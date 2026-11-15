# vat-calculator
Php VAT kalkulator do koszyka i faktur w e-commerce.

## Przykład (karta produktu)

```php
use App\Services\Shop\VatCalculator;

$priceBreakdown = VatCalculator::fromGross($variant->price, $variant->tax_rate);

// Wynik:
// [
//     'net'   => 10000, // 100,00 zł
//     'vat'   => 2300,  // 23,00 zł
//     'gross' => 12300, // 123,00 zł
//     'rate'  => 2300,
// ]

// Wyświetlenie w Blade:
Cena brutto: {{ number_format($priceBreakdown['gross'] / 100, 2, ',', ' ') }} zł (w tym {{ number_format($priceBreakdown['net'] / 100, 2, ',', ' ') }} zł netto)
```

## Przykład

```php
use App\Services\Shop\VatCalculator;

$lines = [
    ['gross' => 12000, 'rate' => 2300], // Produkt (23%)
    ['gross' => 16000, 'rate' => 2300], // Produkt (23%)
    ['gross' => 5500,  'rate' => 800], // Produkt (8%)
    ['gross' => 6500,  'rate' => 800], // Produkt (8%)
    ['gross' => 2110,  'rate' => 550],  // Produkt (5.5%)
    ['gross' => 3110,  'rate' => 550],  // Produkt (5.5%)
    ['gross' => 1900,  'rate' => 2300], // Dostawa (23%)
];

$vatSummary = VatCalculator::summarizeByRates($lines);

// Struktura (przykład)
[
    'by_rate' => [
        [
            'rate'           => 2300,
            'rate_formatted' => '23%',
            'net'            => 24309, // round((29900 * 10000) / 12300) = 24308.94 -> 24309 (243,09)
            'vat'            => 5591,  // 29900 - 24309 = 5591 (55,91)
            'gross'          => 29900, // 299,00
        ],
        [
            'rate'           => 800,
            'rate_formatted' => '8%',
            'net'            => 11111, // round((12000 * 10000) / 10800) = 11111.11 -> 11111 (111,11)
            'vat'            => 889,   // 12000 - 11111 = 889 (8,89)
            'gross'          => 12000, // 120,00
        ],
        [
            'rate'           => 550,
            'rate_formatted' => '5.5%',
            'net'            => 4948,  // round((5220 * 10000) / 10550) = 4947.86 -> 4948 (49,48)
            'vat'            => 272,   // 5220 - 4948 = 272 (2,72)
            'gross'          => 5220,  // 52,20
        ],
    ],
    'total_net'   => 40368, // 24309 + 11111 + 4948 = 40368 (403,68)
    'total_vat'   => 6752,  // 5591 + 889 + 272 = 6752 (67,52)
    'total_gross' => 47120, // 29900 + 12000 + 5220 = 47120 (471,20)
]

// Struktura
[
    'by_rate' => [
        [
            'rate'           => 2000,
            'rate_formatted' => '20%',   // FormatRate automatycznie usuwa zbędne zera
            'net'            => 11000,   // 110,00 € (od sumy 132,00 €)
            'vat'            => 2200,    // 22,00 €
            'gross'          => 13200,   // 132,00 €
        ],
        [
            'rate'           => 1000,
            'rate_formatted' => '10%',
            'net'            => 5000,    // 50,00 €
            'vat'            => 500,     // 5,00 €
            'gross'          => 5500,    // 55,00 €
        ],
        [
            'rate'           => 550,
            'rate_formatted' => '5.5%',  // Ułamkowe stawki działają od ręki
            'net'            => 2000,    // 20,00 €
            'vat'            => 110,     // 1,10 €
            'gross'          => 2110,    // 21,10 €
        ],
    ],
    'total_net'   => 18000, // 180,00 €
    'total_vat'   => 2810,  // 28,10 €
    'total_gross' => 20810, // 208,10 €
]
```

## Metoda w modelu

W modelu App\Models\ShopOrder dodaj.

```php
use App\Services\Shop\VatCalculator;

public function getVatSummary(): array
{
    $lines = $this->items->map(fn ($item) => [
        'gross' => $item->total,    // Kwota pozycji PO RABACIE (brutto w groszach)
        'rate'  => $item->tax_rate, // np. 2300 lub 500
    ])->toArray();

    // Jeśli masz też koszt dostawy w zamówieniu, dorzucasz go jako kolejną linię:
    if (($this->shipping_amount ?? 0) > 0) {
        // Bierzemy stawkę VAT najdroższej grupy produktów w zamówieniu (zamiast sztywnego 2300)
        $dominantRate = $this->items->groupBy('tax_rate')->map(fn ($group) => $group->sum('total'))
            ->sortDesc()->keys()->first() ?? 2300;

        $lines[] = [
            'gross' => $this->shipping_amount,
            'rate'  => (int) $dominantRate,
        ];
    }

    return VatCalculator::summarizeByRates($lines);
}
```

### Przykład

```php
$summary = $order->getVatSummary();

// Wynik:
// [
//     'by_rate' => [
//         [
//             'rate'           => 2300,
//             'rate_formatted' => '23%',
//             'net'            => 5000, // 50,00 zł
//             'vat'            => 1150, // 11,50 zł
//             'gross'          => 6150, // 61,50 zł
//         ],
//         [
//             'rate'           => 500,
//             'rate_formatted' => '5%',
//             'net'            => 5000, // 50,00 zł
//             'vat'            => 250,  // 2,50 zł
//             'gross'          => 5250, // 52,50 zł
//         ],
//     ],
//     'total_net'   => 10000, // 100,00 zł
//     'total_vat'   => 1400,  // 14,00 zł
//     'total_gross' => 11400, // 114,00 zł
// ]
```

## Blade

```php
<table>
    <thead>
        <tr>
            <th>Stawka VAT</th>
            <th>Netto</th>
            <th>Kwota VAT</th>
            <th>Brutto</th>
        </tr>
    </thead>
    <tbody>
        @foreach($order->getVatSummary()['by_rate'] as $row)
            <tr>
                <td>{{ $row['rate_formatted'] }}</td>
                <td>{{ number_format($row['net'] / 100, 2, ',', ' ') }} zł</td>
                <td>{{ number_format($row['vat'] / 100, 2, ',', ' ') }} zł</td>
                <td>{{ number_format($row['gross'] / 100, 2, ',', ' ') }} zł</td>
            </tr>
        @endforeach
    </tbody>
</table>
```
