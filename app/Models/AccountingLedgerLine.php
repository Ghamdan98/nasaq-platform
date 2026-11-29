<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingLedgerLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'company_id',
        'journal_entry_id',
        'journal_entry_line_id',
        'period_id',
        'entry_number',
        'entry_date',
        'account_id',
        'description',
        'side',
        'amount_minor',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'entry_number' => 'integer',
            'entry_date' => 'date:Y-m-d',
            'amount_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(AccountingJournalEntry::class, 'journal_entry_id');
    }

    public function sourceLine(): BelongsTo
    {
        return $this->belongsTo(AccountingJournalEntryLine::class, 'journal_entry_line_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'account_id');
    }
}
