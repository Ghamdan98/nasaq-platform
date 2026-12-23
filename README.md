# Saudi HR Settlement Simulator

## Initial source release

This repository contains application source, migrations, tests and documentation. It excludes employee data, the local database, uploaded documents, backups, logs, dependencies and environment secrets. Install dependencies and create your own `.env` after cloning.

For a **new local installation** (PowerShell, PHP 8.2+, Composer and a Node.js version supported by Vite):

On Windows, the setup script selects a compatible PHP installation and enables bundled GD, ZIP, PostgreSQL PDO, and Sodium extensions for this project. PostgreSQL must be installed and running. `pdo_sqlite` is optional and is used only to inspect legacy SQLite backup archives. The script preserves an existing `.env` and database. Set `NASAQ_PHP` to your PHP executable if it is not on PATH or in `C:\php84`.

Before setup on a new installation, ask the PostgreSQL administrator to create an application role and separate development/test databases. For example, connect with `psql -U postgres -h 127.0.0.1` and run the following with a newly chosen password:

```sql
CREATE ROLE nasaq_app LOGIN PASSWORD 'choose-a-strong-local-password';
CREATE DATABASE nasaq_dev OWNER nasaq_app;
CREATE DATABASE nasaq_test OWNER nasaq_app;
```

Create the local environment file and set the password before running setup:

```powershell
Copy-Item .env.example .env
notepad .env
```

Set `DB_PASSWORD` there. Tests always target `nasaq_test`, which is disposable and must not contain application data.

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/setup-local.ps1
```

Add `-Seed` for sample development accounts. For manual installation, first open PowerShell with `-ExecutionPolicy Bypass` and run `. ./scripts/php-runtime.ps1` to select the same runtime. Set the PostgreSQL connection in `.env` (the example file defaults to `nasaq_dev`), then:

```powershell
composer install
if (!(Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
php artisan migrate
```

The following optional command creates development sample accounts with the passwords listed below. Use it only in a new development database; change all sample passwords before any shared deployment:

```powershell
php artisan db:seed
```

Start the backend using `powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/serve-local.ps1`. In a second terminal:

```powershell
cd frontend
npm ci
npm run dev -- --host 127.0.0.1
```

Open `http://127.0.0.1:5173`. Developer settings accounts are created interactively using `php artisan developer:create` from the project root. See [system configuration](docs/SYSTEM_CONFIGURATION.md), [development standards](docs/DEVELOPMENT_STANDARDS.md), and [implementation report](docs/SYSTEM_CONFIGURATION_IMPLEMENTATION.md).

`BUSINESS_TIMEZONE` defaults to `Asia/Riyadh` for validating financial transaction and payment dates. Stored timestamps continue to use UTC; display timezone settings do not change the financial business day.

Validation: from PowerShell opened with `-ExecutionPolicy Bypass`, load `. ./scripts/php-runtime.ps1` and run `php artisan test` from the root; the suite uses PostgreSQL `nasaq_test`. Run `npm run build` and `npm run lint` from `frontend`. Browser integration tests require their isolated PostgreSQL fixtures and services; see `frontend/e2e/README.md`.

A professional Laravel 12 + React project for simulating and calculating employee final settlements according to Saudi labor requirements.

## Architecture

- Laravel 12 backend API for all legal and accounting logic
- React frontend for form entry, interaction, and result presentation
- PostgreSQL-backed schema for employees, contracts, salary components, rules, settlements, and audit logs
- Role-based access for admin, hr, and reviewer users
- Sanctum-based authentication for API access

## Backend modules

- Authentication
- Users
- Employees
- Contracts
- Salary Components
- Termination Types
- Labor Rules
- Settlements
- Settlement Calculator
- Reports
- Audit Logs

## Core legal calculation service

The settlement engine is kept in the Laravel backend to respect the architecture requirement:

- app/Services/Settlement/SettlementEngine.php
- app/Services/Settlement/ServicePeriodCalculator.php

React is limited to input, rendering, and interaction; legal calculations remain in Laravel services.

## Run locally

Backend:

```bash
powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/serve-local.ps1
```

Frontend:

```bash
cd frontend
npm run dev
```

Seeded users:

- admin@saudihr.local / password123
- hr@saudihr.local / password123
- reviewer@saudihr.local / password123

## Notes

The database schema and service structure are aligned with the requested Saudi settlement specification. Future legal amendments can be implemented in the backend services without changing the React UI layer.
