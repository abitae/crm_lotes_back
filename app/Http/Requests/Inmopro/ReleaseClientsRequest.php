<?php

namespace App\Http\Requests\Inmopro;

use App\Services\Inmopro\ClientReleaseService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReleaseClientsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'threshold' => ['required', 'integer', Rule::in(ClientReleaseService::THRESHOLDS)],
            'all_matching' => ['sometimes', 'boolean'],
            'expected_count' => ['exclude_unless:all_matching,true', 'required', 'integer', 'min:0'],
            'client_ids' => ['exclude_if:all_matching,true', 'required', 'array', 'min:1'],
            'client_ids.*' => ['integer'],
            'search' => ['nullable', 'string', 'max:255'],
            'advisor_id' => ['nullable', 'integer'],
            'team_id' => ['nullable', 'integer'],
            'city_id' => ['nullable', 'integer'],
            'client_type_id' => ['nullable', 'integer'],
        ];
    }
}
