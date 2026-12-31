-- Capri: invalida las sesiones existentes al restablecer o cambiar una contraseña.
-- Ejecutar una sola vez sobre una base ya creada. Es idempotente.
USE capri;

SET @tiene_version_sesion := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'USUARIOS'
    AND COLUMN_NAME = 'VERSION_SESION'
);
SET @sql := IF(@tiene_version_sesion = 0,
  'ALTER TABLE USUARIOS ADD COLUMN VERSION_SESION INT UNSIGNED NOT NULL DEFAULT 1 AFTER EMAIL_VERIFICADO',
  'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
