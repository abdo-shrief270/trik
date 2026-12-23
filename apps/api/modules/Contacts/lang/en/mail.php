<?php

declare(strict_types=1);

// The contacts export email (E13), in the language of the person who asked.
return [
    'export' => [
        'subject' => ':workspace · Your contacts export is ready',
        'title' => 'Your contacts export is ready',
        'line' => 'The file you asked for is ready to download.',
        'file' => 'File',
        'name' => 'Customers of :workspace, CSV',
        'rows' => 'Rows',
        'customers' => '{1} 1 customer|[0,*] :count customers',
        'asked' => 'Asked for',
        'until' => 'Ready until',
        'action' => 'Download the file',
        'safe' => 'You need to sign in to download it. The file holds customers\' data: keep it somewhere safe.',
        'why' => 'You got this email because you asked for this export in the :workspace workspace.',
        'all' => 'Exports',
    ],
];
