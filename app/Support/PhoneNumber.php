<?php

namespace App\Support;

final class PhoneNumber
{
    public static function lookupVariants(string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $international = str_starts_with($digits, '0') && \strlen($digits) === 10
            ? '233'.substr($digits, 1)
            : $digits;
        $local = str_starts_with($digits, '233') && \strlen($digits) === 12
            ? '0'.substr($digits, 3)
            : $digits;

        return array_values(array_unique([
            $phone,
            $digits,
            $international,
            $local,
            '+'.$international,
        ]));
    }
}
