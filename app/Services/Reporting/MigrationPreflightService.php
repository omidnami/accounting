<?php

namespace App\Services\Reporting;

use App\Enums\CheckStatus;
use App\Enums\InvoiceStatus;
use App\Enums\TreasuryDocumentStatus;
use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

class MigrationPreflightService
{
    public function __construct(private readonly ReconciliationService $reconciliation) {}

    /**
     * @return array<string, mixed>
     */
    public function report(Store $store, string $asOf): array
    {
        $asOf = $asOf === '' ? now()->toDateString() : $asOf;
        $parity = $this->reconciliation->report($store, $asOf);
        $issues = [];

        foreach ($parity['checks'] as $check) {
            if ($check['status'] === 'ok'
                || $check['code'] === 'open_pos_sessions') {
                continue;
            }

            $issues[] = [
                'code' => $check['code'],
                'severity' => $check['status'] === 'failed' ? 'blocker' : 'warning',
                'category' => 'parity',
                'entity_type' => 'check',
                'entity_id' => null,
                'reference' => $check['code'],
                'message' => $check['label'].' — اختلاف: '.$check['difference'],
                'amount' => $check['difference'],
                'resolution' => $check['status'] === 'failed'
                    ? 'اختلاف GL/زیرسیستم را قبل از انتقال نهایی تعیین تکلیف کنید.'
                    : 'اختلاف را بررسی و در صورت نیاز با سند کنترل‌شده اصلاح یا quarantine کنید.',
                'details' => $check['details'],
            ];
        }

        foreach (DB::table('pos_sessions as sessions')
            ->leftJoin('branches', 'branches.id', '=', 'sessions.branch_id')
            ->leftJoin('users', 'users.id', '=', 'sessions.user_id')
            ->leftJoin('warehouses', 'warehouses.id', '=', 'sessions.warehouse_id')
            ->where('sessions.store_id', $store->id)
            ->whereNull('sessions.closed_at')
            ->orderBy('sessions.id')
            ->get([
                'sessions.id',
                'sessions.branch_id',
                'sessions.opened_at',
                'branches.name as branch_name',
                'users.name as user_name',
                'warehouses.name as warehouse_name',
            ]) as $session) {
            $issues[] = [
                'code' => 'open_pos_session',
                'severity' => 'blocker',
                'category' => 'pos',
                'entity_type' => 'pos_session',
                'entity_id' => (int) $session->id,
                'reference' => 'POS-SESSION-'.$session->id,
                'message' => sprintf(
                    'شیفت صندوق باز از %s در شعبه %s / کاربر %s / انبار %s',
                    $session->opened_at,
                    $session->branch_name ?? '-',
                    $session->user_name ?? '-',
                    $session->warehouse_name ?? '-',
                ),
                'amount' => null,
                'resolution' => 'شیفت را از مسیر PosSessionService ببندید یا carry-over را با Audit تأیید کنید.',
                'details' => [],
            ];
        }

        $missingSnapshots = $this->missingSnapshots($store);

        foreach ($missingSnapshots as $row) {
            $issues[] = [
                'code' => 'missing_party_snapshot',
                'severity' => 'blocker',
                'category' => 'party_snapshot',
                'entity_type' => $row['type'],
                'entity_id' => $row['id'],
                'reference' => $row['reference'],
                'message' => sprintf(
                    'سند %s بدون Party Snapshot؛ طرف‌حساب فعلی: %s',
                    $row['reference'],
                    $row['party'] ?? 'نامشخص',
                ),
                'amount' => null,
                'resolution' => 'php artisan accounting:repair:party-snapshots --apply',
                'details' => [],
            ];
        }

        foreach (DB::table('inventory_movements as movements')
            ->leftJoin('products', 'products.id', '=', 'movements.product_id')
            ->leftJoin('warehouses', 'warehouses.id', '=', 'movements.warehouse_id')
            ->where('movements.store_id', $store->id)
            ->whereNull('movements.source_type')
            ->orderBy('movements.id')
            ->get([
                'movements.id',
                'movements.movement_date',
                'movements.reference',
                'movements.quantity',
                'products.code as product_code',
                'products.name as product_name',
                'warehouses.name as warehouse_name',
            ]) as $movement) {
            $issues[] = [
                'code' => 'unlinked_inventory_movement',
                'severity' => 'warning',
                'category' => 'inventory_movement',
                'entity_type' => 'inventory_movement',
                'entity_id' => (int) $movement->id,
                'reference' => $movement->reference ?: 'MOVEMENT-'.$movement->id,
                'message' => sprintf(
                    'حرکت انبار %s در %s بدون سند منبع؛ کالا %s %s / انبار %s / مقدار %s',
                    $movement->id,
                    $movement->movement_date,
                    $movement->product_code ?? '-',
                    $movement->product_name ?? '-',
                    $movement->warehouse_name ?? '-',
                    Decimal::normalize($movement->quantity, 3),
                ),
                'amount' => null,
                'resolution' => 'حرکت را فقط با شاهد GL link کنید؛ داده حذف یا بازنویسی نشود.',
                'details' => [],
            ];
        }

        $blockers = array_values(array_filter(
            $issues,
            fn (array $issue): bool => $issue['severity'] === 'blocker',
        ));
        $warnings = array_values(array_filter(
            $issues,
            fn (array $issue): bool => $issue['severity'] === 'warning',
        ));

        return [
            'as_of' => $asOf,
            'ready' => $blockers === [],
            'issues' => $issues,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'counts' => [
                'issues' => count($issues),
                'blockers' => count($blockers),
                'warnings' => count($warnings),
                'open_pos_sessions' => count(array_filter(
                    $issues,
                    fn (array $issue): bool => $issue['code'] === 'open_pos_session',
                )),
                'missing_party_snapshots' => count($missingSnapshots),
                'unlinked_inventory_movements' => count(array_filter(
                    $issues,
                    fn (array $issue): bool => $issue['code'] === 'unlinked_inventory_movement',
                )),
            ],
            'parity' => $parity['summary'],
        ];
    }

    /**
     * @return array<int, array{id: int, type: string, reference: string, party: string|null}>
     */
    private function missingSnapshots(Store $store): array
    {
        $rows = [];

        foreach (DB::table('invoices as invoices')
            ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
            ->leftJoin('parties as customer_parties', 'customer_parties.id', '=', 'customers.party_id')
            ->leftJoin('parties as supplier_parties', 'supplier_parties.id', '=', 'suppliers.party_id')
            ->where('invoices.store_id', $store->id)
            ->whereIn('invoices.status', [
                InvoiceStatus::Confirmed->value,
                InvoiceStatus::PartiallyPaid->value,
                InvoiceStatus::Paid->value,
                InvoiceStatus::Reversed->value,
            ])
            ->whereNull('invoices.party_snapshot')
            ->orderBy('invoices.id')
            ->get([
                'invoices.id',
                'invoices.invoice_number',
                'invoices.type',
                'customer_parties.code as customer_code',
                'customer_parties.name as customer_name',
                'supplier_parties.code as supplier_code',
                'supplier_parties.name as supplier_name',
            ]) as $invoice) {
            $name = $invoice->type === 'sales'
                ? trim(($invoice->customer_code ?? '').' '.($invoice->customer_name ?? ''))
                : trim(($invoice->supplier_code ?? '').' '.($invoice->supplier_name ?? ''));
            $rows[] = [
                'id' => (int) $invoice->id,
                'type' => 'invoice:'.$invoice->type,
                'reference' => $invoice->invoice_number,
                'party' => $name !== '' ? $name : null,
            ];
        }

        foreach (['receipts', 'payments'] as $table) {
            $partyTable = $table === 'receipts' ? 'customers' : 'suppliers';
            $partyColumn = $table === 'receipts' ? 'receipts.customer_id' : 'payments.supplier_id';
            $numberColumn = $table === 'receipts' ? 'receipts.receipt_number' : 'payments.payment_number';
            $alias = $table === 'receipts' ? 'receipts' : 'payments';
            $query = DB::table($table.' as '.$alias)
                ->leftJoin($partyTable, $partyTable.'.id', '=', $partyColumn)
                ->leftJoin('parties', 'parties.id', '=', $partyTable.'.party_id')
                ->where($alias.'.store_id', $store->id)
                ->whereIn($alias.'.status', [
                    TreasuryDocumentStatus::Confirmed->value,
                    TreasuryDocumentStatus::Bounced->value,
                ])
                ->whereNull($alias.'.party_snapshot')
                ->orderBy($alias.'.id')
                ->get([
                    $alias.'.id',
                    $numberColumn.' as reference',
                    'parties.code as party_code',
                    'parties.name as party_name',
                ]);

            foreach ($query as $row) {
                $rows[] = [
                    'id' => (int) $row->id,
                    'type' => $table === 'receipts' ? 'receipt' : 'payment',
                    'reference' => $row->reference,
                    'party' => trim(($row->party_code ?? '').' '.($row->party_name ?? '')) ?: null,
                ];
            }
        }

        foreach (DB::table('checks')
            ->leftJoin('customers', 'customers.id', '=', 'checks.customer_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'checks.supplier_id')
            ->leftJoin('parties as customer_parties', 'customer_parties.id', '=', 'customers.party_id')
            ->leftJoin('parties as supplier_parties', 'supplier_parties.id', '=', 'suppliers.party_id')
            ->where('checks.store_id', $store->id)
            ->whereIn('checks.status', [
                CheckStatus::Collected->value,
                CheckStatus::Spent->value,
                CheckStatus::Bounced->value,
            ])
            ->whereNull('checks.party_snapshot')
            ->orderBy('checks.id')
            ->get([
                'checks.id',
                'checks.document_number',
                'checks.type',
                'customer_parties.code as customer_code',
                'customer_parties.name as customer_name',
                'supplier_parties.code as supplier_code',
                'supplier_parties.name as supplier_name',
            ]) as $check) {
            $name = $check->type === 'receivable'
                ? trim(($check->customer_code ?? '').' '.($check->customer_name ?? ''))
                : trim(($check->supplier_code ?? '').' '.($check->supplier_name ?? ''));
            $rows[] = [
                'id' => (int) $check->id,
                'type' => 'check',
                'reference' => $check->document_number,
                'party' => $name !== '' ? $name : null,
            ];
        }

        return $rows;
    }
}
