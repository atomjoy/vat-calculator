<?php

namespace App\Services;

use App\Models\Donation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class CurrencyConverterNBP
{
	private const FALLBACK_RATES = [
		'EUR' => 4.30,
		'USD' => 4.00,
		'GBP' => 5.10,
	];

	/**
	 * Sumuje dowolną kolekcję lub tablicę dotacji, przeliczając każdą na PLN.
	 *
	 * @param iterable<Donation> $donations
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

		if ($currency === 'PLN') {
			return round($amount, 2);
		}

		$rate = self::getRate($currency);

		return round($amount * $rate, 2);
	}

	private static function getRate(string $currency): float
	{
		$cacheKey = "nbp_rate_{$currency}";

		if (Cache::has($cacheKey)) {
			return (float) Cache::get($cacheKey);
		}

		try {
			$response = Http::timeout(3)
				->get("https://api.nbp.pl/api/exchangerates/rates/a/{$currency}?format=json");

			if ($response->successful() && $rate = $response->json('rates.0.mid')) {
				Cache::put($cacheKey, (float) $rate, now()->addHours(6));
				return (float) $rate;
			}
		} catch (Throwable) {
			// Ignoruje błąd sieciowy i schodzimy do wartości awaryjnej
		}

		$fallback = self::FALLBACK_RATES[$currency] ?? 1.0;

		Cache::put($cacheKey, $fallback, now()->addMinutes(15));

		return $fallback;
	}
}
