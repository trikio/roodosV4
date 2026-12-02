import argparse
import os
import subprocess
import sys

from . import cars, cron, daily, db, dealers, duplicates, hunt, images, landings, runner, sources
from .config import ROOT
from .fmt import day, label, num


def main():
    parser = argparse.ArgumentParser(prog="nexo", description="Scrapers de Roodos y su monitoreo.")
    commands = parser.add_subparsers(dest="command", required=True)
    run = commands.add_parser("run", help="ejecuta una fuente y la registra")
    run.add_argument("source", choices=sorted(sources.BY_ID))
    sources_parser = commands.add_parser("sources", help="lista las fuentes con su última ejecución")
    sources_parser.add_argument("--ids", action="store_true", help="solo los ids de las fuentes activas")
    commands.add_parser("daily", help="foto diaria, vencidos, alertas y resumen por Telegram")
    commands.add_parser("images", help="revisa por muestreo las imágenes de los avisos activos")
    commands.add_parser("hunt", help="busca fuentes candidatas en internet")
    commands.add_parser("duplicates", help="marca los avisos repetidos para que el índice los excluya (cada hora)")
    dealers_parser = commands.add_parser("dealers", help="automotoras chicas: probar, listar, aprobar")
    dealers_parser.add_argument("action", choices=["probe", "review", "list", "approve", "reject", "pause"])
    dealers_parser.add_argument("hosts", nargs="*")
    dealers_parser.add_argument("--all", action="store_true", help="con approve: todas las que están en revisión")
    cron_parser = commands.add_parser("cron", help="instala el bloque de nexo en el crontab")
    cron_parser.add_argument("--print", action="store_true", help="solo muestra el crontab resultante")
    landings_parser = commands.add_parser("landings", help="crea landings marca + modelo + año y limpia las demás (semanal)")
    landings_parser.add_argument("--apply", action="store_true", help="crear las landings nuevas (el cron ya lo hace, salvo LANDINGS_AUTO_APPLY=0)")
    landings_parser.add_argument("--apply-clean", action="store_true", help="bajar landings con 301/410 (sin esto solo reporta, salvo LANDINGS_AUTO_CLEAN=1)")
    landings_parser.add_argument("--force", action="store_true", help="con --apply-clean: aplicar aunque la limpieza supere el freno")
    landings_parser.add_argument("--countries", help="países separados por coma (por defecto cl,mx,pe,ec)")
    landings_parser.add_argument("--setup", action="store_true", help="solo genera la config de Manticore de nexo")
    commands.add_parser("update", help="trae los cambios del repo y reinstala si hubo")
    commands.add_parser("db-init", help="crea o completa la base nexo")
    deactivate_parser = commands.add_parser("deactivate", help="desactiva todos los avisos activos de una fuente")
    deactivate_parser.add_argument("source", choices=sorted(sources.BY_ID))
    deactivate_parser.add_argument("--yes", action="store_true", help="aplicarlo; sin esto solo cuenta")
    args = parser.parse_args()

    if args.command == "run":
        outcome = runner.run(sources.BY_ID[args.source])
        sys.exit(0 if outcome in (None, "ok") else 1)
    elif args.command == "sources":
        if args.ids:
            print("\n".join(source.id for source in sources.SOURCES if source.enabled))
        else:
            list_sources()
    elif args.command == "daily":
        daily.daily()
    elif args.command == "images":
        images.run()
    elif args.command == "hunt":
        hunt.run()
    elif args.command == "duplicates":
        duplicates.refresh()
    elif args.command == "dealers":
        if args.action == "probe":
            dealers.probe()
        elif args.action == "review":
            dealers.review()
        elif args.action == "list":
            dealers.list_sites()
        elif args.action == "approve" and args.all:
            dealers.approve_all_review()
        else:
            status = {"approve": "active", "reject": "rejected", "pause": "paused"}[args.action]
            dealers.set_status(args.hosts, status)
    elif args.command == "cron":
        if args.print:
            current = subprocess.run(["crontab", "-l"], capture_output=True, text=True).stdout
            print(cron.merged(current), end="")
        else:
            cron.install()
    elif args.command == "landings":
        if args.setup:
            landings.setup()
        else:
            countries = args.countries.split(",") if args.countries else None
            landings.run(countries, apply=True if args.apply else None,
                         apply_clean=True if args.apply_clean else None, force=args.force)
    elif args.command == "update":
        update()
    elif args.command == "db-init":
        db_init()
    elif args.command == "deactivate":
        deactivate(sources.BY_ID[args.source], args.yes)


def list_sources():
    conn = db.connect()
    for source in sources.SOURCES:
        last = db.one(
            conn,
            "SELECT started_at, outcome, seen FROM nexo.runs WHERE source_id=%s AND finished_at IS NOT NULL "
            "ORDER BY started_at DESC LIMIT 1",
            (source.id,),
        )
        status = f"{last['outcome']:<6} {num(last['seen']):>7} el {day(last['started_at'])}" if last else "sin ejecuciones"
        print(f"{source.id:<32} {label(source):<26} {source.schedule:<12} {status}")


def update():
    """Trae main y, si cambió algo, reinstala el crontab y reinicia el dashboard."""
    repo = ROOT.parent
    head = lambda: subprocess.run(["git", "-C", repo, "rev-parse", "HEAD"], capture_output=True, text=True).stdout.strip()
    before = head()
    subprocess.run(["git", "-C", repo, "pull", "--ff-only", "-q"], check=True)
    if head() == before:
        return
    print(f"actualizado {before[:7]} -> {head()[:7]}")
    changed = subprocess.run(["git", "-C", repo, "diff", "--name-only", before, "HEAD"], capture_output=True, text=True).stdout.split()
    # Las landings usan los comandos de Laravel del repo (solo si ya se instaló, ver README).
    if "composer.lock" in changed and (repo / "vendor").is_dir():
        # NEXO_COMPOSER: cómo correr Composer en nexo, entre comillas porque los scripts .sh hacen `source .env`
        # (p. ej. "php8.3 /home/trikio/.local/share/composer/composer.phar"). COMPOSER_IGNORE_PLATFORM_REQ,
        # si hace falta, va en el mismo .env y Composer lo lee del entorno.
        composer = [os.path.expanduser(part) for part in os.getenv("NEXO_COMPOSER", "composer").split()]
        result = subprocess.run([*composer, "install", "--no-dev", "--no-interaction", "--quiet"], cwd=repo)
        if result.returncode != 0:
            print(f"composer install falló ({result.returncode}); las landings usan las dependencias anteriores")
    # Columnas y tablas nuevas antes que el código que las usa (nexo.sql es idempotente).
    if "nexo/sql/nexo.sql" in changed:
        db_init()
    if "server-conf/manticoresearch/manticore.conf" in changed and landings.MANTICORE_CONF.exists():
        landings.setup()
    # En un proceso nuevo: este todavía tiene cargado el código anterior al pull.
    subprocess.run([ROOT / "bin" / "nexo", "cron"], check=True)
    subprocess.run(["systemctl", "--user", "restart", "nexo-dashboard"])


def deactivate(source, apply):
    """Para fuentes que ya no se pueden actualizar: sus avisos salen de producción en la siguiente reindexación."""
    conn = db.connect()
    condition, params = cars.where(conn, source)
    if apply:
        affected, _ = db.execute(conn, f"UPDATE {source.table} SET status = 0 WHERE {condition} AND status = 1", params)
        print(f"{label(source)}: {num(affected)} avisos desactivados")
    else:
        row = db.one(conn, f"SELECT COUNT(*) AS n FROM {source.table} WHERE {condition} AND status = 1", params)
        print(f"{label(source)}: {num(row['n'])} avisos activos (agrega --yes para desactivarlos)")
    conn.close()


def db_init():
    with open(ROOT / "sql" / "nexo.sql") as sql:
        subprocess.run(
            ["mysql", "-h", os.getenv("MYSQL_HOST", "localhost"), "-P", os.getenv("MYSQL_PORT", "3306"),
             "-u", os.getenv("MYSQL_USER", "trikio")],
            stdin=sql, check=True, env={**os.environ, "MYSQL_PWD": os.getenv("MYSQL_PASSWORD", "")},
        )
    conn = db.connect()
    sources.sync(conn)
    conn.close()
    print("base nexo lista")


if __name__ == "__main__":
    main()
