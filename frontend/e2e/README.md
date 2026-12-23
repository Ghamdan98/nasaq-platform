# Phase 6 real backend audit

Integration tests use installed Chrome, real Laravel HTTP responses, and a dedicated PostgreSQL database. Employee-directory UI tests use mocked employee responses; the network-failure test aborts a request explicitly.

From the project root, prepare the isolated database and start its API in terminal 1 (open PowerShell with `-ExecutionPolicy Bypass` so the local runtime script can load):

```powershell
$env:APP_ENV='testing'
. ./scripts/php-runtime.ps1
$env:DB_CONNECTION='pgsql'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='5432'
$env:DB_DATABASE='nasaq_e2e'
$env:DB_USERNAME='nasaq_app'
$env:DB_URL=''
$env:CACHE_STORE='array'
$env:SESSION_DRIVER='array'
$env:E2E_DEVELOPER_PASSWORD='IsolatedDeveloper123!'
php frontend/e2e/seed.php
powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/serve-local.ps1 -Port 8001
```

Create `nasaq_e2e` as a separate database owned by the test role before running these commands. The seeder requires `APP_ENV=testing`, PostgreSQL, and that exact database name before migrating or creating fixtures. It never resets a database. Run this only in a new terminal; close it afterward to discard its test environment variables.

Terminal 2:

```powershell
cd frontend
npm run build
$env:VITE_PROXY_TARGET='http://127.0.0.1:8001'
npm run preview -- --host 127.0.0.1 --port 5174 --strictPort
```

Terminal 3:

```powershell
cd frontend
$env:E2E_BASE_URL='http://127.0.0.1:5174'
$env:E2E_DEVELOPER_PASSWORD='IsolatedDeveloper123!'
npx playwright test
```

Chrome defaults to `C:/Program Files/Google/Chrome/Application/chrome.exe`; set `CHROME_PATH` for another installation. The ordinary developer frontend defaults to proxying `/api` to `127.0.0.1:8000`. A production host must likewise proxy `/api` to Laravel, or build with `VITE_API_BASE_URL` set appropriately.

The fixtures contain only synthetic audit employees and accounts. The dedicated database and generated browser outputs are ignored. The normal PHPUnit suite uses the separate, disposable PostgreSQL database `nasaq_test`.
