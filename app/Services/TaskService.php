<?php

namespace App\Services;

use App\Exceptions\TaskAlreadyClaimedException;
use App\Exceptions\TaskDependencyNotDoneException;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

class TaskService
{
    /**
     * Atomically claim an open task for the given user.
     *
     * The correctness property this exists to guarantee: if two users race to
     * claim the same task at the same instant, exactly one must win and the
     * other must receive a clean rejection — never a silent overwrite, never
     * both "succeeding".
     *
     * How it works: DB::transaction() opens a real database transaction, and
     * Task::lockForUpdate() takes a pessimistic row lock (SELECT ... FOR
     * UPDATE) on that specific task row. If two requests hit this method for
     * the same task id at the same time, MySQL/InnoDB serializes them at the
     * row level — the second transaction's lockForUpdate() call physically
     * blocks until the first transaction commits or rolls back. By the time
     * the second transaction acquires the lock, it re-reads the row (the
     * lock forces a fresh read from the row's current, committed state) and
     * sees status has already flipped to 'assigned', so it throws instead of
     * clobbering the first claim. This is why we re-check ->isOpen() *after*
     * acquiring the lock, not before — checking status before locking would
     * leave a classic TOCTOU race (both requests could read "open" before
     * either writes).
     *
     * @throws TaskAlreadyClaimedException
     */
    public function claim(int $taskId, int $userId): Task
    {
        return DB::transaction(function () use ($taskId, $userId) {
            /** @var Task $task */
            $task = Task::where('id', $taskId)->lockForUpdate()->firstOrFail();

            if (! $task->isOpen()) {
                throw new TaskAlreadyClaimedException;
            }

            $task->update([
                'assignee_id' => $userId,
                'status' => Task::STATUS_ASSIGNED,
            ]);

            return $task->fresh();
        });
    }

    /**
     * Mark a task done, enforcing the dependency graph rule: a task that
     * depends on another task cannot be marked done until that dependency
     * is itself done.
     *
     * @throws TaskDependencyNotDoneException
     */
    public function markDone(int $taskId): Task
    {
        return DB::transaction(function () use ($taskId) {
            /** @var Task $task */
            $task = Task::where('id', $taskId)->lockForUpdate()->firstOrFail();

            if ($task->depends_on_task_id !== null) {
                $dependency = Task::find($task->depends_on_task_id);

                if (! $dependency || ! $dependency->isDone()) {
                    throw new TaskDependencyNotDoneException;
                }
            }

            $task->update(['status' => Task::STATUS_DONE]);

            return $task->fresh();
        });
    }
}
