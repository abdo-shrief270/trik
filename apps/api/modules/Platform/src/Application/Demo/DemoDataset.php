<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Demo;

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Addresses\Application\Districts;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Campaigns\Application\Campaigns;
use Modules\Commerce\Application\LabStores;
use Modules\Commerce\Domain\Platform;
use Modules\Confirmation\Application\LabSetup;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Identity\Domain\Totp;
use Modules\Orders\Application\OrderHistory;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Domain\PlatformRole;
use Modules\Support\Application\SellerTickets;
use Modules\WhatsApp\Application\LabNumbers;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The demo dataset (`trik:demo`): a demo organisation with two workspaces, people, a connected (fake) store, about 150
 * orders in every confirmation state and risk level, inbox conversations, consents, campaigns, results and a support
 * ticket, so a buyer's developer or a sales demo has a realistic, working Trik in a minute.
 *
 * Safety: both workspaces are System Lab (sandbox) workspaces (ADR 0014): their WhatsApp number is on the lab provider,
 * which never calls anyone, and their store is a lab store. Mail, the queue and live updates are switched off by the
 * command around this class (DemoCommand). The numbers are made up and nothing reaches them.
 *
 * It goes through the modules' Application classes where there is one (organisations, workspaces, numbers, stores,
 * orders, consents, campaigns, tickets, staff). History a real run would take weeks to write (messages, conversations,
 * confirmation runs, risk assessments, delivery results) is inserted directly, with realistic times.
 * Idempotent: a second run finds the demo organisation and creates nothing; `--fresh` deletes only demo data first.
 */
final class DemoDataset
{
    public const string ORGANIZATION = 'Trik Demo';

    public const string DOMAIN = 'demo.trik.test';

    /** The shortest password `--password` accepts (the generated ones are longer). */
    public const int MIN_PASSWORD = 12;

    private const string FASHION = 'fashion';

    private const string ELECTRONICS = 'electronics';

    /** @var array<string, array{name: string, lang: string, orders: int, customers: int, chats: int, prefix: string}> */
    private const array WORKSPACES = [
        self::FASHION => ['name' => 'ليلى للأزياء — Layla Fashion', 'lang' => 'ar', 'orders' => 90, 'customers' => 64, 'chats' => 30, 'prefix' => 'LF'],
        self::ELECTRONICS => ['name' => 'Nile Electronics', 'lang' => 'en', 'orders' => 60, 'customers' => 44, 'chats' => 22, 'prefix' => 'NE'],
    ];

    /** @var array<string, array{status: OrderStatus, weight: int}> the order states, as a share of 100 orders */
    private const array STATES = [
        'new' => ['status' => OrderStatus::New, 'weight' => 9],
        'sent' => ['status' => OrderStatus::Confirming, 'weight' => 12],
        'call_no_reply' => ['status' => OrderStatus::Confirming, 'weight' => 5],
        'call_change' => ['status' => OrderStatus::Confirming, 'weight' => 3],
        'call_address' => ['status' => OrderStatus::Confirming, 'weight' => 2],
        'address_asked' => ['status' => OrderStatus::Confirming, 'weight' => 2],
        'deposit' => ['status' => OrderStatus::AwaitingDeposit, 'weight' => 4],
        'confirmed' => ['status' => OrderStatus::Confirmed, 'weight' => 9],
        'ready' => ['status' => OrderStatus::ReadyToShip, 'weight' => 6],
        'shipped' => ['status' => OrderStatus::Shipped, 'weight' => 10],
        'delivered' => ['status' => OrderStatus::Delivered, 'weight' => 22],
        'returned' => ['status' => OrderStatus::Returned, 'weight' => 6],
        'cancelled' => ['status' => OrderStatus::Cancelled, 'weight' => 10],
    ];

    /** Risk level weights (low, medium, high) by state: deliveries are mostly low, returns mostly high. */
    private const array RISK = [
        'delivered' => [85, 12, 3], 'returned' => [15, 40, 45], 'cancelled' => [30, 40, 30], 'call_no_reply' => [20, 40, 40],
    ];

    private const array RISK_DEFAULT = [55, 30, 15];

    private const array CANCEL_REASONS = ['customer_cancelled' => 4, 'changed_mind' => 3, 'unreachable' => 2, 'wrong_address' => 2, 'price' => 1, 'out_of_stock' => 1, 'duplicate' => 1];

    private Randomizer $random;

    /** @var array{owner: string, admin: string, agent: string, staff?: string} */
    private array $users;

    public function __construct(
        private readonly CreateOrganization $organizations,
        private readonly SandboxWorkspaces $sandbox,
        private readonly Shards $shards,
        private readonly ShardDirectory $directory,
        private readonly TenantContext $tenant,
        private readonly LabNumbers $numbers,
        private readonly LabStores $stores,
        private readonly LabSetup $confirmation,
        private readonly RecordOrder $recordOrder,
        private readonly OrderHistory $history,
        private readonly ContactDirectory $contacts,
        private readonly ContactConsents $consents,
        private readonly Campaigns $campaigns,
        private readonly SellerTickets $tickets,
        private readonly StaffDirectory $staff,
        private readonly Districts $districts,
    ) {
        $this->random = new Randomizer(new Mt19937(20261214));
    }

    /**
     * The demo's logins (one password for all, made for each run unless given; the HQ account, created only when
     * asked for, also needs a code from its authenticator secret, also made for each run).
     *
     * @return array<string, string>
     */
    public static function emails(): array
    {
        return [
            'owner' => 'owner@'.self::DOMAIN, 'admin' => 'admin@'.self::DOMAIN, 'agent' => 'agent@'.self::DOMAIN, 'staff' => 'hq@'.self::DOMAIN,
        ];
    }

    /**
     * The demo organisation's id, or null when there is none: the organisation called "Trik Demo" that the demo owner
     * account owns (a seller's own organisation with the same name is never taken for it, nor deleted by --fresh).
     */
    public function existing(): ?string
    {
        $owner = Catalog::table('users')->where('email', self::emails()['owner'])->value('id');
        if ($owner === null) {
            return null;
        }
        $owned = Catalog::table('workspaces_organization_members')->where('user_id', $owner)->where('role', 'owner')->pluck('organization_id');
        $id = Catalog::table('workspaces_organizations')->where('name', self::ORGANIZATION)->whereIn('id', $owned)->orderBy('created_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * Credentials are never fixed or stored in the repository: the password is the one given (`--password`) or a random
     * one, the HQ secret is always random, and both are returned once, for the command to print (only hashes and the
     * encrypted secret are kept). The HQ owner account exists only with `$withHq`.
     *
     * @return array{created: bool, workspaces: list<array<string, mixed>>, credentials: array{password: string, staff_secret: string|null}|null}
     *
     * @throws \RuntimeException when demo accounts exist without their organisation (a half-deleted demo): use --fresh
     */
    public function run(bool $fresh, ?string $password = null, bool $withHq = false): array
    {
        if ($password !== null && mb_strlen($password) < self::MIN_PASSWORD) {
            throw new \RuntimeException('The demo password needs at least '.self::MIN_PASSWORD.' characters.');
        }

        if ($fresh) {
            $this->wipe();
        }

        $organization = $this->existing();
        if ($organization !== null) {
            return ['created' => false, 'workspaces' => $this->report($organization), 'credentials' => null];
        }
        if (Catalog::table('users')->whereIn('email', array_values(self::emails()))->exists()) {
            throw new \RuntimeException('Demo accounts exist without the demo organisation (a half-deleted demo). Run trik:demo --fresh.');
        }

        $credentials = ['password' => $password ?? Str::password(20, symbols: false), 'staff_secret' => $withHq ? Totp::newSecret() : null];
        $this->users = $this->createUsers($credentials['password'], $credentials['staff_secret']);
        $organization = $this->organizations->handle(self::ORGANIZATION, $this->users['owner'])->id;
        foreach ([$this->users['admin'] => 'admin', $this->users['agent'] => 'member'] as $user => $role) {
            Catalog::table('workspaces_organization_members')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $organization, 'user_id' => $user, 'role' => $role, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        if ($withHq) {
            $this->staff->grant(self::emails()['staff'], PlatformRole::Owner, 'console:trik-demo', 'Demo HQ account (trik:demo --with-hq)');
        }

        foreach (self::WORKSPACES as $key => $spec) {
            $workspace = $this->sandbox->createIn($spec['name'], $this->users['owner'], $organization);
            foreach ([$this->users['admin'] => 'admin', $this->users['agent'] => 'agent'] as $user => $role) {
                Catalog::table('workspaces_members')->insert([
                    'id' => (string) Str::uuid7(), 'workspace_id' => $workspace->id, 'user_id' => $user, 'role' => $role, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->tenant->run($workspace->id, fn () => $this->seedWorkspace($key, $spec, $workspace->id));
            $this->backdateCreatedEvents($workspace->id);
        }

        $first = (string) Catalog::table('workspaces')->where('organization_id', $organization)->orderBy('created_at')->value('id');
        $this->tickets->open($this->users['owner'], $first, 'Orders from Shopify arrive twice', "Hi,\nsome orders show up twice on the board after the store sends an update. Order LF-1007 is an example.\nThanks!", ['source' => 'demo', 'page' => '/confirmations']);

        return ['created' => true, 'workspaces' => $this->report($organization), 'credentials' => $credentials];
    }

    /** Deletes the demo organisation, its workspaces (lab workspaces only) and its accounts. Nothing else. */
    public function wipe(): void
    {
        $organization = $this->existing();
        if ($organization !== null) {
            $workspaces = Catalog::table('workspaces')->where('organization_id', $organization)->get(['id', 'sandbox']);
            foreach ($workspaces as $workspace) {
                if (! $workspace->sandbox) {
                    throw new \RuntimeException('A workspace of the demo organisation is not a lab workspace: refusing to delete it.');
                }
            }
            foreach ($workspaces as $workspace) {
                $this->sandbox->delete((string) $workspace->id);
            }
            Catalog::table('workspaces_organizations')->where('id', $organization)->delete();
        }

        $ids = Catalog::table('users')->whereIn('email', array_values(self::emails()))->pluck('id');
        if ($ids->isNotEmpty()) {
            Catalog::table('personal_access_tokens')->where('tokenable_type', 'like', '%User')->whereIn('tokenable_id', $ids)->delete();
            Catalog::table('users')->whereIn('id', $ids)->delete(); // memberships, staff grants and tickets follow
        }
    }

    // ------------------------------------------------------------------------------------------------ people

    /** @return array{owner: string, admin: string, agent: string, staff?: string} */
    private function createUsers(string $password, ?string $staffSecret): array
    {
        $hash = Hash::make($password);
        $names = ['owner' => 'Mona El-Sayed', 'admin' => 'Karim Fouad', 'agent' => 'Salma Hassan', 'staff' => 'Trik HQ Demo'];
        $ids = [];

        foreach (self::emails() as $key => $email) {
            if ($key === 'staff' && $staffSecret === null) {
                continue; // no HQ account unless asked for (--with-hq)
            }
            $ids[$key] = (string) Str::uuid7();
            Catalog::table('users')->insert([
                'id' => $ids[$key], 'name' => $names[$key], 'email' => $email, 'email_verified_at' => now(), 'password' => $hash,
                // HQ staff need two-step sign-in (ADR 0013): the demo account has it on, with this run's secret
                'two_factor_secret' => $key === 'staff' && $staffSecret !== null ? Crypt::encryptString($staffSecret) : null,
                'two_factor_confirmed_at' => $key === 'staff' ? now() : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        /** @var array{owner: string, admin: string, agent: string, staff?: string} $ids */
        return $ids;
    }

    // ------------------------------------------------------------------------------------------------ one workspace

    /** @param array{name: string, lang: string, orders: int, customers: int, chats: int, prefix: string} $spec */
    private function seedWorkspace(string $key, array $spec, string $workspaceId): void
    {
        $ar = $spec['lang'] === 'ar';
        $now = CarbonImmutable::now();

        // the Lab's number and store: real rows, fenced from the outside world
        $number = $this->numbers->create();
        $numberId = $number['id'];
        $store = $this->stores->create(Platform::Shopify, $this->users['owner']);
        DB::table('commerce_stores')->where('workspace_id', $workspaceId)->where('id', $store['id'])->update(['name' => $ar ? 'laylafashion.myshopify.com' : 'nile-electronics.myshopify.com', 'last_webhook_at' => $now->subMinutes(7), 'backfill' => json_encode(['status' => 'done', 'imported' => $spec['orders']])]);

        // approved templates: the lab's two utility confirmation templates are built in; these are for campaigns
        $campaignTemplate = $ar ? 'summer_sale_ar' : 'new_arrivals_en';
        $this->numbers->approveTemplate($numberId, $campaignTemplate, $spec['lang'], 'MARKETING', [
            ['type' => 'BODY', 'text' => $ar ? 'أهلاً {{1}} 🌸 خصم 20٪ على كل الفساتين لمدة 3 أيام فقط. اطلبي دلوقتي!' : 'Hi {{1}} 👋 New arrivals are in, with 15% off for 3 days. Reply to order!', 'example' => ['body_text' => [[$ar ? 'منى' : 'Mona']]]],
        ]);
        $this->numbers->approveTemplate($numberId, $ar ? 'shipping_update_ar' : 'shipping_update_en', $spec['lang'], 'UTILITY', [
            ['type' => 'BODY', 'text' => $ar ? 'طلبك رقم {{1}} خرج للتوصيل وهيوصلك خلال 24 ساعة.' : 'Your order {{1}} is out for delivery and arrives within 24 hours.', 'example' => ['body_text' => [['1048']]]],
        ]);

        // customers, then their orders
        $people = $this->people($spec['lang'], $spec['customers']);
        $contactIds = $this->contacts->resolve(array_combine(array_column($people, 'phone'), array_column($people, 'name')));
        $orders = $this->seedOrders($key, $spec, $people, $now);

        // everything that follows the orders: confirmation, risk, messages, consents
        $messages = $this->seedConfirmationAndRisk($workspaceId, $numberId, $spec['lang'], $orders, $now);
        $this->seedChats($workspaceId, $numberId, $spec, $people, $messages, $now);
        $this->writeMessages($workspaceId, $numberId, $messages, $contactIds);
        $this->seedConsents($people);
        $this->seedCampaigns($workspaceId, $numberId, $spec, $campaignTemplate, $people, $now);

        $this->confirmation->enable($numberId); // from here on, a new lab order runs the real engine over the lab number
    }

    /**
     * @return list<array{name: string, phone: string}>
     */
    private function people(string $lang, int $count): array
    {
        $first = $lang === 'ar' ? DemoData::FIRST_AR : DemoData::FIRST_EN;
        $last = $lang === 'ar' ? DemoData::LAST_AR : DemoData::LAST_EN;
        $people = [];
        $phones = [];

        while (count($people) < $count) {
            $phone = '20'.$this->pick(['10', '11', '12', '15']).str_pad((string) $this->random->getInt(0, 99_999_999), 8, '0', STR_PAD_LEFT);
            if (isset($phones[$phone])) {
                continue;
            }
            $phones[$phone] = true;
            $people[] = ['name' => $this->pick($first).' '.$this->pick($last), 'phone' => $phone];
        }

        return $people;
    }

    // ------------------------------------------------------------------------------------------------ orders

    /**
     * @param  array{name: string, lang: string, orders: int, customers: int, chats: int, prefix: string}  $spec
     * @param  list<array{name: string, phone: string}>  $people
     * @return list<array<string, mixed>> what happened to each order, for the confirmation, risk and message steps
     */
    private function seedOrders(string $key, array $spec, array $people, CarbonImmutable $now): array
    {
        $ar = $spec['lang'] === 'ar';
        $out = [];
        $states = $this->stateSequence($spec['orders']);
        $riskForced = ['low', 'medium', 'high'];

        foreach ($states as $i => $state) {
            $person = $people[$i < count($people) ? $i : $this->random->getInt(0, count($people) - 1)]; // everyone orders once, some again
            $plan = $this->timeline($state, $now);
            $placed = $plan['placed'];
            $status = self::STATES[$state]['status'];
            $level = $state === 'new' && $riskForced !== [] ? array_shift($riskForced) : $this->riskLevel($state);

            [$address, $quality] = $this->address($ar, $spec['lang']);
            $items = $this->items($spec['lang']);
            $prepaid = $state !== 'deposit' && $this->chance(8);
            $subtotal = array_sum(array_map(fn (OrderItemInput $item): int => $item->total(), $items));
            $discount = $this->chance(20) ? (int) (round($subtotal * 0.1 / 100) * 100) : 0;
            $number = $spec['prefix'].'-'.(1001 + $i);
            $shipped = in_array($status, [OrderStatus::Shipped, OrderStatus::Delivered, OrderStatus::Returned], true);
            $courier = $shipped ? $this->pick(DemoData::COURIERS) : null;

            $order = $this->recordOrder->handle(new OrderInput(
                source: $this->chance(12) ? OrderSource::Chat : OrderSource::Shopify,
                externalId: (string) (5000 + $i),
                number: $number,
                customerPhone: $person['phone'],
                customerName: $person['name'],
                address: $address,
                items: $items,
                placedAt: $placed,
                shipping: $this->chance(25) ? 0 : 6000,
                discount: $discount,
                paymentMethod: $prepaid ? 'prepaid' : 'cod',
                status: $status,
                note: $this->chance(8) ? ($ar ? 'من فضلكم الاتصال قبل التوصيل' : 'Please call before delivery') : null,
                courier: $courier,
                trackingNumber: $courier !== null ? strtoupper(substr(md5($number), 0, 10)) : null,
            ));

            $needsCall = match ($state) {
                'call_no_reply' => 'no_reply', 'call_change' => 'change_requested', 'call_address' => 'address_unclear', default => null,
            };
            $pending = $status->isPendingConfirmation();
            $handler = $this->pick([$this->users['agent'], $this->users['agent'], $this->users['admin']]);
            $updates = [
                'created_at' => $placed, 'updated_at' => $plan['updated'],
                'confirmed_at' => $plan['confirmed'], 'shipped_at' => $plan['shipped'], 'delivered_at' => $plan['delivered'],
                'returned_at' => $plan['returned'], 'cancelled_at' => $plan['cancelled'],
                'needs_call_at' => $needsCall !== null ? $plan['updated'] : null, 'needs_call_reason' => $needsCall,
                'owner_id' => ($needsCall !== null || (! $pending && $this->chance(55))) ? $handler : null,
                'address_needs_fix' => $pending && $quality === 'poor' && $this->chance(60),
            ];
            DB::table('orders_orders')->where('id', $order->id)->update($updates);

            $out[] = [
                'id' => (string) $order->id, 'phone' => $person['phone'], 'name' => $person['name'], 'state' => $state, 'status' => $status,
                'plan' => $plan, 'level' => $level, 'number' => $number, 'handler' => $handler, 'total' => (int) $order->total, 'needs_call' => $needsCall,
                'cancel' => $state === 'cancelled' ? $this->weighted(self::CANCEL_REASONS) : null,
            ];
        }

        return $out;
    }

    /**
     * Each state's share of the orders, in a fixed shuffled order (every state is present, whatever the count).
     *
     * @return list<string>
     */
    private function stateSequence(int $count): array
    {
        $counts = [];
        $remainders = [];
        foreach (self::STATES as $name => $s) {
            $exact = $count * $s['weight'] / 100;
            $counts[$name] = (int) floor($exact);
            $remainders[$name] = $exact - floor($exact);
        }
        arsort($remainders);
        for ($left = $count - array_sum($counts); $left > 0; $left--) {
            $name = (string) array_key_first($remainders);
            $counts[$name]++;
            unset($remainders[$name]);
        }

        $list = [];
        foreach ($counts as $name => $n) {
            array_push($list, ...array_fill(0, max(1, $n), $name));
        }

        return array_slice($this->random->shuffleArray($list), 0, $count);
    }

    /**
     * When things happened to an order that ends in this state: minutes after it was placed, all in the past.
     *
     * @return array<string, mixed>
     */
    private function timeline(string $state, CarbonImmutable $now): array
    {
        $speed = $this->random->getInt(1, 100); // most customers answer within the hour, some after hours, a few the next day
        $confirmAfter = $speed <= 70 ? $this->random->getInt(3, 60) : ($speed <= 90 ? $this->random->getInt(60, 360) : $this->random->getInt(360, 1500));
        $readyAfter = $this->random->getInt(120, 720);
        $shipAfter = $this->random->getInt(360, 1800);
        $deliverAfter = $this->random->getInt(1440, 4320);
        $returnAfter = $this->random->getInt(2880, 8640);
        $cancelAfter = $this->random->getInt(20, 2000);

        // how long ago the last step happened
        [$chain, $age] = match ($state) {
            'new' => [0, $this->random->getInt(10, 1400)],
            'sent', 'deposit', 'address_asked' => [0, $this->random->getInt(30, 2800)],
            'call_no_reply', 'call_change', 'call_address' => [0, $this->random->getInt(180, 3000)],
            'confirmed' => [$confirmAfter, $this->random->getInt(10, 1400)],
            'ready' => [$confirmAfter + $readyAfter, $this->random->getInt(10, 900)],
            'shipped' => [$confirmAfter + $readyAfter + $shipAfter, $this->random->getInt(60, 4000)],
            'delivered' => [$confirmAfter + $readyAfter + $shipAfter + $deliverAfter, $this->random->getInt(60, 40 * 1440)],
            'returned' => [$confirmAfter + $readyAfter + $shipAfter + $deliverAfter + $returnAfter, $this->random->getInt(60, 25 * 1440)],
            default => [$cancelAfter, $this->random->getInt(60, 35 * 1440)],
        };

        $placed = $now->subMinutes($chain + $age);
        $at = fn (int $m): CarbonImmutable => $placed->addMinutes($m);
        $confirmed = $at($confirmAfter);
        $ready = $confirmed->addMinutes($readyAfter);
        $shipped = $ready->addMinutes($shipAfter);
        $delivered = $shipped->addMinutes($deliverAfter);
        $returned = $delivered->addMinutes($returnAfter);

        $reached = fn (array $states): bool => in_array($state, $states, true);

        return [
            'placed' => $placed,
            'confirmed' => $reached(['confirmed', 'ready', 'shipped', 'delivered', 'returned']) ? $confirmed : null,
            'ready' => $reached(['ready', 'shipped', 'delivered', 'returned']) ? $ready : null,
            'shipped' => $reached(['shipped', 'delivered', 'returned']) ? $shipped : null,
            'delivered' => $reached(['delivered', 'returned']) ? $delivered : null,
            'returned' => $reached(['returned']) ? $returned : null,
            'cancelled' => $state === 'cancelled' ? $at($cancelAfter) : null,
            'updated' => $now->subMinutes($age),
        ];
    }

    /** @return list<OrderItemInput> */
    private function items(string $lang): array
    {
        $items = [];
        for ($n = $this->random->getInt(1, 100) <= 70 ? 1 : $this->random->getInt(2, 3); $n > 0; $n--) {
            [$title, $variants, $price] = $this->pick(DemoData::PRODUCTS[$lang]);
            $items[] = new OrderItemInput($title, $this->chance(80) ? 1 : 2, $price, strtoupper(substr(md5($title), 0, 6)), $this->pick($variants));
        }

        return $items;
    }

    /**
     * An Egyptian delivery address from the Addresses dataset: usually complete, sometimes without a street, sometimes
     * a line only a neighbour could follow (these score low and need a fix).
     *
     * @return array{0: Address, 1: 'good'|'fair'|'poor'}
     */
    private function address(bool $ar, string $lang): array
    {
        $roll = $this->random->getInt(1, 100);
        if ($roll > 86) { // poor
            $raw = $this->pick($ar ? DemoData::VAGUE_AR : DemoData::VAGUE_EN);
            $gov = $this->chance(40) ? Governorate::from($this->weighted(DemoData::GOVERNORATES)) : null;

            return [new Address(raw: $raw, governorate: $gov), 'poor'];
        }

        $governorate = Governorate::from($this->weighted(DemoData::GOVERNORATES));
        $pool = $this->districts->forGovernorate($governorate) ?: $this->districts->all();
        $district = $pool[$this->random->getInt(0, count($pool) - 1)];
        $area = $ar ? $district->nameAr : $district->nameEn;
        $landmark = $this->chance(35) ? $this->pick($ar ? DemoData::LANDMARKS_AR : DemoData::LANDMARKS_EN) : null;

        if ($roll > 70) { // fair: where, but no street
            $raw = $ar ? "{$area}، {$governorate->nameAr()}" : "{$area}, {$governorate->value}";

            return [new Address(raw: $raw, governorate: $governorate, area: $area, landmark: $landmark), 'fair'];
        }

        $street = $this->pick($ar ? DemoData::STREETS_AR : DemoData::STREETS_EN);
        $building = (string) $this->random->getInt(1, 90);
        $floor = (string) $this->random->getInt(1, 9);
        $apartment = (string) $this->random->getInt(1, 24);
        $address = new Address(null, $governorate, $area, $street, $building, $floor, $apartment, $landmark);
        $line = $ar
            ? ($address->line() ?? '').'، الدور '.$floor.'، شقة '.$apartment
            : "{$building} {$street}, {$area}, ".$governorate->name.", floor {$floor}, flat {$apartment}".($landmark !== null ? " ({$landmark})" : '');

        return [new Address($line, $governorate, $area, $street, $building, $floor, $apartment, $landmark), 'good'];
    }

    private function riskLevel(string $state): string
    {
        $weights = self::RISK[$state] ?? self::RISK_DEFAULT;

        return $this->weighted(['low' => $weights[0], 'medium' => $weights[1], 'high' => $weights[2]]);
    }

    // ------------------------------------------------------------------------------------------------ confirmation, risk, messages

    /**
     * Writes each order's confirmation run, risk assessment and timeline, and returns the WhatsApp messages the
     * confirmation produced (written with the chats by writeMessages).
     *
     * @param  list<array<string, mixed>>  $orders
     * @return list<array<string, mixed>>
     */
    private function seedConfirmationAndRisk(string $workspaceId, string $numberId, string $lang, array $orders, CarbonImmutable $now): array
    {
        $messages = [];
        $runs = [];
        $assessments = [];
        $events = [];
        $actors = [$this->users['agent'], $this->users['admin']];

        foreach ($orders as $o) {
            $state = (string) $o['state'];
            $plan = $o['plan'];
            /** @var CarbonImmutable $placed */
            $placed = $plan['placed'];
            $templateName = ['name' => "order_confirmation_{$lang}", 'lang' => $lang];
            $event = function (string $type, CarbonImmutable $at, ?string $actor = null, ?array $data = null) use (&$events, $o, $workspaceId): void {
                $events[] = [
                    'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'order_id' => $o['id'], 'type' => $type,
                    'actor_id' => $actor, 'data' => $data === null ? null : json_encode($data), 'created_at' => $at,
                ];
            };

            // risk: the score, the reasons that add up to it, and (from the threshold) the flag
            [$score, $reasons] = $this->risk((string) $o['level']);
            $assessments[] = [
                'order_id' => $o['id'], 'workspace_id' => $workspaceId, 'score' => $score, 'reasons' => json_encode($reasons),
                'inputs' => json_encode(['demo' => true]), 'model' => 'rules-v1', 'flagged_at' => $score >= 70 ? $placed->addMinute() : null, 'computed_at' => $placed->addMinute(),
            ];
            $this->history->recordRisk((string) $o['id'], $score);
            if ($score >= 70) {
                $event('risk_flagged', $placed->addMinute(), null, ['score' => $score, 'threshold' => 70, 'reasons' => array_column(array_slice($reasons, 1, 3), 'code')]);
            }

            if ($state === 'new') {
                continue; // not yet picked up by the confirmation engine
            }

            // the confirmation message the engine sent over the lab number (utility template, read by most customers)
            $sentAt = $placed->addMinute();
            $messageId = (string) Str::uuid7();
            $messages[] = $this->message($messageId, $workspaceId, $numberId, 'out', (string) $o['phone'], 'template', [
                'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $o['phone'], 'type' => 'template',
                'template' => ['name' => $templateName['name'], 'language' => ['code' => $templateName['lang']], 'components' => [['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'text' => $o['name']], ['type' => 'text', 'text' => $o['number']], ['type' => 'text', 'text' => ($o['total'] / 100).' EGP'],
                ]]]],
            ], $sentAt, 'read');
            $event('confirmation_sent', $sentAt, null, ['message_id' => $messageId, 'template' => $templateName['name'], 'attempt' => 1]);
            $event('status_changed', $sentAt, null, ['from' => 'new', 'to' => $state === 'deposit' ? 'awaiting_deposit' : 'confirming', 'channel' => 'whatsapp']);

            $run = ['id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'order_id' => $o['id'], 'number_id' => $numberId, 'messages_sent' => 1, 'reminders_sent' => 0,
                'last_message_id' => $messageId, 'next_action_at' => null, 'resolved_at' => null, 'outcome' => null, 'status' => 'sent', 'created_at' => $placed, 'updated_at' => $plan['updated']];
            $channel = $this->pick(['whatsapp', 'whatsapp', 'whatsapp', 'whatsapp', 'whatsapp', 'whatsapp', 'call', 'call', 'agent']);
            $actor = $this->pick($actors);
            $fromStatus = 'confirming';

            switch ($state) {
                case 'sent':
                case 'deposit':
                case 'address_asked':
                    $run['status'] = $state === 'address_asked' ? 'awaiting_address' : 'sent';
                    $run['outcome'] = $state === 'address_asked' ? 'address_requested' : null;
                    $run['next_action_at'] = $state === 'address_asked' ? null : $now->addMinutes($this->random->getInt(20, 110));
                    if ($this->chance(35)) { // a reminder went out
                        $run['reminders_sent'] = 1;
                        $run['messages_sent'] = 2;
                        $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'out', (string) $o['phone'], 'template', ['type' => 'template', 'template' => ['name' => $templateName['name'], 'language' => ['code' => $templateName['lang']]]], $sentAt->addMinutes(120), 'delivered');
                        $event('confirmation_reminder', $sentAt->addMinutes(120), null, ['message_id' => $messageId, 'template' => $templateName['name'], 'attempt' => 2]);
                    }
                    if ($state === 'address_asked') {
                        $event('address_requested', $sentAt->addMinutes(8), null, ['trigger' => 'confirm', 'channel' => 'whatsapp', 'message_id' => $messageId]);
                    }
                    break;

                case 'call_no_reply':
                case 'call_change':
                case 'call_address':
                    $run['status'] = 'escalated';
                    $run['outcome'] = (string) $o['needs_call'];
                    $run['resolved_at'] = $plan['updated'];
                    if ($state === 'call_change') {
                        $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'in', (string) $o['phone'], 'text', ['text' => $templateName['lang'] === 'ar' ? 'عايزة أغير المقاس' : 'I want to change the size', 'contact_name' => $o['name']], $sentAt->addMinutes(14), 'received');
                        $event('confirmation_reply', $sentAt->addMinutes(14), null, ['action' => 'change']);
                    }
                    if ($state === 'call_no_reply') {
                        $run['reminders_sent'] = 1;
                        $run['messages_sent'] = 2;
                        $event('confirmation_reminder', $sentAt->addMinutes(120), null, ['message_id' => $messageId, 'template' => $templateName['name'], 'attempt' => 2]);
                    }
                    $event('confirmation_escalated', $plan['updated'], null, ['reason' => $o['needs_call']]);
                    $event('needs_call', $plan['updated'], null, ['reason' => $o['needs_call']]);
                    break;

                case 'cancelled':
                    $by = $o['cancel'] === 'customer_cancelled' ? 'whatsapp' : 'agent';
                    $cancelledAt = $plan['cancelled'];
                    $run['status'] = 'resolved';
                    $run['outcome'] = $by === 'whatsapp' ? 'cancelled' : 'settled_elsewhere';
                    $run['resolved_at'] = $cancelledAt;
                    if ($by === 'whatsapp') {
                        $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'in', (string) $o['phone'], 'text', ['text' => $templateName['lang'] === 'ar' ? 'إلغاء' : 'Cancel', 'contact_name' => $o['name'], 'reply_id' => 'cancel'], $cancelledAt, 'received');
                        $event('confirmation_reply', $cancelledAt, null, ['action' => 'cancel']);
                    }
                    $event('status_changed', $cancelledAt, $by === 'agent' ? $actor : null, ['from' => 'confirming', 'to' => 'cancelled', 'channel' => $by, 'reason_code' => $o['cancel']]);
                    break;

                default: // confirmed, ready, shipped, delivered, returned
                    $confirmedAt = $plan['confirmed'];
                    $run['status'] = 'resolved';
                    $run['outcome'] = $channel === 'whatsapp' ? 'confirmed' : 'settled_elsewhere';
                    $run['resolved_at'] = $confirmedAt;
                    if ($channel === 'whatsapp') {
                        $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'in', (string) $o['phone'], 'text', ['text' => $templateName['lang'] === 'ar' ? 'تأكيد' : 'Confirm', 'contact_name' => $o['name'], 'reply_id' => 'confirm'], $confirmedAt, 'received');
                        $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'out', (string) $o['phone'], 'text', ['messaging_product' => 'whatsapp', 'type' => 'text', 'text' => ['body' => $templateName['lang'] === 'ar' ? 'تم تأكيد طلبك ✅ هنشحنه في أقرب وقت.' : 'Your order is confirmed ✅ We will ship it soon.']], $confirmedAt->addMinute(), 'delivered');
                        $event('confirmation_reply', $confirmedAt, null, ['action' => 'confirm']);
                    }
                    $event('status_changed', $confirmedAt, $channel === 'whatsapp' ? null : $actor, ['from' => $fromStatus, 'to' => 'confirmed', 'channel' => $channel]);
                    $previous = 'confirmed';
                    foreach ([['ready', 'ready_to_ship'], ['shipped', 'shipped'], ['delivered', 'delivered'], ['returned', 'returned']] as [$stage, $to]) {
                        if ($plan[$stage] === null) {
                            break;
                        }
                        $event('status_changed', $plan[$stage], $stage === 'delivered' || $stage === 'returned' ? null : $actors[0], ['from' => $previous, 'to' => $to, 'channel' => $stage === 'delivered' || $stage === 'returned' ? 'courier' : 'agent']);
                        $previous = $to;
                    }
            }

            $runs[] = $run;
        }

        foreach (array_chunk($runs, 100) as $chunk) {
            DB::table('confirmation_runs')->insert($chunk);
        }
        foreach (array_chunk($assessments, 100) as $chunk) {
            DB::table('risk_assessments')->insert($chunk);
        }
        foreach (array_chunk($events, 200) as $chunk) {
            DB::table('orders_events')->insert($chunk);
        }

        return $messages;
    }

    /**
     * A score for the level, and the reasons that add up to it (the first is the baseline, the rest what moved it).
     *
     * @return array{0: int, 1: list<array{code: string, points: int, params: array<string, int|float>}>}
     */
    private function risk(string $level): array
    {
        [$score, $others] = match ($level) {
            'high' => [$this->random->getInt(72, 95), array_slice($this->random->shuffleArray([
                ['code' => 'refused_before', 'points' => 30, 'params' => ['count' => 1]],
                ['code' => 'unreachable_before', 'points' => 15, 'params' => ['count' => 1]],
                ['code' => 'high_value', 'points' => 12, 'params' => ['ratio' => 2.4]],
                ['code' => 'address_incomplete', 'points' => 10, 'params' => ['confidence' => 35]],
                ['code' => 'late_night', 'points' => 5, 'params' => ['hour' => 3]],
            ]), 0, 3)],
            'medium' => [$this->random->getInt(35, 65), array_slice($this->random->shuffleArray([
                ['code' => 'first_order', 'points' => 15, 'params' => []],
                ['code' => 'address_incomplete', 'points' => 10, 'params' => ['confidence' => 55]],
                ['code' => 'high_value', 'points' => 10, 'params' => ['ratio' => 1.8]],
            ]), 0, 2)],
            default => [$this->random->getInt(8, 30), [['code' => 'delivered_before', 'points' => -10, 'params' => ['count' => 2]]]],
        };

        $baseline = max(0, $score - array_sum(array_column($others, 'points')));
        $reasons = [['code' => 'baseline', 'points' => $baseline, 'params' => []], ...$others];

        return [min(100, $baseline + array_sum(array_column($others, 'points'))), $reasons];
    }

    // ------------------------------------------------------------------------------------------------ chats and conversations

    /**
     * Customer chats beyond order confirmations: questions, address changes, a return, and a few STOP requests.
     *
     * @param  array{name: string, lang: string, orders: int, customers: int, chats: int, prefix: string}  $spec
     * @param  list<array{name: string, phone: string}>  $people
     * @param  list<array<string, mixed>>  $messages
     */
    private function seedChats(string $workspaceId, string $numberId, array $spec, array $people, array &$messages, CarbonImmutable $now): void
    {
        $ar = $spec['lang'] === 'ar';
        $threads = DemoData::CHATS[$spec['lang']];
        $team = [$this->users['agent'], $this->users['admin'], $this->users['owner']];

        // leads who only wrote (no order yet): the last people of the list never ordered twice, so reuse them
        $chatters = array_slice($this->random->shuffleArray($people), 0, $spec['chats']);
        foreach ($chatters as $n => $person) {
            [$ask, $answer] = $threads[$n % count($threads)];
            [$q, $a] = $ask;
            [$q2, $a2] = $answer;
            $start = $now->subMinutes($n < 6 ? $this->random->getInt(5, 600) : $this->random->getInt(1500, 20 * 1440)); // the first few are recent: open window, unread
            $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'in', $person['phone'], 'text', ['text' => $q, 'contact_name' => $person['name']], $start, 'received');
            if ($n % 3 !== 0 || $n > 5) {
                $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'out', $person['phone'], 'text', ['messaging_product' => 'whatsapp', 'type' => 'text', 'text' => ['body' => $a]], $start->addMinutes(6), 'read', $this->pick($team));
                $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'in', $person['phone'], 'text', ['text' => $q2, 'contact_name' => $person['name']], $start->addMinutes(11), 'received');
                if ($n % 2 === 0 || $n > 5) {
                    $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'out', $person['phone'], 'text', ['messaging_product' => 'whatsapp', 'type' => 'text', 'text' => ['body' => $a2]], $start->addMinutes(15), 'delivered', $this->pick($team));
                }
            }
        }

        // STOP requests (the consents step revokes marketing for these)
        foreach (array_slice($people, -4) as $person) {
            $messages[] = $this->message((string) Str::uuid7(), $workspaceId, $numberId, 'in', $person['phone'], 'text', ['text' => $ar ? 'إيقاف' : 'STOP', 'contact_name' => $person['name']], $now->subDays($this->random->getInt(2, 12)), 'received');
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function message(string $id, string $workspaceId, string $numberId, string $direction, string $phone, string $type, array $body, CarbonImmutable $at, string $status, ?string $sentBy = null): array
    {
        $out = $direction === 'out';

        return [
            'id' => $id, 'workspace_id' => $workspaceId, 'number_id' => $numberId, 'direction' => $direction,
            'provider_message_id' => ($out ? 'wamid.lab.' : 'wamid.demo.').substr(md5($id), 0, 20), 'contact_phone' => $phone, 'type' => $type,
            'body' => json_encode($body), 'status' => $status, 'attempts' => $out ? 1 : 0, 'sent_by' => $sentBy,
            'sent_at' => $out ? $at : null, 'delivered_at' => $out && in_array($status, ['delivered', 'read'], true) ? $at->addSeconds(4) : null,
            'read_at' => $out && $status === 'read' ? $at->addMinutes($this->random->getInt(1, 40)) : null,
            'received_at' => $out ? null : $at, 'created_at' => $at, 'updated_at' => $at,
        ];
    }

    /**
     * Stores the messages and one conversation per customer who has any: the newest message, unread customer
     * messages since the team's last reply, assignees on some, a few closed.
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, string>  $contactIds  phone => contact id
     */
    private function writeMessages(string $workspaceId, string $numberId, array $messages, array $contactIds): void
    {
        foreach (array_chunk($messages, 150) as $chunk) {
            DB::table('whatsapp_messages')->insert($chunk);
        }

        $byPhone = [];
        foreach ($messages as $m) {
            $byPhone[(string) $m['contact_phone']][] = $m;
        }

        $rows = [];
        $n = 0;
        foreach ($byPhone as $phone => $list) {
            usort($list, fn (array $a, array $b): int => $a['created_at'] <=> $b['created_at']);
            $last = $list[count($list) - 1];
            $lastIn = null;
            $unread = 0;
            foreach ($list as $m) {
                if ($m['direction'] === 'in') {
                    $lastIn = $m['created_at'];
                    $unread++;
                } else {
                    $unread = 0;
                }
            }
            $body = json_decode((string) $last['body'], true);
            $preview = is_array($body) ? ($body['text']['body'] ?? $body['text'] ?? ($body['template']['name'] ?? null)) : null;
            $recent = $last['created_at'] > CarbonImmutable::now()->subDays(3);
            $closed = ! $recent && $unread === 0 && $n % 4 === 0;
            $n++;

            $rows[] = [
                'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'contact_id' => $contactIds[$phone], 'status' => $closed ? 'closed' : 'open',
                'assignee_id' => ! $closed && $n % 3 !== 0 ? ($n % 2 === 0 ? $this->users['agent'] : $this->users['admin']) : null, 'number_id' => $numberId,
                'unread_count' => $closed ? 0 : $unread, 'last_message_at' => $last['created_at'], 'last_message_direction' => $last['direction'],
                'last_message_type' => $last['type'], 'last_message_preview' => is_string($preview) ? Str::limit($preview, 190, '') : null,
                'last_inbound_at' => $lastIn, 'closed_at' => $closed ? $last['created_at'] : null, 'created_at' => $list[0]['created_at'], 'updated_at' => $last['created_at'],
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('inbox_conversations')->insert($chunk);
        }
    }

    // ------------------------------------------------------------------------------------------------ consents, campaigns

    /**
     * Everyone who ordered agreed to order messages (utility); most also agreed to marketing; the last four sent STOP.
     *
     * @param  list<array{name: string, phone: string}>  $people
     */
    private function seedConsents(array $people): void
    {
        $phones = array_column($people, 'phone');
        $actor = $this->users['owner'];
        $this->consents->grantPhones($phones, ConsentPurpose::Utility, ConsentSource::Manual, $actor, true);
        $this->consents->grantPhones(array_slice($phones, 0, (int) floor(count($phones) * 0.75)), ConsentPurpose::Marketing, ConsentSource::CsvImport, $actor, true);
        // a STOP ends every broadcast (#127), as RevokeConsentOnStopWords does
        foreach (ConsentPurpose::cases() as $purpose) {
            $this->consents->revokePhones(array_slice($phones, -4), $purpose, ConsentSource::StopWord);
        }
    }

    /**
     * @param  array{name: string, lang: string, orders: int, customers: int, chats: int, prefix: string}  $spec
     * @param  list<array{name: string, phone: string}>  $people
     */
    private function seedCampaigns(string $workspaceId, string $numberId, array $spec, string $template, array $people, CarbonImmutable $now): void
    {
        $ar = $spec['lang'] === 'ar';
        $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $ar ? 'عميلتنا' : 'there']]]];
        $data = fn (string $name): array => ['name' => $name, 'number_id' => $numberId, 'template' => ['name' => $template, 'language' => $spec['lang'], 'components' => $components]];

        // a draft, ready to review and send
        $this->campaigns->create($data($ar ? 'عرض نهاية الأسبوع (مسودة)' : 'Weekend offer (draft)'), $this->users['owner']);

        // a campaign that went out 9 days ago: written as completed, with its delivery results
        $done = $this->campaigns->create($data($ar ? 'تخفيضات الصيف' : 'New arrivals launch'), $this->users['owner']);
        $audience = array_slice(array_column($people, 'phone'), 0, (int) floor(count($people) * 0.75) - 4);
        $started = $now->subDays(9)->setTime(18, 0);
        DB::table('campaigns_campaigns')->where('id', $done->id)->update([
            'status' => 'completed', 'audience_count' => count($audience), 'scheduled_at' => $started->subDay(), 'schedule_at' => $started,
            'started_at' => $started, 'completed_at' => $started->addMinutes(11), 'created_at' => $started->subDays(2), 'updated_at' => $started->addMinutes(11),
        ]);

        $sends = [];
        $count = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0];
        foreach ($audience as $i => $phone) {
            $at = $started->addSeconds($i * 9);
            $outcome = $i % 17 === 0 ? 'failed' : ($i % 11 === 5 ? 'sent' : ($i % 3 === 0 ? 'delivered' : 'read')); // a send's current status
            $count[$outcome]++;
            $sends[] = [
                'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'number_id' => $numberId, 'broadcast_id' => $done->id, 'contact_phone' => $phone,
                'template' => $template, 'provider_message_id' => 'wamid.lab.'.substr(md5($done->id.$phone), 0, 20), 'status' => $outcome, 'attempts' => 1,
                'error' => $outcome === 'failed' ? json_encode(['code' => '131026', 'message' => 'Message undeliverable']) : null,
                'sent_at' => $outcome === 'failed' ? null : $at, 'delivered_at' => in_array($outcome, ['delivered', 'read'], true) ? $at->addSeconds(5) : null,
                'read_at' => $outcome === 'read' ? $at->addMinutes(20 + $i % 90) : null, 'failed_at' => $outcome === 'failed' ? $at : null,
                'created_at' => $at, 'updated_at' => $at,
            ];
        }
        foreach (array_chunk($sends, 100) as $chunk) {
            DB::table('whatsapp_broadcast_sends')->insert($chunk);
        }
        DB::table('whatsapp_broadcast_stats')->insert([
            'broadcast_id' => $done->id, 'workspace_id' => $workspaceId, 'number_id' => $numberId, 'queued' => 0, 'sent' => $count['sent'],
            'delivered' => $count['delivered'], 'read' => $count['read'], 'failed' => $count['failed'], 'cancelled' => 0, 'created_at' => $started, 'updated_at' => $started->addMinutes(11),
        ]);
    }

    // ------------------------------------------------------------------------------------------------ housekeeping

    /**
     * An order's "created" timeline entry is written by RecordOrder at the time of the run, and the timeline is
     * append-only for the app role: put it at the order's placed time as the owner (the demo is never run on a
     * production database).
     */
    private function backdateCreatedEvents(string $workspaceId): void
    {
        DB::connection($this->shards->owner($this->directory->of($workspaceId)))->statement(
            "update orders_events e set created_at = o.placed_at from orders_orders o where o.id = e.order_id and e.type = 'created' and e.workspace_id = ?",
            [$workspaceId],
        );
    }

    /** @return list<array<string, mixed>> */
    private function report(string $organization): array
    {
        $out = [];
        foreach (Catalog::table('workspaces')->where('organization_id', $organization)->orderBy('created_at')->get(['id', 'name']) as $workspace) {
            $out[] = $this->tenant->run((string) $workspace->id, fn (): array => [
                'id' => (string) $workspace->id,
                'name' => (string) $workspace->name,
                'shard' => $this->directory->of((string) $workspace->id),
                'orders' => DB::table('orders_orders')->count(),
                'by_status' => DB::table('orders_orders')->selectRaw('status, count(*) as n')->groupBy('status')->orderBy('status')->pluck('n', 'status')->map(fn ($n): int => (int) $n)->all(),
                'by_stage' => DB::table('orders_orders')->selectRaw('stage, count(*) as n')->groupBy('stage')->orderBy('stage')->pluck('n', 'stage')->map(fn ($n): int => (int) $n)->all(),
                'risk' => [
                    'low' => DB::table('risk_assessments')->where('score', '<', 35)->count(),
                    'medium' => DB::table('risk_assessments')->whereBetween('score', [35, 69])->count(),
                    'high' => DB::table('risk_assessments')->where('score', '>=', 70)->count(),
                ],
                'low_confidence_addresses' => DB::table('orders_orders')->where('address_confidence', '<', 60)->count(),
                'contacts' => DB::table('contacts_contacts')->count(),
                'conversations' => DB::table('inbox_conversations')->count(),
                'messages' => DB::table('whatsapp_messages')->count(),
                'campaigns' => DB::table('campaigns_campaigns')->pluck('status')->countBy()->all(),
                'stop_requests' => DB::table('contacts_consents')->where('source', 'stop_word')->distinct()->count('contact_id'),
            ]);
        }

        return $out;
    }

    /** The current authenticator code for an HQ secret (for printing; it changes every 30 seconds). */
    public static function staffCode(string $secret): string
    {
        return Totp::code($secret, Totp::step(now()->getTimestamp()));
    }

    // ------------------------------------------------------------------------------------------------ random helpers

    /**
     * @template T
     *
     * @param  non-empty-array<int|string, T>  $items
     * @return T
     */
    private function pick(array $items): mixed
    {
        $values = array_values($items);

        return $values[$this->random->getInt(0, count($values) - 1)];
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    /** @param array<string, int> $weights @return string */
    private function weighted(array $weights): string
    {
        $roll = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return (string) $key;
            }
        }

        return (string) array_key_last($weights);
    }
}
