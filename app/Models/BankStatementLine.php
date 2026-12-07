<?php

namespace App\Models;

use App\Enums\BankStatementLineStatus;
use App\Enums\BankStatementMatchType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $transaction_date
 * @property BankStatementLineStatus $status
 * @property BankStatementMatchType|null $match_type
 * @property string $debit
 * @property string $credit
 */
class BankStatementLine extends Model
{
    protected $fillable = [
        'import_id',
        'line_number',
        'transaction_date',
        'description',
        'reference',
        'debit',
        'credit',
        'status',
        'match_type',
        'matched_journal_entry_line_id',
        'matched_at',
        'matched_by',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'immutable_date',
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
            'status' => BankStatementLineStatus::class,
            'match_type' => BankStatementMatchType::class,
            'matched_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<BankStatementImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(BankStatementImport::class, 'import_id');
    }

    /** @return BelongsTo<JournalEntryLine, $this> */
    public function matchedJournalEntryLine(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class, 'matched_journal_entry_line_id');
    }

    /** @return BelongsTo<User, $this> */
    public function matchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_by');
    }
}
