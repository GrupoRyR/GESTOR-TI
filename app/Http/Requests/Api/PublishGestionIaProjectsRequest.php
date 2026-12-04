<?php

namespace App\Http\Requests\Api;

use App\Models\GestionIaMilestone;
use App\Models\GestionIaProject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * The hub's progress of every office (G6a, contract 1.4): `{"offices": [ {...} ]}`, the whole board in one body.
 *
 * The bridge token middleware already authenticated the caller. Every field has a type and a limit, unknown fields are
 * refused, one body cannot name an office twice nor a milestone twice in one office, `blocked_by` comes with `blocked`
 * and only with it, and `progress` is 100 only when the milestone is `done`. Anything else is a 422 in the API error
 * shape (bootstrap/app.php) and nothing is written. No message repeats a sent value.
 *
 * Texts are stored as received (the framework only trims surrounding spaces and turns an empty string into null); they
 * are data, always printed escaped.
 */
class PublishGestionIaProjectsRequest extends FormRequest
{
    /** A milestone's id, unique in its office, lower case. */
    public const MILESTONE_ID_PATTERN = '/^[a-z0-9][a-z0-9-]{0,59}$/';

    /** A Gestión TI app code as the hub lists it (`APP-17`); matched against the tracked apps without regard to case. */
    public const APP_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9-]{0,19}$/';

    /** @var list<string> */
    public const OFFICE_FIELDS = ['office', 'name', 'apps', 'summary', 'updated', 'milestones'];

    /** @var list<string> */
    public const MILESTONE_FIELDS = ['id', 'title', 'status', 'progress', 'target', 'blocked_by', 'steps'];

    /** @var list<string> */
    public const BLOCKED_FIELDS = ['kind', 'who', 'reason', 'since'];

    /** @var list<string> */
    public const STEP_FIELDS = ['title', 'owner', 'status', 'pendiente'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The shape is checked before the rules run: the validator expands every wildcard rule over every element even when
     * a `max` or `list` rule already failed, so an oversized list (thousands of items fit in 1 MiB) would cost quadratic
     * work (`distinct`) and a huge answer, and a map where a list belongs would echo its keys in `fields`. Here a list
     * over its limit or a map where a list belongs is refused at once, naming its place by list indexes only. Any root
     * field other than `offices` is refused too.
     *
     * @throws ValidationException
     */
    protected function prepareForValidation(): void
    {
        foreach (array_keys($this->json()->all()) as $key) {
            if ($key !== 'offices') {
                throw ValidationException::withMessages([self::rootKey($key) => 'This field is not part of the contract.']);
            }
        }

        $offices = $this->input('offices');
        self::checkList($offices, 'offices', GestionIaProject::MAX_OFFICES);
        foreach (is_array($offices) ? $offices : [] as $o => $office) {
            if (! is_array($office)) {
                continue;
            }
            self::checkList($office['apps'] ?? null, "offices.$o.apps", GestionIaProject::MAX_APPS);
            self::checkList($office['milestones'] ?? null, "offices.$o.milestones", GestionIaMilestone::MAX_MILESTONES);
            foreach (is_array($office['milestones'] ?? null) ? $office['milestones'] : [] as $m => $milestone) {
                if (is_array($milestone)) {
                    self::checkList($milestone['steps'] ?? null, "offices.$o.milestones.$m.steps", GestionIaMilestone::MAX_STEPS);
                }
            }
        }
    }

    /** @throws ValidationException */
    private static function checkList(mixed $value, string $place, int $max): void
    {
        if (! is_array($value)) {
            return; // absent or not an array: the rules answer that, with no wildcard to expand
        }
        if (! array_is_list($value)) {
            throw ValidationException::withMessages([$place => 'The field must be a list.']);
        }
        if (count($value) > $max) {
            throw ValidationException::withMessages([$place => "The field must not have more than {$max} items."]);
        }
    }

    /** A root key as the error names it: the hub's own key when it is short and plain, otherwise a fixed word. */
    private static function rootKey(string|int $key): string
    {
        return is_string($key) && preg_match('/^[a-z_]{1,20}$/', $key) === 1 ? $key : 'body';
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $o = 'offices.*';
        $m = 'offices.*.milestones.*';
        $s = 'offices.*.milestones.*.steps.*';

        return [
            'offices' => ['present', 'array', 'list', 'max:'.GestionIaProject::MAX_OFFICES],
            $o => ['required', 'array:'.implode(',', self::OFFICE_FIELDS)],
            "$o.office" => ['required', 'string', 'distinct', 'regex:'.PublishGestionIaTasksRequest::OFFICE_PATTERN],
            "$o.name" => ['required', 'string', 'max:'.GestionIaProject::MAX_NAME],
            "$o.apps" => ['present', 'array', 'list', 'max:'.GestionIaProject::MAX_APPS],
            "$o.apps.*" => ['required', 'string', 'regex:'.self::APP_PATTERN],
            "$o.summary" => ['required', 'string', 'max:'.GestionIaProject::MAX_SUMMARY],
            "$o.updated" => ['required', 'string', 'date_format:Y-m-d'],
            "$o.milestones" => ['present', 'array', 'list', 'max:'.GestionIaMilestone::MAX_MILESTONES],

            $m => ['required', 'array:'.implode(',', self::MILESTONE_FIELDS)],
            "$m.id" => ['required', 'string', 'regex:'.self::MILESTONE_ID_PATTERN],
            "$m.title" => ['required', 'string', 'max:'.GestionIaMilestone::MAX_TITLE],
            "$m.status" => ['required', 'string', 'in:'.implode(',', GestionIaMilestone::STATUSES)],
            "$m.progress" => ['required', 'integer', 'min:0', 'max:100'],
            "$m.target" => ['nullable', 'string', 'date_format:Y-m-d'],
            "$m.blocked_by" => [
                'nullable',
                'required_if:'.$m.'.status,'.GestionIaMilestone::STATUS_BLOCKED,
                'prohibited_unless:'.$m.'.status,'.GestionIaMilestone::STATUS_BLOCKED,
                'array:'.implode(',', self::BLOCKED_FIELDS),
            ],
            "$m.blocked_by.kind" => ['required_with:'.$m.'.blocked_by', 'string', 'in:'.implode(',', GestionIaMilestone::BLOCKED_KINDS)],
            "$m.blocked_by.who" => ['required_with:'.$m.'.blocked_by', 'string', 'max:'.GestionIaMilestone::MAX_WHO],
            "$m.blocked_by.reason" => ['required_with:'.$m.'.blocked_by', 'string', 'max:'.GestionIaMilestone::MAX_REASON],
            "$m.blocked_by.since" => ['required_with:'.$m.'.blocked_by', 'string', 'date_format:Y-m-d'],
            "$m.steps" => ['present', 'array', 'list', 'max:'.GestionIaMilestone::MAX_STEPS],

            $s => ['required', 'array:'.implode(',', self::STEP_FIELDS)],
            "$s.title" => ['required', 'string', 'max:'.GestionIaMilestone::MAX_STEP_TITLE],
            // `user`, `coordinator`, `external` or an office id: all of them match the office pattern.
            "$s.owner" => ['required', 'string', 'regex:'.PublishGestionIaTasksRequest::OFFICE_PATTERN],
            "$s.status" => ['required', 'string', 'in:'.implode(',', GestionIaMilestone::STEP_STATUSES)],
            "$s.pendiente" => ['nullable', 'string', 'regex:'.PublishGestionIaTasksRequest::ID_PATTERN],
        ];
    }

    /**
     * The rules that span fields: a milestone id once per office, and 100 % only when done.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $offices = $this->input('offices');
            if (! is_array($offices)) {
                return;
            }

            foreach ($offices as $o => $office) {
                if (! is_array($office) || ! is_array($office['milestones'] ?? null)) {
                    continue;
                }

                $seen = [];
                foreach ($office['milestones'] as $m => $milestone) {
                    if (! is_array($milestone)) {
                        continue;
                    }

                    $id = $milestone['id'] ?? null;
                    if (is_string($id)) {
                        if (isset($seen[$id])) {
                            $validator->errors()->add("offices.$o.milestones.$m.id", 'The milestone id is repeated in its office.');
                        }
                        $seen[$id] = true;
                    }

                    // `prohibited_unless` and `required_with` let an empty object through: it is no blocker at all.
                    if (($milestone['blocked_by'] ?? null) === []) {
                        $validator->errors()->add("offices.$o.milestones.$m.blocked_by", 'The blocker must not be empty.');
                    }

                    $progress = $milestone['progress'] ?? null;
                    if (is_numeric($progress) && (float) $progress === 100.0 && ($milestone['status'] ?? null) !== GestionIaMilestone::STATUS_DONE) {
                        $validator->errors()->add("offices.$o.milestones.$m.progress", 'The progress can be 100 only when the milestone is done.');
                    }
                }
            }
        }];
    }

    /**
     * The validated offices with every field present (absent optional values as null) and numbers as integers.
     *
     * @return list<array{office: string, name: string, apps: list<string>, summary: string, updated: string, milestones: list<array{id: string, title: string, status: string, progress: int, target: ?string, blocked_by: ?array{kind: string, who: string, reason: string, since: string}, steps: list<array{title: string, owner: string, status: string, pendiente: ?string}>}>}>
     */
    public function offices(): array
    {
        return array_map(fn (array $office) => [
            'office' => (string) $office['office'],
            'name' => (string) $office['name'],
            'apps' => array_values(array_map('strval', $office['apps'] ?? [])),
            'summary' => (string) $office['summary'],
            'updated' => (string) $office['updated'],
            'milestones' => array_values(array_map(fn (array $milestone) => [
                'id' => (string) $milestone['id'],
                'title' => (string) $milestone['title'],
                'status' => (string) $milestone['status'],
                'progress' => (int) $milestone['progress'],
                'target' => isset($milestone['target']) ? (string) $milestone['target'] : null,
                'blocked_by' => ! empty($milestone['blocked_by']) ? [
                    'kind' => (string) $milestone['blocked_by']['kind'],
                    'who' => (string) $milestone['blocked_by']['who'],
                    'reason' => (string) $milestone['blocked_by']['reason'],
                    'since' => (string) $milestone['blocked_by']['since'],
                ] : null,
                'steps' => array_values(array_map(fn (array $step) => [
                    'title' => (string) $step['title'],
                    'owner' => (string) $step['owner'],
                    'status' => (string) $step['status'],
                    'pendiente' => isset($step['pendiente']) ? (string) $step['pendiente'] : null,
                ], $milestone['steps'] ?? [])),
            ], $office['milestones'] ?? [])),
        ], array_values($this->validated()['offices'] ?? []));
    }
}
