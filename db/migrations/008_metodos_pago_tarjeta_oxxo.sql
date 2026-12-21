-- Capri: limita los métodos de pago a tarjeta de crédito/débito y pago en OXXO o tiendas de servicio.
-- Idempotente: conserva los pedidos históricos con sus métodos anteriores (inactivos)
-- y migra los pedidos con "Tarjeta de crédito" al método renombrado.
USE capri;

SET @tiene_activo := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'METODOS_PAGO'
    AND COLUMN_NAME = 'ACTIVO'
);
SET @sql := IF(@tiene_activo = 0,
  'ALTER TABLE METODOS_PAGO ADD COLUMN ACTIVO TINYINT(1) NOT NULL DEFAULT 1 AFTER METODO',
  'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT INTO METODOS_PAGO (METODO, ACTIVO) VALUES ('Tarjeta de crédito o débito', 1)
  ON DUPLICATE KEY UPDATE ACTIVO = 1;
INSERT INTO METODOS_PAGO (METODO, ACTIVO) VALUES ('Pago en OXXO o tiendas de servicio', 1)
  ON DUPLICATE KEY UPDATE ACTIVO = 1;

SET @id_tarjeta := (
  SELECT ID_METODO_PAGO FROM METODOS_PAGO
  WHERE METODO = 'Tarjeta de crédito o débito' LIMIT 1
);

UPDATE PEDIDOS p
JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
SET p.ID_METODO_PAGO = @id_tarjeta
WHERE mp.METODO LIKE 'Tarjeta de cr%dito'
  AND mp.ID_METODO_PAGO <> @id_tarjeta;

UPDATE METODOS_PAGO
SET ACTIVO = 0
WHERE METODO NOT IN ('Tarjeta de crédito o débito', 'Pago en OXXO o tiendas de servicio');
