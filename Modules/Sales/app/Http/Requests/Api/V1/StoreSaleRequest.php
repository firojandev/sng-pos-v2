<?php

namespace Modules\Sales\Http\Requests\Api\V1;

use Modules\Core\Support\TenantRules;
use Modules\Sales\Http\Requests\StoreSaleRequest as WebStoreSaleRequest;
use Modules\Shop\Models\Warehouse;

/**
 * The web sale form's rules. The app may leave out the warehouse (the
 * shop's default warehouse) and the date (today); the warehouse and the
 * payment accounts must be the current shop's.
 */
class StoreSaleRequest extends WebStoreSaleRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'warehouse_id' => $this->input('warehouse_id') ?? Warehouse::active()->orderByDesc('is_default')->orderBy('id')->value('id'),
            'sale_date' => $this->input('sale_date') ?? now()->toDateString(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'warehouse_id' => ['required', TenantRules::shopExists('warehouses')->where('status', 'active')],
            'payments.*.account_id' => ['nullable', TenantRules::shopExists('accounts')->whereNull('deleted_at')],
        ];
    }
}
