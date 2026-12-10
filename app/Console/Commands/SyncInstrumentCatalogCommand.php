<?php

namespace App\Console\Commands;

use App\Services\Screener\BinanceFuturesCatalogService;
use App\Services\Screener\BinanceSpotCatalogService;
use App\Services\Screener\CTraderCommodityCatalogService;
use App\Services\Screener\CTraderDerivCatalogService;
use App\Services\Screener\CTraderForexCatalogService;
use App\Services\Screener\InstrumentCatalog;
use App\Services\Screener\InstrumentListingSources;
use App\Services\Screener\ScreenerEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class SyncInstrumentCatalogCommand extends Command
{
    protected $signature = 'tradex:instruments:sync {--group=all : all, equities, cse, india, us, markets, forex, indices-commodities, or continuous}';

    protected $description = 'Sync the Screener instrument catalog from configured and exchange sources';

    public function handle(InstrumentCatalog $catalog, InstrumentListingSources $listings, ScreenerEngine $engine): int
    {
        $group = $this->option('group');
        if (! in_array($group, ['all', 'equities', 'cse', 'india', 'us', 'markets', 'forex', 'indices-commodities', 'continuous'], true)) {
            $this->error('Invalid sync group.');

            return self::INVALID;
        }

        if (! $catalog->available()) {
            $this->warn('Instrument catalog migration is pending.');

            return self::FAILURE;
        }

        $lock = Cache::lock('tradex:screener:instrument-catalog-sync', 900);
        if (! $lock->get()) {
            $this->warn('An instrument catalog sync is already running.');

            return self::SUCCESS;
        }

        try {
            $jobs = [];
            if (in_array($group, ['all', 'equities', 'cse'], true)) {
                $jobs[] = ['cse', 'STOCKS', '', fn () => $listings->cse()];
            }
            if (in_array($group, ['all', 'equities', 'india'], true)) {
                $jobs[] = ['nse_main', 'STOCKS', '', fn () => $listings->nse()];
                $jobs[] = ['nse_sme', 'STOCKS', '', fn () => $listings->nse(sme: true)];
                $jobs[] = ['bse', 'STOCKS', '', fn () => $listings->bse()];
                $jobs[] = ['configured_india', 'STOCKS', '', fn () => $this->configuredStocks($engine, 'INDIA')];
            }
            if (in_array($group, ['all', 'equities', 'us'], true)) {
                $jobs[] = ['configured_us', 'STOCKS', '', fn () => $this->configuredStocks($engine, 'INTERNATIONAL')];
            }
            if (in_array($group, ['all', 'equities'], true)) {
                $jobs[] = ['configured_broker', 'STOCKS', '', fn () => $this->unmappedBrokerStocks($engine)];
            }

            if (in_array($group, ['all', 'markets', 'forex'], true)) {
                $jobs[] = ['configured', 'FOREX', '', fn () => $this->configuredForex($engine)];
                if (config('tradex_screener.providers.forex_ctrader.enabled')) {
                    $jobs[] = ['forex_ctrader', 'FOREX', '', fn () => app(CTraderForexCatalogService::class)->catalog()['symbols']];
                }
            }

            if (in_array($group, ['all', 'markets', 'indices-commodities'], true)) {
                foreach (['COMMODITY', 'INDICES'] as $market) {
                    $jobs[] = ['configured', $market, '', fn () => $engine->symbols($market)];
                }
                if (config('tradex_screener.providers.commodity_ctrader.enabled')) {
                    $jobs[] = ['commodity_ctrader', 'COMMODITY', '', fn () => app(CTraderCommodityCatalogService::class)->catalog()['symbols']];
                }
            }

            if (in_array($group, ['all', 'markets', 'continuous'], true)) {
                $jobs[] = ['configured', 'DERIV', '', fn () => $engine->symbols('DERIV')];
                $jobs[] = ['binance', 'CRYPTO', 'SPOT', fn () => $this->freshBinance(app(BinanceSpotCatalogService::class)->catalog())];
                $jobs[] = ['binance', 'CRYPTO', 'FUTURES', fn () => $this->freshBinance(app(BinanceFuturesCatalogService::class)->catalog())];
                if (config('tradex_screener.providers.deriv.enabled')) {
                    $jobs[] = ['deriv', 'DERIV', '', fn () => app(CTraderDerivCatalogService::class)->catalog()['symbols']];
                }
            }

            $failed = false;
            foreach ($jobs as [$source, $market, $segment, $load]) {
                try {
                    $count = $catalog->replaceSource($source, $market, $segment, $load());
                    $this->info(trim("$source $market $segment").": $count instruments");
                } catch (Throwable $exception) {
                    report($exception);
                    $this->warn(trim("$source $market $segment").': refresh failed; previous catalog retained.');
                    $failed = true;
                }
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function freshBinance(array $catalog): array
    {
        if (! in_array($catalog['source'] ?? null, ['BINANCE_LIVE', 'BINANCE_CACHE'], true)) {
            throw new RuntimeException('Binance did not return a fresh or cached exchange catalog.');
        }

        return $catalog['symbols'] ?? [];
    }

    private function configuredForex(ScreenerEngine $engine): array
    {
        $symbols = $engine->symbols('FOREX');
        $registered = array_fill_keys(array_column($symbols, 'symbol'), true);
        foreach ((array) config('ic_markets_forex.instruments', []) as $symbol => $metadata) {
            if (! isset($registered[$symbol])) {
                $symbols[] = ['symbol' => $symbol, ...$metadata];
            }
        }

        return $symbols;
    }

    private function configuredStocks(ScreenerEngine $engine, string $region): array
    {
        return array_values(array_filter(
            $engine->symbols('STOCKS'),
            static fn (array $symbol): bool => ($symbol['region'] ?? '') === $region
                && ($region !== 'INTERNATIONAL' || in_array($symbol['exchange'] ?? '', ['NASDAQ', 'NYSE'], true))
        ));
    }

    private function unmappedBrokerStocks(ScreenerEngine $engine): array
    {
        $symbols = $engine->symbols('STOCKS');
        $registered = array_fill_keys(array_column($symbols, 'symbol'), true);
        $extra = [];
        foreach ((array) config('tradex_ctrader_international_stocks', []) as $symbol => $name) {
            if (! isset($registered[$symbol])) {
                $extra[] = ['symbol' => $symbol, 'name' => $name, 'region' => 'INTERNATIONAL'];
            }
        }

        return $extra;
    }
}
