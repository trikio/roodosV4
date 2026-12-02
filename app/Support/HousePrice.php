<?php

namespace App\Support;

/**
 * The price a house is listed at. Most sales in Peru are listed in dollars: the index keeps `price` in
 * soles (to filter and sort with the rest) and the dollar price in `price_original`/`currency`, which
 * is what the visitor sees, with the soles as a reference.
 */
final class HousePrice
{
    private const SYMBOLS = ['USD' => 'US$'];

    /** @return array{main: string, local: ?string} */
    public static function shown(int $price, string $currency, int $priceOriginal, string $localSymbol): array
    {
        $local = $localSymbol . ' ' . number_format($price, 0, ',', '.');
        $symbol = self::SYMBOLS[strtoupper($currency)] ?? null;
        if ($symbol === null || $priceOriginal <= 0) {
            return ['main' => $local, 'local' => null];
        }

        return ['main' => $symbol . ' ' . number_format($priceOriginal, 0, ',', '.'), 'local' => '≈ ' . $local];
    }
}
