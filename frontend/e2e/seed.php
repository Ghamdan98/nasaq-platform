<?php
// Run only against the dedicated audit database; never against business data.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('testing')
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'nasaq_e2e'
    || ! in_array(config('database.connections.pgsql.host'), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Dedicated E2E database required.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
foreach (['hr', 'reviewer', 'admin'] as $role) {
    App\Models\User::firstOrCreate(['email' => "$role@audit.test"], [
        'name' => "Audit $role", 'password' => 'audit-test-password', 'role' => $role, 'status' => 'active',
    ]);
}
App\Models\User::firstOrCreate(['email' => 'finance-e2e@example.test'], [
    'name' => 'Audit Finance Admin', 'password' => 'FinanceE2E123!', 'role' => 'admin', 'status' => 'active',
]);
if ($password = getenv('E2E_DEVELOPER_PASSWORD')) {
    App\Models\User::updateOrCreate(['email' => 'developer-e2e@example.test'], [
        'name' => 'Audit Developer', 'password' => $password, 'role' => 'developer', 'status' => 'active',
        'permissions_json' => ['manage-system-settings'],
    ]);
}
$employee = App\Models\Employee::firstOrCreate(['employee_number' => 'AUDIT-E2E'], [
    'full_name' => 'Audit Employee', 'hire_date' => '2022-01-01', 'status' => 'active',
]);
App\Models\Contract::firstOrCreate(['employee_id' => $employee->id], [
    'contract_type' => 'indefinite', 'start_date' => '2022-01-01', 'basic_salary' => 6000, 'status' => 'active',
]);
echo "Dedicated audit database prepared.\n";
