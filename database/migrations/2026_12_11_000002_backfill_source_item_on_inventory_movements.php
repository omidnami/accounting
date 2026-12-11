<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('inventory_movements')
            ->whereNull('source_item_id')
            ->where(function ($query): void {
                $query->where('idempotency_key', 'like', 'sale:%:item:%')
                    ->orWhere('idempotency_key', 'like', 'purchase:%:item:%')
                    ->orWhere('idempotency_key', 'like', 'sales-return:%:item:%')
                    ->orWhere('idempotency_key', 'like', 'purchase-return:%:item:%');
            })
            ->orderBy('id')
            ->chunkById(500, function ($movements): void {
                $matches = [];

                foreach ($movements as $movement) {
                    if (preg_match('/:item:(\d+)/', (string) $movement->idempotency_key, $match)) {
                        $matches[(int) $movement->id] = (int) $match[1];
                    }
                }

                if ($matches === []) {
                    return;
                }

                $items = DB::table('invoice_items')
                    ->whereIn('id', array_values(array_unique($matches)))
                    ->get(['id', 'invoice_id'])
                    ->keyBy('id');

                foreach ($movements as $movement) {
                    $itemId = $matches[(int) $movement->id] ?? null;
                    $item = $itemId === null ? null : $items->get($itemId);

                    if ($item === null) {
                        continue;
                    }

                    if ($movement->source_id !== null
                        && (int) $item->invoice_id !== (int) $movement->source_id) {
                        continue;
                    }

                    DB::table('inventory_movements')
                        ->where('id', $movement->id)
                        ->update(['source_item_id' => (int) $item->id]);
                }
            });
    }

    public function down(): void
    {
        // The backfill is historical traceability; rolling it back would lose data.
    }
};
