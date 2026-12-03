<?php

namespace KomaEngine\PremiumChapters;

/**
 * The currencies a site may sell in, with their decimal places. Prices are
 * stored in minor units (cents, or whole yen), as Stripe takes them. The
 * list leaves out currencies Stripe handles specially (such as HUF, ISK,
 * and TWD), so every price here is charged exactly as entered.
 */
final class Currencies
{
    /** @var array<string, array{0: string, 1: int}> code => [name, decimal places] */
    private const ALL = [
        'aud' => ['Australian dollar', 2],
        'brl' => ['Brazilian real', 2],
        'cad' => ['Canadian dollar', 2],
        'chf' => ['Swiss franc', 2],
        'czk' => ['Czech koruna', 2],
        'dkk' => ['Danish krone', 2],
        'eur' => ['Euro', 2],
        'gbp' => ['Pound sterling', 2],
        'hkd' => ['Hong Kong dollar', 2],
        'inr' => ['Indian rupee', 2],
        'jpy' => ['Japanese yen', 0],
        'krw' => ['South Korean won', 0],
        'mxn' => ['Mexican peso', 2],
        'myr' => ['Malaysian ringgit', 2],
        'nok' => ['Norwegian krone', 2],
        'nzd' => ['New Zealand dollar', 2],
        'php' => ['Philippine peso', 2],
        'pln' => ['Polish złoty', 2],
        'sek' => ['Swedish krona', 2],
        'sgd' => ['Singapore dollar', 2],
        'thb' => ['Thai baht', 2],
        'usd' => ['US dollar', 2],
    ];

    /** @return array<string, string> code => "USD — US dollar" */
    public static function options(): array
    {
        $options = [];

        foreach (self::ALL as $code => [$name]) {
            $options[$code] = strtoupper($code).' — '.$name;
        }

        return $options;
    }

    public static function has(?string $code): bool
    {
        return $code !== null && isset(self::ALL[$code]);
    }

    public static function decimals(string $code): int
    {
        return self::ALL[$code][1];
    }

    /**
     * An amount typed by staff ("4.99", "500") in minor units, or null when
     * it is not a plain amount with at most the currency's decimal places.
     * Strings only: a float would round.
     */
    public static function toMinor(string $amount, string $code): ?int
    {
        $decimals = self::decimals($code);
        $pattern = $decimals === 0 ? '/^(\d{1,8})$/' : '/^(\d{1,6})(?:\.(\d{1,'.$decimals.'}))?$/';

        if (preg_match($pattern, trim($amount), $parts) !== 1) {
            return null;
        }

        return (int) ($parts[1].str_pad($parts[2] ?? '', $decimals, '0'));
    }

    /** Minor units as staff type them: 499 USD → "4.99". */
    public static function toAmount(int $minor, string $code): string
    {
        $decimals = self::decimals($code);

        if ($decimals === 0) {
            return (string) $minor;
        }

        $digits = str_pad((string) $minor, $decimals + 1, '0', STR_PAD_LEFT);

        return substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals);
    }

    /** Minor units for display: 499 USD → "USD 4.99". */
    public static function format(int $minor, string $code): string
    {
        return strtoupper($code).' '.self::toAmount($minor, $code);
    }
}
