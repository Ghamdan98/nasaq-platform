<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COMPANY_TABLES = [
        'employees',
        'contracts',
        'salary_components',
        'settlements',
        'hr_transactions',
        'employee_advances',
        'employee_imports',
    ];

    private const ADVANCE_CHILD_TABLES = [
        'advance_transactions',
        'settlement_advance_allocations',
        'advance_documents',
        'settlement_payments',
    ];

    public function up(): void
    {
        foreach (self::COMPANY_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->foreignUuid('company_id')
                    ->nullable()
                    ->constrained('companies')
                    ->restrictOnDelete();
                $table->index('company_id', $tableName.'_company_id_index');
            });
        }

        foreach (self::ADVANCE_CHILD_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->foreignUuid('company_id')
                    ->nullable()
                    ->constrained('companies')
                    ->restrictOnDelete();
                $table->index('company_id', $tableName.'_company_id_index');
            });
        }

        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['company', 'employee_number']);
        });

        Schema::table('hr_transactions', function (Blueprint $table) {
            $table->dropUnique(['reference_number']);
        });

        Schema::table('employee_advances', function (Blueprint $table) {
            $table->dropUnique(['company', 'reference_number']);
        });

        Schema::table('advance_transactions', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
        });

        Schema::table('settlement_payments', function (Blueprint $table) {
            $table->dropUnique(['reference_number']);
        });

        Schema::table('hr_transactions', function (Blueprint $table) {
            $table->dropUnique(['posting_key']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->unique(['company_id', 'id'], 'employees_company_id_id_unique');
            $table->unique(['company_id', 'employee_number'], 'employees_company_employee_number_unique');
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->unique(['company_id', 'id'], 'contracts_company_id_id_unique');
            $table->foreign(['company_id', 'employee_id'], 'contracts_company_employee_fk')
                ->references(['company_id', 'id'])
                ->on('employees')
                ->restrictOnDelete();
        });

        Schema::table('hr_transactions', function (Blueprint $table) {
            $table->unique(['company_id', 'id'], 'hr_transactions_company_id_id_unique');
            $table->unique(['company_id', 'reference_number'], 'hr_transactions_company_reference_unique');
            $table->unique(['company_id', 'posting_key'], 'hr_transactions_company_posting_key_unique');
            $table->foreign(['company_id', 'contract_id'], 'hr_transactions_company_contract_fk')
                ->references(['company_id', 'id'])
                ->on('contracts')
                ->restrictOnDelete();
        });

        Schema::table('salary_components', function (Blueprint $table) {
            $table->foreign(['company_id', 'employee_id'], 'salary_components_company_employee_fk')
                ->references(['company_id', 'id'])
                ->on('employees')
                ->restrictOnDelete();
        });

        Schema::table('settlements', function (Blueprint $table) {
            $table->foreign(['company_id', 'employee_id'], 'settlements_company_employee_fk')
                ->references(['company_id', 'id'])
                ->on('employees')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'contract_id'], 'settlements_company_contract_fk')
                ->references(['company_id', 'id'])
                ->on('contracts')
                ->restrictOnDelete();
        });

        Schema::table('hr_transactions', function (Blueprint $table) {
            $table->foreign(['company_id', 'employee_id'], 'hr_transactions_company_employee_fk')
                ->references(['company_id', 'id'])
                ->on('employees')
                ->restrictOnDelete();
        });

        Schema::table('employee_advances', function (Blueprint $table) {
            $table->unique(['company_id', 'id'], 'employee_advances_company_id_id_unique');
            $table->unique(['company_id', 'reference_number'], 'employee_advances_company_reference_unique');
            $table->foreign(['company_id', 'employee_id'], 'employee_advances_company_employee_fk')
                ->references(['company_id', 'id'])
                ->on('employees')
                ->restrictOnDelete();
        });

        Schema::table('advance_transactions', function (Blueprint $table) {
            $table->unique(['company_id', 'id'], 'advance_transactions_company_id_id_unique');
            $table->unique(['company_id', 'idempotency_key'], 'advance_transactions_company_idempotency_unique');
            $table->foreign(['company_id', 'advance_id'], 'advance_transactions_company_advance_fk')
                ->references(['company_id', 'id'])
                ->on('employee_advances')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'hr_transaction_id'], 'advance_transactions_company_transaction_fk')
                ->references(['company_id', 'id'])
                ->on('hr_transactions')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'reversal_of_id'], 'advance_transactions_company_reversal_fk')
                ->references(['company_id', 'id'])
                ->on('advance_transactions')
                ->restrictOnDelete();
        });

        Schema::table('settlement_advance_allocations', function (Blueprint $table) {
            $table->foreign(['company_id', 'hr_transaction_id'], 'allocations_company_transaction_fk')
                ->references(['company_id', 'id'])
                ->on('hr_transactions')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'advance_id'], 'allocations_company_advance_fk')
                ->references(['company_id', 'id'])
                ->on('employee_advances')
                ->restrictOnDelete();
        });

        Schema::table('advance_documents', function (Blueprint $table) {
            $table->foreign(['company_id', 'advance_id'], 'advance_documents_company_advance_fk')
                ->references(['company_id', 'id'])
                ->on('employee_advances')
                ->restrictOnDelete();
        });

        Schema::table('settlement_payments', function (Blueprint $table) {
            $table->unique(['company_id', 'id'], 'settlement_payments_company_id_id_unique');
            $table->unique(['company_id', 'reference_number'], 'settlement_payments_company_reference_unique');
            $table->foreign(['company_id', 'hr_transaction_id'], 'payments_company_transaction_fk')
                ->references(['company_id', 'id'])
                ->on('hr_transactions')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'reversal_of_id'], 'payments_company_reversal_fk')
                ->references(['company_id', 'id'])
                ->on('settlement_payments')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('settlement_payments', function (Blueprint $table) {
            $table->dropForeign('payments_company_transaction_fk');
            $table->dropForeign('payments_company_reversal_fk');
            $table->dropUnique('settlement_payments_company_reference_unique');
            $table->dropUnique('settlement_payments_company_id_id_unique');
            $table->unique('reference_number');
        });

        Schema::table('advance_documents', function (Blueprint $table) {
            $table->dropForeign('advance_documents_company_advance_fk');
        });

        Schema::table('settlement_advance_allocations', function (Blueprint $table) {
            $table->dropForeign('allocations_company_transaction_fk');
            $table->dropForeign('allocations_company_advance_fk');
        });

        Schema::table('advance_transactions', function (Blueprint $table) {
            $table->dropForeign('advance_transactions_company_advance_fk');
            $table->dropForeign('advance_transactions_company_transaction_fk');
            $table->dropForeign('advance_transactions_company_reversal_fk');
            $table->dropUnique('advance_transactions_company_idempotency_unique');
            $table->dropUnique('advance_transactions_company_id_id_unique');
            $table->unique('idempotency_key');
        });

        Schema::table('employee_advances', function (Blueprint $table) {
            $table->dropForeign('employee_advances_company_employee_fk');
            $table->dropUnique('employee_advances_company_reference_unique');
            $table->dropUnique('employee_advances_company_id_id_unique');
            $table->unique(['company', 'reference_number']);
        });

        Schema::table('hr_transactions', function (Blueprint $table) {
            $table->dropForeign('hr_transactions_company_employee_fk');
            $table->dropForeign('hr_transactions_company_contract_fk');
            $table->dropUnique('hr_transactions_company_posting_key_unique');
            $table->dropUnique('hr_transactions_company_reference_unique');
            $table->dropUnique('hr_transactions_company_id_id_unique');
            $table->unique('reference_number');
            $table->unique('posting_key');
        });

        Schema::table('settlements', function (Blueprint $table) {
            $table->dropForeign('settlements_company_employee_fk');
            $table->dropForeign('settlements_company_contract_fk');
        });

        Schema::table('salary_components', function (Blueprint $table) {
            $table->dropForeign('salary_components_company_employee_fk');
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropForeign('contracts_company_employee_fk');
            $table->dropUnique('contracts_company_id_id_unique');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('employees_company_employee_number_unique');
            $table->dropUnique('employees_company_id_id_unique');
            $table->unique(['company', 'employee_number']);
        });

        foreach (array_reverse(self::ADVANCE_CHILD_TABLES) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropConstrainedForeignId('company_id');
                $table->dropIndex($tableName.'_company_id_index');
            });
        }

        foreach (array_reverse(self::COMPANY_TABLES) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropConstrainedForeignId('company_id');
                $table->dropIndex($tableName.'_company_id_index');
            });
        }
    }
};
