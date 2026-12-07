<?php

namespace App\Services\Reporting;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Support\Decimal;
use App\Support\PaginationPayload;
use App\Support\ReportDateRange;
use Illuminate\Database\Eloquent\Builder;

class TaxReportService
{
    /**
     * @return array<string, mixed>
     */
    public function report(
        int $storeId,
        string $from,
        string $to,
        ?int $branchId = null,
        ?string $direction = null,
    ): array {
        $range = ReportDateRange::between($from, $to);
        $invoices = $this->query($storeId, $range->from, $range->to, $branchId, $direction)
            ->with([
                'items',
                'customer.party',
                'supplier.party',
                'currency',
            ])
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get();

        $invoiceRows = [];
        $lineRows = [];
        $taxableSales = '0.00';
        $taxablePurchases = '0.00';
        $outputTax = '0.00';
        $inputTax = '0.00';
        $salesAdjustments = '0.00';
        $purchaseAdjustments = '0.00';
        $rateBuckets = [];

        foreach ($invoices as $invoice) {
            $isReturn = in_array($invoice->type, [
                InvoiceType::SalesReturn,
                InvoiceType::PurchaseReturn,
            ], true);
            $isSales = in_array($invoice->type, [
                InvoiceType::Sales,
                InvoiceType::SalesReturn,
            ], true);
            $sign = $isReturn ? '-1' : '1';

            $taxable = '0.00';
            $tax = '0.00';
            $expected = '0.00';
            $adjustment = '0.00';
            $lineCount = 0;
            $identity = $invoice->partyIdentity();

            foreach ($invoice->items as $item) {
                $line = $this->lineRow($invoice, $item, $sign);
                $lineRows[] = $line;

                $taxable = Decimal::add($taxable, $line['taxable'], 2);
                $tax = Decimal::add($tax, $line['tax_amount'], 2);
                $expected = Decimal::add($expected, $line['expected_tax'], 2);
                $adjustment = Decimal::add($adjustment, $line['adjustment'], 2);
                $lineCount++;

                $rateKey = $line['tax_rate'];
                $rateBuckets[$rateKey] ??= [
                    'tax_rate' => $rateKey,
                    'taxable' => '0.00',
                    'tax_amount' => '0.00',
                ];
                $rateBuckets[$rateKey]['taxable'] = Decimal::add(
                    $rateBuckets[$rateKey]['taxable'],
                    $line['taxable'],
                    2,
                );
                $rateBuckets[$rateKey]['tax_amount'] = Decimal::add(
                    $rateBuckets[$rateKey]['tax_amount'],
                    $line['tax_amount'],
                    2,
                );
            }

            $invoiceRows[] = [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'type' => $invoice->type->value,
                'kind' => $isReturn ? 'return' : 'invoice',
                'direction' => $isSales ? 'sales' : 'purchase',
                'party_name' => $identity['name'] ?? null,
                'party_code' => $identity['code'] ?? null,
                'party_tax_id' => $identity['tax_id'] ?? $identity['national_id'] ?? null,
                'subtotal' => Decimal::multiply($invoice->subtotal, $sign, 2),
                'discount_total' => Decimal::multiply($invoice->discount_total, $sign, 2),
                'taxable' => $taxable,
                'tax_total' => $tax,
                'expected_tax' => $expected,
                'adjustment' => $adjustment,
                'total' => Decimal::multiply($invoice->total, $sign, 2),
                'line_count' => $lineCount,
                'currency_code' => $invoice->currency?->code,
                'exchange_rate' => $invoice->exchange_rate_snapshot,
            ];

            if ($isSales) {
                $taxableSales = Decimal::add($taxableSales, $taxable, 2);
                $outputTax = Decimal::add($outputTax, $tax, 2);
                $salesAdjustments = Decimal::add($salesAdjustments, $adjustment, 2);
            } else {
                $taxablePurchases = Decimal::add($taxablePurchases, $taxable, 2);
                $inputTax = Decimal::add($inputTax, $tax, 2);
                $purchaseAdjustments = Decimal::add($purchaseAdjustments, $adjustment, 2);
            }
        }

        $netTax = Decimal::subtract($outputTax, $inputTax, 2);

        return [
            'summary' => [
                'taxable_sales' => $taxableSales,
                'taxable_purchases' => $taxablePurchases,
                'output_tax' => $outputTax,
                'input_tax' => $inputTax,
                'net_tax' => $netTax,
                'net_tax_direction' => Decimal::compare($netTax, '0', 2) >= 0 ? 'payable' : 'receivable',
                'sales_adjustments' => $salesAdjustments,
                'purchase_adjustments' => $purchaseAdjustments,
                'invoice_count' => count($invoiceRows),
                'return_count' => collect($invoiceRows)->where('kind', 'return')->count(),
                'line_count' => count($lineRows),
            ],
            'rates' => collect($rateBuckets)
                ->sortBy(fn (array $bucket): float => (float) $bucket['tax_rate'])
                ->values()
                ->all(),
            'invoices' => $invoiceRows,
            'lines' => $lineRows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function pageReport(
        int $storeId,
        string $from,
        string $to,
        ?int $branchId,
        ?string $direction,
        int $invoicePage,
        int $linePage,
    ): array {
        $data = $this->report($storeId, $from, $to, $branchId, $direction);

        return [
            ...$data,
            'invoices' => PaginationPayload::from($data['invoices'], $invoicePage, 30),
            'lines' => PaginationPayload::from($data['lines'], $linePage),
        ];
    }

    /**
     * @return Builder<Invoice>
     */
    private function query(
        int $storeId,
        string $from,
        string $to,
        ?int $branchId,
        ?string $direction,
    ): Builder {
        return Invoice::query()
            ->where('store_id', $storeId)
            ->whereDate('invoice_date', '>=', $from)
            ->whereDate('invoice_date', '<=', $to)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when($direction === 'sales', fn (Builder $query) => $query->whereIn('type', [
                InvoiceType::Sales,
                InvoiceType::SalesReturn,
            ]))
            ->when($direction === 'purchase', fn (Builder $query) => $query->whereIn('type', [
                InvoiceType::Purchase,
                InvoiceType::PurchaseReturn,
            ]))
            ->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->whereIn('type', [InvoiceType::Sales, InvoiceType::Purchase])
                        ->whereIn('status', [
                            InvoiceStatus::Confirmed,
                            InvoiceStatus::PartiallyPaid,
                            InvoiceStatus::Paid,
                            InvoiceStatus::Reversed,
                        ]);
                })->orWhere(function (Builder $query): void {
                    $query->whereIn('type', [InvoiceType::SalesReturn, InvoiceType::PurchaseReturn])
                        ->where('status', InvoiceStatus::Confirmed);
                });
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function lineRow(Invoice $invoice, InvoiceItem $item, string $sign): array
    {
        $gross = Decimal::multiply($item->quantity, $item->unit_price, 2);
        $discount = Decimal::multiply($item->discount_amount, $sign, 2);
        $taxable = Decimal::subtract($gross, $item->discount_amount, 2);
        $taxAmount = Decimal::multiply($item->tax_amount, $sign, 2);
        $rate = Decimal::normalize($item->tax_rate, 2);
        $expected = Decimal::divide(
            Decimal::multiply($taxable, $rate, 4),
            '100',
            2,
        );

        return [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'type' => $invoice->type->value,
            'direction' => in_array($invoice->type, [InvoiceType::Sales, InvoiceType::SalesReturn], true)
                ? 'sales'
                : 'purchase',
            'product_code' => $item->product_code,
            'product_name' => $item->product_name,
            'unit' => $item->unit,
            'quantity' => Decimal::multiply($item->quantity, $sign, 3),
            'unit_price' => $item->unit_price,
            'gross' => Decimal::multiply($gross, $sign, 2),
            'discount' => $discount,
            'taxable' => Decimal::multiply($taxable, $sign, 2),
            'tax_rate' => $rate,
            'tax_amount' => $taxAmount,
            'expected_tax' => Decimal::multiply($expected, $sign, 2),
            'adjustment' => Decimal::subtract($taxAmount, Decimal::multiply($expected, $sign, 2), 2),
        ];
    }
}
