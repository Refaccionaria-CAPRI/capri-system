-- Capri: controla cuándo se descuenta el inventario de un pedido.
-- Los pedidos nuevos parten sin descontar stock; se descuenta al confirmar o facturar.
-- Los pedidos existentes ya habían descontado stock al registrarse (salvo los cancelados,
-- que ya lo repusieron al cancelarse), por eso se marcan con 1.
-- Ejecutar una sola vez sobre una base ya creada. Es idempotente.
USE capri;

SET @tiene_columna_stock := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'PEDIDOS'
    AND COLUMN_NAME = 'STOCK_DESCONTADO'
);
SET @sql := IF(@tiene_columna_stock = 0,
  'ALTER TABLE PEDIDOS ADD COLUMN STOCK_DESCONTADO TINYINT(1) NOT NULL DEFAULT 0 AFTER ESTADO_PEDIDO',
  'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(@tiene_columna_stock = 0,
  'UPDATE PEDIDOS SET STOCK_DESCONTADO = IF(UPPER(ESTADO_PEDIDO) = ''CANCELADO'', 0, 1)',
  'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
