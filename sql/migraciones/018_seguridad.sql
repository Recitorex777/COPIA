-- ============================================================================
-- Migración 018 · Seguridad
--   - ml_avisos_ip: avisos de ML por minuto y por IP (límite de 120 por minuto en el webhook).
--   - Verificación en dos pasos: usuarios.totp_secreto_cifrado (cifrado con la llave de config.php),
--     usuarios.totp_ultimo_paso (un código no vale dos veces) y la tabla usuarios_codigos_respaldo (hash).
--   - log_integracion.origen acepta 'csp' (reportes de la política de contenido).
--   - bitacora.hash: cadena sha256 a prueba de cambios (la sella el cron; herramientas/verificar_bitacora.php).
--   - llaves_api.vence: las llaves vencen a los 180 días. Las activas que ya existían vencen a los 180 días de
--     creadas, pero nunca antes de 30 días desde hoy, para dar tiempo de cambiarlas.
--
-- Correr DESPUÉS de la 017. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

-- phpMyAdmin trabaja en UTC; las fechas de la app están en hora de Chihuahua.
SET time_zone = '-06:00';

CREATE TABLE IF NOT EXISTS ml_avisos_ip (
  minuto INT UNSIGNED NOT NULL,                -- minutos Unix (segundos / 60)
  ip VARCHAR(45) NOT NULL,
  n INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (minuto, ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'totp_secreto_cifrado') = 0,
  'ALTER TABLE usuarios ADD COLUMN totp_secreto_cifrado VARCHAR(255) NULL', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'totp_ultimo_paso') = 0,
  'ALTER TABLE usuarios ADD COLUMN totp_ultimo_paso BIGINT UNSIGNED NULL', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

CREATE TABLE IF NOT EXISTS usuarios_codigos_respaldo (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  hash CHAR(64) NOT NULL,
  usado DATETIME NULL,
  UNIQUE KEY usuario_hash (usuario_id, hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @s = IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'log_integracion' AND COLUMN_NAME = 'origen') NOT LIKE '%csp%',
  "ALTER TABLE log_integracion MODIFY origen ENUM('ml','woo','csp') NOT NULL", 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bitacora' AND COLUMN_NAME = 'hash') = 0,
  'ALTER TABLE bitacora ADD COLUMN hash CHAR(64) NULL', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'llaves_api' AND COLUMN_NAME = 'vence') = 0,
  'ALTER TABLE llaves_api ADD COLUMN vence DATETIME NULL AFTER creada', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
UPDATE llaves_api SET vence = GREATEST(creada + INTERVAL 180 DAY, NOW() + INTERVAL 30 DAY) WHERE vence IS NULL AND activa = 1;
