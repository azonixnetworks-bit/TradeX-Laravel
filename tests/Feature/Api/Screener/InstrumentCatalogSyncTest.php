<?php

namespace Tests\Feature\Api\Screener;

use App\Services\Screener\BinanceFuturesCatalogService;
use App\Services\Screener\BinanceSpotCatalogService;
use App\Services\Screener\InstrumentCatalog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
        $this->assertSame(4, DB::table('screener_instruments')
            ->where('source', 'not like', 'configured%')->count());
        $this->assertDatabaseHas('screener_instruments', ['source' => 'configured_india', 'market' => 'STOCKS']);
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
        $this->assertDatabaseMissing('screener_instruments', ['market' => 'STOCKS']);
        foreach (['INDICES', 'FOREX', 'DERIV', 'COMMODITY'] as $market) {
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

    public function test_stock_schedule_runs_only_during_regular_weekday_sessions(): void
    {
        $events = collect(app(Schedule::class)->events());
        foreach ([
            ['cse', 'Asia/Colombo', '09:15', false],
            ['cse', 'Asia/Colombo', '09:30', true],
            ['cse', 'Asia/Colombo', '14:15', true],
            ['cse', 'Asia/Colombo', '14:30', false],
            ['india', 'Asia/Kolkata', '09:00', false],
            ['india', 'Asia/Kolkata', '09:15', true],
            ['india', 'Asia/Kolkata', '15:15', true],
            ['india', 'Asia/Kolkata', '15:30', false],
            ['us', 'America/New_York', '09:15', false],
            ['us', 'America/New_York', '09:30', true],
            ['us', 'America/New_York', '15:45', true],
            ['us', 'America/New_York', '16:00', false],
        ] as [$group, $zone, $time, $expected]) {
            $event = $events->first(fn ($event) => str_contains($event->command ?? '', 'tradex:instruments:sync --group='.$group));
            $this->assertNotNull($event);
            $this->travelTo(Carbon::parse('2026-12-10 '.$time, $zone));
            $this->assertSame($expected, $event->isDue($this->app) && $event->filtersPass($this->app), "$group $time");
            $this->travelTo(Carbon::parse('2026-12-12 '.$time, $zone));
            $this->assertFalse($event->isDue($this->app) && $event->filtersPass($this->app));
        }
        $this->travelBack();
    }

    public function test_us_sync_does_not_refresh_other_exchanges(): void
    {
        Http::preventStrayRequests();
        $this->artisan('tradex:instruments:sync --group=us')->assertSuccessful();

        $this->assertDatabaseHas('screener_instruments', [
            'source' => 'configured_us', 'exchange' => 'NASDAQ', 'symbol' => 'AAPL',
        ]);
        $this->assertDatabaseHas('screener_instruments', [
            'source' => 'configured_us', 'exchange' => 'NYSE',
        ]);
        $this->assertDatabaseMissing('screener_instruments', ['region' => 'INDIA']);
        $this->assertDatabaseMissing('screener_instruments', ['region' => 'SRI_LANKA']);
        $this->assertDatabaseMissing('screener_instruments', ['source' => 'configured_broker']);
        Http::assertNothingSent();
    }

    public function test_weekend_schedules_pause_ic_markets_but_keep_binance_running(): void
    {
        $events = collect(app(Schedule::class)->events());
        foreach ([
            ['2026-12-11 16:45', true, true],
            ['2026-12-11 17:00', false, false],
            ['2026-12-12 12:00', false, false],
            ['2026-12-13 17:00', false, false],
            ['2026-12-13 17:15', true, false],
            ['2026-12-13 18:00', true, true],
            ['2026-12-13 18:15', true, true],
        ] as [$time, $forex, $indicesAndCommodities]) {
            $this->travelTo(Carbon::parse($time, 'America/New_York'));
            foreach (['forex' => $forex, 'indices-commodities' => $indicesAndCommodities, 'continuous' => true] as $group => $expected) {
                $event = $events->first(fn ($event) => str_contains($event->command ?? '', 'tradex:instruments:sync --group='.$group));
                $this->assertNotNull($event);
                $this->assertSame($expected, $event->isDue($this->app) && $event->filtersPass($this->app), "$group $time");
            }
        }
        $this->travelBack();
    }

    public function test_scheduled_groups_only_sync_their_assigned_markets(): void
    {
        config()->set([
            'tradex_screener.providers.forex_ctrader.enabled' => false,
            'tradex_screener.providers.commodity_ctrader.enabled' => false,
            'tradex_screener.providers.deriv.enabled' => false,
        ]);
        Http::preventStrayRequests();
        foreach ([BinanceSpotCatalogService::class, BinanceFuturesCatalogService::class] as $service) {
            $this->mock($service)->shouldReceive('catalog')->once()->andReturn([
                'source' => 'BINANCE_LIVE',
                'symbols' => [['symbol' => 'NEWUSDT']],
            ]);
        }

        $this->artisan('tradex:instruments:sync --group=continuous')->assertSuccessful();
        $this->assertSame(['CRYPTO', 'DERIV'], DB::table('screener_instruments')->distinct()
            ->orderBy('market')->pluck('market')->all());
        $this->assertSame(['FUTURES', 'SPOT'], DB::table('screener_instruments')->where('market', 'CRYPTO')
            ->orderBy('segment')->pluck('segment')->all());

        $this->artisan('tradex:instruments:sync --group=forex')->assertSuccessful();
        $this->assertDatabaseHas('screener_instruments', ['market' => 'FOREX']);
        $this->assertDatabaseMissing('screener_instruments', ['market' => 'INDICES']);
        $this->assertDatabaseMissing('screener_instruments', ['market' => 'COMMODITY']);

        $this->artisan('tradex:instruments:sync --group=indices-commodities')->assertSuccessful();
        $this->assertDatabaseHas('screener_instruments', ['market' => 'INDICES']);
        $this->assertDatabaseHas('screener_instruments', ['market' => 'COMMODITY']);
        Http::assertNothingSent();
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
