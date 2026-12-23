<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'nasaq_e2e'
    || ! in_array(config('database.connections.pgsql.host'), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Settings E2E setup requires the isolated local PostgreSQL database nasaq_e2e.');
}
$password = getenv('E2E_DEVELOPER_PASSWORD');
if (! $password || strlen($password) < 12) {
    throw new RuntimeException('Set a temporary E2E_DEVELOPER_PASSWORD.');
}
User::updateOrCreate(['email' => 'developer-e2e@example.test'], ['name' => 'مطور اختبار معزول', 'role' => 'developer', 'status' => 'active', 'permissions_json' => ['manage-system-settings'], 'password' => $password]);
echo "Isolated developer test account prepared.\n";
