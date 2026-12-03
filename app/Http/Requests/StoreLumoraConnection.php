<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreLumoraConnection extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['client_id' => trim((string) $this->input('client_id'))]);
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'string', 'max:191'],
            'client_secret' => ['nullable', 'string', 'max:512'],
        ];
    }
}
