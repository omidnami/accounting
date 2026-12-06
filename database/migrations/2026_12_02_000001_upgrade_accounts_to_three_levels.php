<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, array{name: string, type: string, normal_balance: string}>
     */
    private array $classes = [
        '1100' => ['name' => 'دارایی جاری', 'type' => 'asset', 'normal_balance' => 'debit'],
        '1200' => ['name' => 'دارایی غیرجاری', 'type' => 'asset', 'normal_balance' => 'debit'],
        '2100' => ['name' => 'بدهی جاری', 'type' => 'liability', 'normal_balance' => 'credit'],
        '3100' => ['name' => 'سرمایه و سود انباشته', 'type' => 'equity', 'normal_balance' => 'credit'],
        '3200' => ['name' => 'برداشت و contra equity', 'type' => 'equity', 'normal_balance' => 'debit'],
        '4100' => ['name' => 'درآمد عملیاتی', 'type' => 'revenue', 'normal_balance' => 'credit'],
        '4200' => ['name' => 'سایر درآمدها', 'type' => 'revenue', 'normal_balance' => 'credit'],
        '5100' => ['name' => 'بهای تمام‌شده و هزینهٔ عملیاتی', 'type' => 'expense', 'normal_balance' => 'debit'],
        '5200' => ['name' => 'هزینه‌های مالی و بانکی', 'type' => 'expense', 'normal_balance' => 'debit'],
    ];

    /**
     * @var array<int, string>
     */
    private array $classByPrefix = [
        '11' => '1100',
        '12' => '1200',
        '21' => '2100',
        '22' => '2200',
        '31' => '3100',
        '32' => '3200',
        '41' => '4100',
        '42' => '4200',
        '51' => '5100',
        '52' => '5200',
    ];

    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('level', 20)->default('subsidiary')->change();
        });

        $stores = DB::table('stores')->pluck('id');

        foreach ($stores as $storeId) {
            $groupIds = DB::table('accounts')
                ->where('store_id', $storeId)
                ->where('level', 'general')
                ->pluck('id', 'code');

            foreach ($this->classes as $code => $class) {
                if (DB::table('accounts')->where('store_id', $storeId)->where('code', $code)->exists()) {
                    continue;
                }

                $groupId = $groupIds[substr((string) $code, 0, 1).'000'] ?? null;

                if ($groupId === null) {
                    continue;
                }

                DB::table('accounts')->insert([
                    'store_id' => $storeId,
                    'parent_id' => $groupId,
                    'code' => $code,
                    'name' => $class['name'],
                    'type' => $class['type'],
                    'level' => 'class',
                    'normal_balance' => $class['normal_balance'],
                    'requires_party' => false,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $classIds = DB::table('accounts')
                ->where('store_id', $storeId)
                ->where('level', 'class')
                ->pluck('id', 'code');

            if (! DB::table('accounts')->where('store_id', $storeId)->where('code', '1109')->exists()
                && isset($classIds['1100'])) {
                DB::table('accounts')->insert([
                    'store_id' => $storeId,
                    'parent_id' => $classIds['1100'],
                    'code' => '1109',
                    'name' => 'کالای در راه بین شعب',
                    'type' => 'asset',
                    'level' => 'subsidiary',
                    'normal_balance' => 'debit',
                    'requires_party' => false,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $subsidiaries = DB::table('accounts')
                ->where('store_id', $storeId)
                ->where('level', 'subsidiary')
                ->get(['id', 'code']);

            foreach ($subsidiaries as $subsidiary) {
                $classCode = $this->classByPrefix[substr((string) $subsidiary->code, 0, 2)] ?? null;

                if ($classCode === null || ! isset($classIds[$classCode])) {
                    continue;
                }

                if ((int) $subsidiary->id === (int) $classIds[$classCode]) {
                    continue;
                }

                DB::table('accounts')
                    ->where('id', $subsidiary->id)
                    ->update(['parent_id' => $classIds[$classCode]]);
            }
        }
    }

    public function down(): void
    {
        $stores = DB::table('stores')->pluck('id');

        foreach ($stores as $storeId) {
            $groupIds = DB::table('accounts')
                ->where('store_id', $storeId)
                ->where('level', 'general')
                ->pluck('id', 'code');

            $subsidiaries = DB::table('accounts')
                ->where('store_id', $storeId)
                ->where('level', 'subsidiary')
                ->get(['id', 'code']);

            foreach ($subsidiaries as $subsidiary) {
                $groupCode = substr((string) $subsidiary->code, 0, 1).'000';
                $groupId = $groupIds[$groupCode] ?? null;

                if ($groupId !== null) {
                    DB::table('accounts')
                        ->where('id', $subsidiary->id)
                        ->update(['parent_id' => $groupId]);
                }
            }

            $classIds = DB::table('accounts')
                ->where('store_id', $storeId)
                ->where('level', 'class')
                ->pluck('id');

            foreach ($classIds as $classId) {
                $hasChildren = DB::table('accounts')->where('parent_id', $classId)->exists();

                if (! $hasChildren) {
                    DB::table('accounts')->where('id', $classId)->delete();
                }
            }
        }
    }
};
