<?php

namespace App\Utils;

use InvalidArgumentException;

final class DeliveryPhoneNumber
{
    public static function normalize(string $phone, ?string $countryCode = null): array
    {
        $raw = trim($phone);
        if ($raw === '' || preg_match('/[^0-9+()\s.\-]/', $raw)) {
            throw new InvalidArgumentException('Enter a valid phone number.');
        }
        $digits = preg_replace('/\D+/', '', $raw);
        $country = preg_replace('/\D+/', '', (string) $countryCode);
        if (str_starts_with($country, '00')) {
            $country = substr($country, 2);
        }
        if ($country === '' && ((strlen($digits) === 12 && str_starts_with($digits, '255'))
            || (strlen($digits) === 14 && str_starts_with($digits, '00255')))) {
            $country = '255';
        }
        if ($country === '255') {
            if (strlen($digits) === 14 && str_starts_with($digits, '00255')) {
                $digits = substr($digits, 2);
            }
            if (strlen($digits) === 12 && str_starts_with($digits, '255')) {
                $digits = substr($digits, 3);
            } elseif (strlen($digits) === 10 && str_starts_with($digits, '0')) {
                $digits = substr($digits, 1);
            }
            if (!preg_match('/^[1-9][0-9]{8}$/', $digits)) {
                throw new InvalidArgumentException('Enter a Tanzanian number as 697000001, 0697000001 or 255697000001.');
            }
            return [
                'phone' => $digits,
                'country_code' => '+255',
                'country_candidates' => ['255', '+255'],
                'phone_candidates' => array_values(array_unique([
                    $digits, '0' . $digits, '255' . $digits,
                    '+255' . $digits, '00255' . $digits, $raw,
                ])),
                'international' => '+255' . $digits,
            ];
        }

        // Preserve other countries' stored phone representation.
        $international = (str_starts_with($raw, '+') || str_starts_with($raw, '00'))
            ? '+' . (str_starts_with($digits, '00') ? substr($digits, 2) : $digits)
            : '+' . $country . $digits;
        return [
            'phone' => $raw,
            'country_code' => $country === '' ? '' : '+' . $country,
            'country_candidates' => $country === '' ? [] : [$country, '+' . $country],
            'phone_candidates' => array_values(array_unique([$raw, $digits])),
            'international' => $international,
        ];
    }
}
