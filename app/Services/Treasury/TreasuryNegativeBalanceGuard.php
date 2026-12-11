<?php

namespace App\Services\Treasury;

use App\Models\Account;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Support\Decimal;
use DomainException;
use Illuminate\Database\Eloquent\Collection;

class TreasuryNegativeBalanceGuard
{
    /**
     * @param  Collection<int, JournalEntryLine>  $lines
     */
    public function assertAllowed(JournalEntry $entry, Collection $lines): void
    {
        $cashCode = config('accounting.treasury_account_gl_codes.cash');
        $bankCode = config('accounting.treasury_account_gl_codes.bank');
        $cardCode = config('accounting.treasury_account_gl_codes.card');

        if (! is_string($cashCode) || ! is_string($bankCode)) {
            return;
        }

        $policyByCode = [
            $cashCode => 'cash',
            $bankCode => 'bank',
        ];

        if (is_string($cardCode)) {
            $policyByCode[$cardCode] = 'bank';
        }

        $accounts = Account::query()
            ->where('store_id', $entry->store_id)
            ->whereIn('code', array_keys($policyByCode))
            ->get()
            ->keyBy('id');

        if ($accounts->isEmpty()) {
            return;
        }

        $netByAccount = [];

        foreach ($lines as $line) {
            if (! $accounts->has((int) $line->account_id)) {
                continue;
            }

            $accountId = (int) $line->account_id;
            $netByAccount[$accountId] = Decimal::add(
                $netByAccount[$accountId] ?? '0.00',
                Decimal::subtract($line->debit, $line->credit, Decimal::MONEY_SCALE),
                Decimal::MONEY_SCALE,
            );
        }

        if ($netByAccount === []) {
            return;
        }

        $branch = Branch::query()
            ->whereKey($entry->branch_id)
            ->lockForUpdate()
            ->first();

        if ($branch === null) {
            throw new DomainException('شعبهٔ سند برای کنترل موجودی خزانه پیدا نشد.');
        }

        foreach ($netByAccount as $accountId => $net) {
            $account = $accounts->get($accountId);
            $policy = $policyByCode[(string) $account->code] ?? null;

            if ($policy === null) {
                continue;
            }

            if (($policy === 'cash' && $branch->allow_negative_cash)
                || ($policy === 'bank' && $branch->allow_negative_bank)) {
                continue;
            }

            $sum = fn (string $column): string => Decimal::normalize(
                JournalEntryLine::query()
                    ->where('account_id', $accountId)
                    ->whereHas('journalEntry', function ($query) use ($entry): void {
                        $query->posted()
                            ->where('store_id', $entry->store_id)
                            ->where('branch_id', $entry->branch_id);
                    })
                    ->sum($column),
                Decimal::MONEY_SCALE,
            );
            $current = Decimal::subtract(
                $sum('debit'),
                $sum('credit'),
                Decimal::MONEY_SCALE,
            );
            $after = Decimal::add($current, $net, Decimal::MONEY_SCALE);

            if (Decimal::compare($after, '0.00', Decimal::MONEY_SCALE) >= 0) {
                continue;
            }

            $label = $policy === 'cash' ? 'صندوق' : 'بانک/کارت';

            throw new DomainException(
                "ثبت سند موجودی {$label} را منفی می‌کند؛ "
                ."موجودی فعلی: {$current}، تغییر سند: {$net}. "
                .'برای عبور از این کنترل، اجازهٔ منفی‌بودن در تنظیمات شعبه را فعال کنید.',
            );
        }
    }
}
