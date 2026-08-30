<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_authenticated_user_can_create_a_task(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/tasks', [
            'title' => 'Write the README',
            'description' => 'Explain the locking design.',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('status', Task::STATUS_OPEN);
        $response->assertJsonPath('created_by', $user->id);

        $this->assertDatabaseHas('tasks', [
            'title' => 'Write the README',
            'created_by' => $user->id,
        ]);
    }

    public function test_tasks_can_be_filtered_by_status(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api')->plainTextToken;

        Task::factory()->create(['created_by' => $user->id, 'status' => Task::STATUS_OPEN]);
        Task::factory()->create(['created_by' => $user->id, 'status' => Task::STATUS_DONE]);

        $response = $this->withToken($token)->getJson('/api/tasks?status=open');

        $response->assertOk();
        $response->assertJsonCount(1);
        $response->assertJsonPath('0.status', Task::STATUS_OPEN);
    }

    public function test_tasks_can_be_filtered_to_only_mine(): void
    {
        $me = User::factory()->create();
        $someoneElse = User::factory()->create();
        $token = $me->createToken('api')->plainTextToken;

        Task::factory()->create(['created_by' => $me->id, 'status' => Task::STATUS_ASSIGNED, 'assignee_id' => $me->id]);
        Task::factory()->create(['created_by' => $me->id, 'status' => Task::STATUS_ASSIGNED, 'assignee_id' => $someoneElse->id]);

        $response = $this->withToken($token)->getJson('/api/tasks?mine=1');

        $response->assertOk();
        $response->assertJsonCount(1);
        $response->assertJsonPath('0.assignee_id', $me->id);
    }
}
