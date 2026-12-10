<?php

namespace App\Http\Controllers\Api\Screener;

use App\Exceptions\ScreenerProviderException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Screener\BinanceFuturesCatalogService;
use App\Services\Screener\BinanceSpotCatalogService;
use App\Services\Screener\CTraderDerivCatalogService;
use App\Services\Screener\CTraderForexCatalogService;
use App\Services\Screener\InstrumentCatalog;
use App\Services\Screener\MarketBubbleService;
use App\Services\Screener\ScreenerEngine;
use App\Services\Screener\ScreenerHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class ScreenerController extends Controller
{
    public function meta(Request $request, ScreenerEngine $engine): JsonResponse
    {
        $this->requireUser($request);

        $markets = $engine->markets();

        foreach ($markets as $key => &$market) {
            if (is_array($market)) {
                $market['key'] = $key;
            }
        }
        unset($market);

        $stockRegions = (array) config(
            'tradex_screener_stocks.regions',
            []
        );

        foreach ($stockRegions as $key => &$region) {
            if (is_array($region)) {
                $region['key'] = $key;
            }
        }
        unset($region);

        return $this->json([
            'markets' => array_values($markets),
            'timeframes' => $engine->timeframes(),
            'stock_regions' => array_values($stockRegions),
            'filters' => [
                'trend' => ['BULLISH', 'BEARISH', 'SIDEWAYS'],
                'ema_alignment' => ['BULLISH', 'BEARISH', 'MIXED'],
                'rsi_range' => ['min' => 0, 'max' => 100],
                'sort' => [
                    'symbol',
                    'change_percent',
                    'rsi',
                    'atr_percent',
                    'trend',
                ],
            ],
            'capabilities' => [
                'provider_health' => true,
                'stale_fallback' => true,
                'stock_regions' => true,
            ],
            'phase' => 'SCREENER-05',
        ]);
    }

    public function health(
        Request $request,
        ScreenerHealthService $healthService
    ): JsonResponse {
        $this->requireUser($request);

        return $this->json(
            $healthService->snapshot()
        );
    }

    public function symbols(
        Request $request,
        ScreenerEngine $engine,
        BinanceSpotCatalogService $spotCatalog,
        BinanceFuturesCatalogService $futuresCatalog,
        MarketBubbleService $bubbleService,
        CTraderDerivCatalogService $derivCatalog,
        CTraderForexCatalogService $forexCatalog,
        InstrumentCatalog $instrumentCatalog
    ): JsonResponse {
        $this->requireUser($request);

        $market = strtoupper(trim((string) $request->query('market', 'FOREX')));
        $region = strtoupper(trim((string) $request->query('region', '')));
        $exchange = strtoupper(trim((string) $request->query('exchange', '')));
        $page = $request->query('page');
        $perPage = $request->query('per_page');
        $search = trim((string) $request->query('search', ''));
        $sort = strtoupper(trim((string) $request->query('sort', 'SYMBOL')));

        $validator = Validator::make(
            [
                'market' => $market,
                'region' => $region,
                'exchange' => $exchange,
                'page' => $page,
                'per_page' => $perPage,
                'search' => $search,
                'sort' => $sort,
            ],
            [
                'market' => [
                    'required',
                    Rule::in(array_keys($engine->markets())),
                ],
                'region' => ['nullable', 'string', 'max:32'],
                'exchange' => ['nullable', 'string', 'max:32'],
                'page' => ['nullable', 'integer', 'min:1'],
                'per_page' => ['nullable', 'integer', 'between:10,50'],
                'search' => ['nullable', 'string', 'max:30'],
                'sort' => ['nullable', Rule::in(['SYMBOL', 'VOLUME'])],
            ]
        );

        $validator->after(function ($validator) use ($market, $region): void {
            if ($market !== 'STOCKS' && $region !== '') {
                $validator->errors()->add(
                    'region',
                    'The region filter is available for stocks only.'
                );

                return;
            }

            if (
                $market === 'STOCKS'
                && $region !== ''
                && ! array_key_exists(
                    $region,
                    (array) config('tradex_screener_stocks.regions', [])
                )
            ) {
                $validator->errors()->add(
                    'region',
                    'Unsupported stocks region.'
                );
            }
        });

        $validator->validate();

        $segment = $this->cryptoSegment($request, $market);
        $stored = $instrumentCatalog->symbols($market, $market === 'CRYPTO' ? $segment : '');
        $symbols = match (true) {
            $market === 'CRYPTO' && $stored !== [] => $instrumentCatalog->merge($market, $stored),
            $market === 'CRYPTO' && $segment === 'FUTURES' => (array) ($futuresCatalog->catalog()['symbols'] ?? []),
            $market === 'CRYPTO' => (array) ($spotCatalog->catalog()['symbols'] ?? []),
            default => $instrumentCatalog->merge($market, $engine->symbols($market), $stored),
        };

        if ($market === 'DERIV' && config('tradex_screener.providers.deriv.enabled')) {
            try {
                $symbols = collect([...$symbols, ...$derivCatalog->catalog()['symbols']])
                    ->unique(static fn (array $symbol): string => strtoupper($symbol['symbol']))
                    ->values()
                    ->all();
            } catch (ScreenerProviderException) {
                // Keep the configured instruments available if the catalog feed is down.
            }
        }

        if ($market === 'FOREX'
            && $request->hasAny(['page', 'per_page', 'search'])
            && config('tradex_screener.providers.forex_ctrader.enabled')
        ) {
            try {
                $providerSymbols = collect($forexCatalog->catalog()['symbols'])
                    ->keyBy(static fn (array $symbol): string => strtoupper($symbol['symbol']));
                foreach ($symbols as $index => $symbol) {
                    $providerSymbol = $providerSymbols->pull(strtoupper($symbol['symbol']));
                    if (isset($providerSymbol['price'])) {
                        $symbols[$index]['price'] = $providerSymbol['price'];
                    }
                }
                $symbols = [...$symbols, ...$providerSymbols->values()->all()];
            } catch (ScreenerProviderException) {
                // Keep the configured instruments available during a provider outage.
            }
        }

        if ($market === 'CRYPTO') {
            $marketBySymbol = [];
            if ($sort === 'VOLUME') {
                try {
                    $marketBySymbol = collect(
                        (array) ($bubbleService->crypto24h(300, $segment)['assets'] ?? [])
                    )->keyBy(
                        static fn (array $asset): string => strtoupper((string) ($asset['symbol'] ?? ''))
                    )->all();
                } catch (ScreenerProviderException) {
                    $marketBySymbol = [];
                }
            }

            $symbols = array_map(
                static function (array $symbol) use ($marketBySymbol, $segment): array {
                    $key = strtoupper((string) ($symbol['symbol'] ?? ''));
                    $marketData = (array) ($marketBySymbol[$key] ?? []);

                    return [
                        ...$symbol,
                        ...$marketData,
                        'name' => (string) ($symbol['name'] ?? $marketData['name'] ?? ''),
                        'logo_url' => (string) ($symbol['logo_url'] ?? $marketData['logo_url'] ?? ''),
                        'segment' => $segment,
                    ];
                },
                $symbols
            );

            if ($sort === 'VOLUME') {
                usort(
                    $symbols,
                    static fn (array $left, array $right): int => ((float) ($right['quote_volume'] ?? 0)
                            <=> (float) ($left['quote_volume'] ?? 0))
                        ?: strnatcasecmp(
                            (string) ($left['symbol'] ?? ''),
                            (string) ($right['symbol'] ?? '')
                        )
                );
            }
        }

        if ($market === 'STOCKS') {
            if ($region === 'INTERNATIONAL') {
                $registered = array_fill_keys(array_column($symbols, 'symbol'), true);
                foreach (config('tradex_ctrader_international_stocks', []) as $symbol => $name) {
                    if (isset($registered[$symbol])) {
                        continue;
                    }

                    $symbols[] = [
                        'symbol' => $symbol,
                        'name' => $name,
                        'region' => 'INTERNATIONAL',
                    ];
                }
            }

            $symbols = array_values(array_filter(
                $symbols,
                static function (array $symbol) use ($region, $exchange): bool {
                    if (
                        $region !== ''
                        && strtoupper((string) ($symbol['region'] ?? '')) !== $region
                    ) {
                        return false;
                    }

                    if (
                        $exchange !== ''
                        && strtoupper((string) ($symbol['exchange'] ?? '')) !== $exchange
                    ) {
                        return false;
                    }

                    return true;
                }
            ));
        }

        $pagination = null;
        if ($request->hasAny(['page', 'per_page', 'search'])) {
            $needle = strtoupper($search);
            $symbols = array_values(array_filter(
                $symbols,
                static fn (array $symbol): bool => $needle === ''
                    || str_contains(strtoupper(implode(' ', [
                        (string) ($symbol['symbol'] ?? ''),
                        (string) ($symbol['name'] ?? ''),
                        (string) ($symbol['base_currency'] ?? ''),
                        (string) ($symbol['provider_symbol'] ?? ''),
                        ...array_filter((array) ($symbol['aliases'] ?? []), 'is_string'),
                    ])), $needle)
            ));
            $currentPage = max(1, (int) ($page ?? 1));
            $pageSize = (int) ($perPage ?? 20);
            $total = count($symbols);
            $lastPage = max(1, (int) ceil($total / $pageSize));
            $currentPage = min($currentPage, $lastPage);
            $symbols = array_slice(
                $symbols,
                ($currentPage - 1) * $pageSize,
                $pageSize
            );
            $pagination = [
                'current_page' => $currentPage,
                'per_page' => $pageSize,
                'total' => $total,
                'last_page' => $lastPage,
                'has_more' => $currentPage < $lastPage,
            ];
        }

        return $this->json([
            'market' => $market,
            'segment' => $market === 'CRYPTO' ? $segment : null,
            'region' => $market === 'STOCKS' ? $region : null,
            'exchange' => $market === 'STOCKS' ? $exchange : null,
            'symbols' => $symbols,
            'pagination' => $pagination,
        ]);
    }

    public function results(
        Request $request,
        ScreenerEngine $engine,
        BinanceFuturesCatalogService $futuresCatalog
    ): JsonResponse {
        $this->requireUser($request);
        $market = strtoupper((string) $request->query('market', 'FOREX'));
        $segment = $this->cryptoSegment($request, $market);
        $symbolConfigs = null;
        if ($market === 'CRYPTO' && $segment === 'FUTURES') {
            $symbolConfigs = (array) ($futuresCatalog->catalog()['symbols'] ?? []);
        }
        $filters = $this->validatedFilters($request, $engine, $symbolConfigs);
        $filters['crypto_segment'] = $segment;

        try {
            return $this->json($engine->screenWithSymbols($filters, $symbolConfigs));
        } catch (ScreenerProviderException $exception) {
            return $this->providerError($exception);
        } catch (InvalidArgumentException $exception) {
            return $this->unsupportedError($exception);
        }
    }

    public function bubbles(
        Request $request,
        MarketBubbleService $bubbleService
    ): JsonResponse {
        $this->requireUser($request);

        $validated = Validator::make(
            [
                'limit' => $request->query('limit', 50),
                'page' => $request->query('page'),
                'per_page' => $request->query('per_page'),
                'search' => trim((string) $request->query('search', '')),
                'segment' => strtoupper(trim((string) $request->query('segment', 'SPOT'))),
                'bubble_mode' => strtoupper(trim((string) $request->query('bubble_mode', 'GAINERS'))),
            ],
            [
                'limit' => ['required', 'integer', 'between:20,100'],
                'page' => ['nullable', 'integer', 'min:1'],
                'per_page' => ['nullable', 'integer', 'between:10,50'],
                'search' => ['nullable', 'string', 'max:30'],
                'segment' => ['nullable', Rule::in(['SPOT', 'FUTURES'])],
                'bubble_mode' => ['nullable', Rule::in(['GAINERS', 'LOSERS'])],
            ]
        )->validate();

        $paginated = $request->hasAny(['page', 'per_page', 'search']);

        try {
            $dataset = $bubbleService->crypto24h(
                $paginated ? 300 : (int) $validated['limit'],
                (string) ($validated['segment'] ?? 'SPOT')
            );
            $bubbleMode = (string) ($validated['bubble_mode'] ?? 'GAINERS');
            $allAssets = (array) ($dataset['assets'] ?? []);
            $rankedBubbles = array_values($allAssets);
            usort(
                $rankedBubbles,
                static function (array $left, array $right) use ($bubbleMode): int {
                    $changeOrder = $bubbleMode === 'LOSERS'
                        ? ((float) ($left['change_percent'] ?? 0)
                            <=> (float) ($right['change_percent'] ?? 0))
                        : ((float) ($right['change_percent'] ?? 0)
                            <=> (float) ($left['change_percent'] ?? 0));

                    return $changeOrder ?: ((float) ($right['quote_volume'] ?? 0)
                        <=> (float) ($left['quote_volume'] ?? 0));
                }
            );
            $dataset['bubbles'] = array_slice($rankedBubbles, 0, 20);
            $dataset['bubble_selection'] = $bubbleMode === 'LOSERS'
                ? 'TOP_LOSERS_24H'
                : 'TOP_GAINERS_24H';
            if ($paginated) {
                $search = strtoupper((string) ($validated['search'] ?? ''));
                $assets = array_values(array_filter(
                    $allAssets,
                    static fn (array $asset): bool => $search === ''
                        || str_contains(strtoupper(implode(' ', [
                            (string) ($asset['symbol'] ?? ''),
                            (string) ($asset['name'] ?? ''),
                            (string) ($asset['base_currency'] ?? ''),
                        ])), $search)
                ));
                $page = (int) ($validated['page'] ?? 1);
                $perPage = (int) ($validated['per_page'] ?? 20);
                $total = count($assets);
                $lastPage = max(1, (int) ceil($total / $perPage));
                $page = min($page, $lastPage);
                $dataset['assets'] = array_slice(
                    $assets,
                    ($page - 1) * $perPage,
                    $perPage
                );
                $dataset['pagination'] = [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => $lastPage,
                    'has_more' => $page < $lastPage,
                ];
            }

            return $this->json($dataset);
        } catch (ScreenerProviderException $exception) {
            return $this->providerError($exception);
        }
    }

    public function show(
        Request $request,
        string $symbol,
        ScreenerEngine $engine
    ): JsonResponse {
        $this->requireUser($request);

        $request->query->set(
            'symbols',
            strtoupper(trim($symbol))
        );

        $filters = $this->validatedFilters($request, $engine);

        try {
            $data = $engine->screen($filters);
        } catch (ScreenerProviderException $exception) {
            return $this->providerError($exception);
        } catch (InvalidArgumentException $exception) {
            return $this->unsupportedError($exception);
        }

        $row = $data['results'][0] ?? null;

        if (! is_array($row)) {
            abort(404, 'Screener symbol was not found.');
        }

        return $this->json([
            'market' => $data['market'],
            'timeframe' => $data['timeframe'],
            'provider' => $data['provider'],
            'generated_at_utc' => $data['generated_at_utc'],
            'cache' => $data['cache'],
            'symbol' => $row,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedFilters(
        Request $request,
        ScreenerEngine $engine,
        ?array $availableSymbolConfigs = null
    ): array {
        $market = strtoupper(trim((string) $request->query('market', 'FOREX')));
        $timeframe = strtoupper(trim((string) $request->query('timeframe', 'H1')));
        $region = strtoupper(trim((string) $request->query('region', '')));
        $exchange = strtoupper(trim((string) $request->query('exchange', '')));
        $symbolsInput = $request->query('symbols', []);

        $symbols = is_array($symbolsInput)
            ? $symbolsInput
            : explode(',', (string) $symbolsInput);

        $symbols = array_values(array_filter(
            array_map(
                static fn (mixed $symbol): string => strtoupper(trim((string) $symbol)),
                $symbols
            ),
            static fn (string $symbol): bool => $symbol !== ''
        ));

        $availableSymbolConfigs ??= $engine->symbols($market);

        if ($market === 'STOCKS') {
            $availableSymbolConfigs = array_values(array_filter(
                $availableSymbolConfigs,
                static function (array $symbol) use ($region, $exchange): bool {
                    if (
                        $region !== ''
                        && strtoupper((string) ($symbol['region'] ?? '')) !== $region
                    ) {
                        return false;
                    }

                    if (
                        $exchange !== ''
                        && strtoupper((string) ($symbol['exchange'] ?? '')) !== $exchange
                    ) {
                        return false;
                    }

                    return true;
                }
            ));
        }

        $availableSymbols = array_map(
            static fn (array $symbol): string => (string) $symbol['symbol'],
            $availableSymbolConfigs
        );

        $payload = [
            'market' => $market,
            'timeframe' => $timeframe,
            'region' => $region,
            'exchange' => $exchange,
            'symbols' => $symbols,
            'trend' => strtoupper(trim((string) $request->query('trend', ''))),
            'ema_alignment' => strtoupper(trim((string) $request->query('ema_alignment', ''))),
            'rsi_min' => $request->query('rsi_min'),
            'rsi_max' => $request->query('rsi_max'),
            'sort' => strtolower(trim((string) $request->query('sort', 'symbol'))),
            'order' => strtolower(trim((string) $request->query('order', 'asc'))),
        ];

        $validator = Validator::make(
            $payload,
            [
                'market' => [
                    'required',
                    Rule::in(array_keys($engine->markets())),
                ],
                'timeframe' => [
                    'required',
                    Rule::in(array_keys($engine->timeframes())),
                ],
                'region' => ['nullable', 'string', 'max:32'],
                'exchange' => ['nullable', 'string', 'max:32'],
                'symbols' => ['array', 'max:20'],
                'symbols.*' => ['string', Rule::in($availableSymbols)],
                'trend' => [
                    'nullable',
                    Rule::in(['', 'BULLISH', 'BEARISH', 'SIDEWAYS']),
                ],
                'ema_alignment' => [
                    'nullable',
                    Rule::in(['', 'BULLISH', 'BEARISH', 'MIXED']),
                ],
                'rsi_min' => ['nullable', 'numeric', 'between:0,100'],
                'rsi_max' => ['nullable', 'numeric', 'between:0,100'],
                'sort' => [
                    'required',
                    Rule::in([
                        'symbol',
                        'change_percent',
                        'rsi',
                        'atr_percent',
                        'trend',
                    ]),
                ],
                'order' => ['required', Rule::in(['asc', 'desc'])],
            ]
        );

        $validator->after(
            static function ($validator) use ($payload, $engine): void {
                if (
                    $payload['rsi_min'] !== null
                    && $payload['rsi_max'] !== null
                    && (float) $payload['rsi_min'] > (float) $payload['rsi_max']
                ) {
                    $validator->errors()->add(
                        'rsi_min',
                        'The RSI minimum cannot exceed the RSI maximum.'
                    );
                }

                $marketConfig = $engine->markets()[(string) $payload['market']] ?? null;

                if (
                    ! is_array($marketConfig)
                    || ! (bool) ($marketConfig['enabled'] ?? false)
                ) {
                    $validator->errors()->add(
                        'market',
                        'This screener market is not active yet.'
                    );
                }

                if ($payload['market'] !== 'STOCKS') {
                    if ($payload['region'] !== '') {
                        $validator->errors()->add(
                            'region',
                            'The region filter is available for stocks only.'
                        );
                    }

                    if ($payload['exchange'] !== '') {
                        $validator->errors()->add(
                            'exchange',
                            'The exchange filter is available for stocks only.'
                        );
                    }

                    return;
                }

                $regions = (array) config('tradex_screener_stocks.regions', []);
                $region = (string) $payload['region'];

                if ($region === '') {
                    return;
                }

                $regionConfig = $regions[$region] ?? null;

                if (! is_array($regionConfig)) {
                    $validator->errors()->add(
                        'region',
                        'Unsupported stocks region.'
                    );

                    return;
                }

                if (! (bool) ($regionConfig['enabled'] ?? false)) {
                    $validator->errors()->add(
                        'region',
                        'This stocks region is waiting for an approved market-data provider.'
                    );

                    return;
                }

                $supported = array_map(
                    'strtoupper',
                    (array) ($regionConfig['supported_timeframes'] ?? [])
                );

                if (
                    $supported !== []
                    && ! in_array((string) $payload['timeframe'], $supported, true)
                ) {
                    $validator->errors()->add(
                        'timeframe',
                        'This stocks region does not support the selected timeframe.'
                    );
                }
            }
        );

        return $validator->validate();
    }

    private function cryptoSegment(Request $request, string $market): string
    {
        if (strtoupper(trim($market)) !== 'CRYPTO') {
            return 'SPOT';
        }

        return strtoupper(trim((string) $request->query('segment', $request->query('crypto_segment', 'SPOT')))) === 'FUTURES'
            ? 'FUTURES'
            : 'SPOT';
    }

    private function requireUser(Request $request): void
    {
        abort_unless(
            $request->user() instanceof User,
            401,
            'Unauthenticated.'
        );
    }

    private function providerError(
        ScreenerProviderException $exception
    ): JsonResponse {
        return response()
            ->json([
                'success' => false,
                'error' => [
                    'code' => $exception->providerCode,
                    'message' => $exception->getMessage(),
                ],
            ], 503)
            ->header('Cache-Control', 'private, no-store');
    }

    private function unsupportedError(
        InvalidArgumentException $exception
    ): JsonResponse {
        return response()
            ->json([
                'success' => false,
                'error' => [
                    'code' => 'SCREENER_UNSUPPORTED_REQUEST',
                    'message' => $exception->getMessage(),
                ],
            ], 422)
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function json(array $data): JsonResponse
    {
        return response()
            ->json([
                'success' => true,
                'data' => $data,
            ])
            ->header('Cache-Control', 'private, max-age=15');
    }
}
