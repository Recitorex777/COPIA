-- ============================================================================
-- Migración 017 · Freno de Mercado Libre por familia de endpoints
--   Tabla ml_cupo_familias: llamadas de cada segundo por familia (post-purchase, orders, shipments, items,
--   users, otros), para el cupo propio de una familia. Y el cupo de fábrica de posventa:
--   ajustes_app.ml_llamadas_por_segundo:post-purchase = 1 (se cambia en la base; 0 = sin cupo propio).
--   Las pausas por un 429 (ml_pausa_hasta:<familia>) viven en ajustes_app y no necesitan nada aquí.
--   El código funciona sin esta migración (sin cupo por familia; la pausa por familia sí funciona).
--
-- Correr DESPUÉS de la 016. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

CREATE TABLE IF NOT EXISTS ml_cupo_familias (
  segundo INT UNSIGNED NOT NULL,               -- marca de tiempo Unix en segundos
  familia VARCHAR(20) NOT NULL,
  llamadas INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (segundo, familia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ajustes_app (clave, valor) VALUES ('ml_llamadas_por_segundo:post-purchase', '1');
