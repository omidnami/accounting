<?php

use App\Modules\Pos\PosModuleProvider;

return [
    /*
    | Legacy deployment default. Runtime authority is store_modules.status.
    | This list is only used before a store has an explicit lifecycle row.
    */
    'enabled' => ['pos'],

    'catalog' => [
        'core' => [
            'label' => 'هستهٔ حسابداری',
            'version' => '1.0.0',
            'profiles' => [],
            'provider' => null,
            'is_core' => true,
            'dependencies' => [],
            'permissions' => [],
            'ui' => [],
            'migrations' => [],
            'events' => ['listeners' => [], 'jobs' => [], 'schedules' => []],
            'settings_schema' => [],
        ],
        'pos' => [
            'label' => 'فروش صندوق',
            'version' => '1.0.0',
            'profiles' => ['retail', 'general'],
            'provider' => PosModuleProvider::class,
            'is_core' => false,
            'dependencies' => [
                ['code' => 'core', 'constraint' => '^1.0'],
            ],
            'permissions' => [
                ['code' => 'pos.session.open', 'label' => 'باز کردن شیفت صندوق'],
                ['code' => 'pos.sale.checkout', 'label' => 'ثبت فروش صندوق'],
                ['code' => 'pos.shift.close', 'label' => 'بستن شیفت صندوق'],
                ['code' => 'pos.history.view', 'label' => 'مشاهدهٔ تاریخچهٔ صندوق'],
            ],
            'ui' => [
                [
                    'surface' => 'quick_action',
                    'title' => 'صندوق فروش',
                    'route' => 'pos.index',
                    'icon' => 'monitor',
                    'roles' => ['manager', 'accountant', 'cashier'],
                ],
            ],
            'migrations' => [],
            'events' => ['listeners' => [], 'jobs' => [], 'schedules' => []],
            'settings_schema' => [
                'type' => 'object',
                'properties' => [
                    'default_warehouse_id' => ['type' => 'integer', 'minimum' => 1],
                    'allow_negative_cash' => ['type' => 'boolean'],
                ],
                'additionalProperties' => false,
            ],
        ],
    ],
];
