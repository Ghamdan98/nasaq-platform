<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingJournalEntryLine extends Model
{
    protected $fillable = [
        'company_id',
        'journal_entry_id',
        'line_number',
        'account_id',
        'description',
        'side',
        'amount_minor',
    ];

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(AccountingJournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'account_id');
    }
}
