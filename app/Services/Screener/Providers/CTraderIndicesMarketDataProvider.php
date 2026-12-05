<?php

namespace App\Services\Screener\Providers;

class CTraderIndicesMarketDataProvider extends CTraderCommodityMarketDataProvider
{
    public function name(): string
    {
        return 'CTRADER_INDICES';
    }

    public function market(): string
    {
        return 'INDICES';
    }

    protected function configPrefix(): string
    {
        return 'tradex_screener.providers.indices_ctrader';
    }

    protected function endpointSegment(): string
    {
        return 'international-indices';
    }

    protected function healthCacheKey(): string
    {
        return 'tradex:screener:provider:indices-ctrader:health';
    }
}
