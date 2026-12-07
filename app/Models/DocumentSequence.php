<?php

namespace App\Models;

use App\Enums\DocumentType;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * @property int $store_id
 * @property int $branch_id
 * @property int $fiscal_year_id
 * @property DocumentType $document_type
 * @property string $prefix
 * @property string $pattern
 * @property int $next_number
 * @property int $padding
 * @property string $reset_policy
 * @property bool $is_active
 * @property CarbonImmutable|null $last_allocated_at
 * @property-read Branch $branch
 * @property-read FiscalYear $fiscalYear
 */
class DocumentSequence extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'document_type',
        'prefix',
        'pattern',
        'next_number',
        'padding',
        'reset_policy',
        'is_active',
        'last_allocated_at',
    ];

    protected function casts(): array
    {
        return [
            'document_type' => DocumentType::class,
            'next_number' => 'integer',
            'padding' => 'integer',
            'is_active' => 'boolean',
            'last_allocated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeFor(
        Builder $query,
        int $storeId,
        int $branchId,
        int $fiscalYearId,
        DocumentType $type,
    ): Builder {
        return $query->where([
            'store_id' => $storeId,
            'branch_id' => $branchId,
            'fiscal_year_id' => $fiscalYearId,
            'document_type' => $type,
        ]);
    }

    public function allocate(): string
    {
        return DB::transaction(function (): string {
            $sequence = self::query()
                ->whereKey($this->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $sequence->is_active) {
                throw new DomainException('شماره‌گذاری این نوع سند غیرفعال است.');
            }

            $sequence->loadMissing(['branch', 'fiscalYear']);

            $number = $sequence->next_number;
            $sequence->next_number++;
            $sequence->last_allocated_at = now();
            $sequence->save();

            return $sequence->renderNumber($number);
        });
    }

    public function renderNumber(int $number): string
    {
        return $this->renderPattern(
            (string) $this->prefix,
            $this->pattern ?: '{prefix}{number}',
            (int) $this->padding,
            $number,
        );
    }

    public function renderPattern(string $prefix, string $pattern, int $padding, int $number): string
    {
        $padding = max(1, min(12, $padding));

        return strtr($pattern ?: '{prefix}{number}', [
            '{prefix}' => $prefix,
            '{number}' => str_pad((string) $number, $padding, '0', STR_PAD_LEFT),
            '{year}' => (string) $this->fiscalYear->title,
            '{branch}' => (string) $this->branch->code,
            '{type}' => $this->document_type->value,
        ]);
    }
}
