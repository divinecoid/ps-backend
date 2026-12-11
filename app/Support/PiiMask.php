<?php

namespace App\Support;

/** Deterministic masking of customer data for the mirror (test) app. */
class PiiMask
{
    /** "Budi Santoso" -> "B*** S***" */
    public static function name(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }

        return collect(preg_split('/\s+/u', trim($value)))
            ->map(fn ($w) => mb_substr($w, 0, 1) . '***')
            ->implode(' ');
    }

    /** "081234567890" -> "*********890" (last 3 digits kept) */
    public static function phone(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }

        $digits = preg_replace('/\D/', '', $value);

        return str_repeat('*', max(0, strlen($digits) - 3)) . substr($digits, -3);
    }

    /** Keeps only the last two comma-separated parts (city/province); street and name are dropped. */
    public static function address(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));

        return '***' . (count($parts) > 1 ? ', ' . implode(', ', array_slice($parts, -2)) : '');
    }
}
