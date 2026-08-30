<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    protected $model = Task::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(4),
            'description' => fake()->paragraph(),
            'status' => Task::STATUS_OPEN,
            'assignee_id' => null,
            'created_by' => User::factory(),
            'depends_on_task_id' => null,
        ];
    }

    public function assigned(User $user): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => Task::STATUS_ASSIGNED,
            'assignee_id' => $user->id,
        ]);
    }

    public function done(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => Task::STATUS_DONE,
        ]);
    }
}
