-- Base de monitoreo de nexo, separada de `roodos` (que es la que lee producción).
-- Se aplica con `bin/nexo db-init`; es idempotente.

CREATE DATABASE IF NOT EXISTS nexo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Copia de nexo/monitor/sources.py, para cruzar con las demás tablas.
CREATE TABLE IF NOT EXISTS nexo.sources (
  id            VARCHAR(64)  NOT NULL PRIMARY KEY,
  vertical      VARCHAR(10)  NOT NULL,
  country       VARCHAR(3)   NOT NULL,
  name          VARCHAR(100) NOT NULL,
  hosts         VARCHAR(500) NOT NULL,
  schedule      VARCHAR(50)  NOT NULL,
  full_crawl    TINYINT(1)   NOT NULL DEFAULT 0,
  enabled       TINYINT(1)   NOT NULL DEFAULT 1,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Una fila por ejecución de una fuente.
CREATE TABLE IF NOT EXISTS nexo.runs (
  id            BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_id     VARCHAR(64)  NOT NULL,
  started_at    DATETIME     NOT NULL,
  finished_at   DATETIME     NULL,
  exit_code     INT          NULL,
  outcome       VARCHAR(10)  NULL,  -- ok | empty | drop | failed
  seen          INT          NULL,  -- avisos que la ejecución tocó (nuevos + actualizados)
  inserted      INT          NULL,
  log_errors    INT          NULL,
  finish_reason VARCHAR(50)  NULL,
  error_excerpt VARCHAR(500) NULL,
  KEY idx_runs_source (source_id, started_at)
);

-- Foto diaria por fuente.
CREATE TABLE IF NOT EXISTS nexo.daily_stats (
  day             DATE        NOT NULL,
  source_id       VARCHAR(64) NOT NULL,
  active          INT         NOT NULL,
  seen_24h        INT         NOT NULL,
  new_24h         INT         NOT NULL,
  stale           INT         NOT NULL,  -- activos sin verse en EXPIRE_DAYS
  deactivated     INT         NOT NULL,
  images_checked  INT         NOT NULL,
  images_broken   INT         NOT NULL,
  last_seen       DATETIME    NULL,      -- último aviso de la fuente que se vio
  PRIMARY KEY (day, source_id)
);

-- Alertas abiertas y cerradas; solo puede haber una abierta por (kind, source_id).
CREATE TABLE IF NOT EXISTS nexo.alerts (
  id           BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind         VARCHAR(20)  NOT NULL,  -- run | overdue | images | tunnel | disk
  source_id    VARCHAR(64)  NOT NULL DEFAULT '',
  message      VARCHAR(1000) NOT NULL,
  opened_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_at  DATETIME     NULL,
  KEY idx_alerts_open (resolved_at, kind, source_id)
);

-- Revisión por muestreo de las imágenes de los avisos activos.
CREATE TABLE IF NOT EXISTS nexo.image_checks (
  id          BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_id   VARCHAR(64)  NOT NULL,
  car_id      INT          NOT NULL,
  field       VARCHAR(10)  NOT NULL,  -- image (miniatura en R2) | image_big (original en la fuente)
  url         VARCHAR(255) NOT NULL,
  http_status INT          NULL,
  ok          TINYINT(1)   NOT NULL,
  checked_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_image_checks (checked_at, source_id)
);

-- Sitios de autos y de casas encontrados en internet que todavía no son fuente.
CREATE TABLE IF NOT EXISTS nexo.candidates (
  id          BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  host        VARCHAR(190) NOT NULL UNIQUE,
  country     VARCHAR(3)   NOT NULL,
  vertical    VARCHAR(10)  NOT NULL DEFAULT 'autos',  -- autos | casas
  url         VARCHAR(500) NOT NULL,
  score       INT          NOT NULL,
  query       VARCHAR(200) NOT NULL,
  status      VARCHAR(12)  NOT NULL DEFAULT 'new',  -- new | adapting | review | approved | rejected | blocked (robots.txt)
  notes       TEXT         NULL,
  first_seen  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Automotoras con sitio propio que recorre el spider genérico `dealers` (una fuente por país).
CREATE TABLE IF NOT EXISTS nexo.dealer_sites (
  host         VARCHAR(190) NOT NULL PRIMARY KEY,  -- sin www.
  country      VARCHAR(3)   NOT NULL,
  name         VARCHAR(100) NULL,
  status       VARCHAR(10)  NOT NULL DEFAULT 'review',  -- review | active | rejected | paused
  test_items   INT          NOT NULL DEFAULT 0,          -- avisos válidos en la prueba
  sample       TEXT         NULL,                        -- 3 avisos de ejemplo de la prueba
  tested_at    DATETIME     NULL,
  approved_at  DATETIME     NULL,
  KEY idx_dealer_sites (country, status)
);

-- Historial de precios de los autos: una fila al entrar el aviso y otra cada vez que su precio cambia.
-- `roodos.cars` solo guarda el último precio; esto permite graficar precios en el tiempo y mostrar bajadas.
-- Lo llenan los triggers de abajo, así que cubre a todos los scripts que escriben en `cars`.
CREATE TABLE IF NOT EXISTS nexo.car_prices (
  car_id      BIGINT UNSIGNED NOT NULL,
  price       BIGINT          NOT NULL,
  changed_at  DATETIME        NOT NULL,
  PRIMARY KEY (car_id, changed_at),
  KEY idx_car_prices_date (changed_at)
);

-- Punto de partida: el precio actual de los avisos que todavía no tienen historial.
INSERT IGNORE INTO nexo.car_prices (car_id, price, changed_at)
SELECT c.id, c.price, COALESCE(c.updated, c.created, NOW())
FROM roodos.cars c
WHERE c.price > 0 AND NOT EXISTS (SELECT 1 FROM nexo.car_prices p WHERE p.car_id = c.id);

DROP TRIGGER IF EXISTS roodos.cars_price_insert;
CREATE TRIGGER roodos.cars_price_insert AFTER INSERT ON roodos.cars FOR EACH ROW
  INSERT IGNORE INTO nexo.car_prices (car_id, price, changed_at)
  SELECT NEW.id, NEW.price, NOW() FROM DUAL WHERE NEW.price > 0;

DROP TRIGGER IF EXISTS roodos.cars_price_update;
CREATE TRIGGER roodos.cars_price_update AFTER UPDATE ON roodos.cars FOR EACH ROW
  INSERT INTO nexo.car_prices (car_id, price, changed_at)
  SELECT NEW.id, NEW.price, NOW() FROM DUAL WHERE NEW.price > 0 AND NOT (NEW.price <=> OLD.price)
  ON DUPLICATE KEY UPDATE price = VALUES(price);

-- Avisos repetidos (mismo país, modelo, año, km y precio): los rehace `bin/nexo duplicates` cada hora y
-- el índice de Manticore los excluye. Va en `roodos` porque producción solo lee esa base.
CREATE TABLE IF NOT EXISTS roodos.car_duplicates (
  car_id       BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  original_id  BIGINT UNSIGNED NOT NULL,
  KEY idx_car_duplicates_original (original_id)
);

-- Moneda del aviso cuando no es la del país (casas de Perú en dólares, de Infocasas): `price` queda en
-- moneda local para filtrar y ordenar, y `price_original` es el precio publicado en `currency`.
-- MySQL no tiene ADD COLUMN IF NOT EXISTS: se agrega solo si falta.
SET @add_house_currency = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = 'roodos' AND TABLE_NAME = 'houses' AND COLUMN_NAME = 'currency') = 0,
  'ALTER TABLE roodos.houses ADD COLUMN currency CHAR(3) NULL, ADD COLUMN price_original INT UNSIGNED NULL',
  'SELECT 1');
PREPARE add_house_currency FROM @add_house_currency;
EXECUTE add_house_currency;
DEALLOCATE PREPARE add_house_currency;
