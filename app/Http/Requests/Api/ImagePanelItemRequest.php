<?php

namespace App\Http\Requests\Api;

use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Contracts\Validation\Validator;

/** The picture of an existing item: same rules and limits as the web screen (CorrectionImageStore). */
class ImagePanelItemRequest extends PanelRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $problem = app(CorrectionImageStore::class)->requestProblem($this, required: true);

            if ($problem !== null) {
                $validator->errors()->add('image', $problem);
            }
        });
    }
}
