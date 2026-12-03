<?php

namespace Modules\Product\Http\Requests\Api\V1;

use Modules\Core\Support\TenantRules;
use Modules\Product\Http\Requests\StoreProductRequest as WebStoreProductRequest;

/**
 * The web product form's rules, with the app's shorter form: a single
 * `unit_id` becomes the base unit and the status defaults to active.
 */
class StoreProductRequest extends WebStoreProductRequest
{
    protected function prepareForValidation(): void
    {
        $defaults = [];

        if (! $this->has('units') && $this->filled('unit_id')) {
            $defaults['units'] = [['unit_id' => $this->input('unit_id'), 'is_base' => true, 'conversion_factor' => 1]];
        }

        if (! $this->filled('status')) {
            $defaults['status'] = 'active';
        }

        $this->merge($defaults);

        parent::prepareForValidation();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'unit_id' => ['nullable', TenantRules::catalogExists('units')],
        ];
    }
}
