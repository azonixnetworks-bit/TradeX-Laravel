<?php

namespace Tests\Feature\Screener;

use App\Services\Screener\Providers\CTraderIndicesMarketDataProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CTraderIndicesMarketDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tradex_screener.enabled', true);
        config()->set('tradex_screener.providers.indices_ctrader.enabled', true);
        config()->set(
            'tradex_screener.providers.indices_ctrader.base_url',
            'https://market-data.test'
        );
        config()->set('tradex_screener.providers.indices_ctrader.output_size', 3);
    }

    public function test_provider_uses_international_indices_endpoint(): void
    {
        Http::fake([
            'https://market-data.test/api/international-indices/candles/OTC_SPC*' => Http::response([
                'market' => 'international_indices',
                'symbol' => 'OTC_SPC',
                'timeframe' => 'H1',
                'data' => [
                    [
                        'datetime_utc' => '2026-12-05T08:00:00+00:00',
                        'open' => 6100.1,
                        'high' => 6110.2,
                        'low' => 6090.3,
                        'close' => 6105.4,
                    ],
                    [
                        'datetime_utc' => '2026-12-05T09:00:00+00:00',
                        'open' => 6105.4,
                        'high' => 6120.0,
                        'low' => 6101.1,
                        'close' => 6118.8,
                    ],
                ],
            ]),
        ]);

        $series = app(CTraderIndicesMarketDataProvider::class)->timeSeries(
            ['OTC_SPC'],
            '1h',
            3
        );

        $this->assertSame('INDICES', app(CTraderIndicesMarketDataProvider::class)->market());
        $this->assertCount(2, $series['OTC_SPC']);
        $this->assertSame(6118.8, $series['OTC_SPC'][1]['close']);
        Http::assertSent(
            fn ($request): bool => str_contains(
                $request->url(),
                '/api/international-indices/candles/OTC_SPC'
            )
        );
    }
}
