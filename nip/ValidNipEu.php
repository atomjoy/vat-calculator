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
