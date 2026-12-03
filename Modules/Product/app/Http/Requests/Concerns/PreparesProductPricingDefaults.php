<?php

namespace Modules\Product\Http\Requests\Concerns;

use Modules\Product\Models\Product;

/**
 * Defaults for the product form's optional pricing fields: a blank minimum
 * sale price becomes the purchase price plus the default markup, and a blank
 * alert quantity becomes 1.
 */
trait PreparesProductPricingDefaults
{
    protected function prepareForValidation(): void
    {
        $defaults = [];

        if ($this->isBlank('min_sale_price') && is_numeric($this->input('purchase_price'))) {
            $defaults['min_sale_price'] = Product::defaultMinSalePrice((float) $this->input('purchase_price'));
        }

        if ($this->isBlank('alert_qty')) {
            $defaults['alert_qty'] = Product::DEFAULT_ALERT_QTY;
        }

        $this->merge($defaults);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'min_sale_price.lte' => 'সর্বনিম্ন বিক্রয় মূল্য বিক্রয় মূল্যের চেয়ে বেশি হতে পারবে না (Minimum sales price cannot be more than the sale price).',
        ];
    }

    private function isBlank(string $key): bool
    {
        $value = $this->input($key);

        return $value === null || (is_string($value) && trim($value) === '');
    }
}
