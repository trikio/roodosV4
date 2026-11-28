"""Avisos repetidos: el mismo auto publicado en el sitio de la automotora, MercadoLibre y autosusados.

Dos avisos activos del mismo país, modelo, año, km y precio son el mismo auto. Se deja uno (el más antiguo
con foto) y los demás quedan en `roodos.car_duplicates`, que el índice de Manticore excluye. No se toca
`cars.status`: el scraper lo vuelve a 1 cada vez que ve el aviso.

Corre cada hora (:50), antes de que producción reindexe (:00). La tabla se rehace entera en una
transacción, así que si el original vence, la copia vuelve a mostrarse en la siguiente pasada.
"""

from . import db

# Con menos km pueden ser autos nuevos iguales de distintas automotoras, que sí son avisos distintos.
MIN_KM = 1000

REFRESH = f"""
INSERT INTO roodos.car_duplicates (car_id, original_id)
SELECT c.id, k.keep_id
FROM roodos.cars c
JOIN (
    SELECT id_country, id_car_model, year, km, price,
           COALESCE(MIN(CASE WHEN image <> '' THEN id END), MIN(id)) AS keep_id
    FROM roodos.cars
    WHERE status = 1 AND id_car_model > 0 AND year > 0 AND km >= {MIN_KM} AND price > 0
    GROUP BY id_country, id_car_model, year, km, price
    HAVING COUNT(*) > 1
) k ON c.id_country = k.id_country AND c.id_car_model = k.id_car_model
   AND c.year = k.year AND c.km = k.km AND c.price = k.price
WHERE c.status = 1 AND c.id <> k.keep_id
"""


def refresh():
    conn = db.connect()
    conn.autocommit = False
    cur = conn.cursor()
    try:
        cur.execute("DELETE FROM roodos.car_duplicates")
        cur.execute(REFRESH)
        hidden = cur.rowcount
        conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        cur.close()
    rows = db.all(conn, "SELECT c.id_country, COUNT(*) n FROM roodos.car_duplicates d "
                        "JOIN roodos.cars c ON c.id = d.car_id GROUP BY c.id_country ORDER BY c.id_country")
    conn.close()
    print(f"avisos repetidos ocultos: {hidden} (" + ", ".join(f"{r['id_country']} {r['n']}" for r in rows) + ")")
