<?php

namespace Modules\Product\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Product\Models\Product;

/**
 * The shop's own values for a listed product. Every field is optional:
 * left empty, the company value (then the product's base value) applies.
 */
class UpdateShopPriceRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'sale_price' => ['nullable', 'numeric', 'min:0'],
            'min_sale_price' => ['nullable', 'numeric', 'min:0'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'wholesale_price' => ['nullable', 'numeric', 'min:0'],
            'alert_qty' => ['nullable', 'integer', 'min:0'],
            'vat_percentage' => ['nullable', 'numeric', 'between:0,100'],
        ];
    }

    /**
     * The shop's minimum may not exceed the price the shop sells at, whichever
     * layer each of them comes from.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $product = $this->route('product');

            if (! $product instanceof Product || $validator->errors()->isNotEmpty()) {
                return;
            }

            $minSalePrice = $this->filled('min_sale_price') ? (float) $this->input('min_sale_price') : $product->companyValue('min_sale_price');
            $salePrice = $this->filled('sale_price') ? (float) $this->input('sale_price') : $product->companyValue('sale_price');

            if ($minSalePrice !== null && $salePrice !== null && (float) $minSalePrice > (float) $salePrice) {
                $validator->errors()->add('min_sale_price', 'সর্বনিম্ন বিক্রয় মূল্য বিক্রয় মূল্যের চেয়ে বেশি হতে পারবে না (Minimum sales price cannot be more than the sale price).');
            }
        });
    }

    public function authorize(): bool
    {
        return (bool) $this->user()?->shop_id;
    }
}
