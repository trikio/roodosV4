<?php

namespace Tests\Unit;

use App\Support\CarPriceEstimate;
use PHPUnit\Framework\TestCase;

class CarPriceEstimateTest extends TestCase
{
    /** 2019 cars losing 50 mil per 1.000 km, from 20 mil to 200 mil km. */
    private function ads(int $year = 2019): array
    {
        return array_map(
            fn ($i) => ['id' => $i, 'price' => 12000000 - $i * 10000 * 50, 'km' => $i * 10000, 'year' => $year],
            range(2, 20)
        );
    }

    public function test_compares_with_cars_of_similar_km_not_the_whole_model(): void
    {
        // At 100 mil km the twelve nearest cost 7 M (median); the model average is about 6,5 M.
        $cheap = CarPriceEstimate::rate($this->ads(), ['id' => 99, 'price' => 6000000, 'km' => 100000, 'year' => 2019]);
        $this->assertSame('good', $cheap['verdict']);
        $this->assertSame('Buen precio', $cheap['label']);
        $this->assertSame(12, $cheap['count']);

        $this->assertSame('fair', CarPriceEstimate::rate($this->ads(), ['price' => 7100000, 'km' => 100000, 'year' => 2019])['verdict']);
        $this->assertSame('high', CarPriceEstimate::rate($this->ads(), ['price' => 9000000, 'km' => 100000, 'year' => 2019])['verdict']);
    }

    public function test_only_cars_one_year_apart_count(): void
    {
        $this->assertNotNull(CarPriceEstimate::rate($this->ads(2020), ['price' => 7000000, 'km' => 100000, 'year' => 2019]));
        $this->assertNull(CarPriceEstimate::rate($this->ads(2022), ['price' => 7000000, 'km' => 100000, 'year' => 2019]));
    }

    public function test_no_verdict_without_enough_comparable_ads(): void
    {
        $few = array_slice($this->ads(), 0, 7);
        $copies = array_map(fn ($ad) => ['id' => $ad['id'] + 100] + $ad, $few);
        // The same car on several sites counts once: still 7.
        $this->assertNull(CarPriceEstimate::rate(array_merge($few, $copies), ['price' => 9000000, 'km' => 50000, 'year' => 2019]));
    }

    public function test_no_verdict_for_junk_or_cars_outside_the_km_range(): void
    {
        $this->assertNull(CarPriceEstimate::rate($this->ads(), ['price' => 250, 'km' => 100000, 'year' => 2019]));       // UF
        $this->assertNull(CarPriceEstimate::rate($this->ads(), ['price' => 7000000, 'km' => 0, 'year' => 2019]));        // sin km
        $this->assertNull(CarPriceEstimate::rate($this->ads(), ['price' => 3000000, 'km' => 450000, 'year' => 2019]));   // más allá de todos
    }

    public function test_the_car_itself_is_not_its_own_comparison(): void
    {
        $ads = array_slice($this->ads(), 0, 8);
        $car = $ads[0];
        $this->assertNull(CarPriceEstimate::rate($ads, $car));
    }
}
