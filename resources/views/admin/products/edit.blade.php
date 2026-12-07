@extends('admin.layouts.app')

@section('title', 'Edit Product')
@section('page-title', 'Edit Product')

@section('content')
<style>
    .product-edit-form { display:grid; gap:18px; width:100%; max-width:760px; }
    .product-edit-form label { display:grid; gap:7px; min-width:0; }
    .product-edit-form label > span { font-weight:600; }
    .product-edit-form input, .product-edit-form select, .product-edit-form textarea {
        box-sizing:border-box; width:100%; min-height:44px; padding:10px 12px; font:inherit;
    }
    .product-edit-form textarea { min-height:100px; resize:vertical; }
    .product-edit-form small { line-height:1.45; }
    .product-coupon-settings { min-width:0; margin:0; padding:14px 16px 16px; }
    .product-coupon-settings legend { padding:0 6px; font-weight:700; }
    .product-coupon-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%, 220px),1fr)); gap:14px; }
    .product-coupon-settings:has(option[value="percentage"]:checked) .coupon-fixed,
    .product-coupon-settings:has(option[value="fixed"]:checked) .coupon-percentage { display:none; }
</style>
<div class="page-header">
    <div>
        <div class="page-eyebrow">COMMERCIAL CATALOG</div>
        <h1>Edit <span>{{ $product->name }}</span></h1>
        <p>
            Changes affect future purchase attempts only.
            Existing PaymentOrder amount snapshots are not rewritten.
        </p>
    </div>
</div>

<section class="panel" style="padding:18px;margin-bottom:18px;">
    PayPal / Stripe / NOWPayments USD checkout uses this catalog price.
    Local-bank and USDT tender amounts remain separately configured because ADMIN-25 does not invent FX conversion.
</section>

<section class="panel" style="padding:22px;">
    <div class="user-stat-grid" style="margin-bottom:20px;">
        <div class="user-stat-card">
            <span>Product Code</span>
            <strong>{{ $product->code }}</strong>
        </div>
        <div class="user-stat-card">
            <span>Billing Type</span>
            <strong>{{ $product->billing_type }}</strong>
        </div>
        <div class="user-stat-card">
            <span>Currency</span>
            <strong>{{ $product->currency }}</strong>
        </div>
    </div>

    <form
        method="POST"
        action="{{ route('admin.products.update', $product) }}"
    >
        @csrf
        @method('PATCH')

        <div class="product-edit-form">
            <label>
                <span>Name</span>
                <input
                    type="text"
                    name="name"
                    value="{{ old('name', $product->name) }}"
                    maxlength="120"
                    required
                    style="width:100%;"
                >
            </label>

            <label>
                <span>Description</span>
                <textarea
                    name="description"
                    rows="4"
                    maxlength="2000"
                    style="width:100%;"
                >{{ old('description', $product->description) }}</textarea>
            </label>

            <label>
                <span>
                    Price in {{ $product->currency }} minor units
                    (7900 = USD 79.00)
                </span>
                <input
                    type="number"
                    name="amount_minor"
                    min="1"
                    max="999999999"
                    step="1"
                    value="{{ old('amount_minor', $product->amount_minor) }}"
                    required
                    style="width:100%;"
                >
            </label>

            <label>
                <span>Referral Discount %</span>
                <input
                    type="number"
                    name="referral_discount_percent"
                    min="0"
                    max="99"
                    step="1"
                    value="{{ old('referral_discount_percent', $product->referral_discount_percent) }}"
                    required
                    style="width:100%;"
                >
                <small>Set 0 to disable referral discounts for this product.</small>
            </label>

            @if($product->isEducationPremium())
                <fieldset class="panel product-coupon-settings">
                    <legend>Checkout Coupon</legend>
                    <p>Customers enter a valid referral code and a coupon. Set visibility for the mobile checkout here.</p>
                    <div class="product-coupon-grid">
                <label>
                    <span>Show Coupon Field in Mobile Checkout</span>
                    <select name="coupon_input_visible" style="width:100%;">
                        <option value="0" @selected(!old('coupon_input_visible', $product->coupon_input_visible))>Hidden</option>
                        <option value="1" @selected(old('coupon_input_visible', $product->coupon_input_visible))>Visible</option>
                    </select>
                </label>
                <label>
                    <span>Checkout Coupon Code</span>
                    <input name="checkout_coupon_code" maxlength="30" value="{{ old('checkout_coupon_code', $product->checkout_coupon_code) }}" style="width:100%;">
                </label>
                <label>
                    <span>Coupon pricing</span>
                    @php($pricingMode = old('coupon_pricing_mode', $product->coupon_discount_percent === null ? 'fixed' : 'percentage'))
                    <select name="coupon_pricing_mode">
                        <option value="fixed" @selected($pricingMode === 'fixed')>Fixed final price (LKR)</option>
                        <option value="percentage" @selected($pricingMode === 'percentage')>Percentage discount</option>
                    </select>
                </label>
                <label class="coupon-percentage">
                    <span>Coupon discount (%)</span>
                    <input name="coupon_discount_percent" type="number" min="1" max="99" step="1"
                        value="{{ old('coupon_discount_percent', $product->coupon_discount_percent) }}">
                    <small>Applies to the LKR price after the referral discount.</small>
                </label>
                <label class="coupon-fixed">
                    <span>Final Coupon Price (LKR)</span>
                    <input name="coupon_price_lkr" type="number" min="0.01" max="9999999" step="0.01"
                        value="{{ old('coupon_price_lkr', $product->coupon_price_lkr_minor === null ? '' : number_format($product->coupon_price_lkr_minor / 100, 2, '.', '')) }}" style="width:100%;">
                    <small>Enter the final amount, for example 15000.00.</small>
                </label>
                @foreach(['usd' => 'USD', 'usdt' => 'USDT'] as $key => $currency)
                    @php($rate = $product->{'coupon_'.$key.'_rate_lkr_minor'})
                    <label>
                        <span>LKR per 1 {{ $currency }}</span>
                        <input name="coupon_{{ $key }}_rate_lkr" type="number" min="0.01" max="999999" step="0.01"
                            value="{{ old('coupon_'.$key.'_rate_lkr', $rate === null ? '' : number_format($rate / 100, 2, '.', '')) }}" style="width:100%;">
                    </label>
                @endforeach
                    </div>
                </fieldset>
            @endif

            <label>
                <span>New Purchase Status</span>
                <select name="is_active" required style="width:100%;">
                    <option
                        value="1"
                        @selected((string) old('is_active', $product->is_active ? '1' : '0') === '1')
                    >
                        ACTIVE — allow new purchases
                    </option>
                    <option
                        value="0"
                        @selected((string) old('is_active', $product->is_active ? '1' : '0') === '0')
                    >
                        INACTIVE — block new purchases
                    </option>
                </select>
            </label>

            @if($errors->any())
                <div>
                    @foreach($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            @endif

            <div style="display:flex;gap:12px;">
                <button class="primary-btn" type="submit">
                    Save Product
                </button>

                <a
                    class="secondary-btn"
                    href="{{ route('admin.products.index') }}"
                >
                    Cancel
                </a>
            </div>
        </div>
    </form>
</section>
@endsection
