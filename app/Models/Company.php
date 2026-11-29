<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    use HasUuids;

    protected $fillable = [
        'legal_name',
        'trade_name',
        'commercial_registration_number',
        'phone',
        'contact_email',
        'address',
        'setup_status',
        'setup_revision',
        'reviewed_revision',
        'created_by',
        'reviewed_by',
        'reviewed_at',
        'completed_by',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'setup_revision' => 'integer',
            'reviewed_revision' => 'integer',
            'reviewed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(CompanyMembership::class);
    }

    public function financialSetupVersions(): HasMany
    {
        return $this->hasMany(CompanyFinancialSetupVersion::class);
    }

    public function accountingAccounts(): HasMany
    {
        return $this->hasMany(AccountingAccount::class);
    }

    public function accountingFiscalYears(): HasMany
    {
        return $this->hasMany(AccountingFiscalYear::class);
    }

    public function accountingJournalEntries(): HasMany
    {
        return $this->hasMany(AccountingJournalEntry::class);
    }
}
