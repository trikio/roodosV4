"""Infocasas Perú (infocasas.com.pe): casas y departamentos en venta y alquiler (~33.700 en dic-2026).

Es la única fuente de casas de Perú que responde: Urbania, Adondevivir y Nexo Inmobiliario dan 403 y
MercadoLibre pide login (como con los autos). robots.txt solo cierra combinaciones "-y-" de los
listados, que no se usan.

Cada listado es una página Next.js con los avisos en __NEXT_DATA__ (21 por página): precio y moneda,
dormitorios, baños, m², departamento (state) y distrito (neighbourhood). Una búsqueda solo se puede
paginar hasta ~10.000 resultados (página 476); departamentos en venta tiene ~22.500, así que las
búsquedas más grandes se parten por dormitorios y luego por estado (a estrenar / usados / en
construcción). La búsqueda sin partir se recorre igual hasta el tope, por los avisos sin dormitorios.

Casi toda la venta está en dólares: `price` va en soles (para filtrar y ordenar junto al resto) y
`currency`/`price_original` guardan el precio publicado, que es el que se muestra.
"""

import json
import re

import scrapy

from roodos_scraper.items import ListingItem

BASE = "https://www.infocasas.com.pe"
SECTIONS = [  # (ruta, house_operation, house_type): 1 Venta / 2 Arriendo, 1 Casa / 2 Departamento
    ("venta/casas", 1, 1),
    ("venta/departamentos", 1, 2),
    ("alquiler/casas", 2, 1),
    ("alquiler/departamentos", 2, 2),
]
PER_PAGE = 21
MAX_PAGE = 476  # más allá repite páginas anteriores
SPLITS = [
    ["monoambiente", "1-dormitorio", "2-dormitorios", "3-dormitorios", "4-dormitorios", "5-dormitorios"],
    ["a-estrenar", "usados", "en-construccion"],
]
# Soles por dólar hasta ver un aviso en soles, que trae el cambio del día del sitio.
PEN_PER_USD = 3.5
CURRENCIES = {"U$S": "USD", "US$": "USD", "S/": "PEN"}
MAX_PRICE_PEN = 60_000_000  # S/ 430.000.000 por un departamento de 70 m² es un error de tipeo

NEXT_DATA = re.compile(r'<script id="__NEXT_DATA__"[^>]*>(.*?)</script>', re.S)


def small_int(value):
    try:
        n = int(value)
    except (TypeError, ValueError):
        return None
    return n if 0 < n < 50 else None


def area(listing):
    """m² construidos: "97 m2" de la ficha técnica, o el campo m2. Valores enormes son errores de carga."""
    sheet = {t.get("field"): t.get("value") for t in listing.get("technicalSheet") or []}
    for raw in (sheet.get("m2Built"), listing.get("m2Built"), listing.get("m2"), listing.get("m2apto")):
        m = re.search(r"\d+(?:[.,]\d+)?", str(raw or ""))
        if m:
            value = int(float(m.group(0).replace(",", ".")))
            if 10 <= value <= 20000:
                return value
    return None


def names(locations, key):
    value = locations.get(key)
    if isinstance(value, dict):
        value = [value] if value.get("name") else []
    return [x["name"].strip() for x in value or [] if x.get("name")]


class CasasInfocasasPeSpider(scrapy.Spider):
    name = "casas_infocasas_pe"
    allowed_domains = ["www.infocasas.com.pe"]
    custom_settings = {
        # robots.txt cierra todo a "Scrapy" (una lista de bots copiada de GitHub) y abre los listados a
        # los demás: nos identificamos con nombre propio y seguimos sus reglas generales.
        "USER_AGENT": "Mozilla/5.0 (compatible; RoodosBot/1.0; +https://roodos.com/)",
        "CONCURRENT_REQUESTS": 2,
        "DOWNLOAD_DELAY": 1.0,
        "RANDOMIZE_DOWNLOAD_DELAY": True,
    }

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.seen = set()
        self.pen_per_usd = PEN_PER_USD

    def start_requests(self):
        for path, operation_id, type_id in SECTIONS:
            yield self._page(path, 1, operation_id, type_id, depth=0)

    def _page(self, path, page, operation_id, type_id, depth):
        url = f"{BASE}/{path}" + (f"/pagina{page}" if page > 1 else "")
        return scrapy.Request(url, callback=self.parse, cb_kwargs={
            "path": path, "page": page, "operation_id": operation_id, "type_id": type_id, "depth": depth})

    def parse(self, response, path, page, operation_id, type_id, depth):
        m = NEXT_DATA.search(response.text)
        if not m:
            raise ValueError(f"{response.url}: sin __NEXT_DATA__")
        result = (json.loads(m.group(1))["props"]["pageProps"].get("fetchResult") or {}).get("searchFast") or {}
        listings = result.get("data") or []

        if page == 1:
            total = int((result.get("paginatorInfo") or {}).get("total") or 0)
            pages = min(MAX_PAGE, -(-total // PER_PAGE))
            self.logger.info("Infocasas %s: %d avisos, %d páginas", path, total, pages)
            for next_page in range(2, pages + 1):
                yield self._page(path, next_page, operation_id, type_id, depth)
            if total > MAX_PAGE * PER_PAGE:
                if depth < len(SPLITS):
                    for part in SPLITS[depth]:
                        yield self._page(f"{path}/{part}", 1, operation_id, type_id, depth + 1)
                else:
                    self.logger.warning("Infocasas %s: %d avisos y no se puede partir más", path, total)

        # El cambio del sitio viene en los avisos en soles.
        for listing in listings:
            currency = (listing.get("price") or {}).get("currency") or {}
            if CURRENCIES.get(currency.get("name")) == "PEN" and 2.5 < float(currency.get("rate") or 0) < 6:
                self.pen_per_usd = float(currency["rate"])
                break

        for listing in listings:
            listing_id = listing.get("id")
            if not listing_id or listing_id in self.seen:
                continue
            self.seen.add(listing_id)
            item = self._item(listing, operation_id, type_id)
            if item:
                yield item

    def _item(self, listing, operation_id, type_id):
        link = listing.get("link") or ""
        title = " ".join((listing.get("title") or "").split())
        if not link.startswith("/") or not title:
            return None
        url = BASE + link.split("#")[0]

        price_info = listing.get("price") or {}
        currency = CURRENCIES.get(((price_info.get("currency") or {}).get("name") or "").strip())
        amount = price_info.get("amount")
        price = price_original = None
        if currency and amount and not price_info.get("hidePrice"):
            amount = int(float(amount))
            price = amount if currency == "PEN" else round(amount * self.pen_per_usd)
            if not 100 <= price <= MAX_PRICE_PEN:
                price = None
            elif currency == "USD":
                price_original = amount

        locations = listing.get("locations") or {}
        districts = names(locations, "neighbourhood") + names(locations, "commune") + names(locations, "city")
        states = names(locations, "state")
        location = " | ".join(districts + ["region:" + s for s in states]) or None
        address = ", ".join(districts[:1] + states[:1])

        rooms = small_int(listing.get("bedrooms"))
        bath = small_int(listing.get("bathrooms"))
        size = area(listing)
        shown_price = None
        if price_original:
            shown_price = "US$ " + f"{price_original:,}".replace(",", ".")
        details = [f"{rooms} dormitorios" if rooms else None, f"{bath} baños" if bath else None,
                   f"{size} m²" if size else None, address or None, shown_price,
                   "Proyecto" if listing.get("isProject") else None]

        image = listing.get("img") or next((x.get("image") for x in listing.get("images") or [] if x.get("image")), None)

        item = ListingItem()
        item["vertical"] = "house"
        item["source_name"] = self.name
        item["source_label"] = "Infocasas"
        item["country"] = "pe"
        item["url"] = url[:250]
        item["slug"] = link.rstrip("/").split("/")[-2][:255] if link.count("/") >= 2 else str(listing["id"])
        item["title"] = title[:250]
        item["image"] = image
        item["image_big"] = image
        item["details"] = " | ".join(x for x in details if x)[:2000]
        item["price"] = price
        item["currency"] = "USD" if price_original else None
        item["price_original"] = price_original
        item["external_id"] = str(listing["id"])
        item["location"] = location
        item["id_state"] = None
        item["id_city"] = None
        item["id_house_operation"] = operation_id
        item["id_house_type"] = type_id
        item["rooms"] = rooms
        item["bath"] = bath
        item["size"] = size
        return item
