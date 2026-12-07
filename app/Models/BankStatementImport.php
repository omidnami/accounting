<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $period_end
 * @property string $total_debit
 * @property string $total_credit
 * @property-read int $lines_count
 * @property-read int $matched_count
 * @property-read int $unmatched_count
 */
class BankStatementImport extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'treasury_account_id',
        'file_name',
        'period_start',
        'period_end',
        'opening_balance',
        'closing_balance',
        'total_debit',
        'total_credit',
        'status',
        'file_hash',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'opening_balance' => 'decimal:2',
            'closing_balance' => 'decimal:2',
            'total_debit' => 'decimal:2',
            'total_credit' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<TreasuryAccount, $this> */
    public function treasuryAccount(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<BankStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class, 'import_id')->orderBy('line_number');
    }
}
