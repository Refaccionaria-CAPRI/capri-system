-- Capri: repara los acentos perdidos al cargar los datos semilla iniciales.
-- Ejecutar una sola vez sobre una base ya creada. Es idempotente: solo
-- reemplaza los valores corruptos (con "??") por los valores correctos.
USE capri;

UPDATE CATEGORIA
  SET NOMBRE_CATEGORIA = 'Tubería'
  WHERE NOMBRE_CATEGORIA = 'Tuber??a';

UPDATE METODOS_PAGO
  SET METODO = 'Tarjeta de crédito'
  WHERE METODO = 'Tarjeta de cr??dito';

UPDATE PROVEEDOR
  SET NOMBRE_PROVEEDOR = 'Hidráulica del Norte S.A.'
  WHERE NOMBRE_PROVEEDOR = 'Hidr??ulica del Norte S.A.';

UPDATE PROVEEDOR
  SET NOMBRE_PROVEEDOR = 'Plásticos y Tuberías del Bajío'
  WHERE NOMBRE_PROVEEDOR = 'Pl??sticos y Tuber??as del Baj??o';

UPDATE PRODUCTO
  SET DESCRIPCION_PRODUCTO = '125W, 110V, monofásica'
  WHERE ID_PRODUCTO = 'P001' AND DESCRIPCION_PRODUCTO = '125W, 110V, monof??sica';

UPDATE PRODUCTO
  SET NOMBRE_PRODUCTO = 'Tubería PVC 1/2"', DESCRIPCION_PRODUCTO = 'Tramo 3m, alta presión'
  WHERE ID_PRODUCTO = 'P003' AND NOMBRE_PRODUCTO = 'Tuber??a PVC 1/2"';

UPDATE PRODUCTO
  SET NOMBRE_PRODUCTO = 'Válvula de bola 1"', DESCRIPCION_PRODUCTO = 'Latón cromado, palanca'
  WHERE ID_PRODUCTO = 'P004' AND NOMBRE_PRODUCTO = 'V??lvula de bola 1"';

UPDATE PRODUCTO
  SET NOMBRE_PRODUCTO = 'Manómetro 0-100 PSI'
  WHERE ID_PRODUCTO = 'P005' AND NOMBRE_PRODUCTO = 'Man??metro 0-100 PSI';
