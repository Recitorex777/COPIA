-- ============================================================================
-- Migración 015 · Prioridad en la cola de eventos
--   Índice eventos_entrantes (estado, tema, siguiente_intento): la cola busca primero órdenes, envíos y
--   reclamos aunque haya miles de avisos de publicaciones pendientes, sin recorrerlos todos.
--
-- Correr DESPUÉS de la 014. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eventos_entrantes' AND INDEX_NAME = 'estado_tema_intento') = 0,
  'ALTER TABLE eventos_entrantes ADD INDEX estado_tema_intento (estado, tema, siguiente_intento)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
