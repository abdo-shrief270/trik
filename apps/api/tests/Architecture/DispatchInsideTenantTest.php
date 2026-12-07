<?php

declare(strict_types=1);

/*
 * `X::dispatch()` returns a PendingDispatch, which queues the job when it is destroyed. Returned from an arrow function
 * passed to TenantContext::run(), it is destroyed after run() has restored the previous context, so the job is queued
 * without its workspace (QueueTenancy reads the context when the payload is built) and fails with "No workspace is
 * active". The confirmation tick did this in production: every reminder job failed, millions of failed jobs. Dispatch
 * inside a run() with a statement (`function () use (…): void { X::dispatch(…); }`).
 */
it('never dispatches a job as the value of an arrow function given to a tenant run', function (): void {
    $root = dirname(__DIR__, 2);
    $offenders = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/modules', FilesystemIterator::SKIP_DOTS));
    $paths = array_merge(
        array_map(fn (SplFileInfo $f): string => $f->getPathname(), iterator_to_array($files, false)),
        glob($root.'/app/{,*/,*/*/,*/*/*/}*.php', GLOB_BRACE) ?: [],
    );

    foreach ($paths as $path) {
        if (! str_ends_with($path, '.php') || str_contains($path, '/tests/')) {
            continue;
        }
        $source = (string) file_get_contents($path);
        if (preg_match_all('/->run(?:ReadOnly)?\([^;]*?fn\s*\([^)]*\)\s*(?::\s*[\w\\\\?]+\s*)?=>\s*(?:[\w\\\\]+::dispatch|dispatch)\(/s', $source, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [, $offset]) {
                $offenders[] = str_replace($root.'/', '', $path).':'.(substr_count($source, "\n", 0, $offset) + 1);
            }
        }
    }

    expect($offenders)->toBe([]);
});
