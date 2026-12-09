<?php

namespace App\Services\Sales;

use App\Enums\InvoiceType;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\InventoryBalance;
use App\Models\Invoice;
use App\Models\Store;
use App\Services\Accounting\CurrencyService;
use App\Services\Branches\BranchContextService;
use App\Services\Inventory\InventoryReservationService;
use App\Services\Inventory\UnitConversionService;
use App\Support\BusinessClock;
use App\Support\Decimal;
use Illuminate\Support\Str;

class SalesFormDataService
{
    public function __construct(
        private readonly BusinessClock $clock,
        private readonly UnitConversionService $units,
        private readonly InventoryReservationService $reservations,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(?Invoice $invoice, InvoiceType $type = InvoiceType::Sales): array
    {
        $store = $this->mainStore();
        $branch = $this->defaultBranch($store);
        $fiscalYear = $invoice !== null
            ? $invoice->fiscalYear
            : $this->currentFiscalYear($store);
        $invoiceDate = $invoice?->invoice_date->toDateString() ?? max(
            $fiscalYear->starts_on->toDateString(),
            min(
                $fiscalYear->ends_on->toDateString(),
                $this->clock->today($store)->toDateString(),
            ),
        );
        $warehouses = $branch->warehouses()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'name', 'is_default']);
        $defaultWarehouse = $warehouses->firstWhere('is_default', true) ?? $warehouses->first();
        $reservedWarehouseId = $invoice === null
            ? null
            : $this->reservations->activeWarehouseForSource($invoice);
        $warehouseId = ($invoice === null ? null : $invoice->warehouse_id)
            ?? $reservedWarehouseId
            ?? $defaultWarehouse?->id;
        $invoice?->load(['customer.party', 'items.product', 'fiscalYear', 'currency']);
        $stockQuantities = $invoice !== null && $warehouseId !== null
            ? InventoryBalance::query()
                ->where('store_id', $store->id)
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_id', $invoice->items->pluck('product_id'))
                ->selectRaw('product_id, COALESCE(SUM(quantity), 0) as stock_quantity')
                ->groupBy('product_id')
                ->pluck('stock_quantity', 'product_id')
            : collect();
        $party = $invoice === null ? null : $invoice->partyIdentity();
        $baseCurrency = app(CurrencyService::class)->baseCurrency($store);
        $costCenters = $this->dimensionOptions($store, 'cost_center');
        $profitCenters = $this->dimensionOptions($store, 'profit_center');

        return [
            'document_type' => $invoice?->type->value ?? $type->value,
            'allow_presale' => (bool) $branch->allow_presale,
            'invoice' => $invoice === null ? null : [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'notes' => $invoice->notes,
                'currency_id' => $invoice->currency_id,
                'currency_code' => $invoice->currency?->code,
                'cost_center_id' => $invoice->cost_center_dimension_value_id,
                'profit_center_id' => $invoice->profit_center_dimension_value_id,
                'exchange_rate' => $invoice->exchange_rate_snapshot,
                'original_total' => $invoice->original_total,
                'base_total' => $invoice->base_total ?? $invoice->total,
                'warehouse_id' => $warehouseId,
                'customer' => [
                    'id' => (int) $invoice->customer_id,
                    'code' => (string) $party['code'],
                    'name' => (string) $party['name'],
                    'phone' => $party['phone'],
                    'credit_limit' => $invoice->customer->credit_limit,
                    'payment_terms' => $invoice->customer->payment_terms,
                ],
                'items' => $invoice->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'product_id' => (int) $item->product_id,
                    'code' => $item->product_code ?? '',
                    'name' => $item->product_name,
                    'unit' => $item->unit,
                    'unit_of_measure_id' => $item->unit_of_measure_id,
                    'conversion_factor_snapshot' => $item->conversion_factor_snapshot ?? '1.000000',
                    'base_quantity' => $item->base_quantity ?? $item->quantity,
                    'base_unit' => $item->product === null ? $item->unit : $item->product->unit,
                    'units' => $item->product === null
                        ? []
                        : $this->units->options($item->product, 'sales'),
                    'stock_quantity' => Decimal::normalize(
                        (string) ($stockQuantities->get($item->product_id) ?? '0'),
                        Decimal::QUANTITY_SCALE,
                    ),
                    'available_quantity' => $warehouseId === null
                        ? '0.000'
                        : $this->reservations->availableQuantity(
                            (int) $warehouseId,
                            (int) $item->product_id,
                            $invoice,
                        ),
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'discount_amount' => $item->discount_amount,
                    'tax_rate' => $item->tax_rate,
                    'item_type' => $item->product !== null
                        ? $item->product->item_type
                        : 'stock',
                ])->values()->all(),
            ],
            'currencies' => Currency::query()
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name'])
                ->map(fn (Currency $currency): array => [
                    'id' => $currency->id,
                    'code' => $currency->code,
                    'name' => $currency->name,
                ])
                ->values()
                ->all(),
            'base_currency_id' => $baseCurrency->id,
            'costCenters' => $costCenters,
            'profitCenters' => $profitCenters,
            'defaults' => [
                'invoice_date' => $invoiceDate,
                'due_date' => $invoice?->due_date?->toDateString() ?? '',
                'warehouse_id' => $warehouseId,
                'submission_token' => (string) Str::uuid(),
                'fiscal_year' => [
                    'title' => $fiscalYear->title,
                    'starts_on' => $fiscalYear->starts_on->toDateString(),
                    'ends_on' => $fiscalYear->ends_on->toDateString(),
                ],
            ],
            'warehouses' => $warehouses,
        ];
    }

    /**
     * @return array<int, array{id: int, code: string, name: string}>
     */
    private function dimensionOptions(Store $store, string $code): array
    {
        $type = DimensionType::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->where(function ($query) use ($store): void {
                $query->whereNull('store_id')
                    ->orWhere('store_id', $store->id);
            })
            ->orderByRaw('store_id IS NULL ASC')
            ->first();

        if (! $type) {
            return [];
        }

        return DimensionValue::query()
            ->where('dimension_type_id', $type->id)
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (DimensionValue $value): array => [
                'id' => $value->id,
                'code' => $value->code,
                'name' => $value->name,
            ])
            ->all();
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }

    private function defaultBranch(Store $store): Branch
    {
        return app(BranchContextService::class)->active(request()->user(), $store);
    }

    private function currentFiscalYear(Store $store): FiscalYear
    {
        return $store->fiscalYears()
            ->where('is_current', true)
            ->firstOrFail();
    }
}
