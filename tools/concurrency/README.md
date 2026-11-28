# Salary concurrency harness (PAY-M1a-C2)

Two-session concurrency checks for the salary registries (`SalaryAssignmentRegistry`,
`SalaryStructureRegistry`) against the disposable database `proedge_new_hrms_concurrency`.

| File | Purpose |
|---|---|
| `salary-concurrency.php` | Coordinator: identity checks, read-only lock observer, scenarios C01–C08, integrity checks, cleanup. |
| `salary-worker.php` | Independent worker process (A or B) with its own PostgreSQL session; runs real registry methods and a few named SQL operations. |

## Safeguards

- Runs only against `proedge_new_hrms_concurrency` on `127.0.0.1:5432`. The environment, the Laravel
  configuration and the live server identity are checked by the coordinator and by each worker
  before anything else; any mismatch refuses the run.
- `--confirm=proedge_new_hrms_concurrency` is required.
- Does not use `EmployeeDatabaseTestCase`, PHPUnit or the HTTP stack (the HTTP guard is tied to
  the protected test database).
- The coordinator's own connection is read-only and only observes locks and checks integrity.
  All writes happen in the workers.
- Synchronization uses observed lock state (`pg_blocking_pids`, `pg_locks`), not sleeps. Every wait is bounded.
- No retries, no global PostgreSQL settings, no disabled triggers or constraints, no deletes.
- Output contains outcome classes, approved application messages, SQLSTATEs, synthetic IDs and
  timings only. Salary amounts, SQL, bindings and raw exception messages are never printed.
- Never deletes data; committed synthetic records stay in the database. When salary rows already exist,
  `--scenarios` is required, and each run creates a fresh synthetic company, employees and codes.
- Every mutation sends `expected_latest_version` and `expected_latest_state` explicitly (D-C03B).
- A worker result's explicit outcome (for example `db_error`) is never replaced by a default `ok`;
  an unknown or missing outcome counts as a failure (PAY-M1a-C2-F1).

## Run

Use Git Bash from the project root. Every database setting is explicit; `.env` defaults are never used.

```bash
env -u HRMS_TEST_DATABASE_ONLY -u HRMS_DEVICE_LOG_FIXTURE \
  DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=proedge_new_hrms_concurrency DB_URL= \
  php tools/concurrency/salary-concurrency.php --confirm=proedge_new_hrms_concurrency --check-only
```

`--check-only` verifies identities and distinct backend IDs without writing anything. Drop it for the real run.

`--scenarios=` selects scenarios: `C01`, `C02`, `C03A`, `C03B`, `C03R`, `C04`, `C05A`–`C05E`, `C06`, `C07`
(C07A–C07E together) and `C08`. The next authorized run is expected to be:

```bash
... php tools/concurrency/salary-concurrency.php --confirm=proedge_new_hrms_concurrency \
  --scenarios=C01,C02,C03A,C03B,C03R,C04,C07,C08
```

Each execution must be separately authorized.

## What this is not

- **Not HTTP concurrency.** Worker A keeps an outer transaction open after a real registry call so its
  locks stay held; the registry then runs inside a savepoint. A normal HTTP request commits at once.
- **Not least-privilege verification.** The local role is a PostgreSQL superuser. Locking and trigger
  behaviour are the same, but a superuser could disable triggers, so privilege boundaries are not tested.
- C07c–C07e are single-session constraint checks, not concurrency evidence.
