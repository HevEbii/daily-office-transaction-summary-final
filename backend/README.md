# Backend — Laravel 13 + MySQL

Daily Office Transaction Summary (Project 22) API, queue worker and scheduler.
Setup and run instructions are in the [project README](../README.md).

| Part | Where |
|---|---|
| API routes | `routes/api.php` → `app/Http/Controllers/Api/ApiController.php` |
| Business rules | `app/Domain/` (transactions, summary job, scheduler, faults) |
| Queued stage job (retry with backoff) | `app/Jobs/SummaryStageJob.php` |
| Scheduler tick | `routes/console.php` (`dots:tick`) |
| Database tables | `database/migrations/` |
| Settings | `config/dots.php`, `.env.example` |
| Tests (MySQL) | `tests/Feature/` |
