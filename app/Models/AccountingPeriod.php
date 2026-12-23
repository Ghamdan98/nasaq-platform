<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingPeriod extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSING_REVIEW = 'closing_review';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'company_id',
        'fiscal_year_id',
        'name',
        'starts_on',
        'ends_on',
        'is_open',
    ];

    protected $attributes = [
        'status' => self::STATUS_OPEN,
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'is_open' => 'boolean',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Writers that only set `is_open` (legacy toggle, fixtures) keep `status` consistent.
        static::saving(function (self $period) {
            if ($period->isDirty('is_open') && ! $period->isDirty('status')) {
                $period->status = $period->is_open ? self::STATUS_OPEN : self::STATUS_CLOSED;
            }
        });
    }

    /** Lifecycle status changes only through this method, so `is_open` (the enforcement flag) stays in step. */
    public function applyStatus(string $status): void
    {
        $this->status = $status;
        $this->is_open = $status === self::STATUS_OPEN;
    }

    public function closeRequests(): HasMany
    {
        return $this->hasMany(AccountingPeriodCloseRequest::class, 'period_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(AccountingFiscalYear::class, 'fiscal_year_id');
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(AccountingJournalEntry::class, 'period_id');
    }
}
