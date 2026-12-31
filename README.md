# Capri: catálogo y gestión

El proyecto usa HTML/CSS/JavaScript, una API PHP y MariaDB. La contraseña de la base y los datos locales del administrador se configuran en `api/config.local.php`; ese archivo está excluido de Git.

## Páginas

- `index.html`: portada Capri, herramientas y procesos de facturación.
- `pages/catalogo.html`: catálogo completo con búsqueda, filtros por categoría y ordenamiento.
- `pages/carrito.html`: detalle de productos y formulario para registrar pedidos.
- `pages/nosotros.html` y `pages/contacto.html`: información de Capri y canales de contacto.
- `pages/aviso-privacidad.html` y `pages/terminos.html`: aviso de privacidad y términos y condiciones del sitio y de los pedidos.
- `assets/logo-capri.png` y `assets/logo-capri-dark.png`: variantes transparentes del logotipo para documentos y temas claro/oscuro.

## Preparar MariaDB

1. Abre una consola de MariaDB con una cuenta administradora y ejecuta una vez `db/schema.mariadb.sql`. El script crea la base `capri`, las tablas, relaciones, vistas y datos iniciales para el catálogo. En bases existentes, ejecuta en orden las migraciones que falten: `002_utf8_datos.sql` a `009_metodos_pago_independientes.sql` para las mejoras de catálogo, pedidos y pagos; `010_recuperacion_password.sql`, `011_verificacion_email.sql`, `012_perfil_integral.sql` y `013_producto_compatibilidades.sql` para las funciones de cuenta; `014_invalidar_sesiones_password.sql` para invalidar sesiones después de un cambio o recuperación de contraseña; `015_facturacion_interna.sql` para registrar auditoría de emisión/cancelación y garantizar una sola factura activa por pedido; y `016_cfdi_base.sql` para agregar las claves SAT por producto y el seguimiento CFDI en las facturas. Las migraciones conservan los datos y métodos de pago históricos.
2. Crea un usuario de aplicación con acceso a esa base. Por ejemplo, cambia la contraseña por una propia:

   ```sql
   CREATE USER 'capri_app'@'localhost' IDENTIFIED BY 'CAMBIA_ESTA_CONTRASENA';
   GRANT SELECT, INSERT, UPDATE, DELETE ON capri.* TO 'capri_app'@'localhost';
   FLUSH PRIVILEGES;
   ```

3. Copia `api/config.example.php` como `api/config.local.php` y configura host, puerto, base, usuario, contraseña y la contraseña del administrador Capri. En PowerShell puedes crear la copia con `Copy-Item api/config.example.php api/config.local.php`. El usuario MariaDB necesita permiso para crear la cuenta admin en `USUARIOS`. Para habilitar los pagos en línea (tarjeta y OXXO), agrega también las llaves de Stripe en el bloque `stripe` (ver **Pagos en línea con Stripe Checkout**). Para activar registros, configura Google reCAPTCHA y correo SMTP; también usa el bloque `mail` para recuperación de contraseña, verificación de cambio de correo y avisos (ver **Registro y verificación de correo** y **Correo transaccional y recuperación de contraseña**). Las claves secretas van únicamente en `api/config.local.php`, nunca en Git ni en el navegador.

## Ejecutar la página

La página y la API deben servirse desde el mismo servidor PHP para que funcionen las sesiones y las solicitudes a MariaDB. PHP debe tener habilitadas las extensiones `pdo_mysql`, `curl` (para validar reCAPTCHA), `finfo`, `gd` (o `getimagesize`) y `dom`/`libxml` (para generar el XML CFDI 4.0). Desde la carpeta del proyecto, con PHP 8.1 o posterior instalado, ejecuta:

```powershell
php -S 127.0.0.1:8000
```

Si PHP no está en el `PATH` (por ejemplo, en una instalación de XAMPP), usa la ruta completa:

```powershell
& 'C:\xampp\php\php.exe' -S 127.0.0.1:8000
```

Abre `http://127.0.0.1:8000`. No abras `index.html` directamente ni uses Live Server: esos modos no ejecutan PHP. También puedes colocar el proyecto dentro de la carpeta web de XAMPP y abrirlo usando Apache.

La primera solicitud a la API crea el usuario administrador configurado, guardando un hash de su contraseña. El catálogo se carga desde MariaDB; el registro de clientes guarda el hash de contraseña y los pedidos se guardan junto con sus detalles y validan existencias dentro de una transacción; el stock se descuenta al confirmar el pedido o al acreditarse un pago en línea. Si la API no está configurada o no responde, la página conserva únicamente un catálogo de demostración de solo lectura: no hay credenciales demo, ni se pueden registrar pedidos, facturas, productos u órdenes.

## Alcance de la conexión actual

El alta de productos guarda compatibilidades editables y hasta 8 fotografías JPG, PNG o WebP (máximo 5 MB cada una). Las imágenes se almacenan en `uploads/productos/` y sus rutas en `PRODUCTO_IMAGEN`. El usuario de PHP debe tener permiso de escritura en esa carpeta. Si la base ya estaba creada, ejecuta `db/migrations/001_producto_imagen.sql` antes de usar las imágenes y `db/migrations/013_producto_compatibilidades.sql` para habilitar compatibilidades. El botón verde de WhatsApp se activa al completar `WHATSAPP_NUMBER` en `js/app.js` con el teléfono internacional, sin `+`.

El catálogo, el alta de clientes, el inicio/cierre de sesión, el registro de pedidos, la facturación y las órdenes de compra están conectados a MariaDB. El carrito se mantiene en el almacenamiento local del navegador hasta que se registra el pedido.

En el catálogo del cliente, las tarjetas compactas abren un detalle con descripción, compatibilidades, inventario e imágenes. Con existencias se puede comprar ahora o agregar al carrito; sin existencias se puede solicitar la pieza por WhatsApp y conservarla en el carrito. Si al confirmar hay cantidades faltantes, se solicita esa cantidad por WhatsApp y el pedido incluye solo las unidades disponibles.

## Perfil integral del cliente

- **Mi perfil** muestra el resumen de actividad (pedidos, pedidos pendientes, facturas activas, gasto en pedidos no cancelados y último pedido), los datos personales y fiscales, el cambio de contraseña y el cambio de correo con verificación.
- **Foto de perfil**: las cuentas de cliente y administrador pueden subir una imagen JPG, PNG o WebP de máximo 3 MB y 8000 px por lado con `POST perfil/foto` (campo multipart `foto`). El archivo se guarda en `uploads/perfiles/` con un nombre aleatorio y la ruta relativa en `USUARIOS.FOTO_PERFIL`; la carpeta debe ser escribible por PHP y las fotos no se versionan en Git. La foto ya no se guarda en `localStorage`.
- **Datos fiscales**: se guardan en `DATOS_FISCALES` (reutilizando la misma ficha que usa la facturación cuando coinciden RFC, razón social, régimen y código postal) y se vinculan a `CLIENTES.ID_DATOS_FISCALES`. Dejar vacía la sección fiscal desvincula la ficha del cliente sin borrar el historial de facturas. En bases existentes aplica `db/migrations/012_perfil_integral.sql`.
- **Cambio de correo verificado**: desde Mi perfil se solicita el nuevo correo y la API envía un enlace de confirmación a esa dirección. El cambio se aplica únicamente al abrir el enlace y confirmarlo; entonces se actualizan de forma atómica `CLIENTES.CORREO_CLIENTE` y `USUARIOS.NOMBRE_USUARIO`, validando que el correo no pertenezca a otra cuenta. El enlace es de un solo uso, vence a los 30 minutos y se invalida si se solicita uno nuevo.

## Configuración de la cuenta del administrador

Desde el dashboard y el menú de cuenta, el administrador puede consultar su usuario y rol, cambiar la foto de perfil, actualizar su contraseña validando la actual y cambiar entre tema claro y oscuro. La foto y contraseña se guardan en Capri; la preferencia visual se conserva en el navegador.

## Pagos en línea con Stripe Checkout

Los únicos métodos de pago activos son **Tarjeta de crédito**, **Tarjeta de débito** y **Pago en establecimientos autorizados**, mediante Stripe Checkout (página alojada por Stripe). El sistema nunca almacena los datos de tarjeta: Stripe los solicita y procesa de forma segura. Al crear la sesión se envía `card` para ambas tarjetas y `oxxo` para el pago referenciado en establecimientos.

1. En `api/config.local.php`, dentro de `'stripe'`, empieza en modo prueba:
   - `modo`: usa `prueba` para aceptar solo llaves `sk_test_...` o `rk_test_...`. No cambies a `produccion` ni uses llaves `live` hasta completar las pruebas y habilitar HTTPS.
   - `secret_key`: llave secreta de prueba de Stripe. Nunca la publiques, la envíes por chat ni la guardes en Git.
   - `webhook_secret`: secreto de firma de un endpoint de prueba (`whsec_...`), o el que imprime Stripe CLI en modo prueba.
   - `moneda`: moneda de cobro en minúsculas, por ejemplo `mxn`. El pago en OXXO solo funciona con `mxn`.
   - `expiracion_minutos`: vigencia de la sesión de Checkout (entre 30 y 1439, por omisión 30).
   - `oxxo_expira_dias`: vigencia de la referencia OXXO en días (entre 1 y 7, por omisión 3).
   - `url_base`: URL canónica del sitio sin diagonal final. Es obligatoria y no se toma del encabezado `Host`; en producción debe ser HTTPS. En modo prueba se permite HTTP solo para `localhost` o loopback.
   - `api_base`: déjala vacía para usar Stripe. Solo para pruebas automatizadas puede apuntar a un mock en `localhost`, y únicamente en modo prueba.

   Si `secret_key` o `webhook_secret` quedan vacíos, el pago en línea se deshabilita y los pedidos quedan `PENDIENTE` para confirmación manual. El modo `prueba` rechaza llaves `live`; la API personalizada también se limita a loopback para no enviar la llave de Stripe a otro servidor.

2. En el panel de Stripe (modo de prueba o producción), crea un webhook apuntando a:
   `https://tu-dominio/api/index.php?ruta=stripe-webhook`

   Suscríbelo a los eventos `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed` y `checkout.session.expired`. Copia el secreto de firma (`whsec_...`) a `webhook_secret`. El webhook no usa sesión ni token CSRF: se autentica validando la cabecera `Stripe-Signature` (HMAC SHA-256 con tolerancia de 5 minutos) y luego consulta la sesión directamente en Stripe antes de actualizar el pago.

   En desarrollo local puedes reenviar eventos con Stripe CLI (en versiones recientes es obligatorio indicar los eventos):

   ```powershell
   stripe listen --events checkout.session.completed,checkout.session.async_payment_succeeded,checkout.session.async_payment_failed,checkout.session.expired --forward-to "http://127.0.0.1:8000/api/index.php?ruta=stripe-webhook"
   ```

   El comando imprime el secreto de firma (`whsec_...`); también puedes consultarlo sin dejar el listener corriendo con `stripe listen --print-secret`.

3. Flujo y estados: primero se registra el pedido en Capri como `PENDIENTE`; luego se crea y guarda en `PAGOS` la sesión de Stripe asociada a ese pedido, y el navegador se redirige a Checkout. Así los webhooks pueden localizar el pedido incluso mientras OXXO sigue sin pagarse. Los datos de tarjeta se capturan únicamente en la página segura de Stripe. El stock no se descuenta hasta confirmar el pago o hasta que un administrador confirme el pedido. Si Stripe está deshabilitado, el pedido queda `PENDIENTE` para confirmación manual. La tabla `PAGOS` guarda los estados `PENDIENTE`, `PAGADO`, `FALLIDO`, `EXPIRADO`, `CANCELADO` y `REEMBOLSO_PENDIENTE`.
   - **Tarjeta de crédito y tarjeta de débito**: Stripe confirma el pago y el webhook idempotente actualiza el pedido a `CONFIRMADO` y descuenta el stock una sola vez.
   - **Pago en establecimientos autorizados (OXXO)**: Stripe crea la referencia, pero el pago queda `PENDIENTE` y el pedido también. El stock no se descuenta hasta que Stripe envía `checkout.session.async_payment_succeeded`; si la referencia vence o falla, `checkout.session.async_payment_failed` marca el pago como `FALLIDO` y se puede generar otro intento desde Mis pedidos o el retorno.
   - En ambos casos, si ya no hay stock suficiente al confirmar el pago, el pago queda `PAGADO` con el pedido `PENDIENTE` y una nota para revisión del administrador. Un pago recibido sobre un pedido cancelado queda como `REEMBOLSO_PENDIENTE` (el reembolso se gestiona manualmente en Stripe). Al cancelar un pedido desde el panel, los pagos `PENDIENTE` pasan a `CANCELADO` y se intenta expirar la sesión de Stripe después de guardar el cambio; si una referencia OXXO ya generada se paga después, el pago queda como `REEMBOLSO_PENDIENTE`.

4. Al volver de Stripe a `pages/carrito.html` (`?pago=exito&pedido=...&sesion=...` o `?pago=cancelado&pedido=...`), la página consulta el estado del pago, permite actualizar la consulta y reintentar el pago en línea. Con tarjeta se consulta automáticamente durante unos segundos; con OXXO muestra que el pago está en proceso mientras el cliente paga la referencia. El estado del pago también se muestra en **Mis pedidos** y en la tabla de **Gestión de Pedidos** del administrador.

5. Para pruebas en modo test usa las tarjetas de Stripe: `4242 4242 4242 4242` (pago aprobado), `4000 0025 0000 3155` (autenticación 3D Secure) o `4000 0000 0000 9995` (rechazada), con cualquier fecha futura, CVC y código postal. Para OXXO, Stripe genera una referencia de prueba; puedes simular la confirmación o el fallo reenviando los eventos `checkout.session.async_payment_succeeded` o `checkout.session.async_payment_failed` desde la CLI o el panel de Stripe. No uses llaves de producción en pruebas.

## Facturación CFDI 4.0 (base sin timbrado real)

Capri genera el XML CFDI 4.0 de cada factura interna como borrador y mantiene el seguimiento fiscal en `FACTURA` (`ESTADO_CFDI`, `UUID_FISCAL`, `FECHA_TIMBRADO`, `XML_CFDI`, `PAC_PROVEEDOR`, `MENSAJE_CFDI`) sin modificar el flujo interno (`ESTADO_FACTURA = 'TIMBRADA'`). En esta etapa **no se firma con CSD ni se timbra ante el SAT**: el XML descargado no incluye sello, certificado ni timbre fiscal y no tiene validez fiscal.

1. En bases existentes aplica `db/migrations/016_cfdi_base.sql` con un usuario MariaDB que tenga permisos `ALTER`. Agrega `PRODUCTO.CLAVE_PROD_SERV`, `PRODUCTO.CLAVE_UNIDAD` y los campos de seguimiento CFDI en `FACTURA`; las facturas existentes quedan en `ESTADO_CFDI = 'NO_TIMBRADO'`.
2. En `api/config.local.php`, agrega el bloque `facturacion` del archivo de ejemplo y captura los datos del emisor en `facturacion.emisor` (`rfc`, `nombre`, `regimen_fiscal`, `lugar_expedicion` de 5 dígitos y `serie` opcional). Sin un emisor válido, la descarga de XML responde `503` con la lista de datos faltantes.
3. Captura por producto las claves SAT `ClaveProdServ` (8 dígitos) y `ClaveUnidad` (por ejemplo `H87`) en el alta o edición del dashboard. Si un producto no las tiene, el borrador usa `01010101` y `H87` y devuelve un aviso.
4. El XML se genera al vuelo con `GET facturas/cfdi` o se descarga con `GET facturas/xml` (solo dueño de la factura o administrador) y se valida contra los totales del pedido (subtotal, IVA 16% y total) y el catálogo fiscal básico. Para `PPD` la forma de pago debe ser `99`.
5. Para probar el flujo de timbrado sin salir a internet, configura `facturacion.pac.habilitado = true`, `proveedor = 'simulado'` y `modo = 'prueba'`. El administrador puede llamar `POST facturas/timbrar` con `{"id":"FAC-001"}`: el proveedor simulado agrega un `TimbreFiscalDigital` de prueba y guarda UUID/XML locales marcados como **simulación local sin validez fiscal**. Cualquier otro proveedor o el modo `produccion` se rechaza en esta etapa. Al cancelar una factura con CFDI timbrado se solicita la cancelación al PAC configurado; sin PAC disponible la cancelación se bloquea para no dejar un timbre huérfano.

## Registro y verificación de correo

El registro solicita nombre, apellido, correo, contraseña y confirmación de contraseña; ambas contraseñas deben coincidir exactamente. El correo se valida en el navegador y en la API; la contraseña requiere al menos 8 caracteres, una mayúscula y un número. En producción, el formulario solicita Google reCAPTCHA v2 con casilla y la API valida el CAPTCHA con Google. Una cuenta nueva queda pendiente y no puede iniciar sesión hasta usar el enlace, válido durante 24 horas y de un solo uso, enviado al correo. Los usuarios existentes quedan verificados por omisión para conservar su acceso. El correo usa una plantilla HTML adaptable con el logotipo y la estética blanca, gris y roja de las facturas.

1. En la consola de administración de Google reCAPTCHA, registra un sitio de tipo **reCAPTCHA v2 / casilla “No soy un robot”** para los dominios que servirán Capri. En `api/config.local.php`, agrega el bloque `recaptcha` del archivo de ejemplo y configura `habilitado` como `true`, `site_key`, `secret_key` y `dominios`. La clave del sitio es pública; la secreta debe permanecer solo en el servidor.
2. En producción necesitas un dominio registrado en reCAPTCHA y HTTPS. El servidor compara el dominio de la respuesta de Google con el dominio de la solicitud y con la lista `dominios`.
3. En bases existentes aplica `db/migrations/011_verificacion_email.sql`. Las bases nuevas incluyen en el esquema inicial la columna de verificación y la tabla para sus tokens.
4. Configura SMTP en el bloque `mail` (siguiente sección), un remitente autorizado y `url_base` con la URL pública. Sin un SMTP real, deja `habilitado` en `false` durante desarrollo: Capri escribe el correo y su enlace activo en `archivo_log` o en el archivo temporal de PHP. Protege ese archivo y nunca lo compartas.

Para pruebas sin reCAPTCHA, deja `habilitado` en `false` y `permitir_sin_captcha_local` en `true`. El bypass solo se acepta cuando el host de la solicitud y el servidor, además de la dirección IP remota, son localhost/loopback; no se habilita para solicitudes de producción. Desactiva `permitir_sin_captcha_local` en producción. Si el envío de correo falla después de crear la cuenta, se informa que quedó pendiente y se puede solicitar un nuevo enlace desde el mismo formulario.

## Correo transaccional y recuperación de contraseña

La API envía correos transaccionales con un cliente SMTP propio (sin dependencias externas):

- **Verificación de registro**: la cuenta cliente no inicia sesión hasta que se confirma el correo. La API guarda solo el hash SHA-256 del token en `VERIFICACION_EMAIL`, limita los reenvíos y envía un enlace válido 24 horas y de un solo uso.
- **Recuperación de contraseña**: el cliente solicita un enlace desde el modal de inicio de sesión («¿Olvidaste tu contraseña?»). La API responde siempre de forma genérica para no revelar si el correo existe, guarda solo el hash SHA-256 del token en `RECUPERACION_PASSWORD`, limita las solicitudes por IP y por cuenta, y envía un enlace válido 30 minutos y de un solo uso. Al restablecer la contraseña se invalidan todos los tokens pendientes de la cuenta.
- **Cambio de correo**: desde Mi perfil, el cliente solicita cambiar su correo de acceso. La API valida que el nuevo correo sea válido y no esté registrado en otra cuenta, guarda solo el hash SHA-256 del token en `CAMBIO_CORREO`, limita las solicitudes por IP (5 cada 15 minutos) y por cuenta (3 cada 10 minutos), invalida los enlaces anteriores y envía un enlace válido 30 minutos y de un solo uso. El cambio no se aplica hasta confirmar el enlace desde `index.html?cambiar-correo=1&token=...`; la confirmación funciona aun sin sesión iniciada (siempre que se envíe el token CSRF de la sesión pública).
- **Avisos de pedidos**: al registrar un pedido se envía un correo al cliente con el folio, estado, productos y totales; cuando el administrador confirma, cancela o actualiza el estado de un pedido, se envía un aviso de seguimiento. Un fallo de correo se registra en el log de PHP y nunca bloquea el registro del pedido.

1. En `api/config.local.php`, dentro de `'mail'`, configura:
   - `habilitado`: `true` para enviar por SMTP; con `false` los correos no se envían y se escriben en `archivo_log`.
   - `host`, `puerto`, `usuario` y `password`: datos de tu servidor SMTP.
   - `seguridad`: `tls` para STARTTLS (normalmente puerto 587), `ssl` para TLS directo (puerto 465) o `''` solo para un SMTP local sin cifrar.
   - `remitente` y `remitente_nombre`: remitente verificado en tu proveedor de correo.
   - `responder_a`: opcional, dirección para respuestas.
   - `url_base`: URL canónica para enlaces de correo. Se requiere para enviar verificaciones y recuperación; nunca se deduce del encabezado `Host`. Si queda vacía, se usa `stripe.url_base`. Usa HTTPS en producción.
   - `archivo_log`: ruta del archivo donde se guardan los correos cuando `habilitado` es `false`. Si queda vacía se usa el directorio temporal del sistema. No coloques este archivo dentro de una carpeta pública del sitio.
   - `timeout`: tiempo máximo de conexión SMTP en segundos (por omisión 10).

2. En bases existentes, aplica con un usuario MariaDB que tenga permisos `CREATE` y `ALTER`, en orden, las migraciones que falten: `010_recuperacion_password.sql`, `011_verificacion_email.sql`, `012_perfil_integral.sql`, `013_producto_compatibilidades.sql`, `014_invalidar_sesiones_password.sql`, `015_facturacion_interna.sql` y `016_cfdi_base.sql`. Aplícalas antes de iniciar la API actualizada. La migración 014 agrega `USUARIOS.VERSION_SESION`; al aplicarla, las sesiones anteriores requerirán iniciar sesión otra vez. La migración 015 agrega la auditoría de emisión/cancelación y el índice único de factura activa por pedido. La migración 016 agrega las claves SAT por producto y el seguimiento CFDI en `FACTURA`.

3. Para probar en desarrollo sin SMTP, deja `mail.habilitado` en `false` y revisa el archivo `archivo_log`: cada correo incluye destinatario, asunto, versión de texto y el enlace de recuperación. No compartas ese archivo porque contiene enlaces de recuperación activos.

## Endpoints de la API

Todas las rutas se consultan como `api/index.php?ruta=...` y devuelven JSON. Las peticiones con cuerpo envían JSON, excepto el alta de productos y la foto de perfil (`perfil/foto`), que usan `FormData`.

| Ruta | Método | Acceso | Uso |
| --- | --- | --- | --- |
| `session` | GET | público | Estado de la sesión actual. |
| `registro/config` | GET | público | Devuelve la clave pública y el estado de reCAPTCHA; indica si el bypass local de pruebas está activo. |
| `login` / `logout` | POST | público / autenticado | Iniciar y cerrar sesión. |
| `clientes` | POST | público con CAPTCHA (o bypass local de pruebas) | Registrar cliente pendiente de verificación y enviar el correo de activación. |
| `email/verificar` | POST | público con token | Confirmar el correo y activar la cuenta; el token se envía en el cuerpo y se consume una sola vez. |
| `email/verificacion/reenviar` | POST | público con CAPTCHA (o bypass local de pruebas) | Solicitar otro enlace de verificación. |
| `perfil` | GET / PATCH | autenticado / cliente | Consultar el perfil integral (actividad, datos personales, fiscales y correo pendiente). Las cuentas admin reciben datos básicos; PATCH actualiza datos personales y fiscales del cliente. |
| `perfil/foto` | POST | autenticado | Subir o reemplazar la foto de perfil (multipart `foto`, JPG/PNG/WebP, máximo 3 MB). |
| `perfil/correo` | POST | cliente | Solicitar el cambio de correo y enviar el enlace de verificación a la nueva dirección. |
| `perfil/correo/confirmar` | POST | público con token y CSRF | Confirmar el cambio de correo con el token de un solo uso enviado por correo. |
| `password` | PATCH | autenticado | Cambiar la contraseña validando la contraseña actual. |
| `password/recuperar` | POST | público | Solicita un enlace de recuperación por correo; responde de forma genérica exista o no la cuenta. |
| `password/restablecer` | POST | público con token | Valida un token de recuperación vigente y de un solo uso, y actualiza la contraseña. |
| `catalogos` | GET | público | Categorías, métodos de pago, proveedores y disponibilidad de pago en línea (`pagoEnLinea`). |
| `productos` | GET | público | Catálogo activo; `todos=1` incluye los dados de baja (solo admin). |
| `productos` | POST / PUT / PATCH / DELETE | admin | Alta, edición y baja lógica (`DISPONIBLE = 0`). |
| `pedidos` | GET | admin | Todos los pedidos. |
| `mis-pedidos` | GET | autenticado | Pedidos del cliente en sesión. |
| `pedidos` | POST | público | Registrar el pedido pendiente y validar stock/método de pago. Con Stripe, se crea después una sesión vinculada al pedido; el stock se descuenta al confirmar el pedido o acreditarse el pago, nunca al facturar. |
| `pedidos` | PATCH | admin | Cambiar estado con transiciones controladas; confirmar descuenta stock una vez, cancelar lo repone si estaba descontado y cancela los pagos en línea pendientes. |
| `pagos/stripe/checkout` | POST | público con correo del pedido, cliente dueño o admin | Crea o reutiliza la sesión de Stripe Checkout de un pedido pendiente con tarjeta u OXXO y devuelve la URL de pago. |
| `pagos/estado` | GET | por `sesion` (capacidad) o por `pedido` autenticado | Consulta el estado del pago; con `verificar=1` lo sincroniza con Stripe si aún no es definitivo. |
| `stripe-webhook` | POST | firma de Stripe | Recibe eventos de Checkout, valida la firma y sincroniza pagos y pedidos de forma idempotente. |
| `facturas` | GET | autenticado | Todas (admin) o solo las del cliente; filtros `q` y `estado`; incluye estado CFDI, UUID y fecha de cancelación. |
| `facturas` | POST | autenticado | Registro interno de factura para pedidos `CONFIRMADO` o `ENTREGADO`, con validación fiscal y del método de pago; marca el pedido como `FACTURADO` (conserva `ENTREGADO`). |
| `facturas` | PATCH | admin | Cancela una factura con fecha y usuario de cancelación, conserva el registro en el historial y deja el pedido disponible para facturar de nuevo. Si el CFDI está timbrado, solicita la cancelación al PAC configurado. |
| `facturacion/estado` | GET | admin | Consulta los datos públicos del emisor configurado, errores de configuración y estado del PAC (sin exponer secretos). |
| `facturas/cfdi` | GET | dueño o admin | Devuelve el XML CFDI 4.0 guardado o el borrador generado al vuelo, con avisos de catálogo y estado de timbrado. |
| `facturas/xml` | GET | dueño o admin | Descarga el XML CFDI 4.0 (`FAC-XXX.xml`), guardado o borrador. |
| `facturas/timbrar` | POST | admin | Timbra con el PAC configurado; en esta etapa solo acepta el proveedor simulado en modo prueba (sin validez fiscal). |
| `ordenes-compra` | GET / POST / PUT / PATCH | admin | Consulta, alta y cambio de estado de órdenes. |
| `contenido-index` | GET / PUT / PATCH | público / admin | Consulta y guarda banners, mensajes, noticias y borradores locales de publicaciones configurados desde el dashboard. |

Notas sobre el alcance actual:

- La consulta y el historial de facturas están unificados en el panel administrativo, con búsqueda por RFC, pedido, factura o razón social, filtro de estado y acciones de descarga/cancelación. Las facturas se registran con `ESTADO_FACTURA = 'TIMBRADA'` como control interno y su seguimiento fiscal vive en `ESTADO_CFDI`. La base CFDI 4.0 genera borradores XML descargables y permite un PAC simulado local para pruebas; **no hay timbrado CFDI real, CSD ni integración con un PAC de producción**. Solo se pueden facturar pedidos `CONFIRMADO` o `ENTREGADO` sin factura activa; el cliente solo factura sus propios pedidos y la forma de pago se valida contra el método de pago registrado del pedido. La API valida RFC, razón social, CP, régimen fiscal, uso de CFDI, forma y método de pago y correo de envío; reutiliza `DATOS_FISCALES` sin modificar el correo fiscal de fichas existentes y guarda el correo de envío en `FACTURA.CORREO_ENVIO`.
- Cada pedido solo puede tener una factura activa, garantizado también por el índice único `UK_FACTURA_PEDIDO_ACTIVA` de `015_facturacion_interna.sql`. Al cancelar se conserva en el historial con fecha y usuario de cancelación, el pedido `FACTURADO` vuelve a `CONFIRMADO` y puede emitirse una factura nueva; un pedido `ENTREGADO` conserva su estado. La emisión registra el usuario emisor y no modifica el inventario.
- El administrador puede confirmar, entregar o cancelar pedidos desde **Gestión de Pedidos**. El stock se descuenta una sola vez al confirmar el pedido (o al acreditarse un pago con Stripe) y la facturación no lo modifica; la cancelación no está disponible después de la entrega ni mientras exista una factura activa, y repone las partidas solo si el stock estaba descontado. Los pagos con Stripe no sustituyen la facturación CFDI.
- Los pagos en línea solo están disponibles cuando el bloque `stripe` tiene llaves válidas y la tabla `PAGOS` existe (`007_pagos_stripe.sql`). Sin llaves, `POST pedidos` funciona en modo de confirmación manual: crea el pedido `PENDIENTE` sin stock descontado y sin registro en `PAGOS`. Las solicitudes normales siguen requiriendo token CSRF; el webhook de Stripe es la única excepción y se autentica con la firma `Stripe-Signature`.
- El registro de clientes requiere `011_verificacion_email.sql` y correo transaccional listo para activar las cuentas. En producción también requiere Google reCAPTCHA v2 configurado; el bypass sin CAPTCHA está restringido a localhost. Los usuarios previos se consideran verificados; las cuentas nuevas quedan bloqueadas para login hasta confirmar el correo.
- Las órdenes de compra admiten varias partidas de producto. El administrador puede consultar el histórico por folio, proveedor, producto, estado y fecha, y descargar cada orden como PDF. Al pasar una orden de `CONFIRMADA` a `RECIBIDA`, se incrementa una sola vez el stock de cada partida. `RECIBIDA` y `CANCELADA` son estados terminales.
- Los borradores de Mercado Libre, Amazon, Shopify, TikTok y Facebook Marketplace se guardan en Capri. No se publican ni sincronizan automáticamente; para ello se requiere una integración con la API de cada plataforma.
- Un pedido enviado sin sesión solo se acepta si el correo no pertenece a una cuenta registrada; si pertenece a una cuenta, se debe iniciar sesión. Los datos de clientes existentes no se modifican desde pedidos de invitado. Los pedidos de invitado no descuentan stock hasta que Stripe confirma el pago en línea o un administrador confirma el pedido, evitando que reservas sin pago vacíen el inventario.
- Las solicitudes que modifican datos requieren el token CSRF de la sesión. Los intentos fallidos de inicio de sesión se limitan a 5 por usuario/IP y 20 por IP durante 15 minutos; en bases existentes aplica la migración `004_seguridad_login.sql`. La recuperación de contraseña requiere `010_recuperacion_password.sql`, limita las solicitudes por IP y por cuenta, almacena solo el hash del token y genera enlaces desde una URL canónica configurada. `014_invalidar_sesiones_password.sql` invalida sesiones anteriores al cambiar o recuperar la contraseña. La verificación de registro requiere `011_verificacion_email.sql`; el perfil integral, las fotos y el cambio de correo requieren `012_perfil_integral.sql`; las compatibilidades del catálogo requieren `013_producto_compatibilidades.sql`; la facturación interna reforzada requiere `015_facturacion_interna.sql` y la base CFDI 4.0 requiere `016_cfdi_base.sql`.
- El dashboard se entrega desde `dashboard.php` solo después de validar en MariaDB que la sesión siga vigente y pertenezca a un administrador; `dashboard.html` queda bloqueado para solicitudes web directas. Los endpoints administrativos también validan el rol en la API. El contenido público del inicio excluye los borradores privados de publicaciones y solo administradores pueden consultar todos los borradores.
- El HTML, CSS y JavaScript que el navegador necesita siempre pueden inspeccionarse o guardarse. No incluyas claves, contraseñas ni lógica secreta en esos archivos; la seguridad depende de validar permisos en el servidor y proteger las rutas y datos, no de ocultar el código cliente.
- Los correos transaccionales se envían mediante el bloque `mail` de `api/config.local.php`. Sin SMTP configurado (`habilitado = false`) se escriben en `archivo_log` para desarrollo; configura un remitente verificado y `url_base` antes de publicar el sitio.
- Las cookies de sesión son `HttpOnly`, `SameSite=Lax` y se marcan `Secure` al servir el sitio por HTTPS. Configura HTTPS antes de producción; las cabeceras incluyen CSP, protección contra framing y HSTS únicamente bajo HTTPS.
- Las imágenes, categorías, métodos de pago activos y proveedores se leen desde MariaDB; si la API no responde, la interfaz conserva los datos de demostración. La migración `009_metodos_pago_independientes.sql` deja activos **Tarjeta de crédito**, **Tarjeta de débito** y **Pago en establecimientos autorizados**; los métodos anteriores quedan inactivos para conservar el historial de pedidos.
