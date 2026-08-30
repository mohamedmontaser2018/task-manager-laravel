# TaskFlow

A small team task manager built to explore one specific problem properly: **what happens when two people try to claim the same task at the same instant?** Laravel + MySQL API, Vue 3 SPA frontend.

## The interesting part: atomic task claiming

Tasks start `open` with no assignee. Anyone can claim an open task. The correctness property that matters: if two users hit "claim" on the same task within milliseconds of each other, **exactly one must win** — the other must get a clean rejection, never a silent overwrite, never both succeeding.

The naive implementation — `if ($task->status === 'open') { $task->update(['status' => 'assigned', ...]) }` — has a classic TOCTOU (time-of-check-to-time-of-use) race: both requests can read `status === 'open'` before either has written anything, and both proceed to "win."

`App\Services\TaskService::claim()` closes that gap with a real database-level lock:

```php
public function claim(int $taskId, int $userId): Task
{
    return DB::transaction(function () use ($taskId, $userId) {
        $task = Task::where('id', $taskId)->lockForUpdate()->firstOrFail();

        if (! $task->isOpen()) {
            throw new TaskAlreadyClaimedException;
        }

        $task->update(['assignee_id' => $userId, 'status' => Task::STATUS_ASSIGNED]);

        return $task->fresh();
    });
}
```

`lockForUpdate()` issues `SELECT ... FOR UPDATE` inside a real transaction. If two requests call `claim()` for the same task id at the same time, MySQL/InnoDB serializes them **at the row level**: the second transaction's `lockForUpdate()` call physically blocks until the first transaction commits or rolls back. By the time it unblocks, it re-reads the row's current, committed state — so it sees `status = 'assigned'` and throws `TaskAlreadyClaimedException` (mapped to HTTP 409) instead of clobbering the winner.

The status check happens **after** the lock is acquired, not before — checking first would just move the TOCTOU race one line down.

### How the concurrency claim is actually tested (read this before trusting the test)

PHPUnit runs a test method on a single PHP thread, so a test cannot literally fire two simultaneous HTTP requests the way a real load test would. `tests/Feature/ClaimTaskConcurrencyTest.php` instead opens **two independent, raw PDO connections** directly to the real `taskflow_test` MySQL database (bypassing Eloquent's cached connection, which would otherwise hand back the same session). That gives two genuinely separate database sessions — exactly what two concurrent web requests would also have.

The test then:

1. Has "Actor A" (raw PDO) open a transaction and run the exact `SELECT ... FOR UPDATE` that `TaskService::claim()` runs, and deliberately **not** commit yet — simulating a request mid-flight inside the critical section.
2. Has "Actor B" (a second raw PDO connection) try to take the same row lock with a 1-second `innodb_lock_wait_timeout`, and asserts it genuinely times out. This is not a mocked assumption — it's MySQL/InnoDB actually blocking a second session on a locked row.
3. Only after that is proven does Actor A commit its claim.
4. Then the **real** `TaskService::claim()` (the exact code path the HTTP controller uses) is called for Actor B and asserted to throw `TaskAlreadyClaimedException`, with the original assignee left untouched.

**What this does not cover:** a fully black-box test would boot `php artisan serve` and fire two real concurrent HTTP requests (e.g. via Guzzle's async pool, or `k6`/`autocannon`) at `POST /api/tasks/{id}/claim` from two different bearer tokens, asserting one `200` and one `409`. That exercises the HTTP/middleware stack under real network concurrency, not just the DB layer. It wasn't wired into the automated suite because it needs a live server process alongside the test run — but the manual smoke test below demonstrates the equivalent sequence by hand against a real running server, and did produce the expected `200` / `409` split.

This test deliberately does **not** use `RefreshDatabase`: that trait wraps the whole test in an outer, uncommitted transaction on Eloquent's connection, which would make the fixture rows invisible to the independent raw PDO connections (MySQL's default REPEATABLE READ isolation doesn't let one connection see another's uncommitted rows). So this one test creates real, committed rows and cleans them up itself in a `finally` block.

## Secondary correctness rule: dependency graph

A task with `depends_on_task_id` set cannot be marked `done` until its dependency task is itself `done`. Enforced in `TaskService::markDone()`, inside the same locked transaction pattern, throwing `TaskDependencyNotDoneException` (mapped to HTTP 422) otherwise. Covered in `tests/Feature/MarkTaskDoneTest.php`.

## Stack

- **Backend:** Laravel 12, PHP 8.2, Sanctum (bearer-token API auth)
- **Database:** MySQL (MariaDB 10.4 via XAMPP) — `taskflow` for dev, `taskflow_test` for the real test suite (no SQLite, no in-memory DB — tests run against the real engine so the locking behavior above is real, not simulated)
- **Frontend:** Vue 3 (Composition API, `<script setup>`) + Vite, consuming the Laravel API over `axios` with a bearer token in `localStorage`. Plain Tailwind utility classes for styling (already wired into this Laravel skeleton via `@tailwindcss/vite`) — no component library.

## API surface

| Method | Path | Auth | Notes |
|---|---|---|---|
| POST | `/api/register` | – | returns user + Sanctum token |
| POST | `/api/login` | – | returns user + Sanctum token |
| POST | `/api/logout` | token | revokes the current token |
| GET | `/api/tasks` | token | filters: `?status=open`, `?assignee_id=`, `?mine=1` |
| POST | `/api/tasks` | token | create a task, optional `depends_on_task_id` |
| GET | `/api/tasks/{id}` | token | |
| POST | `/api/tasks/{id}/claim` | token | 200 winner / 409 loser |
| POST | `/api/tasks/{id}/done` | token | 200 success / 422 dependency not done |

## Running it locally

Environment note: this was built on a Windows machine using XAMPP's bundled PHP/MySQL rather than a system-wide install, with Composer fetched as a standalone `.phar` (not installed globally). Adjust paths below if your setup differs.

```bash
composer install
cp .env.example .env        # then set DB_* to your MySQL credentials
php artisan key:generate

mysql -u root -e "CREATE DATABASE taskflow; CREATE DATABASE taskflow_test;"
php artisan migrate                                  # against taskflow (.env)
DB_DATABASE=taskflow_test php artisan migrate         # against taskflow_test

npm install
npm run build     # or `npm run dev` while developing

php artisan serve
```

Then run the real test suite:

```bash
php artisan test
```

### A gotcha worth knowing about (left in as a real note, not hypothetical)

This machine also runs an unrelated Oracle DB project with global environment variables `DB_HOST`, `DB_PORT`, `DB_PASSWORD`, etc. already set at the OS level (pointing at Oracle's port 1521). Laravel's `.env` loader (`vlucas/phpdotenv`) does **not** override environment variables that are already set — so those Oracle values silently won by default and every `artisan` DB command connected to the wrong port until this was diagnosed. Fixed two ways: `phpunit.xml` sets its DB env vars with `force="true"` so the test run always uses `taskflow_test` regardless of what's in the parent shell, and any manual `artisan` invocation on this machine needs those Oracle vars unset first (`unset DB_HOST DB_PORT DB_PASSWORD`) or explicitly overridden on the command line. If you don't have a similarly polluted shell, you won't hit this at all.

## Manual smoke test (what was actually run before publishing)

With `php artisan serve` running, this exact sequence was run against a live server and produced the responses shown:

```
POST /api/register {name: Alice, ...}      -> 201, token issued
POST /api/register {name: Bob, ...}        -> 201, token issued
POST /api/login    {Alice's credentials}   -> 200, token issued

POST /api/tasks   (Alice, "Set up database schema")    -> 201, task #1, status: open
POST /api/tasks   (Alice, "Build the API", depends_on_task_id: 1)  -> 201, task #2, status: open

POST /api/tasks/2/claim   (as Bob)     -> 200, task #2 assigned to Bob
POST /api/tasks/2/claim   (as Alice)   -> 409 "This task has already been claimed by another user."
                                           (task #2's assignee is still Bob — confirmed via GET)

POST /api/tasks/2/done   (as Bob, while task #1 is still open)  -> 422
                                           "This task depends on another task that is not yet done."

POST /api/tasks/1/claim  (as Alice)    -> 200
POST /api/tasks/1/done   (as Alice)    -> 200, task #1 done

POST /api/tasks/2/done   (as Bob)      -> 200, task #2 done  (dependency now satisfied)
```

## Test results (real run, against real MySQL)

```
Tests\Unit\ExampleTest                 1 passed
Tests\Feature\AuthTest                 4 passed
Tests\Feature\ClaimTaskConcurrencyTest 1 passed  <- the two-connection race proof
Tests\Feature\ClaimTaskTest            3 passed
Tests\Feature\ExampleTest              1 passed
Tests\Feature\MarkTaskDoneTest         4 passed
Tests\Feature\TaskApiTest              3 passed

Tests: 17 passed (43 assertions)
```

## What's intentionally out of scope

- No role/permission system — any authenticated user can create, claim, or complete any task.
- No pagination on the task list (fine at demo scale, not fine for a real team-sized backlog).
- No real-time updates (no websockets/polling) — the board refetches after each action rather than pushing live state to other open tabs.
- No email verification flow, despite the column existing on `users` (Sanctum token auth doesn't need it).
