<?php
return [
    'meta' => [
        'name' => 'Stapleport Testnet',
        'version' => '0.1.0',
        'icon_type' => 'font',
        'icon' => 'bi bi-wallet2',
        'card-storage-supported' => false,
        'auto-payment-supported' => false,
        'standard-card-form' => false,
        'embedded-pane' => false,
        'subscription-anchor' => false,
    ],
    'settings' => [
        'status' => 'inactive',
        'treasury' => '',
        'commission_rate' => 0,
        'force_convert_to' => 0,
        'min_amount' => 0,
        'max_amount' => 0,
        'amount_limit_cid' => 0,
        'accepted_countries' => [],
        'unaccepted_countries' => [],
    ],
];
