<?php

namespace Tests\Feature\Api\Payments;

use App\Models\IntegrationProviderState;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTradeXMobileSession;
use Tests\TestCase;

class PaymentMethodsApiTest extends TestCase
{
    use CreatesTradeXMobileSession;
    use RefreshDatabase;

    public function test_sri_lanka_user_receives_configured_paypal_and_local_bank_methods(): void
    {
        $this->configurePayPal();
        $this->configureLocalBank();

        config()->set(
            'tradex_payments.paypal.countries',
            ['LK', 'IN']
        );

        config()->set(
            'tradex_payments.local_bank.countries',
            ['LK']
        );

        config()->set(
            'tradex_payments.usdt_trc20.countries',
            ['IN']
        );

        $user = $this->createApiUser([
            'country_code' => 'LK',
        ]);

        $token = $this->issueBoundToken(
            $user
        );

        $response = $this
            ->withToken($token)
            ->getJson(
                '/api/v1/payments/methods'
            )
            ->assertOk()
            ->assertJsonPath(
                'data.country_code',
                'LK'
            )
            ->assertJsonPath(
                'data.purchase_allowed',
                true
            );

        $codes = collect(
            $response->json(
                'data.methods'
            )
        )->pluck('code')->all();

        $this->assertSame(
            [
                'PAYPAL',
                'LOCAL_BANK',
            ],
            $codes
        );

        $payload = json_encode(
            $response->json('data'),
            JSON_THROW_ON_ERROR
        );

        $this->assertStringNotContainsString(
            'super-secret-paypal-client-secret',
            $payload
        );
    }

    public function test_india_user_receives_configured_paypal_and_usdt_methods(): void
    {
        $this->configurePayPal();

        config()->set(
            'tradex_payments.usdt_trc20.countries',
            ['IN']
        );

        config()->set(
            'tradex_payments.usdt_trc20.wallet_address',
            'TTradeXMerchantWallet123456789'
        );

        $user = $this->createApiUser([
            'country_code' => 'IN',
        ]);

        $token = $this->issueBoundToken(
            $user
        );

        $response = $this
            ->withToken($token)
            ->getJson(
                '/api/v1/payments/methods'
            )
            ->assertOk();

        $codes = collect(
            $response->json(
                'data.methods'
            )
        )->pluck('code')->all();

        $this->assertSame(
            [
                'PAYPAL',
                'USDT_TRC20',
            ],
            $codes
        );
    }

    public function test_admin_configured_referral_percentage_is_authoritative_and_zero_disables_it(): void
    {
        $this->configurePayPal();
        config()->set('tradex.performance.payment_methods_cache_seconds', 0);

        $product = Product::query()
            ->where('code', Product::CODE_EDUCATION_PREMIUM)
            ->firstOrFail();
        $product->forceFill([
            'amount_minor' => 50000,
            'referral_discount_percent' => 25,
        ])->save();

        $referrer = $this->createApiUser([
            'account_type' => 'PREMIUM',
            'referral_code' => 'DYNAMIC25',
        ]);
        $buyer = $this->createApiUser(['country_code' => 'LK']);
        $token = $this->issueBoundToken($buyer);

        $this->withToken($token)
            ->getJson('/api/v1/payments/methods?referral_code='.$referrer->referral_code)
            ->assertOk()
            ->assertJsonPath('data.referral.valid', true)
            ->assertJsonPath('data.referral.discount_enabled', true)
            ->assertJsonPath('data.referral.discount_percent', 25)
            ->assertJsonPath('data.product.base_price.amount_minor', 50000)
            ->assertJsonPath('data.product.discount_amount.amount_minor', 12500)
            ->assertJsonPath('data.product.checkout_price.amount_minor', 37500)
            ->assertJsonPath('data.methods.0.amount.amount_minor', 37500);

        $product->forceFill(['referral_discount_percent' => 0])->save();

        $this->withToken($token)
            ->getJson('/api/v1/payments/methods?referral_code='.$referrer->referral_code)
            ->assertOk()
            ->assertJsonPath('data.referral.valid', true)
            ->assertJsonPath('data.referral.discount_enabled', false)
            ->assertJsonPath('data.referral.discount_percent', 0)
            ->assertJsonPath('data.product.discount_amount.amount_minor', 0)
            ->assertJsonPath('data.product.checkout_price.amount_minor', 50000)
            ->assertJsonPath('data.methods.0.amount.amount_minor', 50000);
    }

    private function configurePayPal(): void
    {
        config()->set(
            'tradex_payments.paypal.driver',
            'http'
        );

        config()->set(
            'tradex_payments.paypal.enabled',
            true
        );

        config()->set(
            'tradex_payments.paypal.countries',
            ['LK', 'IN']
        );

        config()->set(
            'tradex_payments.paypal.environment',
            'sandbox'
        );

        config()->set(
            'tradex_payments.paypal.client_id',
            'paypal-client'
        );

        config()->set(
            'tradex_payments.paypal.client_secret',
            'super-secret-paypal-client-secret'
        );

        config()->set(
            'tradex_payments.paypal.webhook_id',
            'paypal-webhook-id'
        );

        config()->set(
            'tradex_payments.paypal.sandbox_base_url',
            'https://api-m.sandbox.paypal.com'
        );

        config()->set(
            'tradex_payments.paypal.live_base_url',
            'https://api-m.paypal.com'
        );

        config()->set(
            'tradex_payments.paypal.return_url',
            'https://app.tradex.test/payments/paypal/return'
        );

        config()->set(
            'tradex_payments.paypal.cancel_url',
            'https://app.tradex.test/payments/paypal/cancel'
        );

        IntegrationProviderState::query()
            ->create([
                'provider_code' =>
                    'PAYPAL',

                'is_enabled' =>
                    true,

                'environment' =>
                    'SANDBOX',

                'countries' =>
                    ['LK', 'IN'],

                'eligibility_confirmed' =>
                    true,

                'version' =>
                    1,
            ]);
    }

    public function test_coupon_requires_referral_and_is_authoritative_for_manual_orders(): void
    {
        $this->configurePayPal();
        $this->configureLocalBank();
        config()->set('tradex_payments.local_bank.countries', ['LK']);
        config()->set('tradex_payments.paypal.countries', ['LK']);
        config()->set('tradex_payments.usdt_trc20.countries', ['LK']);
        config()->set('tradex_payments.usdt_trc20.enabled', true);
        config()->set('tradex_payments.usdt_trc20.wallet_address', 'TTradeXMerchantWallet123456789');
        config()->set('tradex_payments.product.education_premium.usdt_trc20.amount_minor', 150000000);
        config()->set('tradex_payments.product.education_premium.local_bank.amount_minor', 0);

        $product = Product::where('code', Product::CODE_EDUCATION_PREMIUM)->firstOrFail();
        $product->forceFill([
            'amount_minor' => 15000,
            'referral_discount_percent' => 30,
            'coupon_input_visible' => true,
            'checkout_coupon_code' => 'PRIVATE15',
            'coupon_price_lkr_minor' => 1500000,
            'coupon_usd_rate_lkr_minor' => 32000,
            'coupon_usdt_rate_lkr_minor' => 30000,
        ])->save();
        $referrer = $this->createApiUser([
            'account_type' => 'PREMIUM',
            'referral_code' => 'PARTNER15',
        ]);
        $buyer = $this->createApiUser(['country_code' => 'LK']);
        $account = \App\Models\PaymentReceivingAccount::create([
            'type' => 'BANK',
            'display_name' => 'TradeX Test Bank',
            'country_code' => 'LK',
            'currency' => 'LKR',
            'tender_amount_minor' => 5000000,
            'bank_name' => 'TradeX Test Bank',
            'bank_branch' => 'Colombo',
            'account_holder' => 'TradeX',
            'account_number' => '00123456789',
            'is_active' => true,
        ]);

        $this->withToken($this->issueBoundToken($buyer))
            ->getJson('/api/v1/payments/methods?coupon_code=PRIVATE15')
            ->assertOk()
            ->assertJsonPath('data.coupon.visible', true)
            ->assertJsonPath('data.coupon.applied', false);

        $quote = $this->getJson('/api/v1/payments/methods?coupon_code=private15&referral_code=PARTNER15')
            ->assertOk()
            ->assertJsonPath('data.referral.valid', true)
            ->assertJsonPath('data.coupon.applied', true)
            ->assertJsonPath('data.coupon.price.amount', '15000.00');
        $methods = collect($quote->json('data.methods'))->keyBy('code');
        $this->assertSame(1500000, $methods['LOCAL_BANK']['amount']['amount_minor']);
        $this->assertSame(4688, $methods['PAYPAL']['amount']['amount_minor']);
        $this->assertSame(50000000, $methods['USDT_TRC20']['amount']['amount_minor']);
        $this->assertStringNotContainsString('PRIVATE15', $quote->getContent());

        $payload = [
            'receiving_account_uuid' => $account->uuid,
            'referral_code' => $referrer->referral_code,
            'coupon_code' => 'PRIVATE15',
        ];
        $this->withHeader('Idempotency-Key', 'test-coupon-bank-prepare-0001')
            ->postJson('/api/v1/payments/manual-orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.amount.amount_minor', 1500000)
            ->assertJsonPath('data.manual_payment.amount.currency', 'LKR')
            ->assertJsonPath('data.manual_payment.amount.amount', '15000.00');
        $this->assertDatabaseHas('payment_orders', [
            'user_id' => $buyer->getKey(),
            'currency' => 'LKR',
            'amount_minor' => 1500000,
        ]);
        $this->assertSame($buyer->referred_by_user_id, $buyer->fresh()->referred_by_user_id);

        $product->forceFill(['coupon_discount_percent' => 50, 'coupon_price_lkr_minor' => null])->save();
        $this->getJson('/api/v1/payments/methods?coupon_code=PRIVATE15&referral_code=PARTNER15')
            ->assertOk()
            ->assertJsonPath('data.coupon.applied', true)
            ->assertJsonPath('data.coupon.price.amount', '17500.00');

        $product->forceFill(['coupon_input_visible' => false])->save();
        $this->withHeader('Idempotency-Key', 'test-coupon-bank-prepare-0002')
            ->postJson('/api/v1/payments/manual-orders', $payload)
            ->assertUnprocessable();
    }

    private function configureLocalBank(): void
    {
        config()->set(
            'tradex_payments.product.education_premium.local_bank.amount_minor',
            2500000
        );

        config()->set(
            'tradex_payments.local_bank.enabled',
            true
        );

        config()->set(
            'tradex_payments.local_bank.bank_name',
            'TradeX Test Bank'
        );

        config()->set(
            'tradex_payments.local_bank.branch',
            'Colombo'
        );

        config()->set(
            'tradex_payments.local_bank.account_holder',
            'TradeX'
        );

        config()->set(
            'tradex_payments.local_bank.account_number',
            '00123456789'
        );
    }
}
