<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Tests\Fixtures\RealProcesses;

it('locks conversations in the order of a batch of messages: neither stops the other', function (): void {
    $real = new RealProcesses;
    try {
        $db = $real->db();
        $number = trim((string) stream_get_contents($real->start('app(App\Support\Tenancy\TenantContext::class)->run($argv[1], function (): void {
            echo app(Modules\WhatsApp\Application\ConnectNumber::class)->handle(Modules\WhatsApp\Domain\Provider::Fake, "PNID-".bin2hex(random_bytes(6)), ["api_key" => "k"])->id;
        });', $real->ws)[1]));
        // the order of the conversations' ids is the reverse of their customers'. Somebody holds the one in the middle: from opposite ends, each
        // writer would now hold the one the other needs next
        $phones = ['201000000001', '201000000002', '201000000003'];
        $contacts = array_map(fn (): string => (string) Str::uuid7(), $phones);
        $talks = array_reverse(array_map(fn (): string => (string) Str::uuid7(), $phones));
        foreach ($phones as $i => $phone) {
            $db->table('contacts_contacts')->insert(['id' => $contacts[$i], 'workspace_id' => $real->ws, 'phone' => $phone, 'created_at' => now(), 'updated_at' => now()]);
            $db->table('inbox_conversations')->insert(['id' => $talks[$i], 'workspace_id' => $real->ws, 'contact_id' => $contacts[$i], 'number_id' => $number, 'last_message_at' => now()->subHour(), 'last_message_direction' => 'in', 'last_message_type' => 'text', 'created_at' => now(), 'updated_at' => now()]);
        }
        $db->beginTransaction();
        $db->table('inbox_conversations')->where('id', $talks[1])->lockForUpdate()->value('id');
        $run = function (string $what) use ($real, $phones, $number): mixed {
            $code = <<<'PHP'
                use Illuminate\Support\Facades\DB;
                [, $ws, $phones, $number] = $argv;
                $phones = explode(',', $phones);
                app(App\Support\Tenancy\TenantContext::class)->run($ws, function () use ($ws, $phones, $number): void {
                    DB::statement("set application_name = 'free-{$ws}'");
                    app(Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (Throwable $e): void {
                        echo $e->getMessage();
                    });
                    try {
                        /* what */
                    } catch (Throwable $e) {
                        echo $e->getMessage();
                    }
                });
                PHP;

            return $real->start(str_replace('/* what */', $what, $code), $real->ws, implode(',', $phones), $number)[1];
        };
        $said = [
            $run('app(Modules\Inbox\Application\RecordFreeWindows::class)->handle(new Modules\WhatsApp\Application\Events\FreeEntryWindowsSeen($ws, array_fill_keys($phones, ["until" => time() + 500_000, "at" => time()])));'),
            $run('DB::transaction(fn () => app(Modules\Inbox\Application\RecordConversationActivity::class)->handle(new Modules\WhatsApp\Application\Events\MessagesLogged($ws, array_map(
                fn (string $phone) => new Modules\WhatsApp\Application\Events\LoggedMessage((string) Illuminate\Support\Str::uuid7(), $number, Modules\WhatsApp\Domain\Direction::Inbound, $phone, "text", now(), "hi"), $phones))));'),
        ];
        $waiting = function () use ($db, $real): int {
            $db->select('select pg_stat_clear_snapshot()');

            return (int) $db->scalar("select count(*) from pg_stat_activity where application_name = ? and wait_event_type = 'Lock'", ["free-{$real->ws}"]);
        };
        for ($end = microtime(true) + 20; $waiting() < 2 && microtime(true) < $end; usleep(20_000));
        expect($waiting())->toBe(2);
        $db->commit();

        expect(array_map(stream_get_contents(...), $said))->toBe(['', ''])
            ->and($db->table('inbox_conversations')->where('workspace_id', $real->ws)->whereNotNull('free_until')->where('last_message_at', '>', now()->subMinutes(5))->count())->toBe(3);
    } finally {
        while ($real->db()->transactionLevel() > 0) {
            $real->db()->rollBack();
        }
        $real->end();
    }
});
