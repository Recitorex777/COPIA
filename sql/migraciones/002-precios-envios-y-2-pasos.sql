-- Para bases creadas ANTES de los precios, los envíos y la verificación en 2 pasos. Se corre una sola vez.
-- Las instalaciones nuevas no la necesitan: sql/schema.sql ya la incluye.
-- Los productos que ya existen quedan sin precio; no se pierde ningún dato.

SET NAMES utf8mb4;

ALTER TABLE productos
  ADD COLUMN precio DECIMAL(12,2) NULL AFTER stock_min,
  ADD COLUMN moneda ENUM('MXN','USD') NOT NULL DEFAULT 'MXN' AFTER precio,
  ADD COLUMN peso_kg DECIMAL(8,3) NULL AFTER moneda,
  ADD COLUMN largo_cm DECIMAL(6,1) NULL AFTER peso_kg,
  ADD COLUMN ancho_cm DECIMAL(6,1) NULL AFTER largo_cm,
  ADD COLUMN alto_cm DECIMAL(6,1) NULL AFTER ancho_cm;

ALTER TABLE usuarios
  ADD COLUMN totp_secreto VARCHAR(255) NULL AFTER sesion,
  ADD COLUMN totp_ultimo BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER totp_secreto;

-- Códigos de respaldo de la verificación en 2 pasos (solo su huella). Cada uno sirve una vez y se borra.
CREATE TABLE codigos_respaldo (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  huella CHAR(64) NOT NULL,
  UNIQUE KEY usuario_huella (usuario_id, huella),
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Precio al público de cada paquetería (en pesos) hasta cierto peso. Se captura a mano en Precios y envíos;
-- la app le baja el porcentaje de ajustes_app 'descuento_envio' (10 si no está).
CREATE TABLE tarifas_envio (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  paqueteria VARCHAR(60) NOT NULL,
  hasta_kg DECIMAL(8,3) NOT NULL,
  precio DECIMAL(12,2) NOT NULL,
  UNIQUE KEY paqueteria_kg (paqueteria, hasta_kg)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
