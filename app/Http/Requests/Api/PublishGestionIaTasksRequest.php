<?php

namespace App\Http\Requests\Api;

use App\Models\GestionIaTask;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The hub's current list of the owner's manual to-dos (G4b, contract 1.3): `{"tasks": [ {...} ]}`.
 *
 * The bridge token middleware already authenticated the caller. Every field has a type and a limit, unknown fields are
 * refused, and one body cannot name an id twice; anything else is a 422 in the API error shape (bootstrap/app.php) and
 * nothing is written. Texts are stored as received (the framework only trims surrounding spaces and turns an empty
 * string into null); they are data, always printed escaped.
 */
class PublishGestionIaTasksRequest extends FormRequest
{
    /** The hub's task id (`<office>-<topic>`), lower case. */
    public const ID_PATTERN = '/^[a-z0-9][a-z0-9-]{0,99}$/';

    public const OFFICE_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,39}$/';

    /** The most tasks one body may carry. */
    public const MAX_TASKS = 200;

    /** @var list<string> */
    public const FIELDS = ['id', 'office', 'title', 'level', 'minutes', 'unblocks', 'steps', 'why', 'status'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'tasks' => ['present', 'array', 'list', 'max:'.self::MAX_TASKS],
            'tasks.*' => ['array:'.implode(',', self::FIELDS)],
            'tasks.*.id' => ['required', 'string', 'distinct', 'regex:'.self::ID_PATTERN],
            'tasks.*.office' => ['required', 'string', 'regex:'.self::OFFICE_PATTERN],
            'tasks.*.title' => ['required', 'string', 'max:'.GestionIaTask::MAX_TITLE],
            'tasks.*.level' => ['required', 'integer', 'in:'.implode(',', GestionIaTask::LEVELS)],
            'tasks.*.minutes' => ['required', 'integer', 'min:0', 'max:'.GestionIaTask::MAX_MINUTES],
            'tasks.*.unblocks' => ['nullable', 'string', 'max:'.GestionIaTask::MAX_UNBLOCKS],
            'tasks.*.steps' => ['present', 'array', 'list', 'max:'.GestionIaTask::MAX_STEPS],
            'tasks.*.steps.*' => ['required', 'string', 'max:'.GestionIaTask::MAX_STEP],
            'tasks.*.why' => ['nullable', 'string', 'max:'.GestionIaTask::MAX_WHY],
            'tasks.*.status' => ['required', 'string', 'in:'.implode(',', GestionIaTask::STATUSES)],
        ];
    }

    /**
     * The validated tasks with every field present (absent optional texts as null) and numbers as integers.
     *
     * @return list<array{id: string, office: string, title: string, level: int, minutes: int, unblocks: ?string, steps: list<string>, why: ?string, status: string}>
     */
    public function tasks(): array
    {
        return array_map(fn (array $task) => [
            'id' => (string) $task['id'],
            'office' => (string) $task['office'],
            'title' => (string) $task['title'],
            'level' => (int) $task['level'],
            'minutes' => (int) $task['minutes'],
            'unblocks' => $task['unblocks'] ?? null,
            'steps' => array_values(array_map('strval', $task['steps'] ?? [])),
            'why' => $task['why'] ?? null,
            'status' => (string) $task['status'],
        ], array_values($this->validated()['tasks'] ?? []));
    }
}
