# Faktura PDF

## Instalacja

```sh
composer require barryvdh/laravel-dompdf
```

## Migracja (database/migrations/xxxx_create_shop_invoices_table.php)

Osobna tabela invoices dla numeracji. W powyższym przykładzie numer faktury powstaje z ID zamówienia (FV/2026/11/00001). Jeśli jednak część zamówień będzie anulowana bez wystawienia faktury, w numeracji faktur powstaną dziury (czego nie lubi księgowość). Gdy uruchomisz produkcję, warto dodać osobną tabelę invoices (z kolumnami order_id, number, issued_at) i nadawać kolejny numer faktury dopiero w momencie opłacenia zamówienia (status = paid).

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('shop_orders')->cascadeOnDelete();

            // Ciągła numeracja w ramach roku i miesiąca (zero luk!)
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->unsignedInteger('sequence_number');
            $table->string('number', 50)->unique(); // np. FV/2026/11/00001

            // Zamrożone dane nabywcy (z uwzględnieniem B2B / NIP)
            $table->string('buyer_name');
            $table->string('buyer_nip', 30)->nullable();
            $table->string('buyer_address');
            $table->string('buyer_city', 100);
            $table->string('buyer_zip', 20);

            // Zamrożone kwoty z VatCalculator::summarizeByRates (w groszach)
            $table->unsignedInteger('total_net');
            $table->unsignedInteger('total_vat');
            $table->unsignedInteger('total_gross');
            $table->json('vat_breakdown'); // Rozbicie na stawki (by_rate)

            $table->date('issued_at');
            $table->date('sale_date');
            $table->timestamps();

            $table->unique(['year', 'month', 'sequence_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_invoices');
    }
};
```

## Model ShopInvoice (app/Models/Shop/ShopInvoice.php)

```php
<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopInvoice extends Model
{
    protected $fillable = [
        'order_id',
        'year',
        'month',
        'sequence_number',
        'number',
        'buyer_name',
        'buyer_nip',
        'buyer_address',
        'buyer_city',
        'buyer_zip',
        'total_net',
        'total_vat',
        'total_gross',
        'vat_breakdown',
        'issued_at',
        'sale_date',
    ];

    protected $casts = [
        'year'            => 'integer',
        'month'           => 'integer',
        'sequence_number' => 'integer',
        'total_net'       => 'integer',
        'total_vat'       => 'integer',
        'total_gross'     => 'integer',
        'vat_breakdown'   => 'array',
        'issued_at'       => 'date',
        'sale_date'       => 'date',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }
}
```

### Dodaj też relację invoice() w modelu ShopOrder:

```php
public function invoice(): \Illuminate\Database\Eloquent\Relations\HasOne
{
    return $this->hasOne(ShopInvoice::class, 'order_id');
}
```

## Serwis generowania faktury (app/Services/Shop/InvoicePdfService.php)

```php
<?php

namespace App\Services\Shop;

use App\Models\Shop\ShopInvoice;
use App\Models\Shop\ShopOrder;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfInstance;
use Illuminate\Support\Facades\DB;

class InvoiceService
{
    /**
     * Wystawia fakturę w bazie (lub zwraca już istniejącą dla tego zamówienia).
     * Wywołuj w momencie opłacenia zamówienia (np. w webhooku płatności).
     */
    public function issueForOrder(ShopOrder $order): ShopInvoice
    {
        if ($order->invoice) {
            return $order->invoice;
        }

        return DB::transaction(function () use ($order) {
            // Ponowne sprawdzenie wewnątrz transakcji (ochrona przed podwójnym webhookiem)
            $existing = ShopInvoice::where('order_id', $order->id)->first();
            if ($existing) {
                return $existing;
            }

            $order->loadMissing('items');

            $now = now();
            $year = (int) $now->format('Y');
            $month = (int) $now->format('m');

            // Blokujemy ostatnią fakturę z bieżącego miesiąca, aby nadać kolejny numer bez luk
            $lastSequence = ShopInvoice::where('year', $year)
                ->where('month', $month)
                ->lockForUpdate()
                ->max('sequence_number') ?? 0;

            $nextSequence = $lastSequence + 1;
            $invoiceNumber = sprintf('FV/%d/%02d/%05d', $year, $month, $nextSequence);

            // Liczymy VAT przez VatCalculator
            $lines = $order->items->map(fn ($item) => [
                'gross' => $item->total,
                'rate'  => $item->tax_rate,
            ])->toArray();

            if (($order->shipping_amount ?? 0) > 0) {
                $lines[] = [
                    'gross' => $order->shipping_amount,
                    'rate'  => $order->shipping_vat_rate ?? 2300,
                ];
            }

            $vatSummary = VatCalculator::summarizeByRates($lines);

            return ShopInvoice::create([
                'order_id'        => $order->id,
                'year'            => $year,
                'month'           => $month,
                'sequence_number' => $nextSequence,
                'number'          => $invoiceNumber,
                'buyer_name'      => $order->company_name ?? $order->customer_name,
                'buyer_nip'       => $order->company_nip ?? null,
                'buyer_address'   => $order->shipping_address,
                'buyer_city'      => $order->shipping_city,
                'buyer_zip'       => $order->shipping_zip,
                'total_net'       => $vatSummary['total_net'],
                'total_vat'       => $vatSummary['total_vat'],
                'total_gross'     => $vatSummary['total_gross'],
                'vat_breakdown'   => $vatSummary['by_rate'],
                'issued_at'       => $now->toDateString(),
                'sale_date'       => $order->created_at->toDateString(),
            ]);
        });
    }

    /**
     * Generuje plik PDF na podstawie zapisanej w bazie faktury.
     */
    public function generatePdf(ShopInvoice $invoice): DomPdfInstance
    {
        $invoice->loadMissing('order.items');

        return Pdf::loadView('shop.pdf.invoice', [
            'invoice' => $invoice,
            'order'   => $invoice->order,
            'seller'  => [
                'name'    => 'Twoja Firma Sp. z o.o.',
                'address' => 'ul. Przykładowa 12, 00-001 Warszawa',
                'nip'     => '123-456-78-90',
                'bank'    => 'PL 12 3456 7890 1234 5678 9012 3456',
            ],
        ])->setPaper('a4', 'portrait');
    }
}
```

## Serwis generowania faktury (app/Services/Shop/InvoicePdfSlimService.php)

```php
<?php

namespace App\Services\Shop;

use App\Models\Shop\ShopOrder;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfInstance;

class InvoicePdfSlimService
{
    public function generate(ShopOrder $order): DomPdfInstance
    {
        $order->loadMissing('items');

        // Przygotowujemy pozycje do podsumowania VAT (korzystając z Twojego VatCalculator)
        $lines = $order->items->map(fn ($item) => [
            'gross' => $item->total,
            'rate'  => $item->tax_rate,
        ])->toArray();

        if (($order->shipping_cost ?? 0) > 0) {
            $lines[] = [
                'gross' => $order->shipping_cost,
                'rate'  => 2300,
            ];
        }

        $vatSummary = VatCalculator::summarizeByRates($lines);

        // Generujemy numer faktury (w docelowej wersji warto zapisywać go w osobnej tabeli `invoices`)
        $invoiceNumber = sprintf('FV/%s/%05d', $order->created_at->format('Y/m'), $order->id);

        return Pdf::loadView('shop.pdf.invoice', [
            'order'         => $order,
            'vatSummary'    => $vatSummary,
            'invoiceNumber' => $invoiceNumber,
            'seller'        => [
                'name'    => 'Twoja Firma Sp. z o.o.',
                'address' => 'ul. Przykładowa 12, 00-001 Warszawa',
                'nip'     => '123-456-78-90',
                'bank'    => 'PL 12 3456 7890 1234 5678 9012 3456',
            ],
        ])->setPaper('a4', 'portrait');
    }
}
```

## Szablon faktury Blade (resources/views/shop/pdf/invoice.blade.php)

Kluczowe w DomPDF jest ustawienie czcionki DejaVu Sans oraz meta tagu charset=utf-8 — dzięki temu polskie znaki (ą, ć, ę, ł, ń, ó, ś, ź, ż) zawsze renderują się poprawnie bez "krzaczków".

```php
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Faktura {{ $invoice->number }}</title>
    <style>
        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 11px;
            color: #222;
            line-height: 1.4;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-table td {
            vertical-align: top;
        }
        .title {
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 5px;
        }
        .parties-table {
            margin-top: 25px;
            margin-bottom: 25px;
        }
        .parties-table td {
            width: 48%;
            vertical-align: top;
            padding: 10px;
            background: #f8f9fa;
            border: 1px solid #e2e8f0;
        }
        .items-table th, .items-table td {
            border: 1px solid #cbd5e1;
            padding: 6px 8px;
        }
        .items-table th {
            background-color: #f1f5f9;
            font-weight: bold;
            text-align: left;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .summary-wrapper {
            margin-top: 20px;
            width: 55%;
            margin-left: auto;
        }
        .total-box {
            margin-top: 20px;
            padding: 12px;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            text-align: right;
            font-size: 14px;
            font-weight: bold;
        }
        .footer {
            margin-top: 40px;
            font-size: 9px;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>
<body>

    {{-- Nagłówek faktury (dane z modelu ShopInvoice) --}}
    <table class="header-table">
        <tr>
            <td>
                <div class="title">FAKTURA VAT {{ $invoice->number }}</div>
                <div>Data wystawienia: <strong>{{ $invoice->issued_at->format('d.m.Y') }}</strong></div>
                <div>Data sprzedaży: <strong>{{ $invoice->sale_date->format('d.m.Y') }}</strong></div>
                <div>Zamówienie nr: <strong>#{{ $order->id }}</strong></div>
            </td>
            <td class="text-right">
                <div>Metoda płatności: <strong>{{ strtoupper($order->payment_method) }}</strong></div>
                <div>Status płatności: <strong>{{ $order->status === 'paid' ? 'Opłacono' : 'Oczekuje na płatność' }}</strong></div>
            </td>
        </tr>
    </table>

    {{-- Sprzedawca i Nabywca (zamrożone dane nabywcy z ShopInvoice + opcjonalny NIP) --}}
    <table class="parties-table">
        <tr>
            <td>
                <strong>SPRZEDAWCA:</strong><br>
                {{ $seller['name'] }}<br>
                {{ $seller['address'] }}<br>
                NIP: {{ $seller['nip'] }}<br>
                Konto: {{ $seller['bank'] }}
            </td>
            <td style="width: 4%; background: none; border: none;"></td>
            <td>
                <strong>NABYWCA:</strong><br>
                {{ $invoice->buyer_name }}<br>
                {{ $invoice->buyer_address }}<br>
                {{ $invoice->buyer_zip }} {{ $invoice->buyer_city }}<br>
                @if($invoice->buyer_nip)
                    NIP: <strong>{{ $invoice->buyer_nip }}</strong><br>
                @endif
                E-mail: {{ $order->customer_email }}
            </td>
        </tr>
    </table>

    {{-- Pozycje faktury --}}
    <table class="items-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 5%;">Lp.</th>
                <th style="width: 43%;">Nazwa towaru / usługi</th>
                <th class="text-center" style="width: 8%;">Ilość</th>
                <th class="text-right" style="width: 14%;">Cena brutto</th>
                <th class="text-center" style="width: 10%;">VAT</th>
                <th class="text-right" style="width: 20%;">Wartość brutto</th>
            </tr>
        </thead>
        <tbody>
            @foreach($order->items as $index => $item)
                @php
                    $effectiveUnitGross = (int) round($item->total / $item->quantity);
                @endphp
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>
                        {{ $item->product_name }}
                        <br><small style="color: #64748b;">SKU: {{ $item->sku }}</small>
                    </td>
                    <td class="text-center">{{ $item->quantity }} szt.</td>
                    <td class="text-right">{{ number_format($effectiveUnitGross / 100, 2, ',', ' ') }} zł</td>
                    <td class="text-center">{{ \App\Services\Shop\VatCalculator::formatRate($item->tax_rate) }}</td>
                    <td class="text-right">{{ number_format($item->total / 100, 2, ',', ' ') }} zł</td>
                </tr>
            @endforeach

            @if(($order->shipping_cost ?? 0) > 0)
                <tr>
                    <td class="text-center">{{ $order->items->count() + 1 }}</td>
                    <td>Koszt dostawy</td>
                    <td class="text-center">1 szt.</td>
                    <td class="text-right">{{ number_format($order->shipping_cost / 100, 2, ',', ' ') }} zł</td>
                    <td class="text-center">23%</td>
                    <td class="text-right">{{ number_format($order->shipping_cost / 100, 2, ',', ' ') }} zł</td>
                </tr>
            @endif
        </tbody>
    </table>

    {{-- Podsumowanie według stawek VAT (zamrożone dane z $invoice->vat_breakdown) --}}
    <div class="summary-wrapper">
        <table class="items-table">
            <thead>
                <tr>
                    <th class="text-center">Stawka VAT</th>
                    <th class="text-right">Netto</th>
                    <th class="text-right">Kwota VAT</th>
                    <th class="text-right">Brutto</th>
                </tr>
            </thead>
            <tbody>
                @foreach($invoice->vat_breakdown as $row)
                    <tr>
                        <td class="text-center">{{ $row['rate_formatted'] }}</td>
                        <td class="text-right">{{ number_format($row['net'] / 100, 2, ',', ' ') }} zł</td>
                        <td class="text-right">{{ number_format($row['vat'] / 100, 2, ',', ' ') }} zł</td>
                        <td class="text-right">{{ number_format($row['gross'] / 100, 2, ',', ' ') }} zł</td>
                    </tr>
                @endforeach
                <tr style="font-weight: bold; background: #f8f9fa;">
                    <td class="text-center">RAZEM</td>
                    <td class="text-right">{{ number_format($invoice->total_net / 100, 2, ',', ' ') }} zł</td>
                    <td class="text-right">{{ number_format($invoice->total_vat / 100, 2, ',', ' ') }} zł</td>
                    <td class="text-right">{{ number_format($invoice->total_gross / 100, 2, ',', ' ') }} zł</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div class="total-box">
        Do zapłaty: {{ number_format($invoice->total_gross / 100, 2, ',', ' ') }} zł
    </div>

    <div class="footer">
        Dokument wygenerowany elektronicznie — nie wymaga podpisu ani pieczęci.
    </div>

</body>
</html>
```

## Jak tego używać w przepływie sklepu?

- Gdy bramka płatności potwierdzi wpłatę (np. Przelewy24 / Stripe webhook):

```php
$order->update(['status' => 'paid']);

// Wystawia fakturę w bazie z kolejnym wolnym numerem (np. FV/2026/11/00001)
$invoice = $invoiceService->issueForOrder($order);
```

- Gdy klient lub admin chce pobrać PDF:

```php
// Jeśli faktura nie była jeszcze wystawiona, issueForOrder ją utworzy; jeśli była — pobierze istniejącą
$invoice = $invoiceService->issueForOrder($order);
$pdf = $invoiceService->generatePdf($invoice);

return $pdf->download(str_replace('/', '-', $invoice->number) . '.pdf');
```

## Podpięcie w kontrolerze i wysłanie mailem

- Pobranie PDF przez użytkownika w przeglądarce:

```php
use App\Models\Shop\ShopOrder;
use App\Services\Shop\InvoiceService;

public function downloadInvoice(ShopOrder $order, InvoiceService $invoiceService)
{
    // Zabezpieczenie (tylko właściciel zamówienia lub admin)
    abort_unless($order->user_id === auth()->id(), 403);

    // Opcjonalnie: pozwól pobrać fakturę dopiero po opłaceniu zamówienia
    abort_unless($order->status === 'paid' || $order->invoice !== null, 403);

    // Pobiera istniejącą fakturę z bazy lub wystawia ją z kolejnym wolnym numerem
    $invoice = $invoiceService->issueForOrder($order);
    $pdf = $invoiceService->generatePdf($invoice);

    // Zamieniamy ukośniki w numerze faktury (np. FV/2026/11/00001 -> FV-2026-11-00001.pdf)
    $filename = str_replace('/', '-', $invoice->number) . '.pdf';

    return $pdf->download($filename); // lub ->stream($filename) do podglądu w karcie
}
```

- Dołączenie PDF do e-maila (w klasie Mailable):

```php
use App\Services\Shop\InvoiceService;
use Illuminate\Mail\Mailables\Attachment;

public function attachments(): array
{
    $invoiceService = app(InvoiceService::class);
    $invoice = $invoiceService->issueForOrder($this->order);
    $pdf = $invoiceService->generatePdf($invoice);

    $filename = str_replace('/', '-', $invoice->number) . '.pdf';

    return [
        Attachment::fromData(fn () => $pdf->output(),$filename)->withMime('application/pdf'),
    ];
}
```

## Walidacja nip

```php
<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidNip implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) && !is_numeric($value)) {
            $fail('Podany numer NIP jest nieprawidłowy.');
            return;
        }

        // Usuwamy spacje, myślniki oraz opcjonalny prefiks PL
        $nip = preg_replace('/[^A-Z0-9]/i', '', strtoupper((string) $value));
        $nip = preg_replace('/^PL/', '', $nip);

        // Polski NIP musi składać się dokładnie z 10 cyfr (i nie mogą to być same zera)
        if (!preg_match('/^\d{10}$/', $nip) || $nip === '0000000000') {
            $fail('Numer NIP musi składać się z 10 cyfr.');
            return;
        }

        $weights = array(6, 5, 7, 2, 3, 4, 5, 6, 7);
        $sum = 0;

        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $nip[$i] * $weights[$i];
        }

        $checksum = $sum % 11;

        // Jeśli reszta wynosi 10 lub nie zgadza się z 10. cyfrą, NIP jest błędny
        if ($checksum === 10 || $checksum !== (int) $nip[9]) {
            $fail('Podany numer NIP jest nieprawidłowy (błędna suma kontrolna).');
        }
    }
}
```

## Validacja Nip eu

```php
<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidNipEu implements ValidationRule
{
    /**
     * Oficjalne wzorce formatów VAT-UE dla krajów Unii Europejskiej (bez prefiksu kraju).
     */
    private const EU_VAT_PATTERNS = array(
        'AT' => '/^U\d{8}$/',
        'BE' => '/^[01]\d{9}$/',
        'BG' => '/^\d{9,10}$/',
        'CY' => '/^\d{8}[A-Z]$/',
        'CZ' => '/^\d{8,10}$/',
        'DE' => '/^\d{9}$/',
        'DK' => '/^\d{8}$/',
        'EE' => '/^\d{9}$/',
        'EL' => '/^\d{9}$/', // Grecja używa prefiksu EL
        'GR' => '/^\d{9}$/',
        'ES' => '/^[A-Z0-9]\d{7}[A-Z0-9]$/',
        'FI' => '/^\d{8}$/',
        'FR' => '/^[A-Z0-9]{2}\d{9}$/',
        'HR' => '/^\d{11}$/',
        'HU' => '/^\d{8}$/',
        'IE' => '/^\d[A-Z0-9+*]\d{5}[A-Z]{1,2}$/',
        'IT' => '/^\d{11}$/',
        'LT' => '/^(\d{9}|\d{12})$/',
        'LU' => '/^\d{8}$/',
        'LV' => '/^\d{11}$/',
        'MT' => '/^\d{8}$/',
        'NL' => '/^\d{9}B\d{2}$/',
        'PT' => '/^\d{9}$/',
        'RO' => '/^\d{2,10}$/',
        'SE' => '/^\d{12}$/',
        'SI' => '/^\d{8}$/',
        'SK' => '/^\d{10}$/',
    );

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) && !is_numeric($value)) {
            $fail('Podany numer NIP / VAT-UE jest nieprawidłowy.');
            return;
        }

        // Normalizacja: wielkie litery, usunięcie spacji, myślników i kropek
        $clean = preg_replace('/[^A-Z0-9]/i', '', strtoupper((string) $value));

        if (strlen($clean) < 4) {
            $fail('Podany numer NIP / VAT-UE jest za krótki.');
            return;
        }

        // Wyciągamy pierwsze 2 znaki, aby sprawdzić czy to prefiks kraju UE
        $prefix = substr($clean, 0, 2);

        // 1. Polski NIP (wpisany bez prefiksu lub z prefiksem PL)
        if ($prefix === 'PL' || ctype_digit($clean)) {
            $nip = $prefix === 'PL' ? substr($clean, 2) : $clean;

            if (!$this->isValidPolishNip($nip)) {
                $fail('Podany polski numer NIP jest nieprawidłowy (błędna długość lub suma kontrolna).');
            }

            return;
        }

        // 2. Zagraniczny numer VAT-UE (np. DE123456789, FRXX123456789)
        if (isset(self::EU_VAT_PATTERNS[$prefix])) {
            $numberWithoutPrefix = substr($clean, 2);

            if (!preg_match(self::EU_VAT_PATTERNS[$prefix], $numberWithoutPrefix)) {
                $fail("Podany numer VAT dla kraju {$prefix} ma nieprawidłowy format.");
            }

            return;
        }

        $fail('Nieprawidłowy numer NIP lub nieobsługiwany prefiks kraju VAT-UE.');
    }

    private function isValidPolishNip(string $nip): bool
    {
        if (!preg_match('/^\d{10}$/', $nip) || $nip === '0000000000') {
            return false;
        }

        $weights = array(6, 5, 7, 2, 3, 4, 5, 6, 7);
        $sum = 0;

        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $nip[$i] * $weights[$i];
        }

        $checksum = $sum % 11;
        $lastDigit = (int) substr($nip, 9, 1);

        return $checksum !== 10 && $checksum === $lastDigit;
    }
}
```
