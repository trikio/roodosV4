<?php

namespace Tests\Feature;

use App\Services\ManticoreSearchService;
use Mockery;
use Tests\TestCase;

class CarsRoutesTest extends TestCase
{
    private function emptySearchResult(int $total = 0): array
    {
        return [
            'items' => [],
            'info' => [['Variable_name' => 'total_found', 'Value' => (string) $total]],
            'make' => [], 'model' => [], 'state' => [], 'city' => [],
            'fuel' => [], 'transmission' => [], 'body' => [],
        ];
    }

    private function mockManticore(): Mockery\MockInterface
    {
        $mock = Mockery::mock(ManticoreSearchService::class);
        $mock->shouldReceive('similarCarLandings')->andReturn([])->byDefault();
        $mock->shouldReceive('carMatchSample')->andReturn(null)->byDefault();
        $mock->shouldReceive('carLandingTitles')->andReturn([])->byDefault();
        $this->app->instance(ManticoreSearchService::class, $mock);

        return $mock;
    }

    public function test_www_redirects_to_autos_keeping_path_and_query(): void
    {
        $this->get('http://www.roodos.cl/toyota?page=2')
            ->assertStatus(301)
            ->assertRedirect('https://autos.roodos.cl/toyota?page=2');
    }

    public function test_cars_home_queries_country_index(): void
    {
        $manticore = $this->mockManticore();
        $manticore->shouldReceive('carSearch')
            ->once()
            ->with('car_cl', ['page' => 1])
            ->andReturn($this->emptySearchResult(1234));
        $manticore->shouldReceive('existingCarLandingSlugs')->andReturn([]);

        $this->get('http://autos.roodos.cl/')->assertOk();
    }

    public function test_home_links_go_straight_to_existing_landings(): void
    {
        $manticore = $this->mockManticore();
        $manticore->shouldReceive('carSearch')->andReturn($this->emptySearchResult());
        $manticore->shouldReceive('existingCarLandingSlugs')
            ->with('cl', Mockery::on(fn ($slugs) => in_array('autos-vina-del-mar', $slugs, true)))
            ->andReturn(['autos-honda-usados', 'autos-toyota-corolla-usados', 'autos-vina-del-mar', 'autos-usados-valparaiso']);

        $this->get('http://autos.roodos.cl/')
            ->assertOk()
            ->assertSee('href="http://autos.roodos.cl/autos-honda-usados"', false)
            ->assertSee('href="http://autos.roodos.cl/autos-toyota-corolla-usados"', false)
            ->assertSee('href="http://autos.roodos.cl/autos-vina-del-mar"', false)
            ->assertSee('href="http://autos.roodos.cl/autos-usados-valparaiso"', false)
            // No landing for this make: its make page, never a URL that redirects.
            ->assertSee('href="http://autos.roodos.cl/marca/audi"', false)
            ->assertDontSee('href="/honda"', false)
            // Cities without a landing are not linked.
            ->assertDontSee('autos-santiago', false);
    }

    public function test_old_index_html_urls_redirect_to_the_landing(): void
    {
        $this->get('http://autos.roodos.pe/venta-autos-usados-toyota-tercel-trujillo/index.html')
            ->assertStatus(301)
            ->assertRedirect('http://autos.roodos.pe/venta-autos-usados-toyota-tercel-trujillo');
    }

    public function test_robots_declares_the_country_sitemap(): void
    {
        $this->get('http://autos.roodos.pe/robots.txt')
            ->assertOk()
            ->assertSee('Sitemap: https://autos.roodos.pe/sitemap.xml');
    }

    public function test_search_passes_raw_query_to_service(): void
    {
        $this->mockManticore()
            ->shouldReceive('carSearch')
            ->once()
            ->withArgs(fn ($index, $options) => $index === 'car_cl' && $options['q'] === 'toyota "corolla')
            ->andReturn($this->emptySearchResult());

        $this->get('http://autos.roodos.cl/search?q=' . urlencode('toyota "corolla'))->assertOk();
    }

    public function test_pages_beyond_the_cap_return_410_without_searching(): void
    {
        $this->mockManticore()->shouldNotReceive('carSearch');

        $this->get('http://autos.roodos.cl/search?q=toyota&page=51')->assertStatus(410);
    }

    public function test_pagination_does_not_link_beyond_the_cap(): void
    {
        $this->mockManticore()->shouldReceive('carSearch')->andReturn($this->emptySearchResult(24 * 400));

        $this->get('http://autos.roodos.cl/search?q=toyota&page=50')
            ->assertOk()
            ->assertSee('9600', false)
            ->assertSee('page=49', false)
            ->assertDontSee('page=51', false)
            ->assertDontSee('page=400', false);
    }

    public function test_robots_slows_down_ai_and_seo_bots_but_not_everyone(): void
    {
        $body = $this->get('http://autos.roodos.cl/robots.txt')->assertOk()->getContent();
        $this->assertStringStartsWith("User-agent: *\nDisallow:\n", $body);
        $this->assertStringContainsString("User-agent: ClaudeBot\n", $body);
        $this->assertStringContainsString("User-agent: MJ12bot\nCrawl-delay: 5\nDisallow:\n", $body);
        $this->assertStringNotContainsString('Googlebot', $body);

        $this->get('http://casas.roodos.mx/robots.txt')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('User-agent: GPTBot');
    }

    public function test_search_queues_mixpanel_search_event(): void
    {
        $this->mockManticore()->shouldReceive('carSearch')->andReturn($this->emptySearchResult(7));

        $this->get('http://autos.roodos.cl/search?q=toyota&min_year=2015')
            ->assertOk()
            ->assertSee('push([\'Search\', {"vertical":"autos","country":"cl","query":"toyota","results_count":7,"page":1,"order":null,"min_year":"2015"}]);', false)
            ->assertDontSee("'Landing Viewed'", false);
    }

    public function test_removed_landing_returns_410(): void
    {
        $this->mockManticore()
            ->shouldReceive('getLandingBySlug')
            ->with('cl', 'no-existe')
            ->andReturn(null);

        $this->get('http://autos.roodos.cl/no-existe')->assertStatus(410);
    }

    public function test_landing_with_redirect_returns_301(): void
    {
        $this->mockManticore()
            ->shouldReceive('getLandingBySlug')
            ->with('cl', 'toyota-corolla')
            ->andReturn(['title' => 'Toyota Corolla', 'redirect' => '/modelo/toyota-corolla']);

        $this->get('http://autos.roodos.cl/toyota-corolla')
            ->assertStatus(301)
            ->assertRedirect('http://autos.roodos.cl/modelo/toyota-corolla');
    }

    private function carRow(int $id, int $price, array $overrides = []): array
    {
        return array_merge([
            'id' => $id, 'title' => 'Toyota Hilux 4x4', 'make_name' => 'Toyota', 'model_name' => 'Hilux',
            'price' => $price, 'year_int' => 2007, 'km' => 199928, 'state_name' => 'Pichincha', 'city_name' => 'Quito',
            'transmission_name' => 'Manual', 'fuel_name' => '', 'body_name' => '',
            'image' => 'https://img.roodos.com/x.jpg', 'url' => 'https://fuente.example/aviso-' . $id,
            'nexo_id' => 'Patiotuerca', 'id_car_make' => 176, 'id_car_model' => 1842, 'id_city' => 12,
        ], $overrides);
    }

    public function test_car_detail_is_a_page_with_a_link_to_the_source_instead_of_a_redirect(): void
    {
        $manticore = $this->mockManticore();
        $manticore->shouldReceive('getCarById')->with('car_ec', 38282)->andReturn($this->carRow(38282, 14900));
        $manticore->shouldReceive('getCarMakeById')->with(176)->andReturn(['id' => 176, 'slug' => 'toyota']);
        $manticore->shouldReceive('carModelsByIds')->with([1842])->andReturn([['id' => 1842, 'slug' => 'toyota-hilux']]);
        $manticore->shouldReceive('similarCars')->with('car_ec', 38282, 176, 1842, 14900)
            ->andReturn([$this->carRow(45982, 13990, ['title' => '2009 Toyota Hilux'])]);
        $manticore->shouldReceive('carModelPriceStats')->with('car_ec', 1842, 2007)
            ->andReturn(['total' => 11, 'avg' => 17000, 'min' => 8900, 'max' => 19900]);
        $manticore->shouldReceive('carModelPricePoints')->with('car_ec', 1842)->andReturn(array_map(
            fn ($i) => ['id' => 50000 + $i, 'price' => 20000 - $i * 300, 'km' => $i * 9000, 'year' => 2005 + $i % 5],
            range(1, 20)
        ));

        // Model + city and model by id; the make level falls back to its name (no make landings by id).
        $manticore->shouldReceive('carLandingsByIds')->with('ec', ['id_car_model' => 1842, 'id_city' => 12], 150)
            ->andReturn([['id' => 1, 'slug' => 'toyota-hilux-quito', 'title' => 'Toyota Hilux en Quito']]);
        $manticore->shouldReceive('carLandingsByIds')->with('ec', ['id_car_model' => 1842, 'id_city' => 0], 150)
            ->andReturn([
                ['id' => 1, 'slug' => 'toyota-hilux-quito', 'title' => 'Toyota Hilux en Quito'],
                ['id' => 2, 'slug' => 'autos-toyota-hilux-usados', 'title' => 'Autos Toyota Hilux usados'],
            ]);
        $manticore->shouldReceive('carLandingsByIds')->with('ec', ['id_car_make' => 176, 'id_car_model' => 0, 'id_city' => 0], 150)->andReturn([]);
        $manticore->shouldReceive('similarCarLandings')->with('ec', 'toyota hilux quito', true, 500)->andReturn([]);
        $manticore->shouldReceive('similarCarLandings')->with('ec', 'toyota hilux', true, 500)->andReturn([]);
        $manticore->shouldReceive('similarCarLandings')->with('ec', 'toyota', true, 500)
            ->andReturn([['id' => 3, 'slug' => 'autos-toyota-usados', 'title' => 'Autos Toyota usados']]);

        $html = $this->get('http://autos.roodos.ec/auto/38282')->getContent();
        preg_match_all('#<li><a href="http://autos\.roodos\.ec/([a-z-]+)"#', $html, $landings);
        $this->assertSame(['toyota-hilux-quito', 'autos-toyota-hilux-usados', 'autos-toyota-usados'], $landings[1]);

        $this->get('http://autos.roodos.ec/auto/38282')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, follow')
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertSee('href="https://fuente.example/aviso-38282"', false)
            ->assertSee('Ver aviso en Patiotuerca')
            ->assertSee('$ 14.900')
            // Against the twelve 2006–2008 Hilux of the mock: median $ 17.150.
            ->assertSee('Buen precio')
            ->assertSee('13 % bajo del precio típico ($ 17.150)', false)
            ->assertSee('Según 11 avisos')
            ->assertSee('Precio de Toyota Hilux según kilometraje')
            ->assertSee('Este auto: 2007', false)
            ->assertSee('href="/auto/45982"', false)
            ->assertSee('href="http://autos.roodos.ec/modelo/toyota-hilux"', false)
            ->assertSee('href="http://autos.roodos.ec/marca/toyota"', false)
            ->assertSee("push(['Ad Detail Viewed'", false)
            ->assertDontSee('window.location.href', false);
    }

    public function test_search_results_mark_good_and_high_prices_but_not_normal_ones(): void
    {
        $manticore = $this->mockManticore();
        $row = fn (int $id, int $price) => $this->carRow($id, $price, ['km' => 120000, 'title' => "Hilux {$id}"]);
        $manticore->shouldReceive('carSearch')->andReturn(['items' => [$row(1, 12000), $row(2, 15000), $row(3, 19000)]]
            + $this->emptySearchResult(3));
        $manticore->shouldReceive('carModelPricePoints')->once()->with('car_ec', 1842)->andReturn(array_map(
            fn ($i) => ['id' => 60000 + $i, 'price' => 15000 + ($i % 3 - 1) * 200, 'km' => 100000 + $i * 3000, 'year' => 2007],
            range(1, 15)
        ));

        $html = $this->get('http://autos.roodos.ec/search')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '>Buen precio</span>'));
        $this->assertSame(1, substr_count($html, '>Precio alto</span>'));
        $this->assertStringNotContainsString('Precio normal', $html);
    }

    public function test_car_detail_without_make_model_or_enough_prices(): void
    {
        $manticore = $this->mockManticore();
        $manticore->shouldReceive('getCarById')->andReturn($this->carRow(1, 5600, [
            'make_name' => '', 'model_name' => '', 'id_car_make' => 0, 'id_car_model' => 0, 'nexo_id' => '',
        ]));
        $manticore->shouldReceive('carLandingsByIds')->never();
        $manticore->shouldReceive('getCarMakeById')->never();
        $manticore->shouldReceive('carModelsByIds')->never();
        $manticore->shouldReceive('similarCars')->andReturn([]);
        $manticore->shouldReceive('carModelPriceStats')->andReturn(null);
        $manticore->shouldReceive('carModelPricePoints')->andReturn([]);

        $this->get('http://autos.roodos.ec/auto/1')
            ->assertOk()
            ->assertSee('Ver aviso en fuente externa')
            ->assertDontSee('Búsquedas relacionadas')
            ->assertDontSee('similares')
            ->assertDontSee('/marca/', false);
    }

    public function test_missing_car_returns_410(): void
    {
        $this->mockManticore()->shouldReceive('getCarById')->andReturn(null);

        $this->get('http://autos.roodos.ec/auto/999')->assertStatus(410);
    }

    public function test_page_zero_or_negative_is_treated_as_page_one(): void
    {
        $this->mockManticore()->shouldReceive('carSearch')
            ->withArgs(fn ($index, $options) => $options['page'] === 1)
            ->twice()
            ->andReturn($this->emptySearchResult(5));

        $this->get('http://autos.roodos.cl/search?q=toyota&page=0')->assertOk();
        $this->get('http://autos.roodos.cl/search?q=toyota&page=-3')->assertOk();
    }

    public function test_generated_landing_of_a_transmission_and_region_lists_exactly_those_cars(): void
    {
        $manticore = $this->mockManticore();
        $manticore->shouldReceive('getLandingBySlug')->with('cl', 'toyota-corolla-automatico-usados')->andReturn([
            'id' => 9, 'slug' => 'toyota-corolla-automatico-usados', 'title' => 'Toyota Corolla automático usados', 'redirect' => '',
            'meta_description' => '', 'id_car_make' => 176, 'id_car_model' => 2000,
            'content' => json_encode([
                'breadcrumb' => ['make' => 'toyota', 'model' => 'toyota-corolla'],
                'generated' => ['make' => 176, 'model' => 2000, 'transmission' => 2, 'created' => '2026-11-26'],
            ]),
        ]);
        $manticore->shouldReceive('getLandingBySlug')->with('cl', 'toyota-hilux-usados-en-santiago')->andReturn([
            'id' => 10, 'slug' => 'toyota-hilux-usados-en-santiago', 'title' => 'Toyota Hilux usados en Santiago', 'redirect' => '',
            'meta_description' => '', 'id_car_make' => 176, 'id_car_model' => 1842,
            'content' => json_encode([
                'breadcrumb' => ['make' => 'toyota', 'model' => 'toyota-hilux'],
                'generated' => ['make' => 176, 'model' => 1842, 'state' => 11, 'created' => '2026-11-26'],
            ]),
        ]);
        $manticore->shouldReceive('carSearch')->once()
            ->withArgs(fn ($index, $options) => $options['q'] === '' && $options['model'] === 2000
                && $options['transmission'] === 2 && $options['state'] === '' && $options['min_year'] === '')
            ->andReturn($this->emptySearchResult(40));
        $manticore->shouldReceive('carSearch')->once()
            ->withArgs(fn ($index, $options) => $options['q'] === '' && $options['model'] === 1842
                && $options['state'] === 11 && $options['transmission'] === '')
            ->andReturn($this->emptySearchResult(30));

        $this->get('http://autos.roodos.cl/toyota-corolla-automatico-usados')->assertOk();
        $this->get('http://autos.roodos.cl/toyota-hilux-usados-en-santiago')->assertOk();
    }

    public function test_generated_landing_lists_exactly_its_model_and_year(): void
    {
        $manticore = $this->mockManticore();
        $manticore->shouldReceive('getLandingBySlug')->with('ec', 'kia-sportage-2024')->andReturn([
            'id' => 9, 'slug' => 'kia-sportage-2024', 'title' => 'Kia Sportage 2024 usados', 'redirect' => '',
            'meta_description' => '', 'id_car_make' => 92, 'id_car_model' => 956,
            'content' => json_encode([
                'breadcrumb' => ['make' => 'kia', 'model' => 'kia-sportage'],
                'generated' => ['make' => 92, 'model' => 956, 'year' => 2024, 'created' => '2026-11-15'],
            ]),
        ]);
        $manticore->shouldReceive('carSearch')->once()
            ->withArgs(fn ($index, $options) => $index === 'car_ec' && $options['q'] === ''
                && $options['make'] === 92 && $options['model'] === 956
                && $options['min_year'] === 2024 && $options['max_year'] === 2024)
            ->andReturn($this->emptySearchResult(12));

        $this->get('http://autos.roodos.ec/kia-sportage-2024')
            ->assertOk()
            ->assertSee('<link rel="canonical" href="http://autos.roodos.ec/kia-sportage-2024">', false)
            ->assertSee('href="http://autos.roodos.ec/modelo/kia-sportage"', false);
    }
}
