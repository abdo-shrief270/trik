<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use Modules\Automations\Domain\NameMask;
use Modules\Commerce\Application\AbandonedCarts;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\ContactProfile;
use Modules\Contacts\Application\Segments;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Inbox\Application\ConversationActions;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\CustomerValues;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTracking;
use Modules\Team\Application\WorkingHours;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * What one run knows about its customer, read only when a condition or a variable asks (each source at most once per
 * job): the contact, their conversation's tags and window, their orders' value, consent, the order or cart that started
 * the run, the workspace's opening hours. One object per run and job: never shared (Octane).
 */
final class RunFacts
{
    /** @var array<string, mixed> */
    private array $memo = [];

    /** A test run for someone without `contacts.contacts.view`: the name variables read masked (NameMask). */
    private bool $maskNames = false;

    /** @param array<string, mixed> $context the run's context (order_id, cart_id, keyword…) */
    public function __construct(public readonly string $contactId, public readonly array $context) {}

    /** @return array{id: string, name: string|null, phone: string, language: string|null, attributes: array<string, mixed>, blocked: bool}|null */
    public function contact(): ?array
    {
        /** @var array{id: string, name: string|null, phone: string, language: string|null, attributes: array<string, mixed>, blocked: bool}|null */
        return $this->once('contact', fn (): ?array => app(ContactDirectory::class)->details($this->contactId));
    }

    /** The name variables read masked from now on (a test run for someone who may not see customers). */
    public function maskingNames(): self
    {
        $this->maskNames = true;

        return $this;
    }

    /** ar or en: the contact's language, else Arabic. */
    public function language(): string
    {
        return ($this->contact()['language'] ?? null) === 'en' ? 'en' : 'ar';
    }

    public function order(): ?OrderSnapshot
    {
        $id = $this->context['order_id'] ?? null;

        /** @var OrderSnapshot|null */
        return is_string($id) ? $this->once('order', fn (): ?OrderSnapshot => app(OrderReader::class)->find($id)) : null;
    }

    /** @return array{id: string, total: int|null, currency: string|null, url: string|null}|null */
    public function cart(): ?array
    {
        $id = $this->context['cart_id'] ?? null;

        /** @var array{id: string, total: int|null, currency: string|null, url: string|null}|null */
        return is_string($id) ? $this->once('cart', fn (): ?array => app(AbandonedCarts::class)->find($id)) : null;
    }

    /** @return array{open: bool, number_id: string|null} */
    public function window(): array
    {
        /** @var array{open: bool, number_id: string|null} */
        return $this->once('window', fn (): array => app(ConversationReader::class)->windowForContact($this->contactId));
    }

    /**
     * The facts conditions compare (Domain\Condition), only those asked for.
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function forConditions(array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (str_starts_with($field, 'contact.segment:')) {
                $segment = substr($field, strlen('contact.segment:'));
                $out[$field] = $this->once($field, fn (): bool => app(Segments::class)->contains($segment, $this->contactId));

                continue;
            }
            $out[$field] = match ($field) {
                'contact.language' => $this->language(),
                'contact.attributes' => $this->contact()['attributes'] ?? [],
                'contact.tags' => $this->once('tags', fn (): array => app(ConversationActions::class)->tagIds($this->contactId)),
                'contact.tier' => $this->value()['tier'],
                'contact.orders' => $this->value()['orders'],
                'contact.marketing_consent' => $this->once('consent', fn (): bool => app(ContactConsents::class)->mayReceive($this->contactId, ConsentPurpose::Marketing)),
                'order.status' => $this->order()?->status->value,
                'order.total' => $this->order()?->total,
                'order.payment' => $this->order() === null ? null : ($this->order()->isCod() ? 'cod' : 'prepaid'),
                'conversation.window_open' => $this->window()['open'],
                'time.business_hours' => $this->once('open', fn (): bool => app(WorkingHours::class)->isOpen(now())),
                'message.reply_id' => is_string($this->context['reply_id'] ?? null) ? $this->context['reply_id'] : null,
                default => null,
            };
        }

        return $out;
    }

    /**
     * Values for {{variables}} (Domain\Placeholders): only what the texts name is read.
     *
     * @param  list<string>  $names
     * @return array<string, string|null>
     */
    public function variables(array $names): array
    {
        $language = $this->language();
        $out = [];
        foreach (array_unique($names) as $name) {
            $order = str_starts_with($name, 'order.') ? $this->order() : null;
            $cart = str_starts_with($name, 'cart.') ? $this->cart() : null;
            $out[$name] = match ($name) {
                'contact.name' => $this->maskNames ? NameMask::mask($this->contact()['name'] ?? null) : ($this->contact()['name'] ?? null),
                'contact.first_name' => $this->maskNames ? NameMask::mask(self::firstName($this->contact()['name'] ?? null)) : self::firstName($this->contact()['name'] ?? null),
                'order.number' => $order?->number,
                'order.total' => $order === null ? null : WorkspaceLocale::money($order->total, $order->currency, $language),
                'order.status' => $order?->status->value,
                'order.tracking_url' => $order === null ? null : ($order->trackingUrl ?? $order->trackingNumber),
                // Trik's own tracking page; the courier's address while the pages are off (a template needs a value)
                'order.tracking_page' => $order === null ? null : (OrderTracking::pageUrl($order->id) ?? $order->trackingUrl ?? $order->trackingNumber),
                'order.tracking_number' => $order?->trackingNumber,
                'order.courier' => $order?->courier,
                'cart.url' => $cart['url'] ?? null,
                'cart.total' => $cart === null || $cart['total'] === null ? null : WorkspaceLocale::money($cart['total'], $cart['currency'] ?? 'EGP', $language),
                'keyword' => is_string($this->context['keyword'] ?? null) ? $this->context['keyword'] : null,
                default => null,
            };
        }

        return $out;
    }

    /** @return array{tier: string, orders: int} */
    private function value(): array
    {
        /** @var array{tier: string, orders: int} */
        return $this->once('value', function (): array {
            $v = app(CustomerValues::class)->forContact($this->contactId);

            return ['tier' => ContactProfile::tier($v), 'orders' => $v->orders];
        });
    }

    private static function firstName(?string $name): ?string
    {
        $name = $name === null ? '' : trim($name);

        $parts = preg_split('/\s+/u', $name);

        return $name === '' || $parts === false ? null : $parts[0];
    }

    private function once(string $key, \Closure $load): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $load();
        }

        return $this->memo[$key];
    }
}
