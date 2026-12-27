<?php

return [
    'environments' => [
        'local' => [
            'supervisor-1' => [
                'connection' => 'redis',
                'queue' => ['default', 'vlm-image', 'vlm-pdf'],
                'balance' => 'auto',
                'maxProcesses' => 5,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],

        'production' => [
            'supervisor-1' => [
                'connection' => 'redis',
                'queue' => ['vlm-image', 'vlm-pdf'],
                'balance' => 'auto',
                'maxProcesses' => 3,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],
    ],
];
