<?php

declare(strict_types=1);

/*
 * The owner connection (DB_OWNER_*) works only where production gives its credentials: the scheduler and the migrate
 * container (docs/runbooks/database-roles.md). The API and the workers have none: a query on it there fails with
 * "permission denied", which tests never see (they own everything). Trik HQ's overview answered 500 in production for
 * this reason. So only console commands and migrations may ask for it; anything else reads as the app's role, across
 * workspaces through a narrow SECURITY DEFINER function.
 */
it('asks for the owner connection only in console commands and migrations', function (): void {
    $root = dirname(__DIR__, 2);
    // run by a console command in the scheduler container only: deletions, the badge recount, the demo (never production)
    $commandsOnly = [
        'modules/Workspaces/src/Application/DeleteWorkspace.php', 'modules/Inbox/src/Application/BadgeCounts.php',
        'modules/Platform/src/Application/Demo/DemoDataset.php',
    ];
    $offenders = [];

    foreach (['modules', 'app'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace($root.'/', '', $file->getPathname());
            if (! str_ends_with($path, '.php') || preg_match('#/(tests|database/migrations|Console)/|^app/Support/Sharding/#', $path) === 1) {
                continue;
            }
            if (in_array($path, $commandsOnly, true)) {
                continue;
            }
            if (preg_match("/shardOwners\\(|ownerConnections\\(|connection\\('owner'\\)|(shards|Shards::class\\))->owner\\(|->catalogOwner\\(/", (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $path;
            }
        }
    }

    expect($offenders)->toBe([]);
});
