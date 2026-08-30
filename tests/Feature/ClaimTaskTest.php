<?php

namespace Tests\Feature;

use App\Exceptions\TaskAlreadyClaimedException;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * These tests run against a REAL MySQL database (taskflow_test), configured
 * in phpunit.xml with force="true" env overrides so this machine's global
 * DB_HOST/DB_PORT/DB_PASSWORD environment variables (left over from an
 * unrelated Oracle project on this same machine) don't leak into the test
 * run. RefreshDatabase wraps each test in a transaction that is rolled back
 * afterwards, so the real schema is used but no data persists between tests.
 */
class ClaimTaskTest extends TestCase
{
    use RefreshDatabase;

    public function test_claiming_an_open_task_succeeds(): void
    {
        $creator = User::factory()->create();
        $claimer = User::factory()->create();
        $task = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_OPEN,
        ]);

        $token = $claimer->createToken('api')->plainTextToken;

        $response = $this->withToken($token)->postJson("/api/tasks/{$task->id}/claim");

        $response->assertOk();
        $response->assertJsonPath('status', Task::STATUS_ASSIGNED);
        $response->assertJsonPath('assignee_id', $claimer->id);

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => Task::STATUS_ASSIGNED,
            'assignee_id' => $claimer->id,
        ]);
    }

    public function test_claiming_an_already_claimed_task_is_rejected(): void
    {
        $creator = User::factory()->create();
        $firstClaimer = User::factory()->create();
        $secondClaimer = User::factory()->create();

        $task = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_ASSIGNED,
            'assignee_id' => $firstClaimer->id,
        ]);

        $token = $secondClaimer->createToken('api')->plainTextToken;

        $response = $this->withToken($token)->postJson("/api/tasks/{$task->id}/claim");

        $response->assertStatus(409);

        // The loser's attempt must not have changed the assignee.
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => Task::STATUS_ASSIGNED,
            'assignee_id' => $firstClaimer->id,
        ]);
    }

    public function test_service_throws_typed_exception_directly(): void
    {
        $creator = User::factory()->create();
        $firstClaimer = User::factory()->create();
        $secondClaimer = User::factory()->create();

        $task = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_ASSIGNED,
            'assignee_id' => $firstClaimer->id,
        ]);

        $this->expectException(TaskAlreadyClaimedException::class);

        app(TaskService::class)->claim($task->id, $secondClaimer->id);
    }
}
