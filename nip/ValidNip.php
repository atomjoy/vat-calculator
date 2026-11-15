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
