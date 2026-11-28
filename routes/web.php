<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CarsController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\GuidesController;
use App\Http\Controllers\HousesController;
use App\Http\Controllers\SitemapController;
use App\Http\Middleware\PublicCache;

$infoPages = [
    'envie-su-sitio' => 'pages.submit-site',
    'sobre-nosotros' => 'pages.about',
    'terminos-de-uso' => 'pages.terms',
    'politica-de-privacidad' => 'pages.privacy',
    'politica-de-cookies' => 'pages.cookies',
    'nuestras-redes' => 'pages.social',
];

// Páginas públicas, iguales para todos: sin sesión ni cookies, para que Cloudflare las guarde (ver PublicCache).
$public = fn (Closure $routes) => Route::withoutMiddleware(PublicCache::SESSION_MIDDLEWARE)
    ->middleware(PublicCache::class)
    ->group($routes);

// Formulario de contacto, igual en todos los dominios. Máximo 5 envíos cada 10 minutos por IP.
$contactRoutes = function () {
    Route::get('/contacta-con-nosotros', [ContactController::class, 'show']);
    Route::post('/contacta-con-nosotros', [ContactController::class, 'send'])->middleware('throttle:5,10');
};

// Dominio principal global (solo estático)
Route::domain('roodos.com')->group(function () use ($infoPages, $contactRoutes, $public) {
    $contactRoutes();

    $public(function () use ($infoPages) {
        Route::view('/', 'pages.global-home')->name('global.home');

        foreach ($infoPages as $slug => $view) {
            Route::view('/' . $slug, $view);
        }
    });
});

Route::domain('roodos.{country}')->group(function () use ($public) {
    $public(function () {
        Route::get('/', function (string $country) {
            $countryCode = strtoupper($country);
            $countryName = config('countries.names.' . $countryCode, $countryCode);

            return view('pages.country-home', compact('country', 'countryCode', 'countryName'));
        })->name('country.home');
    });
});

Route::domain('www.roodos.{country}')->group(function () use ($public) {
    $public(function () {
        Route::get('/{path?}', function (Request $request, string $country, ?string $path = null) {
            $target = 'https://autos.roodos.' . $country;

            if (!empty($path)) {
                $target .= '/' . ltrim($path, '/');
            }

            $query = $request->getQueryString();
            if (!empty($query)) {
                $target .= '?' . $query;
            }

            return redirect()->away($target, 301);
        })->where('path', '.*');
    });
});

// Rutas con dominio específico para autos
Route::domain('autos.roodos.{country}')->group(function () use ($infoPages, $contactRoutes, $public) {
    $contactRoutes();

    $public(function () use ($infoPages) {
        // Home page
        Route::get('/', [CarsController::class, 'home'])->name('cars.home');

        // Search/Index page
        Route::get('/search', [CarsController::class, 'index'])->name('cars.index');

        Route::get('/marca/{slug}', [CarsController::class, 'brand'])->name('cars.brand');
        Route::get('/modelo/{slug}', [CarsController::class, 'model'])->name('cars.model');

        // Ruta para detalle de auto
        Route::get('/auto/{id}', [CarsController::class, 'show'])->name('cars.show');

        Route::get('/guias', [GuidesController::class, 'index'])->name('guides.index');
        Route::get('/guias/{slug}', [GuidesController::class, 'show'])->name('guides.show');

        Route::get('/robots.txt', [SitemapController::class, 'robots']);
        Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('cars.sitemap');
        Route::get('/sitemaps/{file}', [SitemapController::class, 'show'])->where('file', '(landings|removed)-[0-9]+\.xml');

        // Páginas informativas
        foreach ($infoPages as $slug => $view) {
            Route::view('/' . $slug, $view);
        }

        // Ruta catch-all para landing pages con slug
        Route::get('/{slug}', [CarsController::class, 'landing'])->where('slug', '.*')->name('cars.landing');
    });
});


// Rutas con dominio específico para casas
Route::domain('casas.roodos.{country}')->group(function () use ($infoPages, $contactRoutes, $public) {
    $contactRoutes();

    $public(function () use ($infoPages) {
        // Home page
        Route::get('/', [HousesController::class, 'home'])->name('houses.home');

        // Search/Index page
        Route::get('/search', [HousesController::class, 'index'])->name('houses.index');

        // Ruta para detalle de casa
        Route::get('/casa/{id}', [HousesController::class, 'show'])->name('houses.show');

        Route::get('/robots.txt', [SitemapController::class, 'housesRobots']);
        Route::get('/sitemap.xml', [SitemapController::class, 'housesIndex'])->name('houses.sitemap');
        Route::get('/sitemaps/{file}', [SitemapController::class, 'housesShow'])->where('file', 'casas-[0-9]+\.xml');

        // Páginas informativas
        foreach ($infoPages as $slug => $view) {
            Route::view('/' . $slug, $view);
        }

        // Ruta catch-all para landing pages con slug
        Route::get('/{slug}', [HousesController::class, 'landing'])->where('slug', '.*')->name('houses.landing');
    });
});
