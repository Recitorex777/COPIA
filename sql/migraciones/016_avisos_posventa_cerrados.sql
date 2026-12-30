-- ============================================================================
-- Migración 016 · Avisos de posventa que ya no piden nada
--   Cierra los avisos abiertos de reclamos de ML que ya están cerrados (closed) y los de devoluciones
--   canceladas (cancelled) o vencidas (expired), con la nota "Cerrado al migrar". Desde este cambio la app
--   los cierra sola; esto limpia los que se juntaron antes. Las devoluciones entregadas (delivered) NO se
--   cierran: falta recibirlas en bodega.
--   Solo cambia datos (UPDATE … WHERE atendido IS NULL): no toca el esquema.
--
-- Correr DESPUÉS de la 015. Se puede correr dos veces sin dañar nada (la segunda no encuentra nada).
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

-- La clave de cada aviso es SHA2('<tipo>|<clave>', 256), igual que crear_aviso() en PHP.
UPDATE avisos_integracion a
  JOIN reclamos_ml r ON r.cuenta_ml_id = a.cuenta_ml_id
                    AND a.clave = SHA2(CONCAT('reclamo_ml|claim:', r.cuenta_ml_id, ':', r.claim_id), 256)
   SET a.atendido = NOW(), a.atendido_por = NULL, a.nota = 'Cerrado al migrar'
 WHERE a.tipo = 'reclamo_ml' AND a.atendido IS NULL AND r.estado = 'closed';

UPDATE avisos_integracion a
  JOIN devoluciones_ml d ON d.cuenta_ml_id = a.cuenta_ml_id
                        AND a.clave = SHA2(CONCAT('devolucion_ml|return:', d.cuenta_ml_id, ':', d.return_id), 256)
   SET a.atendido = NOW(), a.atendido_por = NULL, a.nota = 'Cerrado al migrar'
 WHERE a.tipo = 'devolucion_ml' AND a.atendido IS NULL AND d.estado IN ('cancelled', 'expired');
