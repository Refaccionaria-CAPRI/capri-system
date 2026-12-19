-- Capri: permite conservar facturas canceladas y emitir una nueva para el mismo pedido.
-- Ejecutar una sola vez sobre una base ya creada. Es idempotente.
USE capri;

-- Primero crea el índice no único para que la llave foránea siga teniendo respaldo.
SET @tiene_indice_pedido := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'FACTURA'
    AND INDEX_NAME = 'IDX_FACTURA_PEDIDO'
);
SET @sql := IF(@tiene_indice_pedido = 0,
  'ALTER TABLE FACTURA ADD KEY IDX_FACTURA_PEDIDO (ID_PEDIDO)',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Después elimina la restricción única antigua sobre ID_PEDIDO.
SET @tiene_indice_unico := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'FACTURA'
    AND INDEX_NAME = 'ID_PEDIDO'
    AND NON_UNIQUE = 0
);
SET @sql := IF(@tiene_indice_unico > 0,
  'ALTER TABLE FACTURA DROP INDEX ID_PEDIDO',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
