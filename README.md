# Capri: catálogo y gestión

El proyecto usa HTML/CSS/JavaScript, una API PHP y MariaDB. La contraseña de la base y los datos locales del administrador se configuran en `api/config.local.php`; ese archivo está excluido de Git.

## Páginas

- `index.html`: portada Capri, herramientas y procesos de facturación.
- `pages/catalogo.html`: catálogo completo con búsqueda, filtros por categoría y ordenamiento.
- `pages/carrito.html`: detalle de productos y formulario para registrar pedidos.

## Preparar MariaDB

1. Abre una consola de MariaDB con una cuenta administradora y ejecuta una vez `db/schema.mariadb.sql`. El script crea la base `capri`, las tablas, relaciones, vistas y datos iniciales para el catálogo. En bases existentes, ejecuta las migraciones necesarias: `002_utf8_datos.sql` para corregir datos semilla con acentos dañados, `003_factura_historial.sql` para permitir refacturar pedidos después de cancelar su factura, `004_seguridad_login.sql` para habilitar el límite de intentos fallidos y `005_contenido_index.sql` para habilitar los banners, mensajes y noticias editables (todas son idempotentes).
2. Crea un usuario de aplicación con acceso a esa base. Por ejemplo, cambia la contraseña por una propia:

   ```sql
   CREATE USER 'capri_app'@'localhost' IDENTIFIED BY 'CAMBIA_ESTA_CONTRASENA';
   GRANT SELECT, INSERT, UPDATE, DELETE ON capri.* TO 'capri_app'@'localhost';
   FLUSH PRIVILEGES;
   ```

3. Copia `api/config.example.php` como `api/config.local.php` y configura host, puerto, base, usuario, contraseña y la contraseña del administrador Capri. En PowerShell puedes crear la copia con `Copy-Item api/config.example.php api/config.local.php`. El usuario MariaDB necesita permiso para crear la cuenta admin en `USUARIOS`.

## Ejecutar la página

La página y la API deben servirse desde el mismo servidor PHP para que funcionen las sesiones y las solicitudes a MariaDB. PHP debe tener habilitadas las extensiones `pdo_mysql`, `finfo` y `gd` (o `getimagesize`). Desde la carpeta del proyecto, con PHP 8.1 o posterior instalado, ejecuta:

```powershell
php -S 127.0.0.1:8000
```

Si PHP no está en el `PATH` (por ejemplo, en una instalación de XAMPP), usa la ruta completa:

```powershell
& 'C:\xampp\php\php.exe' -S 127.0.0.1:8000
```

Abre `http://127.0.0.1:8000`. No abras `index.html` directamente ni uses Live Server: esos modos no ejecutan PHP. También puedes colocar el proyecto dentro de la carpeta web de XAMPP y abrirlo usando Apache.

La primera solicitud a la API crea el usuario administrador configurado, guardando un hash de su contraseña. El catálogo se carga desde MariaDB; el registro de clientes guarda el hash de contraseña y los pedidos se guardan junto con sus detalles y descuentan existencias dentro de una transacción. Si la API no está configurada o no responde, la página conserva únicamente un catálogo de demostración de solo lectura: no hay credenciales demo, ni se pueden registrar pedidos, facturas, productos u órdenes.

## Alcance de la conexión actual

El alta de productos guarda también hasta 8 fotografías JPG, PNG o WebP (máximo 5 MB cada una). Las imágenes se almacenan en `uploads/productos/` y sus rutas en `PRODUCTO_IMAGEN`. El usuario de PHP debe tener permiso de escritura en esa carpeta. Si la base ya estaba creada, ejecuta `db/migrations/001_producto_imagen.sql` antes de usar las imágenes. El botón verde de WhatsApp se activa al completar `WHATSAPP_NUMBER` en `js/app.js` con el teléfono internacional, sin `+`.

El catálogo, el alta de clientes, el inicio/cierre de sesión, el registro de pedidos, la facturación y las órdenes de compra están conectados a MariaDB. El carrito se mantiene en el almacenamiento local del navegador hasta que se registra el pedido.

## Endpoints de la API

Todas las rutas se consultan como `api/index.php?ruta=...` y devuelven JSON. Las peticiones con cuerpo envían JSON, excepto el alta de productos, que usa `FormData` por las imágenes.

| Ruta | Método | Acceso | Uso |
| --- | --- | --- | --- |
| `session` | GET | público | Estado de la sesión actual. |
| `login` / `logout` | POST | público / autenticado | Iniciar y cerrar sesión. |
| `clientes` | POST | público | Registrar cliente y crear su usuario. |
| `perfil` | GET / PATCH | cliente autenticado | Consultar y actualizar los datos de contacto del cliente. |
| `password` | PATCH | autenticado | Cambiar la contraseña validando la contraseña actual. |
| `catalogos` | GET | público | Categorías, métodos de pago y proveedores. |
| `productos` | GET | público | Catálogo activo; `todos=1` incluye los dados de baja (solo admin). |
| `productos` | POST / PUT / PATCH / DELETE | admin | Alta, edición y baja lógica (`DISPONIBLE = 0`). |
| `pedidos` | GET | admin | Todos los pedidos. |
| `mis-pedidos` | GET | autenticado | Pedidos del cliente en sesión. |
| `pedidos` | POST | público | Registrar pedido, validar stock y descontar existencias. |
| `pedidos` | PATCH | admin | Cambiar estado con transiciones controladas; cancelar repone el stock en la misma transacción. |
| `facturas` | GET | autenticado | Todas (admin) o solo las del cliente; filtros `q` y `estado`. |
| `facturas` | POST | autenticado | Registro interno de factura y marcado del pedido como `FACTURADO`. |
| `facturas` | PATCH | admin | Cancela una factura, conserva el registro en el historial y deja el pedido disponible para facturar de nuevo. |
| `ordenes-compra` | GET / POST / PUT / PATCH | admin | Consulta, alta y cambio de estado de órdenes. |
| `contenido-index` | GET / PUT / PATCH | público / admin | Consulta y guarda banners, mensajes, noticias y borradores locales de publicaciones configurados desde el dashboard. |

Notas sobre el alcance actual:

- La consulta y el historial de facturas están unificados en el panel administrativo, con búsqueda por RFC, pedido, factura o razón social, filtro de estado y acciones de descarga/cancelación. Las facturas se registran con `ESTADO_FACTURA = 'TIMBRADA'` como control interno; **no hay timbrado CFDI real ni integración con PAC**. Los campos fiscales se validan (RFC, CP, régimen, uso y forma de pago) y se reutilizan en `DATOS_FISCALES`.
- Un pedido solo puede tener una factura activa. Al cancelar la factura se conserva en el historial, el pedido vuelve a `CONFIRMADO` y puede emitirse una factura nueva.
- El administrador puede confirmar, entregar o cancelar pedidos desde **Gestión de Pedidos**. La cancelación no está disponible después de la entrega ni mientras exista una factura activa; al cancelar se reponen las partidas del pedido.
- Las órdenes de compra admiten varias partidas de producto. El administrador puede consultar el histórico por folio, proveedor, producto, estado y fecha, y descargar cada orden como PDF. Al pasar una orden de `CONFIRMADA` a `RECIBIDA`, se incrementa una sola vez el stock de cada partida. `RECIBIDA` y `CANCELADA` son estados terminales.
- Los borradores de Mercado Libre, Amazon, Shopify, TikTok y Facebook Marketplace se guardan en Capri. No se publican ni sincronizan automáticamente; para ello se requiere una integración con la API de cada plataforma.
- Un pedido enviado sin sesión solo se acepta si el correo no pertenece a una cuenta registrada; si pertenece a una cuenta, se debe iniciar sesión. Los datos de clientes existentes no se modifican desde pedidos de invitado.
- Las solicitudes que modifican datos requieren el token CSRF de la sesión. Los intentos fallidos de inicio de sesión se limitan a 5 por usuario/IP y 20 por IP durante 15 minutos; en bases existentes aplica la migración `004_seguridad_login.sql`.
- Las cookies de sesión son `HttpOnly`, `SameSite=Lax` y se marcan `Secure` al servir el sitio por HTTPS. Configura HTTPS antes de producción; las cabeceras incluyen CSP, protección contra framing y HSTS únicamente bajo HTTPS.
- Las imágenes, categorías, métodos de pago y proveedores se leen desde MariaDB; si la API no responde, la interfaz conserva los datos de demostración.
