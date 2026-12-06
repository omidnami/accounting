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
            'version' => '1.2.0',
            'profiles' => [],
            'provider' => null,
            'is_core' => true,
            'dependencies' => [],
            'permissions' => [
                [
                    'code' => 'core.modules.lifecycle.manage',
                    'label' => 'مدیریت چرخهٔ عمر ماژول‌ها',
                    'scopes' => ['store', 'global'],
                ],
            ],
            'ui' => [],
            'menu_items' => [],
            'migrations' => [],
            'events' => ['listeners' => [], 'jobs' => [], 'schedules' => []],
            'settings_schema' => [],
        ],
        'pos' => [
            'label' => 'فروش صندوق',
            'version' => '1.2.0',
            'profiles' => ['retail', 'general'],
            'provider' => PosModuleProvider::class,
            'is_core' => false,
            'dependencies' => [
                ['code' => 'core', 'constraint' => '^1.0'],
            ],
            'permissions' => [
                ['code' => 'pos.session.open', 'label' => 'باز کردن شیفت صندوق', 'scopes' => ['store', 'branch']],
                ['code' => 'pos.sale.checkout', 'label' => 'ثبت فروش صندوق', 'scopes' => ['store', 'branch']],
                ['code' => 'pos.shift.close', 'label' => 'بستن شیفت صندوق', 'scopes' => ['store', 'branch']],
                ['code' => 'pos.history.view', 'label' => 'مشاهدهٔ تاریخچهٔ صندوق', 'scopes' => ['store', 'branch']],
                ['code' => 'pos.check.resolve', 'label' => 'ثبت و تعیین تکلیف چک صندوق', 'scopes' => ['store', 'branch']],
            ],
            'menu_items' => [
                [
                    'code' => 'pos.quick',
                    'label' => 'صندوق فروش',
                    'surface' => 'quick_actions',
                    'route' => 'pos.index',
                    'icon' => 'monitor',
                    'sort_order' => 10,
                    'permissions' => ['pos.session.open'],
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
