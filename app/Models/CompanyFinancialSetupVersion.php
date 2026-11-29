<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyFinancialSetupVersion extends Model
{
    protected $fillable = [
        'company_id',
        'version',
        'revision',
        'status',
        'reporting_framework',
        'reporting_framework_details',
        'accounting_basis',
        'base_currency',
        'fiscal_year_start',
        'fiscal_year_end',
        'period_frequency',
        'first_year_transition',
        'chart_setup_mode',
        'chart_setup_status',
        'opening_balance_approach',
        'journal_workflow',
        'requested_modules',
        'requested_reports',
        'decision_states',
        'tax_registration_claim',
        'tax_registration_number',
        'tax_effective_from',
        'tax_verification_status',
        'effective_from',
        'reviewed_at',
        'reviewed_by',
        'approved_at',
        'approved_by',
        'posting_started_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'fiscal_year_start' => 'date:Y-m-d',
            'fiscal_year_end' => 'date:Y-m-d',
            'first_year_transition' => 'boolean',
            'requested_modules' => 'array',
            'requested_reports' => 'array',
            'decision_states' => 'array',
            'tax_registration_number' => 'encrypted',
            'tax_effective_from' => 'date:Y-m-d',
            'effective_from' => 'date:Y-m-d',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'posting_started_at' => 'datetime',
            'version' => 'integer',
            'revision' => 'integer',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
