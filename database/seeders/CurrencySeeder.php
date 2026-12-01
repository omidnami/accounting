<?php

namespace Database\Seeders;

use App\Models\Currency;
use Illuminate\Database\Seeder;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        Currency::query()->updateOrCreate(
            ['code' => 'IRR'],
            [
                'name' => 'ریال ایران',
                'symbol' => '﷼',
                'precision' => 2,
                'is_active' => true,
            ],
        );
    }
}
