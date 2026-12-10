<?php

namespace App\Services\Screener;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class InstrumentListingSources
{
    public function cse(): array
    {
        $rows = Http::acceptJson()->timeout(25)
            ->get('https://www.cse.lk/api/allSecurityCode')->throw()->json();

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Invalid CSE listings response.');
        }

        $symbols = [];
        foreach ($rows as $row) {
            $symbol = strtoupper(trim((string) ($row['symbol'] ?? '')));
            if ((int) ($row['active'] ?? 0) !== 1 || $symbol === '') {
                continue;
            }

            $aliases = match ($symbol) {
                'PKME.N0000' => ['PickMe', 'pickmi', 'PKME'],
                'SAMP.N0000' => ['Sampath', 'SAMP'],
                default => [],
            };
            if (str_ends_with($symbol, '.N0000')) {
                $aliases[] = substr($symbol, 0, -6);
            }

            $symbols[] = $this->stock($symbol, $row['name'] ?? '', 'CSE', array_values(array_unique($aliases)));
        }

        return $symbols;
    }

    public function nse(bool $sme = false): array
    {
        $url = $sme
            ? 'https://nsearchives.nseindia.com/emerge/corporates/content/SME_EQUITY_L.csv'
            : 'https://nsearchives.nseindia.com/content/equities/EQUITY_L.csv';
        $symbols = [];
        foreach ($this->csv($url, ['SYMBOL', $sme ? 'NAME_OF_COMPANY' : 'NAME OF COMPANY']) as $row) {
            $symbols[] = $this->stock($row['SYMBOL'], $row[$sme ? 'NAME_OF_COMPANY' : 'NAME OF COMPANY'], 'NSE');
        }

        return $symbols;
    }

    public function bse(): array
    {
        $url = 'https://developer.paytmmoney.com/data/v1/scrips/bse_security_master.csv';
        $symbols = [];
        foreach ($this->csv($url, ['exchange', 'segment', 'instrument_type', 'symbol', 'name', 'security_id']) as $row) {
            if ($row['exchange'] === 'BSE' && $row['segment'] === 'E' && in_array($row['instrument_type'], ['ES', 'ETF'], true)) {
                $symbols[] = $this->stock($row['symbol'], $row['name'], 'BSE', [$row['security_id']]);
            }
        }

        return $symbols;
    }

    private function stock(string $symbol, string $name, string $exchange, array $aliases = []): array
    {
        return [
            'symbol' => $symbol,
            'name' => $name,
            'region' => $exchange === 'CSE' ? 'SRI_LANKA' : 'INDIA',
            'exchange' => $exchange,
            'quote_currency' => $exchange === 'CSE' ? 'LKR' : 'INR',
            'aliases' => $aliases,
        ];
    }

    private function csv(string $url, array $required): iterable
    {
        $request = Http::connectTimeout(10)->timeout(25);
        if (str_starts_with($url, 'https://nsearchives.nseindia.com/')) {
            $request->withUserAgent('Mozilla/5.0')->withOptions(['version' => 1.1]);
        }
        $response = $request->get($url)->throw();
        $stream = fopen('php://temp', 'w+');

        try {
            fwrite($stream, $response->body());
            rewind($stream);
            $header = fgetcsv($stream, escape: '');
            $header = array_map(
                static fn ($column): string => trim(ltrim((string) $column, "\xEF\xBB\xBF")),
                $header ?: [],
            );
            if (array_diff($required, $header) !== []) {
                throw new RuntimeException('Invalid instrument CSV header.');
            }

            while (($row = fgetcsv($stream, escape: '')) !== false) {
                if (count($header) === count($row)) {
                    yield array_combine($header, $row);
                }
            }
        } finally {
            fclose($stream);
        }
    }
}
