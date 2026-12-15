<?php

declare(strict_types=1);

/*
 * Cached security state goes through App\Support\Cache\Generational (#514). Plain forget-on-change lets a read that
 * loaded the database before the change commit put the old value back after the forget: a suspended workspace stayed
 * active (or a lowered limit stayed raised) until the entry expired. These classes must not touch the cache directly,
 * and nothing may forget their keys by name: a change bumps the generation (invalidate()).
 */
it('keeps cached security state on generations: no direct cache calls in the classes that hold it', function (): void {
    $root = dirname(__DIR__, 2);
    $classes = [
        'app/Support/Workspaces/WorkspaceStatus.php',
        'app/Support/Features/Features.php',
        'app/Support/Maintenance/Maintenance.php',
        'modules/Platform/src/Application/PlatformAccountLimits.php',
        'modules/Billing/src/Application/AccessCache.php',
        'modules/Billing/src/Application/Plans.php',
    ];
    $offenders = [];
    foreach ($classes as $file) {
        $code = (string) file_get_contents($root.'/'.$file);
        expect($code)->toContain('Generational::');
        if (preg_match('/\bCache::|Facades\\\\Cache\b|cache\(\)|Cache::store/', $code) === 1) {
            $offenders[] = $file;
        }
    }

    expect($offenders)->toBe([]);
});

it('never forgets a generational key by name', function (): void {
    $root = dirname(__DIR__, 2);
    $offenders = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app'));
    $modules = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/modules'));
    foreach ([$files, $modules] as $iterator) {
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            if (! str_ends_with($path, '.php') || str_contains($path, '/tests/')) {
                continue;
            }
            foreach (file($path) ?: [] as $n => $line) {
                if (preg_match('/(Cache::|cache\(\)->)(forget|delete|put|set|forever)\(\s*["\'](ws-suspended|workspace-suspended|features|limits|maintenance|platform-maintenance):/', $line) === 1) {
                    $offenders[] = str_replace($root.'/', '', $path).':'.($n + 1);
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
