@extends('layouts.marketplace')

@php
    $pageTitle = isset($slugData) ? $slugData['title'] : (!empty($searchQuery) ? ucfirst($searchQuery) : 'Casas');
    $countryCodeForCurrency = strtoupper((string) (request()->route('country') ?: ($country ?? '')));
    if ($countryCodeForCurrency === '') {
        $host = request()->getHost();
        if (preg_match('/^casas\.roodos\.([^.]+)$/', $host, $matches)) {
            $countryCodeForCurrency = strtoupper($matches[1]);
        }
    }
    $currencySymbol = config('countries.currency.' . $countryCodeForCurrency, '$');
    $metaDescription = $pageTitle;
    $htmlTitle = null;
    $landingStats = $slugData['stats'] ?? null;
    if (!empty($slugData['generated'])) {
        $htmlTitle = \App\Support\HouseLandings::snippetTitle($pageTitle, $houses->total()) . ' | Roodos';
        $metaDescription = \App\Support\HouseLandings::snippetDescription($pageTitle, $houses->total(), $landingStats, $currencySymbol);
    } elseif (isset($slugData)) {
        $sampleTitles = $houses->take(3)->pluck('title')->filter()->implode(', ');
        $metaDescription = $houses->total() . ' anuncios para ' . $pageTitle . '.';
        if ($sampleTitles !== '') {
            $metaDescription .= ' ' . $sampleTitles;
        }
    }
    $adsKeyword = trim((string) ($searchQuery ?? ''));
    if ($adsKeyword === '' && isset($slugData['title'])) {
        $adsKeyword = trim((string) $slugData['title']);
    }
    if ($adsKeyword === '') {
        $adsKeyword = trim((string) request('q', ''));
    }
    // A landing with no ads (Peru and Ecuador until they have a house source) is an empty page: kept
    // out of Google until ads come back.
    $isCleanLanding = isset($slugData) && trim((string) request()->getQueryString()) === '' && $houses->total() > 0;
    $robotsContent = $isCleanLanding ? 'index,follow' : 'noindex,follow';
    $currentOrder = request('order');
    if (empty($currentOrder)) {
        $currentOrder = match (request('sort')) {
            'price_low' => 'priceasc',
            'price_high' => 'pricedesc',
            default => '',
        };
    }
@endphp

@section('page_title', $pageTitle)
@section('meta_description', $metaDescription)
@if($htmlTitle)
@section('html_title', $htmlTitle)
@endif
@section('robots_content', $robotsContent)
@if(isset($slugData))
@section('canonical_url', url()->current())
@endif

@section('content')
@if(request()->routeIs('houses.index'))
@include('partials.mixpanel-search', [
    'vertical' => 'casas',
    'results' => $houses,
    'order' => $currentOrder,
    'filterKeys' => ['operation', 'type', 'location', 'city', 'min_price', 'max_price', 'rooms', 'bath', 'min_size', 'max_size'],
])
@elseif(isset($slugData))
@include('partials.mixpanel-landing', ['vertical' => 'casas', 'results' => $houses])
@endif
<div class="lg:hidden sticky top-0 z-30 bg-white border-b border-gray-200 shadow-sm">
    <div class="max-w-7xl mx-auto px-4 py-2 flex items-center justify-between">
        <button
            id="mobile-filters-btn"
            class="flex items-center gap-2 bg-gray-800 hover:bg-gray-900 text-white px-4 py-2 rounded-lg font-medium flex-shrink-0 text-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2a1 1 0 01-.293.707L13 13.414V19a1 1 0 01-.553.894l-4 2A1 1 0 017 21v-7.586L3.293 6.707A1 1 0 013 6V4z" />
            </svg>
            Filtros
        </button>
        <select name="order" class="sort-order-select px-2 py-1.5 border border-gray-300 rounded-lg text-gray-700 text-xs">
            <option value="" {{ $currentOrder === '' ? 'selected' : '' }}>Más recientes</option>
            <option value="priceasc" {{ $currentOrder === 'priceasc' ? 'selected' : '' }}>Precio: menor a mayor</option>
            <option value="pricedesc" {{ $currentOrder === 'pricedesc' ? 'selected' : '' }}>Precio: mayor a menor</option>
            <option value="sizeasc" {{ $currentOrder === 'sizeasc' ? 'selected' : '' }}>Tamaño: menor a mayor</option>
            <option value="sizedesc" {{ $currentOrder === 'sizedesc' ? 'selected' : '' }}>Tamaño: mayor a menor</option>
        </select>
    </div>
</div>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
    <div class="flex items-center gap-2 text-sm text-gray-600 mb-6">
        <a href="/" class="hover:text-gray-900">Inicio</a>
        <span>></span>
        <span>{{ $pageTitle }}</span>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-[220px_1fr] gap-6">
        <aside class="hidden lg:block">
            <div class="space-y-4">
                @include('houses._filters')
            </div>
        </aside>

        <div>
            <div class="flex items-center justify-between mb-6">
                <div>
                    <h1 class="text-3xl font-bold text-gray-900">{{ $pageTitle }}</h1>
                    <p class="text-gray-600 mt-1">{{ number_format($houses->total(), 0, ',', '.') }} resultados encontrados</p>
                </div>
                <div class="hidden lg:block">
                    <select name="order" class="sort-order-select px-4 py-2 border border-gray-300 rounded-lg text-gray-700">
                        <option value="" {{ $currentOrder === '' ? 'selected' : '' }}>Más recientes</option>
                        <option value="priceasc" {{ $currentOrder === 'priceasc' ? 'selected' : '' }}>Precio: menor a mayor</option>
                        <option value="pricedesc" {{ $currentOrder === 'pricedesc' ? 'selected' : '' }}>Precio: mayor a menor</option>
                        <option value="sizeasc" {{ $currentOrder === 'sizeasc' ? 'selected' : '' }}>Tamaño: menor a mayor</option>
                        <option value="sizedesc" {{ $currentOrder === 'sizedesc' ? 'selected' : '' }}>Tamaño: mayor a menor</option>
                    </select>
                </div>
            </div>

            @if($landingStats && !request()->getQueryString())
            @php
                $landingMoney = fn ($amount) => $currencySymbol . ' ' . number_format($amount, 0, ',', '.');
            @endphp
            <div class="mb-6 grid grid-cols-1 sm:grid-cols-3 gap-3" data-landing-stats>
                <div class="bg-white border border-gray-200 rounded-lg p-4">
                    <p class="text-sm text-gray-500">Precio mediano</p>
                    <p class="text-xl font-bold text-gray-900">{{ $landingMoney($landingStats['price']) }}</p>
                </div>
                @if($landingStats['per_m2'] && $landingStats['size'] && $landingStats['price'] >= $landingStats['size'])
                <div class="bg-white border border-gray-200 rounded-lg p-4">
                    <p class="text-sm text-gray-500">Precio por m²</p>
                    <p class="text-xl font-bold text-gray-900">{{ $landingMoney($landingStats['per_m2']['median']) }}</p>
                    <p class="text-xs text-gray-500">La mitad entre {{ $landingMoney($landingStats['per_m2']['low']) }} y {{ $landingMoney($landingStats['per_m2']['high']) }}</p>
                </div>
                @endif
                @if($landingStats['size'])
                <div class="bg-white border border-gray-200 rounded-lg p-4">
                    <p class="text-sm text-gray-500">Superficie mediana</p>
                    <p class="text-xl font-bold text-gray-900">{{ number_format($landingStats['size'], 0, ',', '.') }} m²</p>
                </div>
                @endif
            </div>
            @endif


            <div class="grid grid-cols-1 lg:grid-cols-[1fr_300px] gap-6 mb-8">
                <div>
                    {{--
                    <div id="afscontainer1" class="mb-4"></div>
                    <script type="text/javascript" charset="utf-8">
                        var pageOptions = {
                            "pubId": "partner-pub-4474623749606512",
                            "query": @json($adsKeyword),
                            "styleId": "6494563446",
                            "adsafe": "high"
                        };

                        var adblock1 = {
                            "container": "afscontainer1",
                            "number": 2
                        };

                        var adblock2 = {
                            "container": "afscontainer2",
                            "number": 4
                        };

                        _googCsa('ads', pageOptions, adblock1, adblock2);
                    </script>
                    --}}
                    @forelse($houses as $house)
                    <a href="/casa/{{ $house->id }}" rel="nofollow" class="block mb-4 js-result-link">
                    <div class="flex flex-col bg-white rounded-lg overflow-hidden shadow hover:shadow-lg transition p-4">
                        <h2 class="font-bold text-lg text-gray-900 mb-2 w-full line-clamp-2">{{ $house->title }}</h2>

                        <div class="flex">
                            <div class="flex-shrink-0 w-36 h-36 max-w-[150px] max-h-[150px] bg-gray-200 overflow-hidden rounded-lg">
                                @if($house->image_url)
                                    @if($loop->first)
                                        <img
                                            src="{{ $house->image_url }}"
                                            alt="{{ $house->title }}"
                                            class="w-full h-full object-cover"
                                            loading="eager"
                                            decoding="async"
                                            fetchpriority="high"
                                        >
                                    @else
                                        <img
                                            src="data:image/gif;base64,R0lGODlhAQABAAAAACw="
                                            data-src="{{ $house->image_url }}"
                                            alt="{{ $house->title }}"
                                            class="w-full h-full object-cover lazy-house-image"
                                            loading="lazy"
                                            decoding="async"
                                            fetchpriority="low"
                                        >
                                    @endif
                                @else
                                    <div class="w-full h-full flex items-center justify-center bg-gray-100">
                                        <img
                                            src="https://casas.roodos.cl/assets/img/houses_logo_v2.png"
                                            alt="Casas Roodos"
                                            class="w-16 h-16 object-contain grayscale opacity-35"
                                            onerror="this.onerror=null;this.src='{{ asset('assets/img/houses_logo_v2.png') }}';"
                                        >
                                    </div>
                                @endif
                            </div>

                            <div class="ml-4 flex-1">
                                @php
                                    $shownPrice = \App\Support\HousePrice::shown((int) $house->price, $house->currency ?? '', (int) ($house->price_original ?? 0), $currencySymbol);
                                @endphp
                                <p class="text-2xl font-bold text-gray-900 mb-3">
                                    {{ $shownPrice['main'] }}
                                    @if($shownPrice['local'])<span class="text-sm font-normal text-gray-500 ml-1">{{ $shownPrice['local'] }}</span>@endif
                                </p>
                                @php
                                    $houseMetaParts = array_values(array_filter([
                                        $house->operation,
                                        $house->type,
                                        $house->location,
                                        $house->city,
                                    ], fn ($value) => filled($value)));
                                @endphp
                                <p class="text-sm text-gray-600 mb-4 line-clamp-2">
                                    {{ implode(' - ', $houseMetaParts) }}
                                </p>
                                <p class="text-xs text-gray-500">
                                    {{ $house->rooms }} habitaciones · {{ $house->bath }} baños · {{ $house->size }} m²
                                </p>
                            </div>
                        </div>
                    </div>
                    </a>
                    @empty
                    <div class="py-12 text-center">
                        <p class="text-gray-600 text-lg">No hay casas que coincidan con tus filtros.</p>
                    </div>
                    @endforelse

                    {{-- <div id="afscontainer2" class="mt-6"></div> --}}

                    @if($houses->hasPages())
                    <div class="mt-8">
                        {{ $houses->onEachSide(0)->appends(request()->query())->links('vendor.pagination.tailwind') }}
                    </div>
                    @endif

                    @if(!empty($landingLinks))
                    <section class="mt-10">
                        <h2 class="text-lg font-bold text-gray-900 mb-3">Búsquedas relacionadas</h2>
                        <ul class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2">
                            @foreach($landingLinks as $link)
                            <li><a href="{{ $link['url'] }}" class="text-sm text-[#008bea] hover:underline">{{ $link['title'] }}</a></li>
                            @endforeach
                        </ul>
                    </section>
                    @endif
                </div>

                <div class="hidden lg:block">
                    <div class="sticky top-6">
                        <div class="w-[300px] h-[600px] rounded-lg border border-gray-200 shadow overflow-hidden bg-white flex items-center justify-center">
                            <ins
                                class="adsbygoogle js-adsense"
                                style="display:inline-block;width:300px;height:600px"
                                data-ad-client="ca-pub-4474623749606512"
                                data-ad-slot="4621188394"
                            ></ins>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div
        id="mobile-filters-modal"
        class="fixed inset-0 bg-black bg-opacity-50 z-50 hidden flex items-end justify-center">
        <div class="bg-white w-full max-w-md rounded-t-2xl shadow-lg flex flex-col max-h-[90vh]">
            <div class="flex items-center justify-between px-6 pt-5 pb-3 border-b border-gray-200 flex-shrink-0">
                <span class="text-lg font-bold">Filtros</span>
                <button
                    id="close-filters-btn"
                    class="text-gray-400 hover:text-gray-700 text-3xl leading-none">
                    &times;
                </button>
            </div>
            <div class="overflow-y-auto flex-1 px-6 py-4">
                <form method="GET" action="{{ url()->current() }}" id="mobile-filters-form" class="space-y-6">
                    <input type="hidden" name="operation" id="modal-operation-input" value="{{ request('operation') }}">
                    <input type="hidden" name="type" id="modal-type-input" value="{{ request('type') }}">
                    <input type="hidden" name="location" id="modal-location-input" value="{{ request('location') }}">
                    <input type="hidden" name="city" id="modal-city-input" value="{{ request('city') }}">
                    @include('houses._filters')
                </form>
            </div>
            <div class="px-6 py-4 border-t border-gray-200 flex-shrink-0">
                <button type="submit" form="mobile-filters-form" class="w-full bg-[#008bea] hover:bg-[#007acc] text-white py-3 rounded-lg font-medium">
                    Aplicar filtros
                </button>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const isDesktopViewport = () => window.matchMedia('(min-width: 1024px)').matches;

            const syncResultLinksTarget = () => {
                document.querySelectorAll('.js-result-link').forEach((link) => {
                    if (isDesktopViewport()) {
                        link.setAttribute('target', '_blank');
                        link.setAttribute('rel', 'nofollow noopener noreferrer');
                    } else {
                        link.removeAttribute('target');
                        link.setAttribute('rel', 'nofollow');
                    }
                });
            };

            syncResultLinksTarget();
            window.addEventListener('resize', syncResultLinksTarget);
            window.addEventListener('orientationchange', syncResultLinksTarget);

            const filtersBtn = document.getElementById('mobile-filters-btn');
            const filtersModal = document.getElementById('mobile-filters-modal');
            const closeFiltersBtn = document.getElementById('close-filters-btn');

            filtersBtn.addEventListener('click', () => {
                filtersModal.classList.remove('hidden');
            });

            closeFiltersBtn.addEventListener('click', () => {
                filtersModal.classList.add('hidden');
            });

            document.querySelectorAll('.filter-link').forEach(link => {
                link.addEventListener('click', (e) => {
                    e.preventDefault();
                    const uri = link.getAttribute('data-uri');
                    const inModal = link.closest('#mobile-filters-form');

                    if (inModal) {
                        const url = new URL(uri, window.location.origin);
                        const params = url.searchParams;

                        if (params.has('operation')) {
                            document.getElementById('modal-operation-input').value = params.get('operation');
                        }
                        if (params.has('type')) {
                            document.getElementById('modal-type-input').value = params.get('type');
                        }
                        if (params.has('location')) {
                            document.getElementById('modal-location-input').value = params.get('location');
                        }
                        if (params.has('city')) {
                            document.getElementById('modal-city-input').value = params.get('city');
                        }

                        link.closest('ul').querySelectorAll('.filter-link').forEach(l => l.classList.remove('font-semibold'));
                        link.classList.add('font-semibold');
                    } else {
                        window.location.href = uri;
                    }
                });
            });

            document.querySelectorAll('select[name^="min_"], select[name^="max_"], select[name="rooms"], select[name="bath"]').forEach(select => {
                const inModal = select.closest('#mobile-filters-form');

                if (!inModal) {
                    select.addEventListener('change', () => {
                        const form = document.createElement('form');
                        form.method = 'GET';
                        form.action = '{{ url()->current() }}';

                        const params = new URLSearchParams(window.location.search);
                        params.set(select.name, select.value);

                        params.forEach((value, key) => {
                            if (value) {
                                const input = document.createElement('input');
                                input.type = 'hidden';
                                input.name = key;
                                input.value = value;
                                form.appendChild(input);
                            }
                        });

                        document.body.appendChild(form);
                        form.submit();
                    });
                }
            });

            const lazyImages = document.querySelectorAll('img.lazy-house-image[data-src]');
            if ('IntersectionObserver' in window) {
                const observer = new IntersectionObserver((entries, obs) => {
                    entries.forEach((entry) => {
                        if (!entry.isIntersecting) {
                            return;
                        }

                        const img = entry.target;
                        const dataSrc = img.getAttribute('data-src');
                        if (dataSrc) {
                            img.setAttribute('src', dataSrc);
                            img.removeAttribute('data-src');
                        }
                        img.classList.remove('lazy-house-image');
                        obs.unobserve(img);
                    });
                }, {
                    rootMargin: '250px 0px',
                    threshold: 0.01
                });

                lazyImages.forEach((img) => observer.observe(img));
            } else {
                lazyImages.forEach((img) => {
                    const dataSrc = img.getAttribute('data-src');
                    if (dataSrc) {
                        img.setAttribute('src', dataSrc);
                        img.removeAttribute('data-src');
                    }
                    img.classList.remove('lazy-house-image');
                });
            }

            document.querySelectorAll('.sort-order-select').forEach(select => {
                select.addEventListener('change', () => {
                    const params = new URLSearchParams(window.location.search);
                    const value = select.value;

                    if (value) {
                        params.set('order', value);
                    } else {
                        params.delete('order');
                    }

                    params.delete('sort');
                    params.delete('page');

                    const query = params.toString();
                    window.location.href = query
                        ? '{{ url()->current() }}?' + query
                        : '{{ url()->current() }}';
                });
            });

            document.querySelectorAll('.toggle-filter-options').forEach((button) => {
                button.addEventListener('click', () => {
                    const group = button.closest('[data-filter-group]');
                    if (!group) {
                        return;
                    }

                    const extraItems = group.querySelectorAll('.filter-extra-option');
                    const isExpanded = button.dataset.expanded === 'true';

                    extraItems.forEach((item) => item.classList.toggle('hidden', isExpanded));
                    button.dataset.expanded = isExpanded ? 'false' : 'true';
                    button.textContent = isExpanded
                        ? button.dataset.openText
                        : button.dataset.closeText;
                });
            });
        });
    </script>
</div>
@endsection
