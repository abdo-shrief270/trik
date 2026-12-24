<?php

declare(strict_types=1);

// The "orders export is ready" email (E13, like the contacts one), in the language of the person who asked for it.
return [
    'export' => [
        'subject' => ':workspace · Your orders export is ready',
        'title' => 'Your orders export is ready',
        'line' => 'The file you asked for is ready to download.',
        'file' => 'File',
        'name' => 'Orders of :workspace, CSV',
        'rows' => 'Rows',
        'orders' => '{1} 1 order|[0,*] :count orders',
        'asked' => 'Asked for',
        'until' => 'Ready until',
        'action' => 'Download the file',
        'safe' => 'You need to sign in to download it. The file holds customers\' data: keep it somewhere safe.',
        'why' => 'You got this email because you asked for this export in the :workspace workspace.',
        'all' => 'Orders',
    ],
];
