<?php

namespace App\Services;

class CurrencyConverterPLN
{
	private const RATES = [
		'PLN' => 1.00,
		'EUR' => 4.30,
		'USD' => 4.00,
		'GBP' => 5.30,
	];

	/**
	 * Sumuje dowolną kolekcję lub tablicę dotacji, przeliczając każdą na PLN.
	 *
	 * @param iterable<Object> $donations
	 * $grouped = Donation::where('status', 'paid')->selectRaw('currency, SUM(amount) as amount')->groupBy('currency')->get();
	 */
	public static function sumToPln(iterable $donations): float
	{
		$total = 0.0;

		foreach ($donations as $donation) {
			$total += self::toPln((float) $donation->amount, (string) $donation->currency);
		}

		return round($total, 2);
	}

	public static function toPln(float $amount, string $currency): float
	{
		$currency = strtoupper(trim($currency));

		$rate = self::RATES[$currency] ?? 1.0;

		return round($amount * $rate, 2);
	}
}
