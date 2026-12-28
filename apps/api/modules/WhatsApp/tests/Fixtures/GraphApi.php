<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Tests\Fixtures;

use Illuminate\Support\Str;

/** WhatsApp's send endpoint in a process of its own on this machine (graph-api.php): what happens on real connections, many at once. */
final class GraphApi
{
    public readonly string $url;

    private readonly string $files;

    /** @var resource */
    private mixed $process;

    /** @param array<string, mixed> $plan see graph-api.php */
    public function __construct(array $plan = ['ms' => 150])
    {
        $this->files = sys_get_temp_dir().'/graph-api-'.Str::random(12);
        $this->plan($plan);
        touch($this->files.'.asked');
        $process = proc_open([PHP_BINARY, __DIR__.'/graph-api.php', $this->files.'.plan', $this->files.'.asked'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        expect($process)->not->toBeFalse();
        $this->process = $process;
        $this->url = 'http://'.trim((string) fgets($pipes[1]));
    }

    /** @param array<string, mixed> $plan */
    public function plan(array $plan): void
    {
        file_put_contents($this->files.'.new', json_encode($plan, JSON_THROW_ON_ERROR));
        rename($this->files.'.new', $this->files.'.plan'); // never read half written
    }

    /** @return list<array{at: float, to: string, open: int, kept: int, head: string, tag: string|null}> */
    public function asked(): array
    {
        // the other process may be in the middle of a line: what comes after the last line's end is read next time
        $lines = explode("\n", (string) file_get_contents($this->files.'.asked'));
        array_pop($lines);

        return array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    }

    /** How often each customer was asked for. @return array<string, int> */
    public function times(): array
    {
        return array_count_values(array_column($this->asked(), 'to'));
    }

    public function stop(): void
    {
        proc_terminate($this->process, SIGKILL);
        proc_close($this->process);
        array_map(unlink(...), glob($this->files.'.*') ?: []);
    }
}
