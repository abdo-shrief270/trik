<?php

/*
 * Privacy requests and retention (#293, #294). See modules/Compliance/README.md.
 */
return [
    // Days a seller has to answer a customer's direct request (export or erasure); most privacy laws give 30.
    'sla_days' => (int) env('COMPLIANCE_SLA_DAYS', 30),

    // Retention (#294): the shortest and longest a workspace may choose, in days, per kind of data. Null in the
    // workspace's settings (the default) keeps the data as long as the workspace exists.
    'retention' => [
        'min_days' => ['conversations' => 30, 'media' => 7, 'logs' => 7],
        'max_days' => 3650,
        // the purge's bounds per workspace and run: batches of `batch` rows, at most `max_batches` per table
        'batch' => (int) env('COMPLIANCE_RETENTION_BATCH', 5000),
        'max_batches' => (int) env('COMPLIANCE_RETENTION_MAX_BATCHES', 20),
    ],
];
