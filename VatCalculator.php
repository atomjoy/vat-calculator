<?php

namespace App\Services\Shop;

class VatCalculator
{
    /**
     * B2C (od kwoty brutto w dół): wylicza netto, kwotę VAT i brutto (w groszach)
     * na podstawie kwoty brutto oraz stawki VAT w punktach bazowych (np. 2300 = 23%).
     *
     * @return array{net: int, vat: int, gross: int, rate: int}
     */
    public static function fromGross(int $grossCents, int $vatBasisPoints = 2300): array
    {
        if ($grossCents <= 0 || $vatBasisPoints <= 0) {
            return [
                'net' => max(0, $grossCents),
                'vat' => 0,
                'gross' => max(0, $grossCents),
                'rate' => $vatBasisPoints,
            ];
        }
        
        $netCents = (int) round(($grossCents * 10000) / (10000 + $vatBasisPoints), 0, PHP_ROUND_HALF_UP);
        $vatCents = $grossCents - $netCents;

        return [
            'net' => $netCents,
            'vat' => $vatCents,
            'gross' => $grossCents,
            'rate' => $vatBasisPoints,
        ];
    }

    /**
     * B2B (od kwoty netto w górę): wylicza netto, kwotę VAT i brutto (w groszach)
     * na podstawie kwoty netto oraz stawki VAT w punktach bazowych (np. 2300 = 23%).
     *
     * @return array{net: int, vat: int, gross: int, rate: int}
     */
    public static function fromNet(int $netCents, int $vatBasisPoints = 2300): array
    {
        if ($netCents <= 0 || $vatBasisPoints <= 0) {
            return [
                'net' => max(0, $netCents),
                'vat' => 0,
                'gross' => max(0, $netCents),
                'rate' => $vatBasisPoints,
            ];
        }

        $vatCents = (int) round(($netCents * $vatBasisPoints) / 10000, 0, PHP_ROUND_HALF_UP);
        $grossCents = $netCents + $vatCents;

        return [
            'net' => $netCents,
            'vat' => $vatCents,
            'gross' => $grossCents,
            'rate' => $vatBasisPoints,
        ];
    }

    /**
     * Wylicza netto, VAT i brutto dla całej pozycji zamówienia (model B2C - od ceny jednostkowej brutto).
     *
     * @return array{unit_gross: int, quantity: int, net: int, vat: int, gross: int, rate: int}
     */
    public static function forLine(int $unitGrossCents, int $quantity, int $vatBasisPoints = 2300): array
    {
        $lineGross = max(0, $unitGrossCents) * max(0, $quantity);
        $breakdown = self::fromGross($lineGross, $vatBasisPoints);

        return [
            'unit_gross' => max(0, $unitGrossCents),
            'quantity' => max(0, $quantity),
            'net' => $breakdown['net'],
            'vat' => $breakdown['vat'],
            'gross' => $breakdown['gross'],
            'rate' => $breakdown['rate'],
        ];
    }

    /**
     * Wylicza netto, VAT i brutto dla całej pozycji zamówienia (model B2B - od ceny jednostkowej netto).
     *
     * @return array{unit_net: int, quantity: int, net: int, vat: int, gross: int, rate: int}
     */
    public static function forLineFromNet(int $unitNetCents, int $quantity, int $vatBasisPoints = 2300): array
    {
        $lineNet = max(0, $unitNetCents) * max(0, $quantity);
        $breakdown = self::fromNet($lineNet, $vatBasisPoints);

        return [
            'unit_net' => max(0, $unitNetCents),
            'quantity' => max(0, $quantity),
            'net' => $breakdown['net'],
            'vat' => $breakdown['vat'],
            'gross' => $breakdown['gross'],
            'rate' => $breakdown['rate'],
        ];
    }

    /**
     * Grupuje pozycje (produkty + dostawę) po stawkach VAT i wylicza podsumowanie faktury
     * od sumy brutto danej stawki — eliminuje różnice zaokrągleń o 1 grosz.
     *
     * @param  array<int, array{gross: int, rate: int}>  $lines
     * @return array{
     *     by_rate: array<int, array{rate: int, rate_formatted: string, net: int, vat: int, gross: int}>,
     *     total_net: int,
     *     total_vat: int,
     *     total_gross: int
     * }
     */
    public static function summarizeByRates(array $lines): array
    {
        $groupedGross = [];

        foreach ($lines as $line) {
            $rate = $line['rate'];
            $groupedGross[$rate] = ($groupedGross[$rate] ?? 0) + $line['gross'];
        }

        krsort($groupedGross);

        $byRate = [];
        $totalNet = 0;
        $totalVat = 0;
        $totalGross = 0;

        foreach ($groupedGross as $rate => $sumGross) {
            $calc = self::fromGross($sumGross, (int) $rate);

            $byRate[] = [
                'rate' => (int) $rate,
                'rate_formatted' => self::formatRate((int) $rate),
                'net' => $calc['net'],
                'vat' => $calc['vat'],
                'gross' => $calc['gross'],
            ];

            $totalNet += $calc['net'];
            $totalVat += $calc['vat'];
            $totalGross += $calc['gross'];
        }

        return [
            'by_rate' => $byRate,
            'total_net' => $totalNet,
            'total_vat' => $totalVat,
            'total_gross' => $totalGross,
        ];
    }

    /**
     * Pomocnicza metoda do wyświetlania stawki na fakturze (np. 2300 -> "23%", 750 -> "7.5%").
     */
    public static function formatRate(int $vatBasisPoints): string
    {
        $percent = $vatBasisPoints / 100;

        return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.') . '%';
    }
}
