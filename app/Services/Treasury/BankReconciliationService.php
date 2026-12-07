<?php

namespace App\Services\Treasury;

use App\Enums\BankStatementLineStatus;
use App\Enums\BankStatementMatchType;
use App\Enums\JournalEntryStatus;
use App\Enums\TreasuryAccountType;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Branch;
use App\Models\DimensionValue;
use App\Models\JournalEntryLine;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use App\Support\Decimal;
use App\Support\Digits;
use Carbon\CarbonImmutable;
use DomainException;
use Hekmatinasser\Verta\Verta;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class BankReconciliationService
{
    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    public function importStatement(
        Store $store,
        Branch $branch,
        TreasuryAccount $account,
        UploadedFile $file,
        ?string $openingBalance,
        ?string $closingBalance,
        User $actor,
    ): BankStatementImport {
        $this->authorize($actor);
        $this->assertAccount($store, $branch, $account);
        $parsed = $this->parse($file);
        $opening = $this->nullableMoney($openingBalance);
        $closing = $this->nullableMoney($closingBalance);
        $fileHash = hash_file('sha256', $file->getRealPath()) ?: '';

        if ($fileHash === '') {
            throw new DomainException('محاسبهٔ checksum فایل صورتحساب انجام نشد.');
        }

        $import = DB::transaction(function () use (
            $store,
            $branch,
            $account,
            $file,
            $opening,
            $closing,
            $parsed,
            $fileHash,
            $actor,
        ): BankStatementImport {
            $exists = BankStatementImport::query()
                ->where('treasury_account_id', $account->id)
                ->where('file_hash', $fileHash)
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                throw new DomainException('این فایل صورتحساب قبلاً برای این حساب وارد شده است.');
            }

            $import = BankStatementImport::query()->create([
                'store_id' => $store->id,
                'branch_id' => $branch->id,
                'treasury_account_id' => $account->id,
                'file_name' => $file->getClientOriginalName(),
                'period_start' => $parsed['period_start'],
                'period_end' => $parsed['period_end'],
                'opening_balance' => $opening,
                'closing_balance' => $closing,
                'total_debit' => $parsed['total_debit'],
                'total_credit' => $parsed['total_credit'],
                'status' => 'imported',
                'file_hash' => $fileHash,
                'created_by' => $actor->id,
            ]);

            foreach ($parsed['rows'] as $row) {
                BankStatementLine::query()->create([
                    'import_id' => $import->id,
                    ...$row,
                    'status' => BankStatementLineStatus::Unmatched,
                ]);
            }

            $this->audit->record(
                'bank_statement_imported',
                $import,
                [],
                [
                    'file_name' => $import->file_name,
                    'treasury_account_id' => $account->id,
                    'period_start' => $parsed['period_start'],
                    'period_end' => $parsed['period_end'],
                    'total_debit' => $parsed['total_debit'],
                    'total_credit' => $parsed['total_credit'],
                    'lines' => count($parsed['rows']),
                ],
                "ورود صورتحساب بانکی {$import->file_name}",
            );

            $this->autoMatch($import, $actor);

            return $import->refresh();
        }, attempts: 3);

        return $import->refresh();
    }

    public function autoMatch(BankStatementImport $import, User $actor): int
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($import, $actor): int {
            $lockedImport = BankStatementImport::query()
                ->whereKey($import->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedImport->load('treasuryAccount');
            $account = $lockedImport->treasuryAccount;

            if ($account === null) {
                throw new DomainException('حساب خزانهٔ صورتحساب معتبر نیست.');
            }

            $matched = 0;

            foreach ($lockedImport->lines()
                ->where('status', BankStatementLineStatus::Unmatched)
                ->orderBy('line_number')
                ->lockForUpdate()
                ->get() as $line) {
                $candidate = $this->findAutoCandidate($lockedImport, $account, $line);

                if ($candidate === null) {
                    continue;
                }

                $this->markMatched(
                    $line,
                    $candidate,
                    BankStatementMatchType::Auto,
                    $actor,
                );
                $matched++;
            }

            $this->refreshImportStatus($lockedImport);

            return $matched;
        }, attempts: 3);
    }

    public function manualMatch(
        BankStatementLine $line,
        JournalEntryLine $entryLine,
        User $actor,
    ): BankStatementLine {
        $this->authorize($actor);

        return DB::transaction(function () use ($line, $entryLine, $actor): BankStatementLine {
            $lockedLine = BankStatementLine::query()
                ->whereKey($line->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedLine->load('import.treasuryAccount');
            $import = $lockedLine->import;

            if ($import === null || $import->treasuryAccount === null) {
                throw new DomainException('صورتحساب بانکی معتبر نیست.');
            }

            if ($lockedLine->status !== BankStatementLineStatus::Unmatched) {
                throw new DomainException('فقط ردیف تطبیق‌نشدهٔ صورتحساب قابل تطبیق دستی است.');
            }

            $lockedEntryLine = JournalEntryLine::query()
                ->whereKey($entryLine->getKey())
                ->with('journalEntry')
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertCandidate($import, $lockedLine, $lockedEntryLine);

            $this->markMatched(
                $lockedLine,
                $lockedEntryLine,
                BankStatementMatchType::Manual,
                $actor,
            );
            $this->refreshImportStatus($import);

            $this->audit->record(
                'bank_statement_manually_matched',
                $lockedLine,
                ['status' => BankStatementLineStatus::Unmatched->value],
                [
                    'status' => BankStatementLineStatus::Matched->value,
                    'journal_entry_line_id' => $lockedEntryLine->id,
                    'journal_entry_number' => $lockedEntryLine->journalEntry?->entry_number,
                ],
                'تطبیق دستی ردیف صورتحساب بانکی',
            );

            return $lockedLine->refresh()->load('matchedJournalEntryLine.journalEntry');
        }, attempts: 3);
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(BankStatementImport $import): array
    {
        $import->loadMissing(['lines', 'treasuryAccount']);

        if ($import->treasuryAccount === null) {
            throw new DomainException('حساب خزانهٔ صورتحساب معتبر نیست.');
        }

        $matched = $import->lines->where('status', BankStatementLineStatus::Matched);
        $unmatched = $import->lines->where('status', BankStatementLineStatus::Unmatched);
        $gl = $this->glSummary($import);
        $unmatchedGlLines = $this->unmatchedGlLines($import);
        $statementClosing = $import->closing_balance !== null
            ? (string) $import->closing_balance
            : ($import->opening_balance !== null
                ? Decimal::subtract(
                    Decimal::add(
                        (string) $import->opening_balance,
                        (string) $import->total_debit,
                        2,
                    ),
                    (string) $import->total_credit,
                    2,
                )
                : null);
        $difference = $statementClosing === null
            ? null
            : Decimal::subtract($statementClosing, $gl['closing_balance'], 2);

        return [
            'statement' => [
                'period_start' => $import->period_start->toDateString(),
                'period_end' => $import->period_end->toDateString(),
                'opening_balance' => $import->opening_balance,
                'closing_balance' => $statementClosing,
                'debit_total' => (string) $import->total_debit,
                'credit_total' => (string) $import->total_credit,
                'lines_count' => $import->lines->count(),
                'matched_count' => $matched->count(),
                'unmatched_count' => $unmatched->count(),
                'matched_debit_total' => $this->sum($matched, 'debit'),
                'matched_credit_total' => $this->sum($matched, 'credit'),
                'unmatched_debit_total' => $this->sum($unmatched, 'debit'),
                'unmatched_credit_total' => $this->sum($unmatched, 'credit'),
            ],
            'gl' => $gl,
            'difference' => $difference,
            'reconciled' => $unmatched->isEmpty()
                && $unmatchedGlLines === []
                && $difference !== null
                && Decimal::isZero($difference),
            'unmatched_gl_lines' => $unmatchedGlLines,
        ];
    }

    /**
     * @return array{rows: array<int, array{line_number: int, transaction_date: string, description: string, reference: string|null, debit: string, credit: string}>, period_start: string, period_end: string, total_debit: string, total_credit: string}
     */
    private function parse(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'rb');

        if ($handle === false) {
            throw new DomainException('فایل صورتحساب قابل خواندن نیست.');
        }

        try {
            $firstLine = fgets($handle);

            if ($firstLine === false) {
                throw new DomainException('فایل صورتحساب خالی است.');
            }

            $delimiter = $this->delimiter($firstLine);
            rewind($handle);
            $columns = $this->columnMap($this->headers(fgets($handle) ?: '', $delimiter));
            $rows = [];
            $lineNumber = 1;
            $totalDebit = '0.00';
            $totalCredit = '0.00';
            $periodStart = null;
            $periodEnd = null;

            while (($values = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $lineNumber++;

                if ($values === [null] || trim(implode('', $values)) === '') {
                    continue;
                }

                if (count($rows) >= 1000) {
                    throw new DomainException('حداکثر ۱۰۰۰ ردیف در هر صورتحساب قابل ورود است.');
                }

                $dateValue = trim((string) ($values[$columns['date']] ?? ''));
                $description = trim((string) ($values[$columns['description']] ?? ''));
                $reference = isset($columns['reference'])
                    ? trim((string) ($values[$columns['reference']] ?? ''))
                    : '';

                if ($dateValue === '') {
                    throw new DomainException("خط {$lineNumber}: تاریخ تراکنش الزامی است.");
                }

                if ($description === '') {
                    $description = 'بدون شرح';
                }

                try {
                    $date = $this->parseDate($dateValue);
                } catch (Throwable) {
                    throw new DomainException("خط {$lineNumber}: تاریخ تراکنش معتبر نیست.");
                }

                [$debit, $credit] = $this->rowAmounts($values, $columns, $lineNumber);

                if (Decimal::isPositive($debit) && Decimal::isPositive($credit)) {
                    throw new DomainException("خط {$lineNumber}: مبلغ واریز و برداشت نمی‌توانند هم‌زمان مثبت باشند.");
                }

                if (! Decimal::isPositive($debit) && ! Decimal::isPositive($credit)) {
                    throw new DomainException("خط {$lineNumber}: مبلغ تراکنش باید بزرگ‌تر از صفر باشد.");
                }

                $dateString = $date->toDateString();
                $periodStart = $periodStart === null || $dateString < $periodStart
                    ? $dateString
                    : $periodStart;
                $periodEnd = $periodEnd === null || $dateString > $periodEnd
                    ? $dateString
                    : $periodEnd;
                $totalDebit = Decimal::add($totalDebit, $debit, 2);
                $totalCredit = Decimal::add($totalCredit, $credit, 2);
                $rows[] = [
                    'line_number' => $lineNumber,
                    'transaction_date' => $dateString,
                    'description' => $description,
                    'reference' => $reference === '' ? null : $reference,
                    'debit' => $debit,
                    'credit' => $credit,
                ];
            }

            if ($rows === []) {
                throw new DomainException('هیچ ردیف معتبری در فایل صورتحساب پیدا نشد.');
            }

            return [
                'rows' => $rows,
                'period_start' => (string) $periodStart,
                'period_end' => (string) $periodEnd,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
            ];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<int, string|null>  $values
     * @param  array{date: int, description: int, reference?: int, debit?: int, credit?: int, amount?: int}  $columns
     * @return array{0: string, 1: string}
     */
    private function rowAmounts(array $values, array $columns, int $lineNumber): array
    {
        if (isset($columns['amount'])) {
            $amountValue = trim((string) ($values[$columns['amount']] ?? ''));

            if ($amountValue === '') {
                throw new DomainException("خط {$lineNumber}: مبلغ تراکنش الزامی است.");
            }

            $amount = Decimal::normalize(Digits::normalizeNumber($amountValue), 2);

            if (Decimal::isPositive($amount)) {
                return [$amount, '0.00'];
            }

            if (Decimal::compare($amount, '0', 2) < 0) {
                return ['0.00', Decimal::multiply($amount, '-1', 2)];
            }

            return ['0.00', '0.00'];
        }

        $debitValue = isset($columns['debit'])
            ? trim((string) ($values[$columns['debit']] ?? ''))
            : '';
        $creditValue = isset($columns['credit'])
            ? trim((string) ($values[$columns['credit']] ?? ''))
            : '';
        $debit = $debitValue === ''
            ? '0.00'
            : Decimal::normalize(Digits::normalizeNumber($debitValue), 2);
        $credit = $creditValue === ''
            ? '0.00'
            : Decimal::normalize(Digits::normalizeNumber($creditValue), 2);

        if (Decimal::compare($debit, '0', 2) < 0 || Decimal::compare($credit, '0', 2) < 0) {
            throw new DomainException("خط {$lineNumber}: مبلغ واریز یا برداشت نمی‌تواند منفی باشد.");
        }

        return [$debit, $credit];
    }

    private function parseDate(string $value): CarbonImmutable
    {
        $value = str_replace('/', '-', Digits::toLatin(trim($value)));
        $year = (int) substr($value, 0, 4);

        if ($year >= 1200 && $year <= 1700) {
            $gregorian = Verta::parse($value)->toCarbon()->toDateString();

            return CarbonImmutable::parse($gregorian);
        }

        return CarbonImmutable::parse($value);
    }

    private function delimiter(string $line): string
    {
        $delimiters = [
            ',' => substr_count($line, ','),
            ';' => substr_count($line, ';'),
            "\t" => substr_count($line, "\t"),
        ];
        arsort($delimiters);

        return (string) array_key_first($delimiters);
    }

    /**
     * @return array<int, string>
     */
    private function headers(string $line, string $delimiter): array
    {
        $headers = str_getcsv($line, $delimiter, '"', '');

        return array_map(
            fn ($value): string => strtolower(trim((string) $value, "\xEF\xBB\xBF \t\n\r\0\x0B")),
            $headers,
        );
    }

    /**
     * @param  array<int, string>  $headers
     * @return array{date: int, description: int, reference?: int, debit?: int, credit?: int, amount?: int}
     */
    private function columnMap(array $headers): array
    {
        $aliases = [
            'date' => ['date', 'transaction_date', 'تاریخ', 'تاریخ تراکنش'],
            'description' => ['description', 'details', 'شرح', 'توضیحات'],
            'reference' => ['reference', 'ref', 'مرجع', 'شماره پیگیری'],
            'debit' => ['debit', 'deposit', 'واریز', 'بدهکار'],
            'credit' => ['credit', 'withdrawal', 'برداشت', 'بستانکار'],
            'amount' => ['amount', 'مبلغ'],
        ];
        $map = [];

        foreach ($aliases as $key => $names) {
            $index = array_search(true, array_map(
                fn (string $header): bool => in_array($header, $names, true),
                $headers,
            ), true);

            if ($index !== false) {
                $map[$key] = $index;
            }
        }

        if (! isset($map['date'], $map['description'])) {
            throw new DomainException('ستون‌های date و description در سربرگ فایل الزامی‌اند.');
        }

        if (! isset($map['amount'])
            && (! isset($map['debit']) || ! isset($map['credit']))) {
            throw new DomainException('فایل باید ستون amount یا هر دو ستون debit و credit را داشته باشد.');
        }

        return $map;
    }

    private function authorize(User $actor): void
    {
        if (! $actor->canManageTreasury()) {
            throw new AuthorizationException;
        }
    }

    private function assertAccount(Store $store, Branch $branch, TreasuryAccount $account): void
    {
        if ((int) $account->store_id !== (int) $store->id
            || (int) $account->branch_id !== (int) $branch->id
            || ! $account->is_active
            || ! in_array($account->type, [TreasuryAccountType::Bank, TreasuryAccountType::Card], true)) {
            throw new DomainException('حساب انتخاب‌شده باید حساب بانکی/کارت فعال همان شعبه باشد.');
        }
    }

    private function findAutoCandidate(
        BankStatementImport $import,
        TreasuryAccount $account,
        BankStatementLine $line,
    ): ?JournalEntryLine {
        $exact = $this->candidateQuery($import, $account, $line, true)->limit(2)->get();

        if ($exact->count() === 1) {
            return $exact->first();
        }

        if ($exact->count() > 1) {
            return null;
        }

        $range = $this->candidateQuery($import, $account, $line, false)->limit(2)->get();

        return $range->count() === 1 ? $range->first() : null;
    }

    /**
     * @return Builder<JournalEntryLine>
     */
    private function candidateQuery(
        BankStatementImport $import,
        TreasuryAccount $account,
        BankStatementLine $line,
        bool $exactDate,
    ): Builder {
        $dimensionValueId = $this->treasuryDimensionValueId($account);

        if ($dimensionValueId === null) {
            return JournalEntryLine::query()->whereRaw('1 = 0');
        }

        $date = $line->transaction_date->toDateString();
        $query = JournalEntryLine::query()
            ->with('journalEntry:id,entry_number,entry_date,description')
            ->where('account_id', $account->gl_account_id)
            ->whereHas('journalEntry', function (Builder $query) use ($import, $date, $exactDate): void {
                $query->where('status', JournalEntryStatus::Posted)
                    ->where('store_id', $import->store_id)
                    ->where('branch_id', $import->branch_id);

                if ($exactDate) {
                    $query->whereDate('entry_date', $date);
                } else {
                    $query->whereDate('entry_date', '>=', CarbonImmutable::parse($date)->subDays(3)->toDateString())
                        ->whereDate('entry_date', '<=', CarbonImmutable::parse($date)->addDays(3)->toDateString());
                }
            })
            ->whereHas('dimensions', fn (Builder $query) => $query
                ->where('dimension_value_id', $dimensionValueId))
            ->whereNotIn(
                'id',
                BankStatementLine::query()
                    ->whereNotNull('matched_journal_entry_line_id')
                    ->select('matched_journal_entry_line_id'),
            );

        if (Decimal::isPositive((string) $line->debit)) {
            $query->where('debit', (string) $line->debit)->where('credit', '0.00');
        } else {
            $query->where('credit', (string) $line->credit)->where('debit', '0.00');
        }

        return $query->orderBy('id');
    }

    private function assertCandidate(
        BankStatementImport $import,
        BankStatementLine $line,
        JournalEntryLine $entryLine,
    ): void {
        $account = $import->treasuryAccount;

        if ($account === null
            || (int) $entryLine->account_id !== (int) $account->gl_account_id
            || $entryLine->journalEntry?->status !== JournalEntryStatus::Posted) {
            throw new DomainException('خط دفتر کل انتخاب‌شده برای تطبیق معتبر نیست.');
        }

        $dimensionValueId = $this->treasuryDimensionValueId($account);

        if ($dimensionValueId === null
            || ! $entryLine->dimensions()
                ->where('dimension_value_id', $dimensionValueId)
                ->exists()) {
            throw new DomainException('خط دفتر کل انتخاب‌شده به این حساب بانکی تعلق ندارد.');
        }

        if (BankStatementLine::query()
            ->where('matched_journal_entry_line_id', $entryLine->id)
            ->whereKeyNot($line->id)
            ->exists()) {
            throw new DomainException('این خط دفتر کل قبلاً به ردیف دیگری از صورتحساب متصل شده است.');
        }

        if (Decimal::isPositive((string) $line->debit)) {
            $valid = Decimal::compare((string) $entryLine->debit, (string) $line->debit, 2) === 0
                && Decimal::isZero((string) $entryLine->credit);
        } else {
            $valid = Decimal::compare((string) $entryLine->credit, (string) $line->credit, 2) === 0
                && Decimal::isZero((string) $entryLine->debit);
        }

        if (! $valid) {
            throw new DomainException('مبلغ یا جهت خط دفتر کل با ردیف صورتحساب یکسان نیست.');
        }
    }

    private function markMatched(
        BankStatementLine $line,
        JournalEntryLine $entryLine,
        BankStatementMatchType $type,
        User $actor,
    ): void {
        $line->forceFill([
            'status' => BankStatementLineStatus::Matched,
            'match_type' => $type,
            'matched_journal_entry_line_id' => $entryLine->id,
            'matched_at' => now(),
            'matched_by' => $actor->id,
        ])->save();
    }

    private function refreshImportStatus(BankStatementImport $import): void
    {
        $import->load('lines');
        $summary = $this->summary($import);

        $import->forceFill([
            'status' => $summary['reconciled'] ? 'reconciled' : 'imported',
        ])->save();
    }

    /**
     * @return array{opening_balance: string, debit_total: string, credit_total: string, closing_balance: string}
     */
    private function glSummary(BankStatementImport $import): array
    {
        $account = $import->treasuryAccount;

        if ($account === null) {
            throw new DomainException('حساب خزانهٔ صورتحساب معتبر نیست.');
        }

        $dimensionValueId = $this->treasuryDimensionValueId($account);

        if ($dimensionValueId === null) {
            return [
                'opening_balance' => '0.00',
                'debit_total' => '0.00',
                'credit_total' => '0.00',
                'closing_balance' => '0.00',
            ];
        }

        $base = DB::table('journal_entry_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('lines.account_id', $account->gl_account_id)
            ->where('entries.status', JournalEntryStatus::Posted)
            ->where('entries.store_id', $import->store_id)
            ->where('entries.branch_id', $import->branch_id)
            ->whereExists(function ($query) use ($dimensionValueId): void {
                $query->selectRaw('1')
                    ->from('journal_entry_line_dimensions as dimensions')
                    ->whereColumn('dimensions.journal_entry_line_id', 'lines.id')
                    ->where('dimensions.dimension_value_id', $dimensionValueId);
            });

        $openingDebit = (string) (clone $base)
            ->whereDate('entries.entry_date', '<', $import->period_start)
            ->sum('lines.debit');
        $openingCredit = (string) (clone $base)
            ->whereDate('entries.entry_date', '<', $import->period_start)
            ->sum('lines.credit');
        $debit = (string) (clone $base)
            ->whereDate('entries.entry_date', '>=', $import->period_start)
            ->whereDate('entries.entry_date', '<=', $import->period_end)
            ->sum('lines.debit');
        $credit = (string) (clone $base)
            ->whereDate('entries.entry_date', '>=', $import->period_start)
            ->whereDate('entries.entry_date', '<=', $import->period_end)
            ->sum('lines.credit');
        $opening = Decimal::subtract(
            Decimal::normalize($openingDebit, 2),
            Decimal::normalize($openingCredit, 2),
            2,
        );
        $debit = Decimal::normalize($debit, 2);
        $credit = Decimal::normalize($credit, 2);

        return [
            'opening_balance' => $opening,
            'debit_total' => $debit,
            'credit_total' => $credit,
            'closing_balance' => Decimal::add(
                Decimal::subtract($opening, $credit, 2),
                $debit,
                2,
            ),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function unmatchedGlLines(BankStatementImport $import): array
    {
        $account = $import->treasuryAccount;

        if ($account === null) {
            return [];
        }

        $dimensionValueId = $this->treasuryDimensionValueId($account);

        if ($dimensionValueId === null) {
            return [];
        }

        return JournalEntryLine::query()
            ->with('journalEntry:id,entry_number,entry_date,description')
            ->where('account_id', $account->gl_account_id)
            ->whereHas('journalEntry', fn (Builder $query) => $query
                ->where('status', JournalEntryStatus::Posted)
                ->where('store_id', $import->store_id)
                ->where('branch_id', $import->branch_id)
                ->whereDate('entry_date', '>=', $import->period_start)
                ->whereDate('entry_date', '<=', $import->period_end))
            ->whereHas('dimensions', fn (Builder $query) => $query
                ->where('dimension_value_id', $dimensionValueId))
            ->whereNotIn(
                'id',
                BankStatementLine::query()
                    ->whereNotNull('matched_journal_entry_line_id')
                    ->select('matched_journal_entry_line_id'),
            )
            ->orderBy('journal_entry_id')
            ->orderBy('id')
            ->limit(300)
            ->get()
            ->map(fn (JournalEntryLine $line): array => [
                'id' => $line->id,
                'journal_entry_id' => $line->journal_entry_id,
                'entry_number' => $line->journalEntry?->entry_number,
                'entry_date' => $line->journalEntry?->entry_date->toDateString(),
                'description' => $line->journalEntry?->description,
                'debit' => $line->debit,
                'credit' => $line->credit,
            ])
            ->all();
    }

    private function treasuryDimensionValueId(TreasuryAccount $account): ?int
    {
        $id = DimensionValue::query()
            ->where('treasury_account_id', $account->id)
            ->whereHas('type', fn ($query) => $query->where('code', 'treasury_account'))
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  Collection<int, BankStatementLine>  $lines
     */
    private function sum(Collection $lines, string $column): string
    {
        $total = '0.00';

        foreach ($lines as $line) {
            $total = Decimal::add($total, (string) $line->{$column}, 2);
        }

        return $total;
    }

    private function nullableMoney(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return Decimal::normalize(Digits::normalizeNumber($value), 2);
    }
}
