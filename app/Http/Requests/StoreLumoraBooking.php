<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreLumoraBooking extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'form_key' => ['required', 'uuid'],
            'branch' => ['required', 'string', 'max:64'],
            'services' => ['required', 'array', 'min:1', 'max:20'],
            'services.*' => ['required', 'string', 'max:64', 'distinct'],
            'employee' => ['nullable', 'string', 'max:64'],
            // بفرق توقيت صريح: بدونه تفهمه لامورا بتوقيت الفرع.
            'start_at' => ['required', 'date_format:Y-m-d\TH:i:sP', 'after:now'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'custom_fields' => ['nullable', 'array', 'max:100'],
            'confirm_overlap' => ['nullable', 'boolean'],
        ];
    }
}
