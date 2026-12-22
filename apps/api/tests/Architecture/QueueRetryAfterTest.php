<?php

declare(strict_types=1);

/*
 * The Redis queue hands a reserved job to another worker after `retry_after` seconds, even while the first worker is still
 * running it. Every job's `$timeout` must stay below it, or a long job (an export, a backfill, a media download) runs
 * twice side by side. Checks the config default, the production env example and the Ansible default
 * (docs/runbooks/deploy.md, "Queue retry_after").
 */
it("keeps the queue's retry_after above every job's timeout", function (): void {
    $api = dirname(__DIR__, 2);
    $repo = dirname($api, 2);

    $timeouts = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($api.'/modules', FilesystemIterator::SKIP_DOTS));
    $paths = array_merge(
        array_map(fn (SplFileInfo $f): string => $f->getPathname(), iterator_to_array($files, false)),
        glob($api.'/app/{,*/,*/*/,*/*/*/}*.php', GLOB_BRACE) ?: [],
    );
    foreach ($paths as $path) {
        if (! str_ends_with($path, '.php') || str_contains($path, '/tests/')) {
            continue;
        }
        if (preg_match('/public\s+(?:int\s+)?\$timeout\s*=\s*([\d_]+)\s*;/', (string) file_get_contents($path), $m) === 1) {
            $timeouts[str_replace($api.'/', '', $path)] = (int) str_replace('_', '', $m[1]);
        }
    }
    expect($timeouts)->not->toBeEmpty();
    $longest = max($timeouts);

    preg_match("/'retry_after'\s*=>\s*\(int\)\s*env\('REDIS_QUEUE_RETRY_AFTER',\s*(\d+)\)/", (string) file_get_contents($api.'/config/queue.php'), $default);
    preg_match('/^REDIS_QUEUE_RETRY_AFTER=(\d+)$/m', (string) file_get_contents($repo.'/infra/production/app.env.example'), $example);
    preg_match('/^REDIS_QUEUE_RETRY_AFTER=\{\{ redis_queue_retry_after \| default\((\d+)\) \}\}$/m', (string) file_get_contents($repo.'/infra/ansible/templates/app.env.j2'), $ansible);

    foreach (['config/queue.php' => $default, 'infra/production/app.env.example' => $example, 'infra/ansible/templates/app.env.j2' => $ansible] as $where => $found) {
        expect($found[1] ?? null)->not->toBeNull("REDIS_QUEUE_RETRY_AFTER is missing from {$where}");
        expect((int) $found[1])->toBeGreaterThan($longest, "{$where}: retry_after must exceed the longest job timeout ({$longest} s, ".array_search($longest, $timeouts, true).')');
    }
});
