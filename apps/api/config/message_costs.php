<?php

return [
    // Meta bills in USD. Amounts are also shown in Egyptian pounds at this rate, labelled as an estimate (#133).
    'egp_per_usd' => (float) env('MESSAGE_COSTS_EGP_PER_USD', 50.0),
    // Meta's free service messages per number per month (since 2026-10-01): the free tier (#134).
    'free_service_per_number' => (int) env('MESSAGE_COSTS_FREE_SERVICE_PER_NUMBER', 1000),
];
