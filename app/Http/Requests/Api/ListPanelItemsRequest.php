<?php

namespace App\Http\Requests\Api;

use App\Models\Correction;
use Illuminate\Validation\Rule;

/** Filters and paging of the list: status, kind, exact reference, page and page size. */
class ListPanelItemsRequest extends PanelRequest
{
    public const DEFAULT_PER_PAGE = 50;

    public const MAX_PER_PAGE = 100;

    protected function prepareForValidation(): void
    {
        $ref = $this->query('ref');

        if (is_string($ref)) {
            $this->merge(['ref' => strtoupper(trim($ref))]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in([Correction::STATUS_PENDING, Correction::STATUS_DONE])],
            'kind' => ['sometimes', 'string', Rule::in(array_keys(Correction::KINDS))],
            'ref' => ['sometimes', 'string', 'regex:'.StorePanelItemRequest::REF_PATTERN],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }
}
