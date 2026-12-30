<?php

namespace Modules\Product\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Support\TenantRules;
use Modules\Product\Models\Product;

/**
 * Adding a product by scanning its barcode: only the barcode and the unit are
 * needed. Blank fields get defaults, so the user types as little as possible.
 */
class QuickStoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $defaults = [];

        if (! $this->filled('name')) {
            $defaults['name'] = $this->input('barcode');
        }

        foreach (['purchase_price', 'sale_price', 'stock'] as $field) {
            if (! $this->filled($field)) {
                $defaults[$field] = 0;
            }
        }

        if (! $this->filled('min_sale_price')) {
            $defaults['min_sale_price'] = $this->defaultMinSalePrice();
        }

        $this->merge($defaults);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'barcode' => ['required', 'string', 'max:255', TenantRules::uniqueInShopCatalogue('barcode')],
            'unit_id' => ['required', 'integer', TenantRules::catalogExists('units')],
            'name' => ['nullable', 'string', 'max:255'],
            // Stock without a cost would overstate the profit when it is sold.
            'purchase_price' => ['numeric', $this->addsStock() ? 'gt:0' : 'min:0', 'max:9999999999'],
            'sale_price' => ['numeric', 'min:0', 'max:9999999999'],
            'min_sale_price' => ['nullable', 'numeric', 'min:0', 'lte:sale_price'],
            'stock' => ['numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'barcode.required' => 'বারকোড স্ক্যান করুন। / Scan the barcode.',
            'barcode.unique' => 'এই বারকোডের পণ্য ইতিমধ্যে আছে। / A product with this barcode already exists.',
            'unit_id.required' => 'ইউনিট নির্বাচন করুন। / Select a unit.',
            'purchase_price.gt' => 'স্টক যোগ করতে ক্রয় মূল্য দিন। / Enter the purchase price to add stock.',
            'min_sale_price.lte' => 'সর্বনিম্ন বিক্রয় মূল্য বিক্রয় মূল্যের চেয়ে বেশি হতে পারবে না। / Minimum sales price cannot be more than the sales price.',
        ];
    }

    public function addsStock(): bool
    {
        return is_numeric($this->input('stock')) && (float) $this->input('stock') > 0;
    }

    /**
     * Cost plus the default markup, never above the sale price; no minimum
     * while either price is unknown.
     */
    private function defaultMinSalePrice(): ?float
    {
        $purchasePrice = is_numeric($this->input('purchase_price')) ? (float) $this->input('purchase_price') : 0.0;
        $salePrice = is_numeric($this->input('sale_price')) ? (float) $this->input('sale_price') : 0.0;

        if ($purchasePrice <= 0 || $salePrice <= 0) {
            return null;
        }

        return min(Product::defaultMinSalePrice($purchasePrice), $salePrice);
    }
}
