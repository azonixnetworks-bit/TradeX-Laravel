<?php

namespace App\Http\Requests\Admin\Products;

use App\Models\AdminUser;
use App\Services\Payments\ManualPaymentAccountCatalogService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof AdminUser
            && (
                $admin->isSuperAdmin()
                || $admin->hasPermission(
                    'products.manage'
                )
            );
    }

    public function rules(): array
    {
        $product = $this->route('product');
        $referralPercent = (int) $this->input('referral_discount_percent', $product?->referral_discount_percent ?? 0);
        $couponLimit = $this->boolean('coupon_input_visible')
            ? round(app(ManualPaymentAccountCatalogService::class)->couponBankBaseMinor()
                * (100 - max(0, min(99, $referralPercent))) / 100) / 100
            : 9999999;

        return [
            'name' => [
                'required',
                'string',
                'max:120',
            ],
            'description' => [
                'nullable',
                'string',
                'max:2000',
            ],
            'amount_minor' => [
                'required',
                'integer',
                'min:1',
                'max:999999999',
            ],
            'referral_discount_percent' => [
                'sometimes',
                'integer',
                'min:0',
                'max:99',
            ],
            'coupon_input_visible' => ['sometimes', 'boolean'],
            'checkout_coupon_code' => ['nullable', 'required_if:coupon_input_visible,1', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
            'coupon_pricing_mode' => ['sometimes', 'in:fixed,percentage'],
            'coupon_price_lkr' => ['exclude_if:coupon_pricing_mode,percentage', 'nullable', 'required_if:coupon_input_visible,1', 'numeric', 'decimal:0,2', 'min:0.01', 'max:'.min(9999999, $couponLimit)],
            'coupon_discount_percent' => ['exclude_unless:coupon_pricing_mode,percentage', 'nullable', 'required_if:coupon_input_visible,1', 'integer', 'min:1', 'max:99'],
            'coupon_usd_rate_lkr' => ['nullable', 'required_if:coupon_input_visible,1', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999'],
            'coupon_usdt_rate_lkr' => ['nullable', 'required_if:coupon_input_visible,1', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999'],
            'is_active' => [
                'required',
                'boolean',
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active')) {
            $this->merge([
                'is_active' =>
                    filter_var(
                        $this->input('is_active'),
                        FILTER_VALIDATE_BOOL,
                        FILTER_NULL_ON_FAILURE
                    ),
            ]);
        }
    }
}
