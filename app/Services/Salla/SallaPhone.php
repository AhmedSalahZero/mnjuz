<?php

namespace App\Services\Salla;

use App\Services\PhoneService;

/** أرقام سلة: عدد ومعه mobile_code، أو نص دولي بـ + أو بدونها. */
final class SallaPhone
{
    public static function e164(mixed $number, mixed $code = null): ?string
    {
        $number = trim((string) $number);
        if ($number === '' || $number === '0') {
            return null;
        }

        $code = preg_replace('/\D/', '', (string) $code);
        if ($code !== '' && !str_starts_with($number, '+') && !str_starts_with($number, '00')) {
            $national = PhoneService::toE164('+' . $code . ltrim(preg_replace('/\D/', '', $number), '0'));
            if ($national !== null) {
                return $national;
            }
        }

        return PhoneService::toE164($number);
    }

    public static function ofCustomer(array $customer): ?string
    {
        return self::e164($customer['mobile'] ?? null, $customer['mobile_code'] ?? null);
    }
}
