<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AccountingJournalEntry extends Model
{
    use HasUuids;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'company_id',
        'period_id',
        'entry_date',
        'description',
        'reference',
        'status',
        'entry_number',
        'cancelled_at',
        'cancelled_by',
        'posted_at',
        'posted_by',
        'posting_idempotency_key',
        'reversal_of_id',
        'posted_reversal_of_id',
        'reversal_reason',
        'reversal_request_key',
        'source_type',
        'source_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'cancelled_at' => 'datetime',
            'posted_at' => 'datetime',
            'entry_number' => 'integer',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'period_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AccountingJournalEntryLine::class, 'journal_entry_id')->orderBy('line_number');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(AccountingJournalEntryStatusHistory::class, 'journal_entry_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversalAttempts(): HasMany
    {
        return $this->hasMany(self::class, 'reversal_of_id')->orderByDesc('created_at');
    }

    public function postedReversal(): HasOne
    {
        return $this->hasOne(self::class, 'posted_reversal_of_id');
    }
}
