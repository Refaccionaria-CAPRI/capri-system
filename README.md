# Capri: catálogo y gestión

El proyecto usa HTML/CSS/JavaScript, una API PHP y MariaDB. La contraseña de la base y los datos locales del administrador se configuran en `api/config.local.php`; ese archivo está excluido de Git.

## Páginas

- `index.html`: portada Capri, herramientas y procesos de facturación.
- `pages/catalogo.html`: catálogo completo con búsqueda, filtros por categoría y ordenamiento.
- `pages/carrito.html`: detalle de productos y formulario para registrar pedidos.
- `assets/logo-capri.png` y `assets/logo-capri-dark.png`: variantes transparentes del logotipo para documentos y temas claro/oscuro.

## Preparar MariaDB

1. Abre una consola de MariaDB con una cuenta administradora y ejecuta una vez `db/schema.mariadb.sql`. El script crea la base `capri`, las tablas, relaciones, vistas y datos iniciales para el catálogo. En bases existentes, ejecuta las migraciones necesarias: `002_utf8_datos.sql` para corregir datos semilla con acentos dañados, `003_factura_historial.sql` para permitir refacturar pedidos después de cancelar su factura, `004_seguridad_login.sql` para habilitar el límite de intentos fallidos, `005_contenido_index.sql` para habilitar los banners, mensajes y noticias editables, `006_control_stock_pedidos.sql` para descontar el inventario solo al confirmar o facturar un pedido, `007_pagos_stripe.sql` para crear la tabla de pagos en línea con Stripe Checkout, `008_metodos_pago_tarjeta_oxxo.sql` y `009_metodos_pago_independientes.sql`. Las migraciones conservan los métodos anteriores como inactivos para no romper pedidos históricos.
2. Crea un usuario de aplicación con acceso a esa base. Por ejemplo, cambia la contraseña por una propia:

   ```sql
   CREATE USER 'capri_app'@'localhost' IDENTIFIED BY 'CAMBIA_ESTA_CONTRASENA';
   GRANT SELECT, INSERT, UPDATE, DELETE ON capri.* TO 'capri_app'@'localhost';
   FLUSH PRIVILEGES;
   ```

3. Copia `api/config.example.php` como `api/config.local.php` y configura host, puerto, base, usuario, contraseña y la contraseña del administrador Capri. En PowerShell puedes crear la copia con `Copy-Item api/config.example.php api/config.local.php`. El usuario MariaDB necesita permiso para crear la cuenta admin en `USUARIOS`. Para habilitar los pagos en línea (tarjeta y OXXO), agrega también las llaves de Stripe en el bloque `stripe` (ver **Pagos en línea con Stripe Checkout**).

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

La primera solicitud a la API crea el usuario administrador configurado, guardando un hash de su contraseña. El catálogo se carga desde MariaDB; el registro de clientes guarda el hash de contraseña y los pedidos se guardan junto con sus detalles y validan existencias dentro de una transacción; el stock se descuenta hasta confirmar o facturar el pedido. Si la API no está configurada o no responde, la página conserva únicamente un catálogo de demostración de solo lectura: no hay credenciales demo, ni se pueden registrar pedidos, facturas, productos u órdenes.

## Alcance de la conexión actual

El alta de productos guarda también hasta 8 fotografías JPG, PNG o WebP (máximo 5 MB cada una). Las imágenes se almacenan en `uploads/productos/` y sus rutas en `PRODUCTO_IMAGEN`. El usuario de PHP debe tener permiso de escritura en esa carpeta. Si la base ya estaba creada, ejecuta `db/migrations/001_producto_imagen.sql` antes de usar las imágenes. El botón verde de WhatsApp se activa al completar `WHATSAPP_NUMBER` en `js/app.js` con el teléfono internacional, sin `+`.

El catálogo, el alta de clientes, el inicio/cierre de sesión, el registro de pedidos, la facturación y las órdenes de compra están conectados a MariaDB. El carrito se mantiene en el almacenamiento local del navegador hasta que se registra el pedido.

## Pagos en línea con Stripe Checkout

Los únicos métodos de pago activos son **Tarjeta de crédito**, **Tarjeta de débito** y **Pago en establecimientos autorizados**, mediante Stripe Checkout (página alojada por Stripe). El sistema nunca almacena los datos de tarjeta: Stripe los solicita y procesa de forma segura. Al crear la sesión se envía `card` para ambas tarjetas y `oxxo` para el pago referenciado en establecimientos.

1. En `api/config.local.php`, dentro de `'stripe'`, configura:
   - `secret_key`: llave secreta de Stripe (`sk_test_...` para pruebas o `sk_live_...` en producción).
   - `webhook_secret`: secreto del endpoint de webhook (`whsec_...`).
   - `moneda`: moneda de cobro en minúsculas, por ejemplo `mxn`. El pago en OXXO solo funciona con `mxn`.
   - `expiracion_minutos`: vigencia de la sesión de Checkout (entre 30 y 1439, por omisión 30).
   - `oxxo_expira_dias`: vigencia de la referencia OXXO en días (entre 1 y 7, por omisión 3).
   - `url_base`: URL pública del sitio sin diagonal final, por ejemplo `https://capri.mx`. Si se omite, se deduce del dominio de la solicitud; en producción conviene fijarla.
   - `api_base`: opcional, solo para pruebas automatizadas contra un mock; su valor por omisión es `https://api.stripe.com`.

   Si `secret_key` o `webhook_secret` quedan vacíos, el pago en línea se deshabilita y los pedidos con tarjeta u OXXO quedan pendientes de confirmación manual del administrador.

2. En el panel de Stripe (modo de prueba o producción), crea un webhook apuntando a:
   `https://tu-dominio/api/index.php?ruta=stripe-webhook`

   Suscríbelo a los eventos `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed` y `checkout.session.expired`. Copia el secreto de firma (`whsec_...`) a `webhook_secret`. El webhook no usa sesión ni token CSRF: se autentica validando la cabecera `Stripe-Signature` (HMAC SHA-256 con tolerancia de 5 minutos) y luego consulta la sesión directamente en Stripe antes de actualizar el pago.

   En desarrollo local puedes reenviar eventos con Stripe CLI:
   `stripe listen --forward-to http://127.0.0.1:8000/api/index.php?ruta=stripe-webhook`

3. Flujo y estados: al confirmar el formulario se valida el carrito y se crea primero una sesión de Stripe Checkout. El navegador se redirige a Stripe y los datos de tarjeta se capturan únicamente en la página segura. La API consulta el pago con Stripe después del retorno; si no está confirmado, no crea ningún pedido. Cuando el cobro queda confirmado, genera el pedido una sola vez, confirma el pedido y registra el pago. La tabla `PAGOS` guarda los estados `PENDIENTE`, `PAGADO`, `FALLIDO`, `EXPIRADO`, `CANCELADO` y `REEMBOLSO_PENDIENTE`.
   - **Tarjeta de crédito y tarjeta de débito**: Stripe solicita los datos en su Checkout seguro y confirma el pago. Cuando el pago de un pedido `PENDIENTE` queda `PAGADO`, el pedido pasa a `CONFIRMADO` y el stock se descuenta una sola vez; el webhook es idempotente.
   - **Pago en establecimientos autorizados**: al generar la referencia, Stripe marca la sesión como completada pero sin pago (`complete` + `unpaid`). El pago local permanece `PENDIENTE`, el pedido sigue `PENDIENTE` y el stock no se descuenta hasta que Stripe recibe el pago en efectivo y envía `checkout.session.async_payment_succeeded`, momento en que se confirma el pedido y se descuenta el stock. Si la referencia vence o el pago falla, `checkout.session.async_payment_failed` marca el pago como `FALLIDO` y el cliente puede generar una nueva referencia desde Mis pedidos o la página de retorno.
   - En ambos casos, si ya no hay stock suficiente al confirmar el pago, el pago queda `PAGADO` con el pedido `PENDIENTE` y una nota para revisión del administrador. Un pago recibido sobre un pedido cancelado queda como `REEMBOLSO_PENDIENTE` (el reembolso se gestiona manualmente en Stripe). Al cancelar un pedido desde el panel, los pagos `PENDIENTE` pasan a `CANCELADO` y se intenta expirar la sesión de Stripe después de guardar el cambio; si una referencia OXXO ya generada se paga después, el pago queda como `REEMBOLSO_PENDIENTE`.

4. Al volver de Stripe a `pages/carrito.html` (`?pago=exito&pedido=...&sesion=...` o `?pago=cancelado&pedido=...`), la página consulta el estado del pago, permite actualizar la consulta y reintentar el pago en línea. Con tarjeta se consulta automáticamente durante unos segundos; con OXXO muestra que el pago está en proceso mientras el cliente paga la referencia. El estado del pago también se muestra en **Mis pedidos** y en la tabla de **Gestión de Pedidos** del administrador.

5. Para pruebas en modo test usa las tarjetas de Stripe: `4242 4242 4242 4242` (pago aprobado), `4000 0025 0000 3155` (autenticación 3D Secure) o `4000 0000 0000 9995` (rechazada), con cualquier fecha futura, CVC y código postal. Para OXXO, Stripe genera una referencia de prueba; puedes simular la confirmación o el fallo reenviando los eventos `checkout.session.async_payment_succeeded` o `checkout.session.async_payment_failed` desde la CLI o el panel de Stripe. No uses llaves de producción en pruebas.

## Endpoints de la API

Todas las rutas se consultan como `api/index.php?ruta=...` y devuelven JSON. Las peticiones con cuerpo envían JSON, excepto el alta de productos, que usa `FormData` por las imágenes.

| Ruta | Método | Acceso | Uso |
| --- | --- | --- | --- |
| `session` | GET | público | Estado de la sesión actual. |
| `login` / `logout` | POST | público / autenticado | Iniciar y cerrar sesión. |
| `clientes` | POST | público | Registrar cliente y crear su usuario. |
| `perfil` | GET / PATCH | cliente autenticado | Consultar y actualizar los datos de contacto del cliente. |
| `password` | PATCH | autenticado | Cambiar la contraseña validando la contraseña actual. |
| `catalogos` | GET | público | Categorías, métodos de pago, proveedores y disponibilidad de pago en línea (`pagoEnLinea`). |
| `productos` | GET | público | Catálogo activo; `todos=1` incluye los dados de baja (solo admin). |
| `productos` | POST / PUT / PATCH / DELETE | admin | Alta, edición y baja lógica (`DISPONIBLE = 0`). |
| `pedidos` | GET | admin | Todos los pedidos. |
| `mis-pedidos` | GET | autenticado | Pedidos del cliente en sesión. |
| `pedidos` | POST | público | Registrar pedido, validar stock y método de pago sin descontar existencias todavía. |
| `pedidos` | PATCH | admin | Cambiar estado con transiciones controladas; confirmar descuenta stock una vez, cancelar lo repone si estaba descontado y cancela los pagos en línea pendientes. |
| `pagos/stripe/checkout` | POST | público con correo del pedido, cliente dueño o admin | Crea o reutiliza la sesión de Stripe Checkout de un pedido pendiente con tarjeta u OXXO y devuelve la URL de pago. |
| `pagos/estado` | GET | por `sesion` (capacidad) o por `pedido` autenticado | Consulta el estado del pago; con `verificar=1` lo sincroniza con Stripe si aún no es definitivo. |
| `stripe-webhook` | POST | firma de Stripe | Recibe eventos de Checkout, valida la firma y sincroniza pagos y pedidos de forma idempotente. |
| `facturas` | GET | autenticado | Todas (admin) o solo las del cliente; filtros `q` y `estado`. |
| `facturas` | POST | autenticado | Registro interno de factura y marcado del pedido como `FACTURADO`. |
| `facturas` | PATCH | admin | Cancela una factura, conserva el registro en el historial y deja el pedido disponible para facturar de nuevo. |
| `ordenes-compra` | GET / POST / PUT / PATCH | admin | Consulta, alta y cambio de estado de órdenes. |
| `contenido-index` | GET / PUT / PATCH | público / admin | Consulta y guarda banners, mensajes, noticias y borradores locales de publicaciones configurados desde el dashboard. |

Notas sobre el alcance actual:

- La consulta y el historial de facturas están unificados en el panel administrativo, con búsqueda por RFC, pedido, factura o razón social, filtro de estado y acciones de descarga/cancelación. Las facturas se registran con `ESTADO_FACTURA = 'TIMBRADA'` como control interno; **no hay timbrado CFDI real ni integración con PAC**. Los campos fiscales se validan (RFC, CP, régimen, uso y forma de pago) y se reutilizan en `DATOS_FISCALES`.
- Un pedido solo puede tener una factura activa. Al cancelar la factura se conserva en el historial, el pedido vuelve a `CONFIRMADO` y puede emitirse una factura nueva.
- El administrador puede confirmar, entregar o cancelar pedidos desde **Gestión de Pedidos**. El stock se descuenta una sola vez al confirmar o facturar el pedido (o al acreditarse un pago con Stripe); la cancelación no está disponible después de la entrega ni mientras exista una factura activa, y repone las partidas solo si el stock estaba descontado. Los pagos con Stripe no sustituyen la facturación CFDI.
- Los pagos en línea solo están disponibles cuando el bloque `stripe` tiene llaves válidas y la tabla `PAGOS` existe (`007_pagos_stripe.sql`). Las solicitudes normales siguen requiriendo token CSRF; el webhook de Stripe es la única excepción y se autentica con la firma `Stripe-Signature`.
- Las órdenes de compra admiten varias partidas de producto. El administrador puede consultar el histórico por folio, proveedor, producto, estado y fecha, y descargar cada orden como PDF. Al pasar una orden de `CONFIRMADA` a `RECIBIDA`, se incrementa una sola vez el stock de cada partida. `RECIBIDA` y `CANCELADA` son estados terminales.
- Los borradores de Mercado Libre, Amazon, Shopify, TikTok y Facebook Marketplace se guardan en Capri. No se publican ni sincronizan automáticamente; para ello se requiere una integración con la API de cada plataforma.
- Un pedido enviado sin sesión solo se acepta si el correo no pertenece a una cuenta registrada; si pertenece a una cuenta, se debe iniciar sesión. Los datos de clientes existentes no se modifican desde pedidos de invitado. Los pedidos de invitado no descuentan stock hasta que Stripe confirma el pago en línea o un administrador confirma o factura el pedido, evitando que reservas sin pago vacíen el inventario.
- Las solicitudes que modifican datos requieren el token CSRF de la sesión. Los intentos fallidos de inicio de sesión se limitan a 5 por usuario/IP y 20 por IP durante 15 minutos; en bases existentes aplica la migración `004_seguridad_login.sql`.
- Las cookies de sesión son `HttpOnly`, `SameSite=Lax` y se marcan `Secure` al servir el sitio por HTTPS. Configura HTTPS antes de producción; las cabeceras incluyen CSP, protección contra framing y HSTS únicamente bajo HTTPS.
- Las imágenes, categorías, métodos de pago activos y proveedores se leen desde MariaDB; si la API no responde, la interfaz conserva los datos de demostración. La migración `009_metodos_pago_independientes.sql` deja activos **Tarjeta de crédito**, **Tarjeta de débito** y **Pago en establecimientos autorizados**; los métodos anteriores quedan inactivos para conservar el historial de pedidos.
