-- Capri: desglosa los métodos de tarjeta y profesionaliza el pago referenciado.
-- Idempotente: conserva pedidos históricos y desactiva métodos reemplazados.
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

INSERT INTO METODOS_PAGO (METODO, ACTIVO) VALUES ('Tarjeta de crédito', 1)
  ON DUPLICATE KEY UPDATE ACTIVO = 1;
INSERT INTO METODOS_PAGO (METODO, ACTIVO) VALUES ('Tarjeta de débito', 1)
  ON DUPLICATE KEY UPDATE ACTIVO = 1;
INSERT INTO METODOS_PAGO (METODO, ACTIVO) VALUES ('Pago en establecimientos autorizados', 1)
  ON DUPLICATE KEY UPDATE ACTIVO = 1;

SET @id_credito := (
  SELECT ID_METODO_PAGO FROM METODOS_PAGO
  WHERE METODO = 'Tarjeta de crédito' LIMIT 1
);
SET @id_establecimientos := (
  SELECT ID_METODO_PAGO FROM METODOS_PAGO
  WHERE METODO = 'Pago en establecimientos autorizados' LIMIT 1
);

UPDATE PEDIDOS p
JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
SET p.ID_METODO_PAGO = @id_credito
WHERE mp.METODO IN ('Tarjeta de crédito o débito', 'Tarjeta de crédito')
  AND mp.ID_METODO_PAGO <> @id_credito;

UPDATE PEDIDOS p
JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
SET p.ID_METODO_PAGO = @id_establecimientos
WHERE (mp.METODO LIKE '%OXXO%' OR mp.METODO LIKE '%tiendas de servicio%')
  AND mp.ID_METODO_PAGO <> @id_establecimientos;

UPDATE METODOS_PAGO
SET ACTIVO = 0
WHERE METODO NOT IN (
  'Tarjeta de crédito',
  'Tarjeta de débito',
  'Pago en establecimientos autorizados'
);
