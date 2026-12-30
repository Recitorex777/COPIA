-- ============================================================================
-- Migración 014 · Órdenes de Mercado Libre para métricas (Reportes)
--   1 · ml_ordenes y ml_ordenes_partidas: cada orden de ML que la app ve (notificación, reconciliación
--       o historial), en sombra y en real. Solo las leen los Reportes: NUNCA tocan stock, apartados ni movimientos.
--   2 · cuentas_ml.historial_desde e historial_estado: hasta dónde llegó "Traer historial de ventas".
--
-- Correr DESPUÉS de la 013. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

CREATE TABLE IF NOT EXISTS ml_ordenes (
  cuenta_ml_id INT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  pack_id BIGINT UNSIGNED NULL,
  fecha_venta DATETIME NOT NULL,
  estado VARCHAR(30) NOT NULL,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  comision DECIMAL(12,2) NOT NULL DEFAULT 0,
  es_full TINYINT(1) NOT NULL DEFAULT 0,
  venta_id BIGINT UNSIGNED NULL,
  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY cuenta_orden (cuenta_ml_id, order_id),
  INDEX fecha (fecha_venta),
  INDEX cuenta_fecha (cuenta_ml_id, fecha_venta),
  INDEX venta (venta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ml_ordenes_partidas (
  cuenta_ml_id INT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  item_id VARCHAR(30) NOT NULL,
  variacion_id VARCHAR(30) NOT NULL DEFAULT '',
  sku VARCHAR(120) NULL,
  titulo VARCHAR(255) NULL,
  cantidad INT NOT NULL DEFAULT 1,
  precio_unitario DECIMAL(12,2) NULL,
  producto_id INT UNSIGNED NULL,
  PRIMARY KEY (cuenta_ml_id, order_id, item_id, variacion_id),
  INDEX item (cuenta_ml_id, item_id, variacion_id),
  INDEX producto (producto_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'historial_desde') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN historial_desde DATE NULL AFTER ultima_reconciliacion', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'historial_estado') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN historial_estado VARCHAR(80) NULL AFTER historial_desde', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
