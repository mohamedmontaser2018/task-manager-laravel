<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Http\Request;

class TaskController extends Controller
{
    public function __construct(private readonly TaskService $taskService) {}

    public function index(Request $request)
    {
        $query = Task::query()->with(['assignee:id,name', 'creator:id,name', 'dependsOn:id,title,status']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('assignee_id')) {
            $query->where('assignee_id', $request->integer('assignee_id'));
        }

        if ($request->boolean('mine')) {
            $query->where('assignee_id', $request->user()->id);
        }

        return response()->json(
            $query->orderByDesc('created_at')->get()
        );
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'depends_on_task_id' => ['nullable', 'integer', 'exists:tasks,id'],
        ]);

        $task = Task::create([
            ...$data,
            'status' => Task::STATUS_OPEN,
            'created_by' => $request->user()->id,
        ]);

        return response()->json($task, 201);
    }

    public function show(Task $task)
    {
        return response()->json(
            $task->load(['assignee:id,name', 'creator:id,name', 'dependsOn:id,title,status'])
        );
    }

    public function claim(Request $request, Task $task)
    {
        $claimed = $this->taskService->claim($task->id, $request->user()->id);

        return response()->json($claimed);
    }

    public function markDone(Task $task)
    {
        $done = $this->taskService->markDone($task->id);

        return response()->json($done);
    }
}
