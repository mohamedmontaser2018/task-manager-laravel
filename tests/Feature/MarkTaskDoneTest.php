<?php

namespace Tests\Feature;

use App\Exceptions\TaskDependencyNotDoneException;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers the dependency-graph rule: a task with depends_on_task_id set
 * cannot be marked done until its dependency task is done. Runs against
 * real MySQL (taskflow_test) via RefreshDatabase, same as ClaimTaskTest.
 */
class MarkTaskDoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_marking_done_is_rejected_when_dependency_is_not_done(): void
    {
        $creator = User::factory()->create();
        $assignee = User::factory()->create();

        $dependency = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_OPEN,
        ]);

        $task = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_ASSIGNED,
            'assignee_id' => $assignee->id,
            'depends_on_task_id' => $dependency->id,
        ]);

        $token = $assignee->createToken('api')->plainTextToken;

        $response = $this->withToken($token)->postJson("/api/tasks/{$task->id}/done");

        $response->assertStatus(422);

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => Task::STATUS_ASSIGNED,
        ]);
    }

    public function test_marking_done_succeeds_once_dependency_is_done(): void
    {
        $creator = User::factory()->create();
        $assignee = User::factory()->create();

        $dependency = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_DONE,
        ]);

        $task = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_ASSIGNED,
            'assignee_id' => $assignee->id,
            'depends_on_task_id' => $dependency->id,
        ]);

        $token = $assignee->createToken('api')->plainTextToken;

        $response = $this->withToken($token)->postJson("/api/tasks/{$task->id}/done");

        $response->assertOk();
        $response->assertJsonPath('status', Task::STATUS_DONE);

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => Task::STATUS_DONE,
        ]);
    }

    public function test_marking_done_succeeds_when_task_has_no_dependency(): void
    {
        $creator = User::factory()->create();
        $assignee = User::factory()->create();

        $task = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_ASSIGNED,
            'assignee_id' => $assignee->id,
            'depends_on_task_id' => null,
        ]);

        $done = app(TaskService::class)->markDone($task->id);

        $this->assertSame(Task::STATUS_DONE, $done->status);
    }

    public function test_service_throws_typed_exception_when_dependency_not_done(): void
    {
        $creator = User::factory()->create();

        $dependency = Task::factory()->create([
            'created_by' => $creator->id,
            'status' => Task::STATUS_OPEN,
        ]);

        $task = Task::factory()->create([
            'created_by' => $creator->id,
            'depends_on_task_id' => $dependency->id,
        ]);

        $this->expectException(TaskDependencyNotDoneException::class);

        app(TaskService::class)->markDone($task->id);
    }
}
