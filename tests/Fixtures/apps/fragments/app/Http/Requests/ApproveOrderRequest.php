<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApproveOrderRequest extends FormRequest
{
    public function rules(): array
    {
        return ['note' => ['nullable', 'string']];
    }
}
