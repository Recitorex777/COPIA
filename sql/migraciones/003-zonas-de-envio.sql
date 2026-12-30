-- Para bases que ya corrieron 002-precios-envios-y-2-pasos.sql. Se corre una sola vez, después de esa.
-- Las instalaciones nuevas no la necesitan: sql/schema.sql ya la incluye.
-- Las tarifas que ya existen quedan sin zona, o sea que valen para cualquier destino; no se pierde ningún dato.

SET NAMES utf8mb4;

ALTER TABLE tarifas_envio
  ADD COLUMN zona VARCHAR(60) NOT NULL DEFAULT '' AFTER paqueteria,
  DROP KEY paqueteria_kg,
  ADD UNIQUE KEY paqueteria_zona_kg (paqueteria, zona, hasta_kg);
