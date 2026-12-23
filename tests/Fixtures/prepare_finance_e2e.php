<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'nasaq_e2e'
    || ! in_array(config('database.connections.pgsql.host'), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Finance E2E setup requires the isolated local PostgreSQL database nasaq_e2e.');
}
User::firstOrCreate(['email' => 'finance-e2e@example.test'], ['name' => 'Finance E2E Admin', 'password' => 'FinanceE2E123!', 'role' => 'admin', 'status' => 'active']);
echo "Isolated finance E2E account prepared.\n";
