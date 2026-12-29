-- Para bases creadas ANTES de la bitácora. Se corre una sola vez.
-- Las instalaciones nuevas no la necesitan: sql/schema.sql ya la incluye.

SET NAMES utf8mb4;

-- Bitácora: quién cambió qué, de qué valor a cuál y cuándo (los cambios de stock viven en movimientos).
CREATE TABLE bitacora (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT UNSIGNED NULL,
  usuario VARCHAR(50) NOT NULL DEFAULT '',   -- copia del nombre: se conserva aunque el usuario cambie
  accion VARCHAR(30) NOT NULL,
  entidad VARCHAR(30) NOT NULL,
  entidad_id INT UNSIGNED NULL,
  descripcion VARCHAR(255) NOT NULL DEFAULT '',
  cambios TEXT NULL,                         -- JSON: {"campo": [antes, después]}
  ip VARCHAR(45) NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (creado),
  INDEX (entidad, entidad_id),
  INDEX (usuario_id, creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Después de este archivo importa sql/proteccion-bitacora.sql (impide editar o borrar la bitácora).

-- Al subir este número se cierran todas las sesiones abiertas de ese usuario.
ALTER TABLE usuarios ADD COLUMN sesion INT UNSIGNED NOT NULL DEFAULT 1 AFTER activo;

-- Una regla borrada se oculta, para no perder el historial de sus alertas.
ALTER TABLE reglas_alerta ADD COLUMN borrada TINYINT(1) NOT NULL DEFAULT 0 AFTER activa;
