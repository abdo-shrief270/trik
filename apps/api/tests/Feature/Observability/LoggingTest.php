<?php

declare(strict_types=1);

use App\Support\Observability\ErrorReporter;
use App\Support\Observability\Redactor;
use App\Support\Observability\StructuredLogging;
use Illuminate\Contracts\Log\ContextLogProcessor;
use Illuminate\Database\QueryException;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Modules\Platform\Application\FailedJobs;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;

/** A logger built like a channel: the tap, then Laravel's Context processor (as LogManager does). */
function tappedLogger(TestHandler $handler): Logger
{
    $logger = new Logger(new Monolog('test', [$handler]), app('events'));
    (new StructuredLogging)($logger);
    $logger->getLogger()->pushProcessor(app(ContextLogProcessor::class));

    return $logger;
}

it('adds the request, workspace and trace ids, and masks personal data and secrets', function (): void {
    $handler = new TestHandler;
    $logger = tappedLogger($handler);
    Context::add('request_id', 'req-abcdefgh');
    $owner = ownerWithWorkspace();

    inWs($owner['workspace'], fn () => $logger->warning('customer mona@example.com (01012345678) failed', ['token' => 'secret-value', 'order' => ['phone' => '201112345678', 'id' => 'o-1']]));

    $record = $handler->getRecords()[0];
    expect($record->message)->toBe('customer m***@example.com (***678) failed')
        ->and($record->context)->toBe(['token' => '[redacted]', 'order' => ['phone' => '***678', 'id' => 'o-1']])
        ->and($record->extra['request_id'])->toBe('req-abcdefgh')
        ->and($record->extra['workspace_id'])->toBe($owner['workspace']);
});

it('masks personal data in a logged exception\'s message', function (): void {
    config(['observability.logs.format' => 'json']);
    $stream = fopen('php://memory', 'w+');
    $logger = new Logger(new Monolog('test', [new StreamHandler($stream)]), app('events'));
    (new StructuredLogging)($logger);

    $logger->error('insert failed', ['exception' => new RuntimeException('values (01012345678, mona@example.com)')]);

    rewind($stream);
    $raw = (string) stream_get_contents($stream);
    expect($raw)->not->toContain('01012345678')->not->toContain('mona@')
        ->and(json_decode(trim($raw), true)['context']['exception']['message'])->toBe('values (***678, m***@example.com)');
});

it('writes WhatsApp message ids as the Go services do', function (): void {
    $file = json_decode((string) file_get_contents(base_path('../../packages/contracts/fixtures/log-message-ids.json')), true, flags: JSON_THROW_ON_ERROR);
    config(['app.key' => $file['key']]);

    foreach ($file['cases'] as $case) {
        expect(Redactor::text($case['in']))->toBe($case['out']);
    }
});

it('keeps the message ids that a database error quotes out of the log and the error tracker', function (string $sql, array $bindings): void {
    config(['observability.logs.format' => 'json', 'observability.errors.dsn' => 'https://pubkey@errors.example.com/9']);
    $id = 'wamid.HBgMMjAxMDEyMzQ1Njc4FQIAEhg/+0VCMEM0MzFDMjZBMTkxNkUwN0EA==';
    $phone = 'MjAxMDEyMzQ1Njc4'; // 201012345678, as it is inside the id
    $bindings = array_map(fn (string $b): string => sprintf($b, $id), $bindings);
    try {
        DB::transaction(fn () => DB::select($sql, $bindings));
        $this->fail('the statement went through');
    } catch (QueryException $e) {
    }
    expect($e->getMessage())->toContain($phone); // Laravel puts the bindings into it, PostgreSQL the refused value

    $stream = fopen('php://memory', 'w+');
    $logger = new Logger(new Monolog('test', [new StreamHandler($stream)]), app('events'));
    (new StructuredLogging)($logger);
    $logger->error($e->getMessage(), ['exception' => $e]);
    rewind($stream);
    $log = (string) stream_get_contents($stream);
    $event = json_encode((new ErrorReporter)->event($e), JSON_THROW_ON_ERROR);

    foreach ([$log, $event, FailedJobs::summary((string) $e)] as $written) {
        expect($written)->not->toContain($phone)->toContain(Redactor::text($id));
    }
})->with([
    'an id' => ['select ?::uuid', ['%s']],
    'a delivery in JSON' => ['select ?::jsonb, ?::int', ['{"id":"x"}', '%s']],
]);

it('masks the number of an id that PostgreSQL quotes without its beginning', function (): void {
    $json = '{"message_id":"wamid.HBgMMjAxMDEyMzQ1Njc4FQIAEhgUM0E=","emoji":"\u0000"}'; // a reaction with a character that jsonb can't hold
    try {
        DB::transaction(fn () => DB::select('select ?::jsonb', [$json]));
        $this->fail('the statement went through');
    } catch (QueryException $e) {
    }

    expect($e->getMessage())->toContain('...HBgMMjAxMDEyMzQ1Njc4FQ')
        ->and(Redactor::text($e->getMessage()))->toContain('...HBgM***FQ')->not->toContain('MjAxMDEy')->not->toContain('MzQ1Njc4');
});

it('masks in every channel that writes', function (): void {
    foreach (config('logging.channels') as $name => $channel) {
        expect(in_array($name, ['null', 'emergency'], true) || ($channel['tap'] ?? null) === [StructuredLogging::class])->toBeTrue($name);
    }
});

it('writes one JSON object per line when LOG_FORMAT is json', function (): void {
    config(['observability.logs.format' => 'json']);
    $stream = fopen('php://memory', 'w+');
    $logger = new Logger(new Monolog('test', [new StreamHandler($stream)]), app('events'));
    (new StructuredLogging)($logger);

    $logger->info('outbox.relay', ['published' => 3, 'password' => 'x']);

    rewind($stream);
    $line = json_decode(trim((string) stream_get_contents($stream)), true);
    expect($line['message'])->toBe('outbox.relay')
        ->and($line['context'])->toBe(['published' => 3, 'password' => '[redacted]'])
        ->and($line['level_name'])->toBe('INFO');
});

it('can turn the masking off on a developer machine', function (): void {
    config(['observability.logs.redact' => false]);
    $handler = new TestHandler;
    tappedLogger($handler)->info('to 01012345678');

    expect($handler->getRecords()[0]->message)->toBe('to 01012345678');
});

it('taps the configured channels', function (): void {
    foreach (['stack', 'single', 'daily', 'stderr'] as $channel) {
        expect(config("logging.channels.{$channel}.tap"))->toContain(StructuredLogging::class);
    }
});
