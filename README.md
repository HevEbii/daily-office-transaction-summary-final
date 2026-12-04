# Daily Office Transaction Summary

A Flutter Web app with a Laravel 13 API and a MySQL database. Office staff record transactions; after the daily cutoff a scheduler builds the summary for that business date and delivers it to a separate summary receiver; a supervisor reviews and acknowledges it. Failed steps are retried automatically, and anything that fails permanently goes to a manual-review queue.

Final release of a PFEBSIT 002 (Integrative Programming and Technologies 2) school project.

## Structure

```
backend/                 Laravel 13 API, queue worker and scheduler
  app/Domain/            business rules: transactions, summary job, scheduler
  app/Jobs/              queued summary stage (aggregate / deliver) with retry and backoff
  app/Http/              API, auth and receiver controllers; middleware
  app/Security/          AES-256-GCM sealed delivery and receiver
  routes/                api.php, receiver.php, console.php (dots:tick, dots:status)
  database/migrations/   MySQL tables; receiver/ for the receiver's own database
  tests/                 PHPUnit feature and unit tests (MySQL)
lib/                     Flutter Web client (sign-in, dashboard, transactions, summaries, automation, logs)
scripts/setup_dev.sh     local certificates, keys, receiver settings, demo accounts
scripts/start_tls.cmd    Apache TLS front for local development
scripts/deploy/          production-like build, deploy, rollback, backup and monitoring (ops.py, monitor.py)
```

## Requirements

* PHP 8.3+ with `pdo_mysql`, Composer 2
* MySQL 8 or MariaDB 10.4+ (e.g. XAMPP)
* Apache (XAMPP) for the HTTPS front
* Flutter 3.47+ with web support
* Python 3 (deployment scripts), Git Bash (setup script)

## Set up

1. Create the databases and accounts as MySQL root (choose your own passwords):

   ```sql
   CREATE DATABASE dots_week18 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE DATABASE dots_week18_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE DATABASE dots_week18_receiver CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'dots_app'@'localhost' IDENTIFIED BY 'choose-a-password';
   CREATE USER 'dots_receiver'@'localhost' IDENTIFIED BY 'choose-another-password';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES ON dots_week18.* TO 'dots_app'@'localhost';
   GRANT ALL PRIVILEGES ON dots_week18_test.* TO 'dots_app'@'localhost';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES ON dots_week18_receiver.* TO 'dots_receiver'@'localhost';
   ```

2. Install the backend (from `backend/`):

   ```powershell
   composer install; Copy-Item .env.example .env; php artisan key:generate
   ```

   In `backend/.env` set `DB_DATABASE=dots_week18` and `DB_PASSWORD`. For tests, copy it to `.env.testing` with `APP_ENV=testing` and `DB_DATABASE=dots_week18_test`.

3. Generate certificates, keys, receiver settings, tables and demo accounts (Git Bash, project folder):

   ```bash
   DOTS_RECEIVER_DB_PASSWORD='the dots_receiver password' bash scripts/setup_dev.sh
   ```

   Demo account passwords are written to `backend/storage/app/private/demo_credentials.txt`. Trust the development CA for your Windows account, then restart the browser:

   ```powershell
   certutil -user -addstore Root backend\storage\tls\ca.pem
   ```

## Run (development)

Start MySQL, then each in its own terminal:

```powershell
scripts\start_tls.cmd                                                      # HTTPS front on https://localhost:8443
php artisan serve --host=127.0.0.1 --port=8100                             # in backend/: API
$env:APP_ENV='receiver'; php artisan serve --host=127.0.0.1 --port=8101    # in backend/: summary receiver
php artisan queue:work --sleep=1                                           # in backend/
php artisan schedule:work                                                  # in backend/
flutter run -d chrome --web-port=5000                                      # project folder: web client
```

Sign in with an account from `demo_credentials.txt`. Manage accounts with `php artisan dots:user`; check health with `php artisan dots:status`. All settings are listed in `backend/.env.example`.

## Production-like server

Releases are built from a Git commit and served by Apache with PHP on `https://localhost:8443`. Output goes to `deploy/` (git-ignored).

```
python scripts/deploy/ops.py build <commit>
python scripts/deploy/ops.py deploy prod <commit>
python scripts/deploy/ops.py status prod | start prod | stop prod | rollback prod
python scripts/deploy/ops.py watch prod
python scripts/deploy/monitor.py --instance prod
```

## Tests

```powershell
cd backend; php artisan test
```

```powershell
flutter test
```
