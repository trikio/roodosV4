<?php

namespace Tests\Unit;

use App\Support\HousePrice;
use PHPUnit\Framework\TestCase;

class HousePriceTest extends TestCase
{
    public function test_dollar_listings_show_dollars_and_the_local_price_as_reference(): void
    {
        $this->assertSame(['main' => 'US$ 698.000', 'local' => '≈ S/ 2.433.416'], HousePrice::shown(2433416, 'USD', 698000, 'S/'));
    }

    public function test_local_currency_listings_show_only_the_local_price(): void
    {
        $this->assertSame(['main' => 'S/ 963.300', 'local' => null], HousePrice::shown(963300, '', 0, 'S/'));
        // Without the original price there is nothing else to show.
        $this->assertSame(['main' => '$ 4.000.000', 'local' => null], HousePrice::shown(4000000, 'USD', 0, '$'));
    }
}
