<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('company_memberships', 'permissions_json')) {
            Schema::table('company_memberships', function (Blueprint $table) {
                $table->json('permissions_json')->nullable()->after('role');
            });
        }
    }

    public function down(): void
    {
        // Keep the column on rollback because it may have existed before this
        // repair migration and contain company-specific permission data.
    }
};
