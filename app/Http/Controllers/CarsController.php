<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Support\CappedPaginator;
use Illuminate\Support\Str;
use App\Services\LandingLinks;
use App\Services\ManticoreSearchService;
use App\Support\CarPriceChart;
use App\Support\CarPriceEstimate;
use App\Support\CarLandingSnippet;
use App\Support\LandingClassifier;
use Illuminate\Support\Facades\Cache;

class CarsController extends Controller
{
    protected $manticore;

    /** Cars a landing needs to be its own canonical; below this it shows and points to its parent. */
    private const LANDING_MIN_RESULTS = 10;

    public function __construct(ManticoreSearchService $manticore, private LandingLinks $links)
    {
        $this->manticore = $manticore;
    }

    private function normalizeOrder(Request $request): string
    {
        $order = (string) $request->get('order', '');
        if ($order !== '') {
            return $order;
        }

        // Backward compatibility with legacy "sort" query param used in views.
        return match ($request->get('sort')) {
            'price_low' => 'priceasc',
            'price_high' => 'pricedesc',
            default => '',
        };
    }

    public function home(Request $request, $country = null)
    {
        // Extract type from subdomain (autos.roodos.* -> 'autos')
        $type = 'autos';
        $countryCode = $this->resolveCountryCode($request, $country);
        $searchIndex = $this->getCarsIndexName($countryCode);

        // Filters default to "no filter" in the service, so an empty search returns the total count.
        $results = $this->manticore->carSearch($searchIndex, ['page' => 1]);
        $totalCars = $this->extractTotal($results['info'] ?? []);

        $homeLinks = $this->homeLinks($countryCode);

        $country = $countryCode;
        return view('cars.home', compact('type', 'country', 'totalCars', 'homeLinks'));
    }

    /**
     * Home links pointing straight at the final URL: the "autos-x-usados", "autos-usados-x" or "autos-x" landing
     * when the country has it, otherwise the make/model page. Cities without a landing are left out.
     *
     * @return array{models: array, brands: array, cities: array, landings: array}
     */
    private function homeLinks(string $countryCode): array
    {
        $models = ['Ford Ranger', 'Honda Accord', 'BMW 320', 'Toyota Corolla', 'Chevrolet Aveo', 'Mazda 3', 'Nissan Sentra', 'Hyundai Tucson'];
        $brands = LandingLinks::MAIN_MAKES;
        $cities = config('countries.autos_home.locations.' . strtoupper($countryCode), []);
        $urls = $this->links->landingUrls($countryCode, array_merge($models, $brands, $cities));

        $link = function (string $label, ?string $fallbackPrefix) use ($urls) {
            $url = $urls[$label] ?? ($fallbackPrefix !== null ? url($fallbackPrefix . Str::slug($label)) : null);

            return $url !== null ? ['label' => $label, 'url' => $url] : null;
        };

        return [
            'models' => array_map(fn ($label) => $link($label, '/modelo/'), $models),
            'brands' => array_map(fn ($label) => $link($label, '/marca/'), $brands),
            'cities' => array_values(array_filter(array_map(fn ($label) => $link($label, null), $cities))),
            'landings' => $this->links->forHome($countryCode, $cities),
        ];
    }

    public function index(Request $request)
    {
        return $this->renderCarsIndex($request);
    }

    public function brand(Request $request, $country = null, string $slug = '')
    {
        $make = $this->manticore->getCarMakeBySlug($slug);

        if (!$make || empty($make['id'])) {
            abort(404);
        }

        $request->merge(['brand' => (int) $make['id']]);

        $makeName = $make['name'] ?? ucfirst(str_replace('-', ' ', $slug));

        return $this->renderCarsIndex($request, $country, [
            'make' => (int) $make['id'],
        ], [
            'slugData' => [
                'original' => $slug,
                'title' => $makeName,
            ] + $this->catalogSeo($makeName, $this->resolveCountryCode($request, $country)),
            'searchQuery' => '',
            'linkModels' => true,
            'landingLinks' => [
                'title' => 'Búsquedas de ' . $makeName,
                'links' => $this->links->forName($this->resolveCountryCode($request, $country), $makeName),
            ],
        ]);
    }

    public function model(Request $request, $country = null, string $slug = '')
    {
        $model = $this->manticore->getCarModelBySlug($slug);

        if (!$model || empty($model['id'])) {
            abort(404);
        }

        $request->merge([
            'brand' => (int) ($model['id_car_make'] ?? 0),
            'model' => (int) $model['id'],
        ]);

        // car_model has no make slug: the breadcrumb link to the make page needs car_make.
        $makeSlug = (string) ($this->manticore->getCarMakeById((int) ($model['id_car_make'] ?? 0))['slug'] ?? '');
        $modelTitle = $model['make_model'] ?? $model['model_name'] ?? ucfirst(str_replace('-', ' ', $slug));

        return $this->renderCarsIndex($request, $country, [
            'make' => (int) ($model['id_car_make'] ?? 0),
            'model' => (int) $model['id'],
        ], [
            'slugData' => [
                'original' => $slug,
                'title' => $modelTitle,
                'breadcrumb' => [
                    [
                        'label' => 'Autos',
                        'url' => url('/'),
                    ],
                    [
                        'label' => $model['make_name'] ?? $this->formatBreadcrumbLabel($makeSlug),
                        'url' => $makeSlug !== '' ? url('/marca/' . $makeSlug) : null,
                    ],
                    [
                        'label' => $modelTitle,
                        'url' => null,
                    ],
                ],
            ] + $this->catalogSeo($modelTitle, $this->resolveCountryCode($request, $country)),
            'searchQuery' => '',
            'landingLinks' => [
                'title' => 'Búsquedas de ' . $modelTitle,
                'links' => $this->links->forName($this->resolveCountryCode($request, $country), $modelTitle),
            ],
            'priceChart' => $this->priceChart($this->resolveCountryCode($request, $country), (int) $model['id']),
            'priceChartTitle' => 'Precio de ' . $modelTitle . ' según kilometraje',
        ]);
    }

    /** Price-by-km chart of a model (see CarPriceChart); the ads are kept 6 hours. */
    private function priceChart(string $countryCode, int $modelId, ?array $highlight = null): ?array
    {
        if ($modelId <= 0) {
            return null;
        }

        return CarPriceChart::build($this->modelPricePoints($countryCode, $modelId), $highlight,
            config('countries.currency.' . strtoupper($countryCode), '$'));
    }

    /** Price, km and year of a model's ads, for the chart and the price verdicts; kept 6 hours. */
    private function modelPricePoints(string $countryCode, int $modelId): array
    {
        if ($modelId <= 0) {
            return [];
        }
        $index = $this->getCarsIndexName($countryCode);

        return Cache::remember("car-price-points:v1:{$index}:{$modelId}", 21600,
            fn () => $this->manticore->carModelPricePoints($index, $modelId));
    }

    /**
     * "Buen precio" / "Precio alto" for each listed car (see CarPriceEstimate). A page mixing many
     * models rates only the first few, so a cold cache costs a bounded number of queries.
     *
     * @param iterable<object{id: int, model_id: int, price: int, kilometers: int, year: int}> $cars
     * @return array<int, array> by car id
     */
    private function priceVerdicts(string $countryCode, iterable $cars, int $maxModels = 12): array
    {
        $verdicts = [];
        $models = [];
        foreach ($cars as $car) {
            $modelId = (int) ($car->model_id ?? 0);
            if ($modelId <= 0) {
                continue;
            }
            if (!isset($models[$modelId])) {
                if (count($models) >= $maxModels) {
                    continue;
                }
                $models[$modelId] = $this->modelPricePoints($countryCode, $modelId);
            }
            $rating = CarPriceEstimate::rate($models[$modelId], [
                'id' => (int) $car->id,
                'price' => (int) $car->price,
                'km' => (int) $car->kilometers,
                'year' => (int) $car->year,
            ]);
            if ($rating) {
                $verdicts[(int) $car->id] = $rating;
            }
        }

        return $verdicts;
    }

    public function landing(Request $request, $country = null, $slug = null)
    {
        // Extract type from subdomain (autos.roodos.* -> 'autos')
        $type = 'autos';
        $countryCode = $this->resolveCountryCode($request, $country);

        // Old site URLs ("/x/index.html") are the same landing; nginx 301s them, this is the fallback.
        if (str_ends_with((string) $slug, '/index.html')) {
            return redirect()->to(url('/' . substr((string) $slug, 0, -strlen('/index.html'))), 301);
        }

        $landing = $this->manticore->getLandingBySlug($countryCode, (string) $slug);

        // Legacy landings removed by landings:clean: 410 tells Google they are gone for good.
        if (!$landing || empty($landing['title'])) {
            abort(410);
        }

        $redirectPath = trim((string) ($landing['redirect'] ?? ''));
        if ($redirectPath !== '') {
            return redirect()->to(url($redirectPath), 301);
        }

        $searchQuery = trim((string) $landing['title']);
        $breadcrumbSlugs = LandingClassifier::breadcrumbSlugs($landing['content'] ?? null);
        // Parent levels are "autos-{make}[-{model}]-usados"; camionetas, motos or new-car landings
        // have no such parent and keep searching by title.
        $filters = config('services.landings.widening') && LandingClassifier::isAutosUsados($searchQuery)
            ? $this->resolveLandingFilters($landing, $breadcrumbSlugs, (string) $slug)
            : [];
        $canonicalUrl = url('/' . ltrim((string) $slug, '/'));
        $widened = false;
        $resultsQuery = $searchQuery;

        // Landings created from the inventory list exactly their model and year (or transmission,
        // fuel, region), not every car that shares a word with the title.
        $generated = LandingClassifier::generated($landing['content'] ?? null);
        if ($generated !== null) {
            $filters = LandingClassifier::generatedFilters($generated);
            $resultsQuery = '';
        }

        if ($filters !== [] && $generated === null) {
            $level = $this->resolveLandingLevel($countryCode, (string) $slug, $searchQuery, $filters, $breadcrumbSlugs);
            $filters = $level['filters'];
            $canonicalUrl = $level['canonical'] ?? $canonicalUrl;
            $widened = $level['widened'];
            $resultsQuery = trim($searchQuery . ' ' . $level['extra_terms']);
        }

        $snippet = $this->landingSnippet($countryCode, (string) $slug, (string) $landing['title'], $generated !== null ? $filters : null);
        $landingMeta = trim((string) ($landing['meta_description'] ?? ''));

        // A text landing listed every car sharing one word with its title: "Chevrolet Camaro Quito"
        // showed 16 Camaros and then any Chevrolet. Same URL and canonical, better list: the cars
        // with every word of the title when there are enough, else its model ranked by the title.
        $matchAll = false;
        if ($generated === null && $filters === []) {
            if ($snippet['matching'] >= self::LANDING_MIN_RESULTS) {
                $resultsQuery = $snippet['terms'];
                $matchAll = true;
            } else {
                $filters = $this->landingModelFilters($countryCode, $landing, $breadcrumbSlugs, (string) $slug);
            }
        }

        $slugData = [
            'original' => $slug,
            'title' => $snippet['name'],
            'html_title' => $snippet['title'],
            'breadcrumb' => $this->buildLandingBreadcrumb($landing, $countryCode),
            // A hand-written description stays unless there are real figures to give.
            'meta_description' => $snippet['stats'] !== null || $landingMeta === '' ? $snippet['description'] : $landingMeta,
            'canonical_url' => $canonicalUrl,
            'widened' => $widened,
        ];

        return $this->renderCarsIndex($request, $country, array_merge(
            ['q' => $resultsQuery, 'match_all' => $matchAll],
            array_fill_keys(array_keys(ManticoreSearchService::LANDING_FILTER_ATTRIBUTES), ''),
            $filters
        ), array_merge(compact('slugData', 'type', 'searchQuery'), [
            'landingLinks' => [
                'title' => 'Búsquedas relacionadas',
                'links' => $this->links->related($countryCode, $landing),
            ],
        ]));
    }

    /**
     * Title and description for Google from the cars the landing is about: every specific word of
     * its title (or, for a landing made from the inventory, its exact filters). Kept 6 hours.
     *
     * @return array{name: string, title: string, description: string, stats: ?array, terms: string, matching: int}
     */
    private function landingSnippet(string $countryCode, string $slug, string $title, ?array $exactFilters): array
    {
        $name = CarLandingSnippet::tidy($title);
        $code = strtoupper($countryCode);
        $terms = $exactFilters !== null ? '' : CarLandingSnippet::terms($title);
        $cached = Cache::remember("car-landing-snippet:v2:{$countryCode}:{$slug}", 21600, function () use ($countryCode, $terms, $exactFilters, $code) {
            if ($exactFilters === null && $terms === '') {
                return ['stats' => null, 'matching' => 0];
            }
            $sample = $this->manticore->carMatchSample($this->getCarsIndexName($countryCode), $terms, $exactFilters ?? []);
            $floor = config("countries.guide_price_floor.{$code}");

            return [
                'stats' => $sample ? CarLandingSnippet::stats($sample['total'], $sample['rows'], $floor !== null ? (int) $floor : null) : null,
                'matching' => (int) ($sample['total'] ?? 0),
            ];
        });
        $stats = $cached['stats'] ?? null;
        $currency = (string) config("countries.currency.{$code}", '$');

        return [
            'name' => $name,
            'title' => CarLandingSnippet::title($name, $stats, $currency),
            'description' => CarLandingSnippet::description($name, $stats, $currency),
            'stats' => $stats,
            'terms' => $terms,
            'matching' => (int) ($cached['matching'] ?? 0),
        ];
    }

    /**
     * The make and model of a text landing whose slug names its model, when that model has enough
     * cars in the country (its place stays a word of the search: it ranks those cars first without
     * leaving the page thin). Empty otherwise: the landing keeps its plain title search.
     */
    private function landingModelFilters(string $countryCode, array $landing, array $breadcrumbSlugs, string $slug): array
    {
        if (($breadcrumbSlugs['model'] ?? '') === '' || (int) ($landing['id_car_model'] ?? 0) <= 0) {
            return [];
        }
        $filters = $this->resolveLandingFilters($landing, $breadcrumbSlugs, $slug);
        if (empty($filters['model'])) {
            return [];
        }
        $filters = array_intersect_key($filters, ['make' => true, 'model' => true]);

        return $this->manticore->countCars($this->getCarsIndexName($countryCode), $filters) >= self::LANDING_MIN_RESULTS / 2
            ? $filters
            : [];
    }

    /**
     * Make/model/state/city filters for a landing, from its ids when the slug confirms them
     * (see LandingClassifier::confirmedNames). An empty result means a text-only landing,
     * searched by its title as before.
     */
    private function resolveLandingFilters(array $landing, array $breadcrumbSlugs, string $slug): array
    {
        ['make' => $makeConfirmed, 'model' => $modelConfirmed] = LandingClassifier::confirmedNames($slug, $breadcrumbSlugs['make'], $breadcrumbSlugs['model']);

        if (!$makeConfirmed && !$modelConfirmed) {
            return [];
        }

        $filters = [];

        if ($modelConfirmed) {
            $modelId = (int) ($landing['id_car_model'] ?? 0);
            $makeId = (int) ($landing['id_car_make'] ?? 0);
            if ($modelId <= 0) {
                $model = $this->manticore->getCarModelBySlug($breadcrumbSlugs['model']);
                $modelId = (int) ($model['id'] ?? 0);
                $makeId = $makeId ?: (int) ($model['id_car_make'] ?? 0);
            }
            if ($modelId > 0) {
                $filters['model'] = $modelId;
            }
            if ($makeId > 0) {
                $filters['make'] = $makeId;
            }
        }

        if (empty($filters['make']) && $makeConfirmed) {
            $makeId = (int) ($landing['id_car_make'] ?? 0);
            if ($makeId <= 0) {
                $makeId = (int) ($this->manticore->getCarMakeBySlug($breadcrumbSlugs['make'])['id'] ?? 0);
            }
            if ($makeId > 0) {
                $filters['make'] = $makeId;
            }
        }

        // Without a make the landing has no parent to widen to; keep it as a text landing.
        if (empty($filters['make'])) {
            return [];
        }

        foreach (['state' => 'id_state', 'city' => 'id_city'] as $key => $attribute) {
            if ((int) ($landing[$attribute] ?? 0) > 0) {
                $filters[$key] = (int) $landing[$attribute];
            }
        }

        return $filters;
    }

    /**
     * Backlog rule: a landing with LANDING_MIN_RESULTS cars matching every specific term of its
     * title is its own canonical. Otherwise it shows its model results (or make results, if the
     * model also falls short) and the canonical points to that parent.
     *
     * @return array{filters: array, canonical: ?string, widened: bool, extra_terms: string}
     */
    private function resolveLandingLevel(string $countryCode, string $slug, string $title, array $filters, array $breadcrumbSlugs): array
    {
        $searchIndex = $this->getCarsIndexName($countryCode);
        $specificTerms = implode(' ', LandingClassifier::classify($title)['terms']);
        $parents = $this->landingParents($filters, $breadcrumbSlugs);

        // A landing whose title only names its make/model ("autos-honda") lists the same cars as
        // the main landing of that level, so it points there instead of competing with it.
        $nameTokens = array_merge(LandingClassifier::slugTokens($breadcrumbSlugs['make']), LandingClassifier::slugTokens($breadcrumbSlugs['model']));
        $termTokens = $specificTerms === '' ? [] : explode(' ', $specificTerms);
        // A model level short of cars still widens to its make below, like any other landing.
        if (empty($filters['state']) && empty($filters['city']) && array_diff($termTokens, $nameTokens) === []) {
            $level = $parents[0]['filters'] == $filters ? $parents[0] : $parents[count($parents) - 1];
            $isMakeLevel = empty($level['filters']['model']);

            if ($isMakeLevel || $this->manticore->countCars($searchIndex, $level['filters']) >= self::LANDING_MIN_RESULTS) {
                return ['filters' => $filters, 'canonical' => $this->landingParentCanonical($countryCode, $slug, $level), 'widened' => false, 'extra_terms' => ''];
            }
        }

        if ($this->manticore->countCars($searchIndex, ['q' => $specificTerms] + $filters, true) >= self::LANDING_MIN_RESULTS) {
            return ['filters' => $filters, 'canonical' => null, 'widened' => false, 'extra_terms' => ''];
        }

        foreach ($parents as $index => $parent) {
            $isLast = $index === count($parents) - 1;
            if (!$isLast && $this->manticore->countCars($searchIndex, $parent['filters']) < self::LANDING_MIN_RESULTS) {
                continue;
            }

            $canonical = $this->landingParentCanonical($countryCode, $slug, $parent);

            return [
                'filters' => $parent['filters'],
                'canonical' => $canonical,
                // Pointing to itself means this landing already is the parent level: same cars.
                'widened' => $canonical !== null,
                // The results query needs at least one title word per car; the parent names make
                // sure every car of the parent level qualifies, even if the title lacks them.
                'extra_terms' => str_replace('-', ' ', $parent['slug']),
            ];
        }

        return ['filters' => $filters, 'canonical' => null, 'widened' => false, 'extra_terms' => ''];
    }

    /**
     * Parent levels of a filtered landing, most specific first: its model (if any), then its make.
     */
    private function landingParents(array $filters, array $breadcrumbSlugs): array
    {
        $parents = [];
        if (!empty($filters['model'])) {
            $parents[] = ['filters' => ['make' => $filters['make'], 'model' => $filters['model']], 'slug' => $breadcrumbSlugs['model'], 'page' => '/modelo/'];
        }
        $parents[] = ['filters' => ['make' => $filters['make']], 'slug' => $breadcrumbSlugs['make'], 'page' => '/marca/'];

        return $parents;
    }

    /**
     * Canonical URL of a parent level, or null when $slug already is that level's main landing.
     */
    private function landingParentCanonical(string $countryCode, string $slug, array $parent): ?string
    {
        $parentSlug = $parent['slug'] !== '' ? 'autos-' . $parent['slug'] . '-usados' : '';
        if ($parentSlug === $slug) {
            return null;
        }

        return $this->landingParentUrl($countryCode, $parentSlug, $parent['page'] . $parent['slug']);
    }

    /**
     * The "autos-{make}[-{model}]-usados" landing when it exists, otherwise the make/model page.
     */
    private function landingParentUrl(string $countryCode, string $parentSlug, string $fallbackPath): ?string
    {
        if ($parentSlug !== '') {
            $parent = $this->manticore->getLandingBySlug($countryCode, $parentSlug);
            if (!empty($parent['title']) && trim((string) ($parent['redirect'] ?? '')) === '') {
                return url('/' . $parentSlug);
            }
        }

        return str_ends_with($fallbackPath, '/') ? null : url($fallbackPath);
    }

    private function resolveCountryFromHost(Request $request): ?string
    {
        $host = $request->getHost();
        if (preg_match('/^autos\.roodos\.([^.]+)$/', $host, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function buildLandingBreadcrumb(array $landing, string $countryCode): array
    {
        $items = [[
            'label' => 'Autos',
            'url' => url('/'),
        ]];

        $breadcrumb = LandingClassifier::breadcrumbSlugs($landing['content'] ?? null);
        if ($breadcrumb['make'] === '' && $breadcrumb['model'] === '') {
            return $items;
        }

        $makeSlug = $breadcrumb['make'];
        if ($makeSlug !== '') {
            $items[] = [
                'label' => $this->formatBreadcrumbLabel($makeSlug),
                'url' => url('/marca/' . $makeSlug),
            ];
        }

        $modelSlug = $breadcrumb['model'];
        if ($modelSlug !== '') {
            $items[] = [
                'label' => $this->formatBreadcrumbLabel($modelSlug),
                'url' => url('/modelo/' . $modelSlug),
            ];
        }

        $title = trim((string) ($landing['title'] ?? ''));
        if ($title !== '') {
            $items[] = [
                'label' => $title,
                'url' => null,
            ];
        }

        return $items;
    }

    private function formatBreadcrumbLabel(string $slug): string
    {
        return (string) Str::of($slug)
            ->replace('-', ' ')
            ->squish()
            ->title();
    }

    public function show($country = null, $id = null)
    {
        $request = request();
        $countryCode = $this->resolveCountryCode($request, $country);
        $searchIndex = $this->getCarsIndexName($countryCode);
        $carId = (int) $id;

        if ($carId <= 0) {
            abort(404);
        }

        $car = $this->manticore->getCarById($searchIndex, $carId);

        if (!$car || empty($car['url'])) {
            abort(410); // dado de baja: Google lo saca antes que con un 404
        }

        $makeId = (int) ($car['id_car_make'] ?? 0);
        $modelId = (int) ($car['id_car_model'] ?? 0);
        $price = (int) ($car['price'] ?? 0);
        $year = (int) ($car['year_int'] ?? 0);

        $makeSlug = $makeId > 0 ? (string) ($this->manticore->getCarMakeById($makeId)['slug'] ?? '') : '';
        $modelSlug = $modelId > 0 ? (string) ($this->manticore->carModelsByIds([$modelId])[0]['slug'] ?? '') : '';

        $similar = collect($this->manticore->similarCars($searchIndex, $carId, $makeId, $modelId, $price))
            ->map(fn ($item) => $this->carSummary($item))
            ->all();

        // A comparison against two or three ads says nothing; below this it is not shown.
        $priceStats = $this->manticore->carModelPriceStats($searchIndex, $modelId, $year);
        if ($priceStats && $priceStats['total'] < 3) {
            $priceStats = null;
        }

        $highlight = ['id' => $carId, 'price' => $price, 'km' => (int) ($car['km'] ?? 0), 'year' => $year];

        return response()
            ->view('cars.show', [
                'car' => $this->carSummary($car),
                'adId' => $carId,
                'country' => $countryCode,
                'source' => (string) (($car['nexo_id'] ?? '') ?: 'fuente externa'),
                'targetUrl' => (string) $car['url'],
                'makeUrl' => $makeSlug !== '' ? url('/marca/' . $makeSlug) : null,
                'modelUrl' => $modelSlug !== '' ? url('/modelo/' . $modelSlug) : null,
                'similar' => $similar,
                'landingLinks' => $this->links->forCar($countryCode, [
                    'make_id' => $makeId,
                    'model_id' => $modelId,
                    'city_id' => (int) ($car['id_city'] ?? 0),
                    'make' => (string) ($car['make_name'] ?? ''),
                    'model' => (string) ($car['model_name'] ?? ''),
                    'city' => (string) ($car['city_name'] ?? ''),
                    'year' => $year,
                    'transmission' => (string) ($car['transmission_name'] ?? ''),
                    'fuel' => (string) ($car['fuel_name'] ?? ''),
                    'state' => (string) ($car['state_name'] ?? ''),
                ]),
                'priceStats' => $priceStats,
                'yearSpan' => $year > 0 ? [$year - 2, $year + 2] : null,
                'priceChart' => $this->priceChart($countryCode, $modelId, $highlight),
                'priceEstimate' => CarPriceEstimate::rate($this->modelPricePoints($countryCode, $modelId), $highlight),
            ])
            // Listing data copied from the sources and short-lived: kept out of the index, but its
            // links to landings are followed.
            ->header('X-Robots-Tag', 'noindex, follow');
    }

    private function carSummary(array $item): object
    {
        return (object) [
            'id' => (int) $item['id'],
            'title' => (string) ($item['title'] ?? ''),
            'brand' => (string) ($item['make_name'] ?? ''),
            'model' => (string) ($item['model_name'] ?? ''),
            'price' => (int) ($item['price'] ?? 0),
            'year' => (int) ($item['year_int'] ?? 0) ?: null,
            'kilometers' => isset($item['km']) && (int) $item['km'] > 0 ? (int) $item['km'] : null,
            'location' => (string) ($item['state_name'] ?? ''),
            'city' => (string) ($item['city_name'] ?? ''),
            'transmission' => (string) ($item['transmission_name'] ?? ''),
            'fuel' => (string) ($item['fuel_name'] ?? ''),
            'body' => (string) ($item['body_name'] ?? ''),
            'image_url' => ($item['image'] ?? '') ?: null,
            'nexo_id' => (string) ($item['nexo_id'] ?? ''),
        ];
    }

    private function resolveCountryCode(Request $request, ?string $country = null): string
    {
        $countryCode = strtolower((string) ($country ?: $this->resolveCountryFromHost($request) ?: 'lab'));

        if (!preg_match('/^[a-z]{2,5}$/', $countryCode)) {
            return 'lab';
        }

        return $countryCode;
    }

    private function getCarsIndexName(string $countryCode): string
    {
        return 'car_' . strtolower($countryCode);
    }

    /**
     * Make and model pages: title and H1 in the shape of the landings that get clicks ("<name>
     * usados en venta en <país>"), instead of the bare name. The view builds the description from
     * the results (models, regions).
     */
    private function catalogSeo(string $name, string $countryCode): array
    {
        $countryName = config('countries.display_names.' . strtoupper($countryCode), '');
        $heading = $name . ' usados en venta';

        return [
            'catalog' => true,
            'heading' => $heading,
            'html_title' => $heading . ($countryName !== '' ? ' en ' . $countryName : ''),
            'country_name' => $countryName,
        ];
    }

    private function renderCarsIndex(Request $request, ?string $country = null, array $overrides = [], array $viewData = [])
    {
        $countryCode = $this->resolveCountryCode($request, $country);
        $searchIndex = $this->getCarsIndexName($countryCode);

        $options = array_merge([
            'page' => max(1, (int) $request->get('page', 1)),
            'q' => $request->get('q', ''),
            'make' => $request->get('brand', ''),
            'model' => $request->get('model', ''),
            'state' => $request->get('location', ''),
            'city' => $request->get('city', ''),
            'fuel' => $request->get('fuel', ''),
            'transmission' => $request->get('transmission', ''),
            'body' => $request->get('body', ''),
            'min_price' => $request->get('min_price', ''),
            'max_price' => $request->get('max_price', ''),
            'min_year' => $request->get('min_year', ''),
            'max_year' => $request->get('max_year', ''),
            'min_km' => $request->get('min_km', ''),
            'max_km' => $request->get('max_km', ''),
            'order' => $this->normalizeOrder($request),
        ], $overrides);

        $request->merge([
            'q' => $options['q'],
            'brand' => $options['make'],
            'model' => $options['model'],
            'location' => $options['state'],
            'city' => $options['city'],
            'fuel' => $options['fuel'],
            'transmission' => $options['transmission'],
            'body' => $options['body'],
            'min_price' => $options['min_price'],
            'max_price' => $options['max_price'],
            'min_year' => $options['min_year'],
            'max_year' => $options['max_year'],
            'min_km' => $options['min_km'],
            'max_km' => $options['max_km'],
            'order' => $options['order'],
        ]);

        abort_if(CappedPaginator::beyondCap($options['page']), 410);

        $results = $this->manticore->carSearch($searchIndex, $options);
        $total = $this->extractTotal($results['info'] ?? []);

        $maxPage = min(CappedPaginator::MAX_PAGE, $total > 0 ? (int) ceil($total / ManticoreSearchService::RESULTS_PER_PAGE) : 1);
        if ((int) $options['page'] > $maxPage) {
            $query = $request->query();
            $query['page'] = $maxPage;
            return redirect()->to($request->path() . '?' . http_build_query($query));
        }

        $carsCollection = collect($results['items'])->map(function ($item) {
            return (object) [
                'id' => $item['id'],
                'title' => $item['title'],
                'brand' => $item['make_name'],
                'model' => $item['model_name'],
                'price' => $item['price'],
                'year' => $item['year_int'],
                'kilometers' => $item['km'],
                'location' => $item['state_name'],
                'city' => $item['city_name'],
                'transmission' => $item['transmission_name'],
                'fuel' => $item['fuel_name'],
                'body' => $item['body_name'],
                'condition' => 'usado',
                'image_url' => $item['image'] ?? null,
                'url' => $item['url'] ?? '#',
                'slug' => $item['slug'] ?? '',
                'nexo_id' => $item['nexo_id'] ?? '',
                'model_id' => (int) ($item['id_car_model'] ?? 0),
            ];
        });
        $viewData['priceVerdicts'] = $this->priceVerdicts($countryCode, $carsCollection);

        $cars = new CappedPaginator(
            $carsCollection,
            $total,
            ManticoreSearchService::RESULTS_PER_PAGE,
            $options['page'],
            ['path' => url($request->path()), 'query' => $this->paginationQuery($request, $options, $viewData)]
        );

        $brands = $this->mapFacetCollection($results['make'] ?? [], 'id_car_make');
        $models = $this->mapFacetCollection($results['model'] ?? [], 'id_car_model');
        $locations = $this->mapFacetCollection($results['state'] ?? [], 'id_state');
        $cities = $this->mapFacetCollection($results['city'] ?? [], 'id_city');
        // Make pages link to the pages of their models that have ads (the model facet).
        if (!empty($viewData['linkModels'])) {
            $slugs = array_column($this->manticore->carModelsByIds($models->take(40)->pluck('id')->all()), 'slug', 'id');
            $viewData['modelLinks'] = $models->take(40)
                ->filter(fn ($model) => !empty($slugs[$model['id']]))
                ->map(fn ($model) => ['title' => $model['name'], 'url' => url('/modelo/' . $slugs[$model['id']])])
                ->values()
                ->all();
        }

        $searchQuery = $viewData['searchQuery'] ?? $options['q'];
        $type = $viewData['type'] ?? 'autos';
        $country = $countryCode;

        return view('cars.index', array_merge([
            'cars' => $cars,
            'brands' => $brands,
            'models' => $models,
            'locations' => $locations,
            'cities' => $cities,
            'searchQuery' => $searchQuery,
            'type' => $type,
            'country' => $country,
        ], $viewData));
    }

    /**
     * Query string for page links. Landing, make and model pages merge their filters into the
     * request; repeating them in every link created endless URL variants, so those pages keep
     * only the order. Search pages keep the non-empty filters the visitor chose.
     */
    private function paginationQuery(Request $request, array $options, array $viewData): array
    {
        if (isset($viewData['slugData'])) {
            return array_filter(['order' => $options['order']], fn ($value) => $value !== '' && $value !== null);
        }

        return array_filter($request->except('page'), fn ($value) => $value !== '' && $value !== null);
    }

    private function extractTotal(array $info): int
    {
        foreach ($info as $meta) {
            if (($meta['Variable_name'] ?? null) === 'total_found') {
                return (int) $meta['Value'];
            }
        }

        return 0;
    }

    private function mapFacetCollection(array $items, string $idField)
    {
        return collect($items)
            ->filter(function ($item) {
                return !empty($item['name']);
            })
            ->map(function ($item) use ($idField) {
                return ['id' => $item[$idField], 'name' => $item['name'], 'total' => $item['total']];
            });
    }
}
