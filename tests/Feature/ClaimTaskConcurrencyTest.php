<?php

namespace Tests\Feature;

use App\Exceptions\TaskAlreadyClaimedException;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use PDO;
use Tests\TestCase;

/**
 * The key correctness test: proves that two concurrent claim attempts on the
 * same task are serialized by the pessimistic row lock, so exactly one wins.
 *
 * HONEST CAVEAT ON HOW THIS IS TESTED
 * ------------------------------------
 * A single PHPUnit test method runs on one PHP thread, so it cannot literally
 * fire two simultaneous HTTP requests the way a real load test would. Instead
 * this test opens TWO independent, raw PDO connections directly to the real
 * `taskflow_test` MySQL database (bypassing Eloquent's connection pooling,
 * which would otherwise hand back the same cached connection). That gives us
 * two genuinely separate database sessions, which is exactly what two
 * concurrent web requests would also have.
 *
 * "Actor A" (raw PDO) opens a transaction and issues the exact
 * `SELECT ... FOR UPDATE` that TaskService::claim() issues, and deliberately
 * does NOT commit yet — simulating a request that is mid-flight inside the
 * critical section. "Actor B" (a second raw PDO connection) then tries to
 * take the same row lock with a 1-second lock-wait timeout. We assert that
 * Actor B's attempt genuinely times out at the database engine level — this
 * is not a mocked assumption, it is MySQL/InnoDB actually blocking a second
 * session on a locked row. Only after that is proven does Actor A commit its
 * claim, and then the real TaskService::claim() (used exactly as the HTTP
 * controller uses it) is called for Actor B and asserted to throw
 * TaskAlreadyClaimedException, leaving the original assignee untouched.
 *
 * What a fully black-box concurrency test would add on top of this: actually
 * booting `php artisan serve` and firing two real concurrent HTTP requests
 * (e.g. via Guzzle's async pool, or a small k6/autocannon script) at
 * POST /api/tasks/{id}/claim from two different bearer tokens, then asserting
 * one 200 and one 409 come back. That exercises the HTTP/middleware stack
 * under real network concurrency too, not just the DB layer. We didn't wire
 * that into the automated suite because it requires a live server process
 * running alongside the test run, but the manual smoke test in the README
 * demonstrates the equivalent sequence by hand.
 *
 * This test intentionally does NOT use RefreshDatabase: RefreshDatabase
 * wraps the whole test method in an outer, uncommitted transaction on
 * Eloquent's connection, which would make the fixture rows invisible to the
 * independent raw PDO connections opened below (MySQL's default REPEATABLE
 * READ isolation does not let one connection see another's uncommitted
 * rows). So this test creates real, committed rows directly against
 * taskflow_test and cleans them up itself in a finally block.
 */
class ClaimTaskConcurrencyTest extends TestCase
{
    public function test_concurrent_claim_attempts_are_serialized_by_row_lock(): void
    {
        $creator = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $task = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_OPEN,
        ]);

        try {
            $config = config('database.connections.mysql');
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']);

            $connA = new PDO($dsn, $config['username'], $config['password']);
            $connA->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $connB = new PDO($dsn, $config['username'], $config['password']);
            $connB->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // --- Actor A: acquire the row lock and hold it (uncommitted). ---
            $connA->beginTransaction();
            $connA->prepare('SELECT * FROM tasks WHERE id = ? FOR UPDATE')->execute([$task->id]);

            // --- Actor B: prove a second connection genuinely blocks on the ---
            // --- same row right now, at the real database engine level.   ---
            $connB->exec('SET innodb_lock_wait_timeout = 1');
            $connB->beginTransaction();

            $genuinelyBlocked = false;
            try {
                $connB->prepare('SELECT * FROM tasks WHERE id = ? FOR UPDATE')->execute([$task->id]);
            } catch (\PDOException $e) {
                $genuinelyBlocked = str_contains($e->getMessage(), 'Lock wait timeout') || str_contains($e->getMessage(), '1205');
            }
            $connB->rollBack();

            $this->assertTrue(
                $genuinelyBlocked,
                'Expected a second, independent MySQL connection to time out acquiring FOR UPDATE on a row already locked by another open transaction.'
            );

            // --- Actor A now performs the claim exactly as TaskService::claim() ---
            // --- would, and commits, releasing the lock. ---
            $connA->prepare("UPDATE tasks SET status = 'assigned', assignee_id = ? WHERE id = ?")
                ->execute([$userA->id, $task->id]);
            $connA->commit();

            // --- Actor B now calls the REAL application service (through the ---
            // --- normal Eloquent connection) to attempt the same claim. The ---
            // --- lock is free, so it acquires it immediately, re-reads the  ---
            // --- now-committed row, sees status is no longer open, and is   ---
            // --- correctly rejected instead of silently overwriting.       ---
            $rejected = false;

            try {
                app(TaskService::class)->claim($task->id, $userB->id);
            } catch (TaskAlreadyClaimedException $e) {
                $rejected = true;
            }

            $this->assertTrue($rejected, 'Expected the losing claim attempt to be rejected with TaskAlreadyClaimedException.');

            $task->refresh();
            $this->assertSame(Task::STATUS_ASSIGNED, $task->status);
            $this->assertSame($userA->id, $task->assignee_id);
            $this->assertNotSame($userB->id, $task->assignee_id);
        } finally {
            // Real commits happened above (this test deliberately bypasses
            // RefreshDatabase), so clean up manually to leave taskflow_test tidy.
            Task::whereKey($task->id)->delete();
            User::whereIn('id', [$creator->id, $userA->id, $userB->id])->delete();
        }
    }
}
