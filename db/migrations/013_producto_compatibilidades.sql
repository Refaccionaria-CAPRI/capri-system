-- Capri: aplicaciones y compatibilidades de producto.
-- Ejecutar una sola vez sobre una base ya creada. Es idempotente.
USE capri;

SET @tiene_compatibilidades := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'PRODUCTO'
    AND COLUMN_NAME = 'COMPATIBILIDADES'
);
SET @sql := IF(@tiene_compatibilidades = 0,
  'ALTER TABLE PRODUCTO ADD COLUMN COMPATIBILIDADES TEXT NULL AFTER DESCRIPCION_PRODUCTO',
  'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
