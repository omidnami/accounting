<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountDimensionRequirement;
use App\Models\Branch;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\JournalEntryLine;
use App\Models\JournalEntryLineDimension;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\Warehouse;
use DomainException;

class DimensionService
{
    public function type(string $code): DimensionType
    {
        $type = DimensionType::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->orderByRaw('store_id IS NULL DESC')
            ->first();

        if (! $type) {
            throw new DomainException("نوع تفصیلی «{$code}» تعریف نشده است.");
        }

        return $type;
    }

    public function partyValue(Store $store, Party $party): DimensionValue
    {
        $type = $this->type('party');

        return DimensionValue::query()->firstOrCreate(
            [
                'dimension_type_id' => $type->id,
                'party_id' => $party->id,
            ],
            [
                'store_id' => $store->id,
                'branch_id' => null,
                'branch_scope_id' => 0,
                'source_kind' => 'party',
                'code' => $party->code,
                'name' => $party->name,
                'is_active' => $party->is_active,
                'version' => 1,
            ],
        );
    }

    public function branchValue(Store $store, Branch $branch): DimensionValue
    {
        $type = $this->type('branch');

        return DimensionValue::query()->firstOrCreate(
            [
                'dimension_type_id' => $type->id,
                'branch_id' => $branch->id,
            ],
            [
                'store_id' => $store->id,
                'branch_scope_id' => $branch->id,
                'source_kind' => 'branch',
                'code' => $branch->code,
                'name' => $branch->name,
                'is_active' => $branch->is_active,
                'version' => 1,
            ],
        );
    }

    public function warehouseValue(Store $store, Warehouse $warehouse): DimensionValue
    {
        $type = $this->type('warehouse');

        return DimensionValue::query()->firstOrCreate(
            [
                'dimension_type_id' => $type->id,
                'warehouse_id' => $warehouse->id,
            ],
            [
                'store_id' => $store->id,
                'branch_id' => $warehouse->branch_id,
                'branch_scope_id' => $warehouse->branch_id ?? 0,
                'source_kind' => 'warehouse',
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'is_active' => $warehouse->is_active,
                'version' => 1,
            ],
        );
    }

    public function treasuryValue(Store $store, TreasuryAccount $account): DimensionValue
    {
        $type = $this->type('treasury_account');

        return DimensionValue::query()->firstOrCreate(
            [
                'dimension_type_id' => $type->id,
                'treasury_account_id' => $account->id,
            ],
            [
                'store_id' => $store->id,
                'branch_id' => $account->branch_id,
                'branch_scope_id' => $account->branch_id ?? 0,
                'source_kind' => 'treasury_account',
                'code' => $account->code,
                'name' => $account->name,
                'is_active' => $account->is_active,
                'version' => 1,
            ],
        );
    }

    /**
     * @param  array<int, array{dimension_type_id?: int|null, type?: string|null, dimension_value_id?: int|null, value_id?: int|null}>  $requests
     */
    public function attachRequested(JournalEntryLine $line, array $requests, Store $store): void
    {
        foreach ($requests as $request) {
            $valueId = (int) ($request['dimension_value_id'] ?? $request['value_id'] ?? 0);

            if ($valueId <= 0) {
                continue;
            }

            $typeId = (int) ($request['dimension_type_id'] ?? 0);
            $typeCode = isset($request['type']) ? (string) $request['type'] : null;

            $type = $typeId > 0
                ? DimensionType::query()->whereKey($typeId)->where('is_active', true)->first()
                : ($typeCode !== null ? $this->type($typeCode) : null);

            if (! $type) {
                throw new DomainException('نوع تفصیلی انتخاب‌شده معتبر نیست.');
            }

            $value = DimensionValue::query()
                ->whereKey($valueId)
                ->where('dimension_type_id', $type->id)
                ->where('store_id', $store->id)
                ->where('is_active', true)
                ->first();

            if (! $value) {
                throw new DomainException('مقدار تفصیلی انتخاب‌شده معتبر یا متعلق به این فروشگاه نیست.');
            }

            $line->loadMissing('journalEntry');
            $branchId = $line->journalEntry?->branch_id;

            $goodsInTransitCode = (string) config('accounting.default_accounts.goods_in_transit', '');
            $isGoodsInTransitLine = $goodsInTransitCode !== ''
                && (string) Account::query()->whereKey($line->account_id)->value('code') === $goodsInTransitCode;

            if (! $isGoodsInTransitLine
                && $value->branch_id !== null
                && $branchId !== null
                && (int) $value->branch_id !== (int) $branchId) {
                throw new DomainException('مقدار تفصیلی متعلق به شعبهٔ سند نیست.');
            }

            if ($type->source_kind === 'party' && $line->party_id === null) {
                throw new DomainException('برای تفصیلی طرف‌حساب، طرف‌حساب ردیف الزامی است.');
            }

            $this->attach($line, $type, $value);
        }
    }

    public function syncLine(JournalEntryLine $line): void
    {
        if ($line->party_id === null) {
            return;
        }

        $party = Party::query()->find($line->party_id);

        if (! $party) {
            return;
        }

        $store = Store::query()->find($line->journalEntry?->store_id);

        if (! $store) {
            return;
        }

        $type = DimensionType::query()
            ->where('code', 'party')
            ->where('is_active', true)
            ->first();

        if (! $type) {
            return;
        }

        $this->attach($line, $type, $this->partyValue($store, $party));
    }

    public function enforceLine(JournalEntryLine $line, Store $store, string $entryDate): void
    {
        $requirements = AccountDimensionRequirement::query()
            ->with('type')
            ->where('account_id', $line->account_id)
            ->where('store_id', $store->id)
            ->where(function ($query) use ($entryDate): void {
                $query->whereNull('effective_from')
                    ->orWhere('effective_from', '<=', $entryDate);
            })
            ->where(function ($query) use ($entryDate): void {
                $query->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $entryDate);
            })
            ->orderByDesc('version')
            ->get()
            ->unique('dimension_type_id')
            ->filter(fn (AccountDimensionRequirement $requirement): bool => (bool) $requirement->required)
            ->values();

        foreach ($requirements as $requirement) {
            $exists = JournalEntryLineDimension::query()
                ->where('journal_entry_line_id', $line->id)
                ->where('dimension_type_id', $requirement->dimension_type_id)
                ->exists();

            if ($exists) {
                continue;
            }

            if ($requirement->default_dimension_value_id !== null) {
                $default = DimensionValue::query()
                    ->whereKey($requirement->default_dimension_value_id)
                    ->where('dimension_type_id', $requirement->dimension_type_id)
                    ->where('store_id', $store->id)
                    ->where('is_active', true)
                    ->first();

                if ($default) {
                    $this->attach($line, $requirement->type, $default);

                    continue;
                }
            }

            throw new DomainException(
                "برای حساب {$line->account->code}، تفصیلی «{$requirement->type->name}» الزامی است.",
            );
        }
    }

    public function attach(JournalEntryLine $line, DimensionType $type, DimensionValue $value): JournalEntryLineDimension
    {
        return JournalEntryLineDimension::query()->updateOrCreate(
            [
                'journal_entry_line_id' => $line->id,
                'dimension_type_id' => $type->id,
            ],
            [
                'dimension_value_id' => $value->id,
                'dimension_type_code_snapshot' => $type->code,
                'value_code_snapshot' => $value->code,
                'value_name_snapshot' => $value->name,
                'value_version_snapshot' => $value->version,
                'snapshot_source' => 'live',
            ],
        );
    }
}
