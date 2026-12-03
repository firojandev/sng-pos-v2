<?php

namespace Modules\Core\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class DashboardSalesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * An optional custom range (`from` and `to`, inclusive).
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }
}
