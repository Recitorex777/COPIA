-- Protección de la bitácora: ni la app ni una consulta suelta pueden editarla o borrarla.
-- Se importa DESPUÉS de crear las tablas (schema.sql o la migración 001).
-- Va aparte porque algunos hostings rechazan los triggers: si falla, la app funciona igual,
-- pero la bitácora queda sin este candado.

CREATE TRIGGER bitacora_no_editar BEFORE UPDATE ON bitacora
  FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La bitacora no se puede editar';
CREATE TRIGGER bitacora_no_borrar BEFORE DELETE ON bitacora
  FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La bitacora no se puede borrar';
