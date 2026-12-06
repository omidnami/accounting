<?php

return [
    'roles' => [
        'manager' => [
            'label' => 'مدیر',
            'permissions' => [
                'core.modules.lifecycle.manage',
                'pos.session.open',
                'pos.sale.checkout',
                'pos.shift.close',
                'pos.history.view',
                'pos.check.resolve',
            ],
        ],
        'accountant' => [
            'label' => 'حسابدار',
            'permissions' => [
                'pos.session.open',
                'pos.sale.checkout',
                'pos.shift.close',
                'pos.history.view',
                'pos.check.resolve',
            ],
        ],
        'cashier' => [
            'label' => 'صندوق‌دار',
            'permissions' => [
                'pos.session.open',
                'pos.sale.checkout',
                'pos.shift.close',
                'pos.history.view',
            ],
        ],
        'warehouse' => [
            'label' => 'انباردار',
            'permissions' => [],
        ],
        'viewer' => [
            'label' => 'مشاهده‌گر',
            'permissions' => [],
        ],
    ],

    'grant_scope' => 'store',
];
