<?php

namespace App\Services\Screener;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class InstrumentCatalog
{
    public function available(): bool
    {
        return Schema::hasTable('screener_instruments');
    }

    public function symbols(string $market, string $segment = ''): array
    {
        if (! $this->available()) {
            return [];
        }

        return DB::table('screener_instruments')
            ->where(['market' => $market, 'segment' => $segment, 'active' => true])
            ->orderByRaw("CASE WHEN source LIKE 'configured%' THEN 0 ELSE 1 END")
            ->orderBy('source')
            ->orderBy('symbol')
            ->get()
            ->map(static fn (object $row): array => [
                ...json_decode($row->metadata, true, flags: JSON_THROW_ON_ERROR),
                'symbol' => $row->symbol,
                'name' => $row->name,
                'enabled' => true,
                ...($row->region !== '' ? ['region' => $row->region] : []),
                ...($row->exchange !== '' ? ['exchange' => $row->exchange] : []),
            ])
            ->all();
    }

    public function merge(string $market, array ...$catalogs): array
    {
        $merged = [];
        foreach ($catalogs as $catalog) {
            foreach ($catalog as $row) {
                $symbol = strtoupper(trim((string) ($row['symbol'] ?? '')));
                if ($symbol === '') {
                    continue;
                }

                $identity = $market === 'STOCKS'
                    ? strtoupper(($row['region'] ?? '').':'.($row['exchange'] ?? '')).':'.$symbol
                    : $symbol;
                $previous = $merged[$identity] ?? [];
                if (strcasecmp((string) ($row['name'] ?? ''), $symbol) === 0 && isset($previous['name'])) {
                    $row['name'] = $previous['name'];
                }
                $aliases = array_unique([...($previous['aliases'] ?? []), ...($row['aliases'] ?? [])]);
                if ($aliases !== []) {
                    $row['aliases'] = array_values($aliases);
                }
                $merged[$identity] = array_replace($previous, $row);
            }
        }

        return array_values($merged);
    }

    public function replaceSource(string $source, string $market, string $segment, array $symbols): int
    {
        $now = now();
        $syncId = (string) Str::uuid();
        $rows = [];
        foreach ($symbols as $symbol) {
            $code = strtoupper(trim((string) ($symbol['symbol'] ?? '')));
            if ($code === '' || strlen($code) > 64) {
                continue;
            }

            $region = strtoupper(trim((string) ($symbol['region'] ?? '')));
            $exchange = strtoupper(trim((string) ($symbol['exchange'] ?? '')));
            $rows[$region.':'.$exchange.':'.$code] = [
                'source' => $source,
                'market' => $market,
                'segment' => $segment,
                'region' => $region,
                'exchange' => $exchange,
                'symbol' => $code,
                'name' => Str::limit(trim((string) ($symbol['name'] ?? '')) ?: $code, 255, ''),
                'metadata' => json_encode(Arr::only($symbol, [
                    'provider_symbol', 'base_currency', 'quote_currency', 'logo_url',
                    'tradingview_symbol', 'category', 'mic_code', 'aliases',
                ]), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'active' => true,
                'sync_id' => $syncId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return DB::transaction(function () use ($source, $market, $segment, $rows, $syncId, $now): int {
            $scope = DB::table('screener_instruments')->where([
                'source' => $source, 'market' => $market, 'segment' => $segment, 'active' => true,
            ]);
            $previous = (clone $scope)->count();
            if ($rows === [] || count($rows) * 2 < $previous) {
                throw new RuntimeException('Empty or incomplete instrument snapshot.');
            }

            foreach (array_chunk($rows, 100) as $batch) {
                DB::table('screener_instruments')->upsert(
                    $batch,
                    ['source', 'market', 'segment', 'region', 'exchange', 'symbol'],
                    ['name', 'metadata', 'active', 'sync_id', 'updated_at']
                );
            }
            $scope->where('sync_id', '!=', $syncId)->update([
                'active' => false,
                'updated_at' => $now,
            ]);

            return count($rows);
        });
    }
}
