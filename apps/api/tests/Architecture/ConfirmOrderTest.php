<?php

declare(strict_types=1);

/*
 * A customer's yes confirms an order in one place, Confirmation's ConfirmOrder, so a new channel can't skip the hold, the
 * risk line or the deposit. The others here are people deciding on purpose: the order page and the bulk action.
 */
it('moves an order to confirmed only from ConfirmOrder and from the team\'s own screens', function (): void {
    $allowed = [
        'Confirmation/src/Application/ConfirmOrder.php',
        'Confirmation/src/Http/Controllers/BulkController.php',
        'Orders/src/Http/Controllers/OrderController.php',
    ];
    $root = dirname(__DIR__, 2).'/modules'; // no app here: base_path() needs one
    $found = [];
    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace($root.'/', '', $file->getPathname());
        if ($file->getExtension() !== 'php' || ! str_contains($path, '/src/')) {
            continue;
        }
        if (preg_match('/(?:moveTo|moveById|->move)\([^;]*OrderStatus::Confirmed/', (string) file_get_contents($file->getPathname())) === 1) {
            $found[] = $path;
        }
    }
    sort($found);
    expect($found)->toBe($allowed);
});
