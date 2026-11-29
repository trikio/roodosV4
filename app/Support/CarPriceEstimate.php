<?php

namespace App\Support;

/**
 * Whether an ad is cheap or dear for what it is: its price against the median of the same model's
 * ads of about the same year (±1) and the nearest km. The plain average of the model ignored the
 * km, so every high-km car looked like a bargain.
 */
final class CarPriceEstimate
{
    /** Ads compared with; fewer says nothing. */
    public const NEIGHBOURS = 12;
    public const MIN_NEIGHBOURS = 8;
    public const YEAR_SPAN = 1;
    /** Below or above the typical price by this much (0.1 = 10 %). */
    public const MARGIN = 0.1;

    public const VERDICTS = [
        'good' => 'Buen precio',
        'fair' => 'Precio normal',
        'high' => 'Precio alto',
    ];

    /**
     * @param array<int, array{id?: int, price: int, km: int, year: int}> $points ads of the car's model
     * @param array{id?: int, price: int, km: int, year: int} $car
     * @return array{verdict: string, label: string, typical: int, diff: float, count: int}|null
     */
    public static function rate(array $points, array $car): ?array
    {
        $price = (int) ($car['price'] ?? 0);
        $km = (int) ($car['km'] ?? 0);
        $year = (int) ($car['year'] ?? 0);
        $id = (int) ($car['id'] ?? 0);
        if ($price <= 0 || !self::plausible($km, $year)) {
            return null;
        }

        $similar = [];
        foreach ($points as $point) {
            $pYear = (int) ($point['year'] ?? 0);
            $pKm = (int) ($point['km'] ?? 0);
            $pPrice = (int) ($point['price'] ?? 0);
            if ($pPrice <= 0 || abs($pYear - $year) > self::YEAR_SPAN || !self::plausible($pKm, $pYear)
                || ($id > 0 && (int) ($point['id'] ?? 0) === $id)) {
                continue;
            }
            // The same car listed on several sites counts once.
            $similar["{$pYear}|{$pKm}|{$pPrice}"] ??= ['price' => $pPrice, 'km' => $pKm];
        }
        if (count($similar) < self::MIN_NEIGHBOURS) {
            return null;
        }

        usort($similar, fn ($a, $b) => abs($a['km'] - $km) <=> abs($b['km'] - $km));
        $near = array_slice($similar, 0, self::NEIGHBOURS);
        // The car's km has to sit among them: the twelve "nearest" to a 300 mil km car may all have 90 mil.
        $kms = array_column($near, 'km');
        if ($km < min($kms) * 0.8 || $km > max($kms) * 1.25) {
            return null;
        }

        $typical = self::median(array_column($near, 'price'));
        // Another currency (UF in Chile) or a typo: no verdict instead of a wrong one.
        if ($typical <= 0 || $price < $typical / 3 || $price > $typical * 3) {
            return null;
        }

        $diff = ($price - $typical) / $typical;
        $verdict = match (true) {
            $diff <= -self::MARGIN => 'good',
            $diff >= self::MARGIN => 'high',
            default => 'fair',
        };

        return [
            'verdict' => $verdict,
            'label' => self::VERDICTS[$verdict],
            'typical' => $typical,
            'diff' => round($diff, 3),
            'count' => count($near),
        ];
    }

    /** Same junk filter as the chart: no km, absurd km, or an old car with almost none. */
    private static function plausible(int $km, int $year): bool
    {
        if ($km < 100 || $km > 600000 || $year < 1950) {
            return false;
        }

        return !($km < CarPriceChart::OLD_CAR_MIN_KM && $year <= (int) date('Y') - CarPriceChart::OLD_CAR_YEARS);
    }

    private static function median(array $values): int
    {
        sort($values);
        $n = count($values);
        if ($n === 0) {
            return 0;
        }

        return (int) round($n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
    }
}
