<?php

namespace App\Providers;

use App\Contracts\Screener\DerivWebSocketTransport;
use App\Services\Screener\IndicatorEngine;
use App\Services\Screener\Providers\BinanceCryptoProvider;
use App\Services\Screener\Providers\BinanceFuturesCryptoProvider;
use App\Services\Screener\Providers\CTraderCommodityMarketDataProvider;
use App\Services\Screener\Providers\CTraderForexMarketDataProvider;
use App\Services\Screener\Providers\CTraderIndicesMarketDataProvider;
use App\Services\Screener\Providers\DerivMarketDataProvider;
use App\Services\Screener\Providers\TwelveDataForexProvider;
use App\Services\Screener\Providers\TwelveDataStocksProvider;
use App\Services\Screener\ScreenerEngine;
use App\Services\Screener\StocksScreenerEngine;
use App\Services\Screener\Transports\NativeDerivWebSocketTransport;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ScreenerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            DerivWebSocketTransport::class,
            NativeDerivWebSocketTransport::class
        );

        $this->app->tag(
            [
                BinanceCryptoProvider::class,
                BinanceFuturesCryptoProvider::class,
                DerivMarketDataProvider::class,
                CTraderCommodityMarketDataProvider::class,
                CTraderIndicesMarketDataProvider::class,
                TwelveDataStocksProvider::class,
            ],
            'tradex.screener.providers'
        );

        $this->app->singleton(
            ScreenerEngine::class,
            function ($app): ScreenerEngine {
                $forexProvider = (bool) config(
                    'tradex_screener.providers.forex_ctrader.enabled',
                    false
                )
                    ? CTraderForexMarketDataProvider::class
                    : TwelveDataForexProvider::class;

                $providers = [
                    $app->make($forexProvider),
                ];

                foreach ($app->tagged('tradex.screener.providers') as $provider) {
                    $providers[] = $provider;
                }

                return new StocksScreenerEngine(
                    $providers,
                    $app->make(IndicatorEngine::class)
                );
            }
        );
    }

    public function boot(): void
    {
        RateLimiter::for(
            'api-screener-read',
            fn (Request $request): Limit => Limit::perMinute(
                (int) config(
                    'tradex_screener.rate_limits.read_per_minute',
                    60
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        Route::middleware('api')
            ->prefix('api')
            ->group(
                base_path(
                    'routes/api_screener.php'
                )
            );
    }
}
