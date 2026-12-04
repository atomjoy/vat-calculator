<?php

namespace App\Services;

use App\Models\Setting;

class CurrencyConverter
{
	private const RATES = [
		'PLN' => 1.00,
		'EUR' => 4.30,
		'USD' => 4.00,
		'GBP' => 5.10,
	];

	// To liczy sumę dla danej waluty nie dla PLN (można zmienić nazwę)!!!
	public static function sumToPln(iterable $donations): float
	{
		$total = 0.0;

		foreach ($donations as $donation) {
			$total += self::toPln((float) $donation->amount, (string) $donation->currency);
		}

		return round($total, 2);
	}

	// To liczy sumę dla danej waluty nie dla PLN (można zmienić nazwę)!!!
	public static function toPln(float $amount, string $currency): float
	{
		$from = strtoupper(trim($currency));
		$to = strtoupper(trim((string) Setting::get('widget_currency', 'PLN')));

		if ($from === $to) {
			return round($amount, 2);
		}

		$fromRate = self::RATES[$from] ?? 1.0;
		$toRate = self::RATES[$to] ?? 1.0;

		return round(($amount * $fromRate) / $toRate, 2);
	}

	/**
	 * Convert a decimal amount (e.g. "49.99" or "49,99") to integer cents using BCMath.
	 *
	 * @param string|int|float $amount
	 * @return int
	 */
	public static function toCents(string|int|float $amount): int
	{
		$normalized = str_replace(',', '.', trim((string) $amount));

		return (int) bcmul($normalized, '100', 0);
	}

	/**
	 * Convert a int amount to decimal.
	 *
	 * @param string|int $amount
	 * @return string
	 */
	public static function toDecimal(string|int $amount): string
	{
		return bcdiv((string) $amount, '100', 2);
	}
}
