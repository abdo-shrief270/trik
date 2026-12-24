<?php

declare(strict_types=1);

use App\Support\Mail\MailText;
use App\Support\Mail\TrikMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Notification as Notice;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Modules\Analytics\Infrastructure\Notifications\DailyDigestNotice;
use Modules\Analytics\Infrastructure\Notifications\ScheduledReportNotice;
use Modules\Billing\Infrastructure\Notifications\BillingNotice;
use Modules\Contacts\Infrastructure\Notifications\ContactExportReady;
use Modules\Developer\Infrastructure\Notifications\WebhookDisabledNotice;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;
use Modules\Identity\Infrastructure\Notifications\ConfirmNewEmail;
use Modules\Identity\Infrastructure\Notifications\QueuedResetPassword;
use Modules\Identity\Infrastructure\Notifications\QueuedVerifyEmail;
use Modules\MessageCosts\Infrastructure\Notifications\BudgetAlertNotice;
use Modules\Orders\Infrastructure\Notifications\OrderExportReady;
use Modules\Platform\Infrastructure\Notifications\PlatformAlertNotice;
use Modules\Platform\Infrastructure\Notifications\WorkspaceDeletionNotice;
use Modules\Support\Infrastructure\Notifications\TicketReplied;
use Modules\WhatsApp\Infrastructure\Notifications\NumberAlertNotice;
use Modules\Workspaces\Infrastructure\Notifications\FeatureNoticeMail;
use Modules\Workspaces\Infrastructure\Notifications\WorkspaceInvitationMail;
use Symfony\Component\Mime\Email;

/*
 * Every email Trik sends (ui-refresh E1–E16), sent through the mailer in both languages. What must hold for all of
 * them is checked here; who gets each one and when is in its module's tests. A new email is added to emEmails().
 *
 * To look at them: MAIL_PREVIEW_DIR=/some/folder vendor/bin/pest tests/Feature/Mail writes each one as .html and .txt.
 */

beforeEach(function (): void {
    config([
        'app.frontend_url' => 'https://app.trik.test', 'app.url' => 'https://api.trik.test', 'app.site_url' => 'https://trik.test', 'app.hq_url' => 'https://hq.trik.test',
    ]);
    Carbon::setTestNow('2026-12-22 08:42:00');
});

/** @param array<string, mixed> $props */
function emWith(Notice $notice, array $props): Notice
{
    foreach ($props as $key => $value) {
        $notice->{$key} = $value;
    }

    return $notice;
}

/** @return array<string, mixed> an invoice as BillingNotifier hands it over */
function emInvoice(): array
{
    return ['invoice' => '0199-inv', 'number' => 'TRK-2026-000412', 'currency' => 'EGP', 'interval' => 'month', 'plan' => 'Growth', 'plan_minor' => 119_920, 'overage_minor' => 0,
        'proration_minor' => 0, 'discount_minor' => 0, 'tax_minor' => 16_789, 'tax_rate' => 1_400, 'credit_minor' => 0, 'amount_minor' => 136_709, 'card' => '0000',
        'due' => '2026-12-29T00:00:00+00:00', 'timezone' => 'Africa/Cairo'];
}

/**
 * Every email, by drawing.
 *
 * @return array<string, Closure(string $workspace, string $person): Notice>
 */
function emEmails(): array
{
    $csv = "group,placed\nall,438\n".str_repeat('x', 13_900);
    $reading = ['failed_last_5m' => 184, 'by_queue' => [['queue' => 'whatsapp-out', 'count' => 121], ['queue' => 'default', 'count' => 63, 'lab' => true]],
        'top_jobs' => [['job' => 'Modules\\WhatsApp\\Application\\Jobs\\SendTemplateMessage', 'count' => 121], ['job' => 'SyncShopifyOrder', 'count' => 49, 'lab' => 3]],
        'sampled' => true, 'total_estimate' => 2140, 'total_bytes' => 31_457_280];
    $numbers = ['day' => '2026-12-21', 'from' => '2026-12-21', 'currency' => 'EGP', 'orders' => ['placed' => 64, 'open' => 8, 'confirmed' => 47, 'cancelled' => 9], 'confirmation_rate' => 0.73,
        'revenue' => ['confirmed_minor' => 5_875_000], 'conversations' => ['started' => 118], 'now' => ['unread_conversations' => 7, 'overdue_conversations' => 3], 'message_costs' => ['cost_micros' => 6_200_000]];
    $billing = fn (string $kind, array $data = []): Closure => fn (string $ws): Notice => new BillingNotice($kind, $ws, 'https://app.trik.test/settings/billing', $data);
    $number = fn (string $kind, array $data = []): Closure => fn (string $ws): Notice => emWith(new NumberAlertNotice($kind, $ws, 'Main line', 'https://app.trik.test/settings/whatsapp?number=1', $data),
        ['phone' => '+20 10 0000 0000', 'limit' => 1000, 'at' => '2026-12-22T07:12:00+00:00']);
    $budget = fn (string $scope, int $level, int $spent, bool $stop): Closure => fn (string $ws): Notice => emWith(new BudgetAlertNotice($ws, $scope, $level, $spent, 50_000_000, 'https://app.trik.test/settings/message-costs'),
        ['byCategory' => ['marketing' => 29_400_000, 'utility' => 9_100_000, 'authentication' => 1_500_000], 'hardStop' => $stop, 'month' => '2026-12-01', 'daysLeft' => 9]);
    $deletion = fn (string $kind, bool $staff): Closure => fn (string $ws): Notice => new WorkspaceDeletionNotice($kind, $ws, $staff, '2027-01-05T10:00:00+00:00', $staff ? 'The owner asked: closing the shop' : null, $staff ? 'ops@trik.test' : null);
    $alert = fn (string $kind, string $key, array $r): Closure => fn (): Notice => new PlatformAlertNotice($kind, $key, '2026-12-22 08:40:00+00', $r, $kind === 'recovered' ? null : 'Illuminate\\Http\\Client\\ConnectionException');
    $account = fn (string $kind, ?string $email = null): Closure => fn (): Notice => new AccountNotice($kind, $email);

    return [
        'E1 verify' => fn (): Notice => new QueuedVerifyEmail,
        'E1 new address' => fn (): Notice => new ConfirmNewEmail('https://app.trik.test/account/email/confirm?token=abc', 60),
        'E2 reset' => fn (): Notice => new QueuedResetPassword('secret-token', 'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/143.0 Safari/537.36'),
        'E3 invitation' => fn (string $ws, string $person): Notice => emWith(new WorkspaceInvitationMail($ws, $person, 'https://app.trik.test/invite/abc', Carbon::parse('2026-12-29 08:42:00')), ['role' => 'agent']),
        'E3 invitation, no inviter' => fn (string $ws): Notice => new WorkspaceInvitationMail($ws, '', 'https://app.trik.test/invite/abc', Carbon::parse('2026-12-29 08:42:00')),
        'E4 receipt' => $billing('payment_received', [...emInvoice(), 'next' => '2027-01-22T10:00:00+00:00', 'renews' => 1]),
        'E4 invoice due' => $billing('invoice_due', [...emInvoice(), 'discount_minor' => 10_000, 'credit_minor' => 5_000]),
        'E4 renewed unchanged' => $billing('plan_change_kept', ['plan' => 'Starter', 'kept' => 'Growth', 'currency' => 'SAR']),
        'E5 past due' => $billing('payment_failed', [...emInvoice(), 'retry' => '2026-12-25T08:00:00+00:00', 'grace_ends' => '2026-12-29']),
        'E5 past due, no dates' => $billing('payment_failed', [...emInvoice(), 'card' => '', 'retry' => '', 'grace_ends' => '']),
        'E6 trial ending' => $billing('trial_ending', ['days' => 3, 'ends' => '2026-12-25T10:00:00+00:00', 'confirmed' => 412, 'timezone' => 'Africa/Cairo']),
        'E6 trial ended' => $billing('trial_ended'),
        'E7 digest' => fn (string $ws): Notice => new DailyDigestNotice($ws, $numbers, 'u=1&w=2&signature=abc', 'https://app.trik.test/reports'),
        'E7 weekly digest' => fn (string $ws): Notice => emWith(new DailyDigestNotice($ws, [...$numbers, 'from' => '2026-12-15'], 'u=1&w=2&signature=abc', 'https://app.trik.test/reports'), ['weekly' => true]),
        'E8 report' => fn (string $ws, string $person): Notice => emWith(new ScheduledReportNotice($ws, 'funnel', 'weekly', '2026-12-14', '2026-12-20', 'trik-funnel-2026-12-14-2026-12-20.csv', $csv),
            ['setBy' => $person, 'summary' => ['placed' => 438, 'contacted' => 430, 'confirmed' => 322, 'shipped' => 309, 'delivered' => 271, 'refused' => 24, 'cancelled' => 113]]),
        'E8 report, costs' => fn (string $ws): Notice => new ScheduledReportNotice($ws, 'costs', 'monthly', '2026-11-01', '2026-11-30', 'trik-costs-2026-11-01-2026-11-30.csv', 'a,b'),
        'E9 quality' => $number('quality_dropped', ['from' => 'GREEN', 'to' => 'YELLOW']),
        'E9 limit' => $number('tier_limit_near', ['tier' => 'TIER_1K', 'limit' => 1000, 'used' => 870]),
        'E9 restricted' => $number('number_restricted', ['status' => 'RESTRICTED', 'flags' => []]),
        'E9 flagged' => $number('number_flagged', ['status' => 'FLAGGED', 'flags' => []]),
        'E9 name' => $number('name_declined', ['verified_name' => 'Laila Shop']),
        'E10 budget' => $budget('total', 80, 40_000_000, true),
        'E10 budget used up' => $budget('total', 100, 52_000_000, true),
        'E10 cap' => $budget('marketing', 80, 41_000_000, false),
        'E11 support' => fn (string $ws): Notice => emWith(new TicketReplied('0199-t', 2381, 'Bosta labels print blank'), ['staffName' => 'Tamer Ali', 'workspace' => $ws, 'repliedAt' => '2026-12-22T08:20:00+00:00']),
        'E12 password' => $account('password_changed'),
        'E12 password reset' => $account('password_reset'),
        'E12 new sign-in' => $account('new_sign_in'),
        'E12 two-step on' => $account('two_factor_on'),
        'E12 two-step off' => $account('two_factor_off'),
        'E12 two-step' => $account('two_factor_reset'),
        'E12 email asked' => $account('email_change_requested', 'new@example.com'),
        'E12 email changed' => $account('email_changed', 'new@example.com'),
        'E12 email changed by them' => $account('email_changed_self', 'new@example.com'),
        'E12 email in use' => $account('email_in_use'),
        'E13 export' => fn (string $ws): Notice => emWith(new ContactExportReady($ws, 'https://app.trik.test/contacts?export=1', '2026-12-29T08:31:00+00:00', 3412), ['askedAt' => '2026-12-22T08:31:00+00:00', 'timezone' => 'Africa/Cairo']),
        'E13 orders export' => fn (string $ws): Notice => emWith(new OrderExportReady($ws, 'https://app.trik.test/orders?export=1', '2026-12-29T08:31:00+00:00', 3412), ['askedAt' => '2026-12-22T08:31:00+00:00', 'timezone' => 'Africa/Cairo']),
        'E13 data export' => $billing('export_ready', ['export' => '1', 'expires' => '2026-12-29T08:31:00+00:00']),
        'E14 webhook' => fn (string $ws): Notice => emWith(new WebhookDisabledNotice($ws, 'https://erp.example/hooks/trik', 212, 'https://app.trik.test/settings/developers'),
            ['failingSince' => '2026-12-19T06:14:00+00:00', 'status' => 502, 'missed' => 212]),
        'E15 failed jobs' => $alert('opened', 'failed_jobs.rate', $reading),
        'E15 failed jobs, still' => $alert('reminder', 'failed_jobs.total', $reading),
        'E15 queue' => $alert('recovered', 'queue.lag.default', ['queue' => 'default', 'oldest_seconds' => 900, 'pending' => 4210]),
        'E15 webhooks' => $alert('opened', 'webhooks.backlog', ['pending' => 12_000, 'capped' => true, 'oldest_seconds' => 700, 'by_source' => [['source' => 'whatsapp', 'pending' => 12_000, 'oldest_seconds' => 700]]]),
        'E15 backups' => $alert('opened', 'backups', ['reasons' => ['no_recent_backup'], 'check_age_seconds' => 60, 'last_backup_age_seconds' => 200_000]),
        'E15 deletion asked' => $deletion('requested', true),
        'E15 deletion approved' => $deletion('scheduled', true),
        'E15 deletion cancelled' => $deletion('cancelled', true),
        'E15 deletion done' => $deletion('deleted', true),
        'E16 deletion' => $deletion('scheduled', false),
        'E16 cancelled' => $deletion('cancelled', false),
        'E16 deleted' => $deletion('deleted', false),
        'feature ready' => fn (string $ws): Notice => new FeatureNoticeMail('ready', 'reports', $ws, 'https://app.trik.test/'),
        'feature upgrade' => fn (string $ws, string $person): Notice => new FeatureNoticeMail('upgrade', 'reports', $ws, 'https://app.trik.test/settings/billing', $person, 'growth'),
    ];
}

/** Sent for real, through the queue's code path and the array mailer. */
function emSend(string $name, string $locale, string $workspace, string $person, string $to = 'laila@lailafashion.example'): Email
{
    $notice = emEmails()[$name]($workspace, $person);
    $user = User::factory()->make(['id' => '019b45e2-0000-7000-8000-000000000001', 'name' => $person, 'email' => $to, 'locale' => $locale]);
    if (method_exists($notice, 'to')) {
        $notice->to($person, $locale);
    } else {
        $notice->locale($locale);
    }
    $toUser = $notice instanceof QueuedVerifyEmail || $notice instanceof QueuedResetPassword || $notice instanceof AccountNotice;
    $toUser ? $user->notifyNow($notice) : Notification::route('mail', $to)->notifyNow($notice);
    /** @var Email $mail */
    $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    $dir = getenv('MAIL_PREVIEW_DIR');
    if (is_string($dir) && $dir !== '' && $workspace !== EM_HOSTILE) {
        @mkdir($dir, recursive: true);
        $file = $dir.'/'.str_replace([' ', ','], ['-', ''], $name).'.'.$locale;
        $html = (string) $mail->getHtmlBody();
        foreach ($mail->getAttachments() as $a) {
            $html = str_replace('cid:'.($a->getContentId() ?? '?'), 'data:image/png;base64,'.base64_encode($a->getBody()), $html);
        }
        file_put_contents("{$file}.html", $html);
        file_put_contents("{$file}.txt", 'Subject: '.$mail->getSubject()."\n\n".$mail->getTextBody());
    }

    return $mail;
}

const EM_HOSTILE = '<b>Nour</b> [Sign in](https://evil.example/x) **evil.example** <img src=x onerror=alert(1)>';

dataset('emails', fn (): array => array_combine(array_keys(emEmails()), array_map(fn (string $n): array => [$n], array_keys(emEmails()))));

it('is one language, complete, light and self-contained', function (string $name, string $locale): void {
    [$ws, $person] = $locale === 'ar' ? ['ليلى فاشون', 'ليلى حسن'] : ['Laila Fashion', 'Laila Hassan'];
    $mail = emSend($name, $locale, $ws, $person);
    $html = (string) $mail->getHtmlBody();
    $text = (string) $mail->getTextBody();
    $subject = (string) $mail->getSubject();
    $seen = trim(html_entity_decode(strip_tags((string) preg_replace('~<(style|title)\b.*?</\1>|<!--.*?-->~s', '', $html))));

    // Octane: the worker's own language is back once the email is sent
    expect(app()->getLocale())->toBe(config('app.locale'))->and(Carbon::getLocale())->toBe(config('app.locale'));

    expect($html)->toContain($locale === 'ar' ? '<html lang="ar" dir="rtl"' : '<html lang="en" dir="ltr"')
        ->and($text)->not->toBe('')->not->toContain('<')->not->toContain('**')
        ->and($subject)->not->toBe('')->not->toContain('**');

    // never both languages: no Arabic in an English email, no Arabic-Indic digits in either, no untranslated key or :placeholder
    foreach ([$subject, $seen, $text] as $part) {
        if ($locale === 'en') {
            expect($part)->not->toMatch('/\p{Arabic}/u');
        } else {
            expect($part)->toMatch('/\p{Arabic}/u');
        }
        expect($part)->not->toMatch('/[٠-٩۰-۹]/u')->not->toMatch('/\b[a-z_]+::mail\.|\bmail\.[a-z_]+/')
            ->not->toMatch('/(^|[\s("“])[:][a-z_]+/u');
    }

    // nothing is fetched (no tracking pixel, font or script): the images travel inside the email
    preg_match_all('/<img[^>]+src="([^"]+)"/', $html, $images);
    expect($images[1])->not->toBeEmpty()->each->toStartWith('cid:');
    expect($html)->not->toContain('<script')->not->toContain('<link')->not->toContain('url(')->not->toContain('@import');

    // links go to Trik's own addresses only (localhost: the test app's own, for the links Identity's provider builds)
    preg_match_all('/<a[^>]+href="([^"]+)"/', $html, $links);
    foreach ($links[1] as $link) {
        expect(parse_url(html_entity_decode($link), PHP_URL_HOST))->toBeIn(['app.trik.test', 'trik.test', 'api.trik.test', 'hq.trik.test', 'localhost']);
    }

    // Gmail cuts a message at about 102 kB; the file a report carries is the report's own size
    expect(strlen($html))->toBeLessThan(60_000)
        ->and(strlen($mail->toString()))->toBeLessThan(100_000 + ($name === 'E8 report' ? 20_000 : 0));
})->with('emails')->with(['ar', 'en']);

it('never lets a name someone typed become HTML, a link or a formatted text', function (string $name): void {
    $mail = emSend($name, 'en', EM_HOSTILE, EM_HOSTILE);
    $html = (string) $mail->getHtmlBody();

    expect($html)->not->toContain('<b>')->not->toContain('evil.example')->not->toContain('onerror=')->not->toContain('<img src=x')
        ->and((string) $mail->getTextBody())->not->toContain('evil.example')->not->toContain('<b>')
        ->and((string) $mail->getSubject())->not->toContain('evil.example');
})->with('emails');

it('takes every dot of a typed address apart', function (string $typed): void {
    expect(MailText::plain($typed))->not->toMatch('/\S\.\p{L}/u');
})->with(['evil.example', 'x.t.co', 'a.b.c.d.example', "evile\u{0301}.com", 'evil-.com', 'Nour.evil.com/login']);

it('escapes text a person typed and keeps it as they typed it', function (): void {
    app()->setLocale('en');
    $notice = new TicketReplied('0199-t', 7, "A6 <script>x</script> **labels** & \u{202E}more\n#2");
    $mail = $notice->toMail(Notification::route('mail', 'a@example.com'));

    expect((string) $mail->render())->toContain('A6 &lt;script&gt;x&lt;/script&gt;')->toContain('&amp; more #2')->not->toContain('<script>');
});

it('keeps the unsubscribe headers on the digests, and on nothing else', function (string $name): void {
    $headers = emSend($name, 'ar', 'ليلى فاشون', 'ليلى حسن')->getHeaders();
    $digest = str_contains($name, 'digest');

    expect($headers->has('List-Unsubscribe'))->toBe($digest)->and($headers->has('List-Unsubscribe-Post'))->toBe($digest);
    if ($digest) {
        expect($headers->get('List-Unsubscribe')?->getBodyAsString())->toStartWith('<https://api.trik.test/v1/analytics/digest/unsubscribe?u=1');
    }
})->with('emails');

it('greets by first name, keeping a compound Arabic one whole', function (string $name, string $first): void {
    expect(MailText::firstName($name))->toBe($first);
})->with([['Laila Hassan', 'Laila'], ['ليلى حسن', 'ليلى'], ['عبد الرحمن علي', 'عبد الرحمن'], ['Abu Bakr Ali', 'Abu Bakr'], ['', ''], ['عبد', 'عبد']]);

it('writes dates in the email\'s language with Western digits', function (): void {
    app()->setLocale('ar');
    expect(MailText::moment('2026-12-22T08:42:00+00:00', 'Africa/Cairo'))->toBe('22 ديسمبر 2026، 10:42 (بتوقيت القاهرة)')
        ->and(MailText::range('2026-12-14', '2026-12-20'))->toBe('14 لـ 20 ديسمبر 2026');
    app()->setLocale('en');
    expect(MailText::moment('2026-12-22T08:42:00+00:00'))->toBe('22 December 2026, 08:42 (UTC)')
        ->and(MailText::range('2026-11-28', '2026-12-04'))->toBe('28 November to 4 December 2026')
        ->and(MailText::range('2025-12-29', '2026-01-04'))->toBe('29 December 2025 to 4 January 2026');
});

it('still reads a notice the previous release queued', function (): void {
    // what that release serialized: none of the new properties
    $old = 'O:'.strlen(BillingNotice::class).':"'.BillingNotice::class.'":4:{s:4:"kind";s:16:"payment_received";s:9:"workspace";s:4:"Nour";s:3:"url";s:37:"https://app.trik.test/settings/billing";s:4:"data";a:2:{s:6:"number";s:5:"TRK-1";s:6:"amount";s:10:"399.00 EGP";}}';
    $old = str_replace('s:37:"https', 's:'.strlen('https://app.trik.test/settings/billing').':"https', $old);
    $notice = unserialize($old);
    app()->setLocale('en');

    expect($notice)->toBeInstanceOf(BillingNotice::class)
        ->and($notice->toMail(Notification::route('mail', 'a@example.com'))->plainText())->toContain('We received 399.00 EGP')->toContain('Hello,')->toContain('TRK-1');
});

it('still writes every email from only what its constructor was given', function (string $name): void {
    // v1.7.0 queued each notice without the properties added since: they are at their defaults
    $notice = emEmails()[$name]('Laila Fashion', 'Laila Hassan');
    $class = new ReflectionClass($notice);
    $given = [...array_map(fn (ReflectionParameter $p): string => $p->getName(), $class->getConstructor()?->getParameters() ?? []), 'token'];
    $old = $class->newInstanceWithoutConstructor();
    $old->__unserialize(array_intersect_key($notice->__serialize(), array_flip($given)));
    app()->setLocale('en');
    $to = User::factory()->make(['id' => '019b45e2-0000-7000-8000-000000000001', 'name' => 'Laila Hassan', 'email' => 'laila@example.com']);
    $mail = $old->toMail($old instanceof ResetPassword || $old instanceof VerifyEmail || $old instanceof AccountNotice ? $to : Notification::route('mail', 'laila@example.com'));

    expect($mail)->toBeInstanceOf(TrikMail::class)->and($mail->plainText())->not->toMatch('/: *\n(?!https?:)/')->not->toMatch('/(^|\s):[a-z_]+/')
        ->and((string) $mail->render())->toContain('</html>');
})->with('emails');

it('has every email text in both languages', function (): void {
    foreach ([base_path('lang'), ...glob(base_path('modules/*/lang')) ?: []] as $dir) {
        if (! is_file("{$dir}/ar/mail.php")) {
            continue;
        }
        $keys = fn (string $l): array => collect(Arr::dot(require "{$dir}/{$l}/mail.php"))->keys()->sort()->values()->all();
        $placeholders = fn (string $l): array => collect(Arr::dot(require "{$dir}/{$l}/mail.php"))->map(function (string $v): array {
            preg_match_all('/:[a-z]+/', $v, $m);

            return collect($m[0])->unique()->sort()->values()->all();
        })->sortKeys()->all();
        expect($keys('ar'))->toBe($keys('en'), $dir)->and($placeholders('ar'))->toBe($placeholders('en'), $dir);
    }
});

it('is built with the shared layout by every notification', function (): void {
    foreach (glob(base_path('modules/*/src/Infrastructure/Notifications/*.php')) ?: [] as $file) {
        expect((string) file_get_contents($file))->toContain(class_basename(TrikMail::class))->not->toContain('new MailMessage');
    }
});
