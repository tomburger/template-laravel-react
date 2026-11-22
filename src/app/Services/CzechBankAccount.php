<?php

namespace App\Services;

class CzechBankAccount
{
    public static function isValid(string $account): bool
    {
        if (!preg_match('/^(?:(\d{1,6})-)?(\d{1,10})$/D', $account, $parts)) {
            return false;
        }

        $prefix = str_pad($parts[1] ?? '', 6, '0', STR_PAD_LEFT);
        $number = str_pad($parts[2], 10, '0', STR_PAD_LEFT);

        return $number !== '0000000000'
            && self::hasValidChecksum($prefix, [10, 5, 8, 4, 2, 1])
            && self::hasValidChecksum($number, [6, 3, 7, 9, 10, 5, 8, 4, 2, 1]);
    }

    private static function hasValidChecksum(string $digits, array $weights): bool
    {
        $sum = 0;
        foreach ($weights as $index => $weight) {
            $sum += (int) $digits[$index] * $weight;
        }

        return $sum % 11 === 0;
    }
}
