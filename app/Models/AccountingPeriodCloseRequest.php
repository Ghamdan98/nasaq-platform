<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingPeriodCloseRequest extends Model
{
    public const ACTION_CLOSE = 'close';

    public const ACTION_REOPEN = 'reopen';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'company_id',
        'period_id',
        'action',
        'status',
        'reason',
        'checklist',
        'approval_checklist',
        'requested_by',
        'requested_at',
        'decided_by',
        'decided_at',
        'decision_note',
        'self_approved',
        'request_key',
    ];

    protected function casts(): array
    {
        return [
            'checklist' => 'array',
            'approval_checklist' => 'array',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
            'self_approved' => 'boolean',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'period_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
