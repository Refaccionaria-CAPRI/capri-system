# Capri: catálogo y gestión

El proyecto usa HTML/CSS/JavaScript, una API PHP y MariaDB. La contraseña de la base y los datos locales del administrador se configuran en `api/config.local.php`; ese archivo está excluido de Git.

## Páginas

- `index.html`: portada Capri, herramientas y procesos de facturación.
- `pages/catalogo.html`: catálogo completo con búsqueda, filtros por categoría y ordenamiento.
- `pages/carrito.html`: detalle de productos y formulario para registrar pedidos.

## Preparar MariaDB

1. Abre una consola de MariaDB con una cuenta administradora y ejecuta una vez `db/schema.mariadb.sql`. El script crea la base `capri`, las tablas, relaciones, vistas y datos iniciales para el catálogo.
2. Crea un usuario de aplicación con acceso a esa base. Por ejemplo, cambia la contraseña por una propia:

   ```sql
   CREATE USER 'capri_app'@'localhost' IDENTIFIED BY 'CAMBIA_ESTA_CONTRASENA';
   GRANT SELECT, INSERT, UPDATE, DELETE ON capri.* TO 'capri_app'@'localhost';
   FLUSH PRIVILEGES;
   ```

3. Copia `api/config.example.php` como `api/config.local.php` y configura host, puerto, base, usuario, contraseña y la contraseña del administrador Capri. En PowerShell puedes crear la copia con `Copy-Item api/config.example.php api/config.local.php`. El usuario MariaDB necesita permiso para crear la cuenta admin en `USUARIOS`.

## Ejecutar la página

La página y la API deben servirse desde el mismo servidor PHP para que funcionen las sesiones y las solicitudes a MariaDB. PHP debe tener habilitada la extensión `pdo_mysql`. Desde la carpeta del proyecto, con PHP 8.1 o posterior instalado, ejecuta:

```powershell
php -S 127.0.0.1:8000
```

Abre `http://127.0.0.1:8000`. No abras `index.html` directamente ni uses Live Server: esos modos no ejecutan PHP. También puedes colocar el proyecto dentro de la carpeta web de XAMPP y abrirlo usando Apache.

La primera solicitud a la API crea el usuario administrador configurado, guardando un hash de su contraseña. El catálogo se carga desde MariaDB; el registro de clientes guarda el hash de contraseña y los pedidos se guardan junto con sus detalles y descuentan existencias dentro de una transacción. Si la API no está configurada o no responde, la página conserva el catálogo de demostración en memoria.

## Alcance de la conexión actual

El alta de productos guarda también hasta 8 fotografías JPG, PNG o WebP (máximo 5 MB cada una). Las imágenes se almacenan en `uploads/productos/` y sus rutas en `PRODUCTO_IMAGEN`. El usuario de PHP debe tener permiso de escritura en esa carpeta. Si la base ya estaba creada, ejecuta `db/migrations/001_producto_imagen.sql` antes de usar las imágenes. El botón verde de WhatsApp se activa al completar `WHATSAPP_NUMBER` en `js/app.js` con el teléfono internacional, sin `+`.

El catálogo, el alta de clientes, el inicio/cierre de sesión de administrador y el registro de pedidos están conectados. La administración de productos/proveedores, facturación y órdenes de compra todavía usa los datos en memoria de la interfaz; sus tablas ya están en el esquema para conectarlas en una siguiente etapa. El carrito se mantiene en el almacenamiento local del navegador hasta que se registra el pedido.
