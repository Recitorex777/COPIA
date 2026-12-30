-- ============================================================================
-- Migración 013 · Roles nuevos (Admin CFO, Ventas y Bajador de inventario) y varios roles por persona
--   1 · El rol de cada usuario es un ENUM: se agregan 'admin_cfo', 'ventas' y 'bajador'.
--   2 · usuarios.roles_extra: roles adicionales de la persona, separados por coma (p. ej. 'ventas,bodega').
--       Sus permisos son la suma de su rol principal y estos. Solo roles operativos: Administrador y
--       Admin CFO van siempre como rol principal.
--   Bodega y Paquetería conservan su clave ('bodega', 'paqueteria'); en pantalla ahora se llaman
--   Inventarios y Paquetero. No cambia ningún dato: cada usuario se queda con su rol.
--
-- Correr DESPUÉS de la 012. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'rol'
               AND COLUMN_TYPE LIKE '%''admin_cfo''%') = 0,
  'ALTER TABLE usuarios MODIFY rol ENUM(''admin'',''admin_cfo'',''compras'',''bodega'',''paqueteria'',''full'',''ventas'',''bajador'') NOT NULL', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'roles_extra') = 0,
  'ALTER TABLE usuarios ADD COLUMN roles_extra VARCHAR(120) NOT NULL DEFAULT '''' AFTER rol', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
