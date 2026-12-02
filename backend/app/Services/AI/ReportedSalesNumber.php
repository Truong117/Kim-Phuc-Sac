<?php

namespace App\Services\AI;

/** Fixed-point arithmetic only. No floating-point money or inferred unit conversions. */
final class ReportedSalesNumber
{
    public const LIMIT = 9000000000000000;

    public static function parse(string $number, int $scale): ?int
    {
        $number = trim($number);
        if (! preg_match('/^\d+(?:[.,]\d+)*$/D', $number) || strlen($number) > 30) {
            return null;
        }
        if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,6})?$/D', $number)) {
            $number = str_replace('.', '', $number);
        } elseif (preg_match('/^\d{1,3}(?:,\d{3}){2,}$/D', $number)) {
            $number = str_replace(',', '', $number);
        } elseif (preg_match('/^\d+,\d{3}$/D', $number)) {
            // 1,000 can mean one or one thousand: require the report to clarify it.
            return null;
        }
        $number = str_replace(',', '.', $number);
        if (! preg_match('/^(\d+)(?:\.(\d{1,6}))?$/D', $number, $m)) {
            return null;
        }
        $whole = ltrim($m[1], '0');
        if (strlen($whole) > 16 || (int) $whole > intdiv(self::LIMIT, $scale)) {
            return null;
        }
        $fraction = $m[2] ?? '';
        $denominator = 10 ** strlen($fraction);
        $numerator = (int) $fraction * $scale;
        if ($numerator % $denominator !== 0) {
            return null;
        }
        $value = (int) $whole * $scale + intdiv($numerator, $denominator);

        return $value <= self::LIMIT ? $value : null;
    }

    public static function value(int $value, int $scale = 1): string
    {
        if ($scale === 1) {
            return (string) $value;
        }
        $fraction = rtrim(str_pad((string) ($value % $scale), strlen((string) $scale) - 1, '0', STR_PAD_LEFT), '0');

        return intdiv($value, $scale).($fraction === '' ? '' : '.'.$fraction);
    }
}
