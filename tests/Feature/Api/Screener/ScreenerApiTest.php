<?php

namespace Tests\Feature\Api\Screener;

use App\Services\Screener\ScreenerEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTradeXMobileSession;
use Tests\TestCase;

class ScreenerApiTest extends TestCase
{
    use CreatesTradeXMobileSession;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config()->set(
            'tradex_screener.providers.twelve_data.enabled',
            true
        );

        config()->set(
            'tradex_screener.providers.twelve_data.api_key',
            'test-twelve-data-key'
        );

        config()->set(
            'tradex_screener.providers.twelve_data.base_url',
            'https://api.twelvedata.com'
        );

        config()->set(
            'tradex_screener.providers.forex_ctrader.enabled',
            false
        );

        // The application may resolve the singleton during boot. Rebuild it
        // after this test explicitly switches the Forex provider.
        $this->app->forgetInstance(ScreenerEngine::class);

        config()->set(
            'tradex_screener.forex.symbols',
            [
                [
                    'symbol' => 'EURUSD',
                    'provider_symbol' => 'EUR/USD',
                    'name' => 'Euro / US Dollar',
                    'base_currency' => 'EUR',
                    'quote_currency' => 'USD',
                    'enabled' => true,
                ],
            ]
        );
    }

    public function test_paginated_forex_catalog_includes_provider_quotes(): void
    {
        config()->set('tradex_screener.providers.forex_ctrader.enabled', true);
        Http::fake([
            '*/api/forex/prices' => Http::response([
                'data' => [
                    ['symbol' => 'EURUSD', 'price' => 1.15],
                    ...array_map(
                        static fn (string $symbol): array => ['symbol' => $symbol, 'ask' => 1.25],
                        ['AUDCAD', 'AUDCHF', 'AUDJPY', 'AUDNZD', 'AUDUSD', 'CADCHF',
                            'CADJPY', 'CHFJPY', 'EURAUD', 'EURCAD', 'EURCHF']
                    ),
                ],
            ]),
        ]);

        $token = $this->issueBoundToken($this->createApiUser());
        $path = '/api/v1/screener/symbols?market=FOREX&per_page=10&page=';
        $this->withToken($token)->getJson($path.'1')->assertOk()
            ->assertJsonCount(10, 'data.symbols')
            ->assertJsonPath('data.symbols.0.name', 'Euro / US Dollar')
            ->assertJsonPath('data.symbols.0.price', 1.15)
            ->assertJsonPath('data.pagination.total', 12)
            ->assertJsonPath('data.pagination.has_more', true);

        $this->withToken($token)->getJson($path.'2')->assertOk()
            ->assertJsonCount(2, 'data.symbols')
            ->assertJsonPath('data.symbols.0.symbol', 'EURCAD')
            ->assertJsonPath('data.symbols.0.price', 1.25)
            ->assertJsonPath('data.pagination.has_more', false);

        Http::assertSentCount(1);
    }

    public function test_international_stock_catalog_includes_ctrader_equities_across_pages(): void
    {
        Http::fake();
        $token = $this->issueBoundToken($this->createApiUser());
        $path = '/api/v1/screener/symbols?market=STOCKS&region=INTERNATIONAL&per_page=10';
        $symbols = [];
        for ($page = 1; $page <= 6; $page++) {
            $data = $this->withToken($token)->getJson($path.'&page='.$page)
                ->assertOk()
                ->assertJsonPath('data.pagination.current_page', $page)
                ->assertJsonPath('data.pagination.has_more', $page < 6)
                ->json('data');
            $symbols = [...$symbols, ...array_column($data['symbols'], 'symbol')];
        }

        $this->assertCount(59, $symbols);
        $this->assertSame($symbols, array_values(array_unique($symbols)));
        $this->assertContains('AAPL', $symbols);
        $this->assertContains('AIR', $symbols);
        $this->assertContains('GOOG', $symbols);
        $this->assertNotContains('VIXUSD', $symbols);
        $this->assertNotContains('SPY.US', $symbols);
        Http::assertNothingSent();
    }

    public function test_screener_requires_mobile_authentication(): void
    {
        $this->getJson(
            '/api/v1/screener/meta'
        )->assertUnauthorized();
    }

    public function test_mobile_user_can_read_screener_meta_without_provider_call(): void
    {
        Http::fake();

        $user = $this->createApiUser();
        $token = $this->issueBoundToken($user);

        $this->withToken($token)
            ->getJson('/api/v1/screener/meta')
            ->assertOk()
            ->assertJsonPath(
                'data.phase',
                'SCREENER-05'
            )
            ->assertJsonPath(
                'data.capabilities.provider_health',
                true
            )
            ->assertJsonPath(
                'data.markets.0.key',
                'FOREX'
            )
            ->assertJsonPath(
                'data.markets.0.status',
                'ACTIVE'
            )
            ->assertJsonPath(
                'data.markets.1.key',
                'CRYPTO'
            )
            ->assertJsonPath(
                'data.markets.1.status',
                'ACTIVE'
            )
            ->assertJsonPath(
                'data.markets.2.key',
                'DERIV'
            )
            ->assertJsonPath(
                'data.markets.2.status',
                'ACTIVE'
            )
            ->assertJsonPath(
                'data.markets.3.key',
                'COMMODITY'
            )
            ->assertJsonPath(
                'data.markets.3.status',
                'ACTIVE'
            )
            ->assertJsonPath(
                'data.markets.4.key',
                'STOCKS'
            )
            ->assertJsonPath(
                'data.markets.4.status',
                'ACTIVE'
            );

        Http::assertNothingSent();
    }

    public function test_forex_results_are_calculated_internally_and_cached(): void
    {
        Http::fake([
            'https://api.twelvedata.com/*' => Http::response(
                $this->timeSeriesPayload(),
                200
            ),
        ]);

        $user = $this->createApiUser();
        $token = $this->issueBoundToken($user);

        $first = $this->withToken($token)
            ->getJson(
                '/api/v1/screener/results?market=FOREX&timeframe=H1&trend=BULLISH'
            );

        $first
            ->assertOk()
            ->assertJsonPath(
                'data.market',
                'FOREX'
            )
            ->assertJsonPath(
                'data.timeframe',
                'H1'
            )
            ->assertJsonPath(
                'data.results.0.symbol',
                'EURUSD'
            )
            ->assertJsonPath(
                'data.results.0.trend',
                'BULLISH'
            )
            ->assertJsonPath(
                'data.results.0.ema_alignment',
                'BULLISH'
            )
            ->assertJsonPath(
                'data.cache.hit',
                false
            )
            ->assertJsonPath(
                'data.cache.stale',
                false
            );

        $this->withToken($token)
            ->getJson(
                '/api/v1/screener/results?market=FOREX&timeframe=H1'
            )
            ->assertOk()
            ->assertJsonPath(
                'data.cache.hit',
                true
            );

        Http::assertSentCount(1);

        Http::assertSent(
            static fn ($request): bool => $request['timezone'] === 'UTC'
                && $request['interval'] === '1h'
                && $request['symbol'] === 'EUR/USD'
        );
    }

    public function test_stale_dataset_is_served_when_provider_temporarily_fails(): void
    {
        Http::fakeSequence()
            ->push(
                $this->timeSeriesPayload(),
                200
            )
            ->push(
                ['message' => 'temporary failure'],
                500
            );

        $user = $this->createApiUser();
        $token = $this->issueBoundToken($user);

        $this->withToken($token)
            ->getJson(
                '/api/v1/screener/results?market=FOREX&timeframe=H1'
            )
            ->assertOk();

        Cache::forget(
            'tradex:screener:fresh:v1:FOREX:TWELVE_DATA:H1'
        );

        $this->withToken($token)
            ->getJson(
                '/api/v1/screener/results?market=FOREX&timeframe=H1'
            )
            ->assertOk()
            ->assertJsonPath(
                'data.cache.stale',
                true
            );

        Http::assertSentCount(2);
    }

    public function test_provider_failure_without_stale_cache_returns_safe_503(): void
    {
        Http::fake([
            '*' => Http::response(
                ['message' => 'upstream failure'],
                500
            ),
        ]);

        $user = $this->createApiUser();
        $token = $this->issueBoundToken($user);

        $response = $this->withToken($token)
            ->getJson(
                '/api/v1/screener/results?market=FOREX&timeframe=H1'
            );

        $response
            ->assertStatus(503)
            ->assertJsonPath(
                'success',
                false
            )
            ->assertJsonPath(
                'error.code',
                'SCREENER_PROVIDER_HTTP_ERROR'
            );

        $this->assertStringNotContainsString(
            'test-twelve-data-key',
            $response->getContent()
        );
    }

    public function test_non_stock_market_rejects_stock_region_filter(): void
    {
        $user = $this->createApiUser();
        $token = $this->issueBoundToken($user);

        $this->withToken($token)
            ->getJson(
                '/api/v1/screener/results?market=FOREX&region=INDIA&timeframe=H1'
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'region'
            );
    }

    /**
     * @return array<string, mixed>
     */
    private function timeSeriesPayload(): array
    {
        $values = [];

        for ($index = 0; $index < 260; $index++) {
            $close = 1.0500 + ($index * 0.0002);

            $values[] = [
                'datetime' => now('UTC')
                    ->subHours(
                        259 - $index
                    )
                    ->format(
                        'Y-m-d H:i:s'
                    ),
                'open' => number_format(
                    $close - 0.00005,
                    5,
                    '.',
                    ''
                ),
                'high' => number_format(
                    $close + 0.00010,
                    5,
                    '.',
                    ''
                ),
                'low' => number_format(
                    $close - 0.00010,
                    5,
                    '.',
                    ''
                ),
                'close' => number_format(
                    $close,
                    5,
                    '.',
                    ''
                ),
            ];
        }

        return [
            'meta' => [
                'symbol' => 'EUR/USD',
                'interval' => '1h',
                'currency_base' => 'Euro',
                'currency_quote' => 'US Dollar',
                'type' => 'Physical Currency',
            ],
            'values' => $values,
            'status' => 'ok',
        ];
    }
}
