<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('legal_name')->nullable();
            $table->string('trade_name')->nullable();
            $table->string('commercial_registration_number', 64)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('contact_email')->nullable();
            $table->text('address')->nullable();
            $table->string('setup_status', 30)->default('draft');
            $table->unsignedInteger('setup_revision')->default(0);
            $table->unsignedInteger('reviewed_revision')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('company_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('role', 40);
            $table->json('permissions_json')->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('company_provisioning_states', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->foreignUuid('primary_company_id')->nullable()->unique()->constrained('companies')->restrictOnDelete();
        });

        DB::table('company_provisioning_states')->insert([
            'id' => 1,
            'primary_company_id' => null,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('company_provisioning_states');
        Schema::dropIfExists('company_memberships');
        Schema::dropIfExists('companies');
    }
};
