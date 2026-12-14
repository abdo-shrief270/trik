<?php

declare(strict_types=1);

/*
 * Campaigns v1: the Campaigns module reaches contacts and sends only through their modules' Application classes
 * (ContactConsents for the audience; SendBroadcast, CancelBroadcast and BroadcastStats for sending and counters), never
 * their tables: the consent rules, the daily cap, the lab fence and the counters live there and nowhere else.
 */
it('never touches the WhatsApp or Contacts tables from the Campaigns module', function (): void {
    $root = dirname(__DIR__, 2).'/modules/Campaigns/src';
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/\b(whatsapp|contacts)_[a-z_]+/', (string) file_get_contents($file->getPathname()), $m) === 1) {
            $offenders[] = str_replace($root.'/', '', $file->getPathname()).': '.$m[0];
        }
    }

    expect($offenders)->toBe([]);
});

arch('Campaigns sends through WhatsApp\'s Application layer only')
    ->expect('Modules\Campaigns')
    ->not->toUse(['Modules\WhatsApp\Application\Jobs', 'Modules\WhatsApp\Application\ProviderRegistry', 'Modules\WhatsApp\Application\Contracts']);
