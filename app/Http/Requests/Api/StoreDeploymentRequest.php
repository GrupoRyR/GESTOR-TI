<?php

namespace App\Http\Requests\Api;

use App\Models\AppRequest;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\ProjectRole;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A deployment record sent by an office coordinator (docs/gestion-ia-api.md). The token middleware already
 * authenticated the caller and chose the app, so nothing here names an app.
 *
 * Texts are stored as received (the framework's global middleware only trims surrounding spaces and turns an empty
 * string into null, before validation and before the fingerprint); they are data and always printed escaped. Every
 * field has a type and a length limit; anything else fails with 422 in the API error shape (bootstrap/app.php).
 */
class StoreDeploymentRequest extends FormRequest
{
    public const ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/';

    public const OFFICE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$/';

    public const VERSION_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';

    /** A QA key such as `tests` or `sap_compare`, and the three values a record may give it. */
    public const QA_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /** @var list<string> */
    public const QA_VALUES = ['ok', 'fail', 'n/a'];

    public const MAX_QA_KEYS = 10;

    public const MAX_SUMMARY = 200;

    public const MAX_CHANGES = 5000;

    public const MAX_REPORT = 10000;

    /** G3 (contract 1.2): the most requests one record may cite. */
    public const MAX_REQUESTS = 20;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $roleKey = 'regex:'.ProjectRole::KEY_PATTERN;

        return [
            'id' => ['required', 'string', 'regex:'.self::ID_PATTERN],
            'office' => ['required', 'string', 'regex:'.self::OFFICE_PATTERN],
            'date' => ['required', 'string', 'date', 'after_or_equal:2020-01-01', 'before:2038-01-01'],
            'version' => ['required', 'string', 'regex:'.self::VERSION_PATTERN],
            'previous' => ['nullable', 'string', 'regex:'.self::VERSION_PATTERN],
            'prs' => ['nullable', 'array', 'list', 'max:50'],
            'prs.*' => ['integer', 'min:1', 'max:99999999'],
            'url' => ['nullable', 'string', 'max:255', 'url:http,https'],
            'result' => ['required', 'string', 'in:'.implode(',', Deployment::RESULTS)],
            'summary' => ['required', 'string', 'max:'.self::MAX_SUMMARY],
            'qa_before' => ['nullable', 'array', $this->qa()],
            'qa_after' => ['nullable', 'array', $this->qa()],
            'audiences' => ['nullable', 'array', 'list', 'max:'.ProjectRole::MAX_PER_APP],
            'audiences.*' => ['string', 'max:'.ProjectRole::MAX_KEY, $roleKey],
            'changes' => ['nullable', 'string', 'max:'.self::MAX_CHANGES],
            'checks' => ['nullable', 'array', 'list', 'max:'.DeploymentCheck::MAX_PER_DEPLOYMENT],
            'checks.*' => ['array:role,text'],
            'checks.*.role' => ['required', 'string', 'max:'.ProjectRole::MAX_KEY, $roleKey],
            'checks.*.text' => ['required', 'string', 'max:'.DeploymentCheck::MAX_TEXT],
            'technical_report' => ['nullable', 'string', 'max:'.self::MAX_REPORT],
            'requests' => ['nullable', 'array', 'list', 'max:'.self::MAX_REQUESTS],
            'requests.*' => ['string', 'distinct', 'regex:'.AppRequest::REF_PATTERN],
        ];
    }

    /**
     * The distinct role keys of one record must fit the per-app role limit too.
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function ($validator): void {
            $checks = $this->input('checks');
            if (! is_array($checks)) {
                return;
            }

            $keys = array_unique(array_filter(array_map(fn ($check) => is_array($check) ? ($check['role'] ?? null) : null, $checks), 'is_string'));
            if (count($keys) > ProjectRole::MAX_PER_APP) {
                $validator->errors()->add('checks', 'A record can name at most '.ProjectRole::MAX_PER_APP.' roles.');
            }
        }];
    }

    /**
     * The record as it is stored and compared: only the known fields, in a fixed order, with absent optional fields as
     * null and the QA maps sorted by key. Two sends of the same record give the same array, so the same hash.
     *
     * `requests` (G3, contract 1.2) is added at the end only when the record cites at least one request: a 1.0 record
     * (without it, or with an empty list) keeps exactly the array, and so the hash, it had before 1.2.
     *
     * @return array<string, mixed>
     */
    public function record(): array
    {
        $data = $this->validated();
        $qa = function (mixed $map): ?array {
            if (! is_array($map) || $map === []) {
                return null;
            }
            ksort($map);

            return $map;
        };

        return [
            'id' => $data['id'],
            'office' => $data['office'],
            'date' => $data['date'],
            'version' => $data['version'],
            'previous' => $data['previous'] ?? null,
            'prs' => array_values(array_map('intval', $data['prs'] ?? [])),
            'url' => $data['url'] ?? null,
            'result' => $data['result'],
            'summary' => $data['summary'],
            'qa_before' => $qa($data['qa_before'] ?? null),
            'qa_after' => $qa($data['qa_after'] ?? null),
            'audiences' => array_values($data['audiences'] ?? []),
            'changes' => $data['changes'] ?? null,
            'checks' => array_map(fn (array $check) => ['role' => $check['role'], 'text' => $check['text']], array_values($data['checks'] ?? [])),
            'technical_report' => $data['technical_report'] ?? null,
        ] + (($data['requests'] ?? []) === [] ? [] : ['requests' => array_values($data['requests'])]);
    }

    private function qa(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_array($value) || count($value) > self::MAX_QA_KEYS || array_is_list($value) && $value !== []) {
                $fail('The :attribute must be a map of at most '.self::MAX_QA_KEYS.' checks.');

                return;
            }

            foreach ($value as $key => $result) {
                if (! is_string($key) || ! preg_match(self::QA_KEY_PATTERN, $key) || ! in_array($result, self::QA_VALUES, true)) {
                    $fail('Each :attribute entry must be a lower-case key with the value ok, fail or n/a.');

                    return;
                }
            }
        };
    }
}
