-- ============================================================================
-- Migración 019 · Precio en dólares, peso y medidas, tarifas de envío
--   - productos.precio_usd: solo si el precio se capturó en dólares. productos.precio sigue SIEMPRE en pesos
--     (lo usan notas, reportes y la API) y se vuelve a calcular al cambiar el tipo de cambio.
--   - productos.peso_kg, largo_cm, ancho_cm, alto_cm: el paquete ya empacado, para calcular el envío.
--   - tarifas_envio: precio al público por paquetería, zona y peso; se captura a mano.
--
-- Correr DESPUÉS de la 018. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'productos' AND COLUMN_NAME = 'precio_usd') = 0,
  'ALTER TABLE productos ADD COLUMN precio_usd DECIMAL(10,2) NULL AFTER precio', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'productos' AND COLUMN_NAME = 'peso_kg') = 0,
  'ALTER TABLE productos ADD COLUMN peso_kg DECIMAL(8,3) NULL AFTER precio_usd, ADD COLUMN largo_cm DECIMAL(6,1) NULL AFTER peso_kg, ADD COLUMN ancho_cm DECIMAL(6,1) NULL AFTER largo_cm, ADD COLUMN alto_cm DECIMAL(6,1) NULL AFTER ancho_cm', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

CREATE TABLE IF NOT EXISTS tarifas_envio (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  paqueteria VARCHAR(60) NOT NULL,
  zona VARCHAR(60) NOT NULL DEFAULT '',        -- '' = vale para los destinos sin tarifa propia
  hasta_kg DECIMAL(8,3) NOT NULL,
  precio DECIMAL(12,2) NOT NULL,               -- al público, en pesos; la app le baja el descuento
  UNIQUE KEY paqueteria_zona_kg (paqueteria, zona, hasta_kg)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
