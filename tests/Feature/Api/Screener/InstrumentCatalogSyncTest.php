<?php

namespace Tests\Feature\Api\Screener;

use App\Services\Screener\BinanceFuturesCatalogService;
use App\Services\Screener\BinanceSpotCatalogService;
use App\Services\Screener\InstrumentCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\CreatesTradeXMobileSession;
use Tests\TestCase;

class InstrumentCatalogSyncTest extends TestCase
{
    use CreatesTradeXMobileSession;
    use RefreshDatabase;

    public function test_exchange_listings_are_synced_and_searchable_through_the_existing_route(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://www.cse.lk/api/allSecurityCode' => Http::response([
                ['symbol' => 'PKME.N0000', 'name' => 'Digital Mobility Solutions Lanka PLC', 'active' => 1],
                ['symbol' => 'OLD.N0000', 'name' => 'Inactive', 'active' => 0],
            ]),
            'https://nsearchives.nseindia.com/content/equities/EQUITY_L.csv' => Http::response(
                "SYMBOL,NAME OF COMPANY\nRELIANCE,Reliance Industries\n"
            ),
            'https://nsearchives.nseindia.com/emerge/corporates/content/SME_EQUITY_L.csv' => Http::response(
                "SYMBOL,NAME_OF_COMPANY\nAIRPRO,Airpro Technology India Limited\n"
            ),
            'https://developer.paytmmoney.com/data/v1/scrips/bse_security_master.csv' => Http::response(
                "exchange,segment,instrument_type,symbol,name,security_id\nBSE,E,ES,RELIANCE,Reliance Industries,500325\nBSE,D,OPTIDX,OPT,Option,777\n"
            ),
        ]);

        $this->artisan('tradex:instruments:sync --group=equities')->assertSuccessful();
        $this->artisan('tradex:instruments:sync --group=equities')->assertSuccessful();
        $this->assertDatabaseCount('screener_instruments', 4);
        $this->withToken($this->issueBoundToken($this->createApiUser()));

        foreach ([
            ['SRI_LANKA', 'CSE', 'pickmi', 'PKME.N0000'],
            ['INDIA', 'NSE', 'airpro', 'AIRPRO'],
            ['INDIA', 'BSE', '500325', 'RELIANCE'],
        ] as [$region, $exchange, $search, $symbol]) {
            $this->getJson('/api/v1/screener/symbols?'.http_build_query([
                'market' => 'STOCKS', 'region' => $region, 'exchange' => $exchange, 'search' => $search,
            ]))->assertOk()
                ->assertJsonCount(1, 'data.symbols')
                ->assertJsonPath('data.symbols.0.symbol', $symbol)
                ->assertJsonPath('data.symbols.0.exchange', $exchange);
        }
    }

    public function test_market_sync_preserves_crypto_segment_identity_and_configured_markets(): void
    {
        config()->set([
            'tradex_screener.providers.forex_ctrader.enabled' => false,
            'tradex_screener.providers.commodity_ctrader.enabled' => false,
            'tradex_screener.providers.deriv.enabled' => false,
        ]);

        $listing = ['symbol' => 'NEWUSDT', 'name' => 'New / USDT', 'base_currency' => 'NEW'];
        $this->mock(BinanceSpotCatalogService::class)
            ->shouldReceive('catalog')->once()
            ->andReturn(['source' => 'BINANCE_LIVE', 'symbols' => [$listing]]);
        $this->mock(BinanceFuturesCatalogService::class)
            ->shouldReceive('catalog')->once()
            ->andReturn(['source' => 'BINANCE_LIVE', 'symbols' => [
                [...$listing, 'name' => 'New / USDT Perpetual'],
            ]]);

        $this->artisan('tradex:instruments:sync --group=markets')->assertSuccessful();
        foreach (['INDICES', 'FOREX', 'DERIV', 'COMMODITY', 'STOCKS'] as $market) {
            $this->assertDatabaseHas('screener_instruments', ['market' => $market, 'source' => 'configured']);
        }

        $this->withToken($this->issueBoundToken($this->createApiUser()));
        foreach (['SPOT' => 'New / USDT', 'FUTURES' => 'New / USDT Perpetual'] as $segment => $name) {
            $this->getJson('/api/v1/screener/symbols?market=CRYPTO&segment='.$segment.'&search=NEWUSDT')
                ->assertOk()
                ->assertJsonPath('data.symbols.0.symbol', 'NEWUSDT')
                ->assertJsonPath('data.symbols.0.name', $name);
        }
    }

    public function test_incomplete_snapshots_keep_the_previous_catalog(): void
    {
        $catalog = app(InstrumentCatalog::class);
        $catalog->replaceSource('binance', 'CRYPTO', 'SPOT', [
            ['symbol' => 'OLDUSDT'],
            ['symbol' => 'OTHERUSDT'],
        ]);

        try {
            $catalog->replaceSource('binance', 'CRYPTO', 'SPOT', []);
            $this->fail('Empty snapshots must fail.');
        } catch (RuntimeException) {
            $this->assertCount(2, $catalog->symbols('CRYPTO', 'SPOT'));
        }

        $catalog->replaceSource('binance', 'CRYPTO', 'SPOT', [
            ['symbol' => 'NEWUSDT'],
            ['symbol' => 'OTHERUSDT'],
        ]);
        $this->assertSame(['NEWUSDT', 'OTHERUSDT'], array_column($catalog->symbols('CRYPTO', 'SPOT'), 'symbol'));
        $this->assertDatabaseHas('screener_instruments', ['symbol' => 'OLDUSDT', 'active' => false]);
    }
}
