<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingOpeningBalanceBatch extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'fiscal_year_id',
        'financial_setup_version_id',
        'journal_entry_id',
        'opening_date',
        'currency_code',
        'created_by',
    ];

    protected function casts(): array
    {
        return ['opening_date' => 'date:Y-m-d'];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(AccountingFiscalYear::class, 'fiscal_year_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(AccountingJournalEntry::class, 'journal_entry_id');
    }

    public function financialSetup(): BelongsTo
    {
        return $this->belongsTo(CompanyFinancialSetupVersion::class, 'financial_setup_version_id');
    }
}
