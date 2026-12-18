// ===================== ALMACENES DE DATOS =====================
const DB = {
  usuarios: [{ user: 'admin', pass: '1234' }],
  productos: [
    { id: 'P001', nombre: 'Bomba de agua 1HP', categoria: 'Bombas', marca: 'Capri', modelo: 'BA-100', caracteristicas: '125W, 110V, monofásica', costo: 850, precio: 1200, stock: 15, stockMin: 4, proveedorId: 'PR01' },
    { id: 'P002', nombre: 'Filtro de sedimentos 10"', categoria: 'Filtros', marca: 'AquaPure', modelo: 'FS-10', caracteristicas: 'Polipropileno, rosca 3/4"', costo: 210, precio: 350, stock: 42, stockMin: 10, proveedorId: 'PR03' },
    { id: 'P003', nombre: 'Tubería PVC 1/2"', categoria: 'Tubería', marca: 'Pavco', modelo: 'PVC-12', caracteristicas: 'Tramo 3m, alta presión', costo: 55, precio: 95, stock: 80, stockMin: 20, proveedorId: 'PR03' },
    { id: 'P004', nombre: 'Válvula de bola 1"', categoria: 'Refacciones', marca: 'Capri', modelo: 'VB-100', caracteristicas: 'Latón cromado, palanca', costo: 130, precio: 220, stock: 30, stockMin: 8, proveedorId: 'PR02' },
    { id: 'P005', nombre: 'Manómetro 0-100 PSI', categoria: 'Refacciones', marca: 'Wika', modelo: 'M100', caracteristicas: 'Carcasa acero inox', costo: 320, precio: 480, stock: 12, stockMin: 5, proveedorId: 'PR02' },
    { id: 'P006', nombre: 'Bomba sumergible 3/4HP', categoria: 'Bombas', marca: 'Capri', modelo: 'BS-34', caracteristicas: 'Inoxidable, 220V', costo: 1750, precio: 2450, stock: 8, stockMin: 3, proveedorId: 'PR01' }
  ],
  proveedores: [
    { id: 'PR01', nombre: 'Hidráulica del Norte S.A.' },
    { id: 'PR02', nombre: 'Refacciones Industriales MX' },
    { id: 'PR03', nombre: 'Plásticos y Tuberías del Bajío' }
  ],
  categorias: ['Bombas', 'Filtros', 'Tubería', 'Refacciones'],
  metodosPago: ['Transferencia bancaria', 'Tarjeta de crédito', 'Efectivo contra entrega'],
  pedidos: [],
  clientes: [],
  facturas: [],
  ordenesCompra: []
};

let carrito = JSON.parse(localStorage.getItem('capri-carrito') || '[]');
let adminAutenticado = false;
let usuarioActivo = null;
let apiConectada = false;
const FOTO_PERFIL_DEFAULT = 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"%3E%3Crect width="96" height="96" rx="48" fill="%233f3f46"/%3E%3Ccircle cx="48" cy="35" r="17" fill="%23a1a1aa"/%3E%3Cpath d="M16 88c2-20 14-30 32-30s30 10 32 30" fill="%23a1a1aa"/%3E%3C/svg%3E';
const API_URL = window.location.pathname.split('/').includes('pages') ? '../api/index.php' : 'api/index.php';
const indiceImagenProducto = {};
// Completar con el número internacional, solo dígitos, cuando esté disponible.
const WHATSAPP_NUMBER = '';
// Define el correo de Capri para habilitar el envío desde la página de contacto.
const CONTACT_EMAIL = '';

function escaparHTML(valor) {
  return String(valor ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
function urlImagenProducto(ruta) {
  if (/^(data:|https?:\/\/|\/)/i.test(String(ruta || ''))) return ruta;
  return `${window.location.pathname.split('/').includes('pages') ? '../' : ''}${ruta}`;
}

function cambiarImagenProducto(id, indice) {
  indiceImagenProducto[id] = indice;
  renderCatalogo('cli');
}

function renderInicio() {
  const contenedor = document.getElementById('home-best-sellers');
  if (!contenedor) return;
  const destacados = DB.productos.slice(0, 4);
  contenedor.innerHTML = destacados.map(producto => `
    <article class="home-product-card">
      <div class="home-product-mark" aria-hidden="true">${escaparHTML((producto.marca || 'C').slice(0, 1).toUpperCase())}</div>
      <span class="home-product-category">${escaparHTML(producto.categoria || 'Refacción')}</span>
      <h3>${escaparHTML(producto.nombre)}</h3>
      <p>${escaparHTML(producto.marca || 'Capri')}${producto.modelo ? ` · ${escaparHTML(producto.modelo)}` : ''}</p>
      <div class="home-product-bottom"><strong>$${Number(producto.precio || 0).toLocaleString('es-MX')}</strong><button class="btn btn-primary" type="button" onclick="agregarAlCarrito('${escaparHTML(producto.id)}')">Agregar</button></div>
    </article>`).join('');
}

function desplazarCarrusel(id, direccion) {
  const carrusel = document.getElementById(id);
  if (carrusel) carrusel.scrollBy({ left: direccion * Math.max(260, carrusel.clientWidth * 0.7), behavior: 'smooth' });
}

function cotizarPorWhatsApp(id) {
  const producto = DB.productos.find(p => p.id === id);
  if (!WHATSAPP_NUMBER) { toast('El número de WhatsApp está pendiente de configurar.'); return; }
  const texto = `Hola, quisiera cotizar: ${producto?.nombre || id} (${id}).`;
  window.open(`https://wa.me/${WHATSAPP_NUMBER}?text=${encodeURIComponent(texto)}`, '_blank', 'noopener,noreferrer');
}

// ===================== UTILIDADES =====================
function toast(msg) {
  const t = document.createElement('div');
  t.className = 'toast';
  t.textContent = msg;
  document.body.appendChild(t);
  setTimeout(() => t.remove(), 2600);
}

function fechaHoy() {
  return new Date().toISOString().split('T')[0];
}

async function solicitarAPI(ruta, datos, metodo = 'GET', parametros = {}) {
  const opciones = { method: metodo, credentials: 'same-origin', headers: {} };
  if (datos) {
    opciones.headers['Content-Type'] = 'application/json';
    opciones.body = JSON.stringify(datos);
  }
  const query = new URLSearchParams({ ruta, ...parametros });
  const response = await fetch(`${API_URL}?${query}`, opciones);
  const resultado = await response.json();
  if (!response.ok) throw new Error(resultado.error || 'No se pudo completar la solicitud.');
  return resultado;
}

async function cargarDatosMariaDB() {
  let rol = '';
  try {
    const sesion = await solicitarAPI('session');
    if (sesion.authenticated) rol = sesion.rol || '';
  } catch (_) { /* La sesión pública no impide mostrar el catálogo. */ }
  const [catalogos, inventario] = await Promise.all([
    solicitarAPI('catalogos'),
    solicitarAPI('productos', null, 'GET', rol === 'ADMIN' ? { todos: '1' } : {})
  ]);
  DB.categorias = catalogos.categorias?.length ? catalogos.categorias : DB.categorias;
  DB.metodosPago = catalogos.metodosPago?.length ? catalogos.metodosPago : DB.metodosPago;
  DB.proveedores = catalogos.proveedores?.length ? catalogos.proveedores : (inventario.proveedores || DB.proveedores);
  DB.productos = inventario.productos || DB.productos;
  apiConectada = true;
  const avisoLogin = document.getElementById('login-hint');
  if (avisoLogin) avisoLogin.textContent = 'Acceso con la base de datos MariaDB.';
}

async function cargarColeccion(ruta, claveRespuesta, claveDB = claveRespuesta) {
  try {
    const respuesta = await solicitarAPI(ruta);
    DB[claveDB] = respuesta[claveRespuesta] || [];
  } catch (error) {
    console.warn(`No se pudo cargar ${ruta}:`, error.message);
  }
}

async function cargarColeccionesAPI() {
  if (!apiConectada) return;
  if (usuarioActivo?.rol === 'ADMIN') {
    await Promise.all([
      cargarColeccion('pedidos', 'pedidos'),
      cargarColeccion('facturas', 'facturas'),
      cargarColeccion('ordenes-compra', 'ordenes', 'ordenesCompra')
    ]);
    return;
  }
  if (!usuarioActivo) return;
  await Promise.all([
    cargarColeccion('mis-pedidos', 'pedidos'),
    cargarColeccion('facturas', 'facturas')
  ]);
}

// ===================== NAVEGACIÓN / LOGIN =====================
function irCliente(winId) {
  if (winId === 'cli-catalogo' && !document.getElementById('catalogo-grid-cli')) {
    navegarCatalogo();
    return;
  }
  document.getElementById('pantalla-login').classList.add('hidden');
  document.getElementById('vista-admin')?.classList.add('hidden');
  document.getElementById('vista-cliente').classList.remove('hidden');
  actualizarPanelCuenta();

  document.querySelectorAll('.win-cliente').forEach(el => el.classList.add('hidden'));
  document.getElementById('win-' + winId).classList.remove('hidden');
  document.querySelectorAll('#vista-cliente .sub-nav button').forEach(b => {
    b.classList.toggle('active', b.id === 'btn-' + winId);
  });
}

function seleccionarHerramienta(winId) {
  toggleAccountPanel(false);
  if (winId.startsWith('adm-')) {
    if (!adminAutenticado) { mostrarLogin(); return; }
    if (!document.getElementById('vista-admin')) { window.location.href = 'dashboard.html'; return; }
    document.getElementById('vista-cliente').classList.add('hidden');
    document.getElementById('vista-admin').classList.remove('hidden');
    irAdmin(winId);
    return;
  }
  if (winId === 'cli-catalogo') {
    navegarCatalogo();
    return;
  }
  irCliente(winId);
  document.getElementById('vista-cliente').scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function actualizarPanelCuenta() {
  const autenticado = Boolean(usuarioActivo);
  document.getElementById('btn-acceso-admin')?.classList.toggle('hidden', autenticado);
  document.getElementById('btn-cuenta')?.classList.toggle('hidden', !autenticado);
  const nombre = usuarioActivo?.nombre || 'Cliente Capri';
  const foto = usuarioActivo?.foto || FOTO_PERFIL_DEFAULT;
  const photo = document.getElementById('account-photo');
  const triggerAvatar = document.getElementById('account-trigger-avatar');
  if (photo) photo.src = foto;
  if (triggerAvatar) {
    if (foto !== FOTO_PERFIL_DEFAULT) triggerAvatar.innerHTML = `<img src="${foto}" alt="">`;
    else triggerAvatar.textContent = nombre.trim().charAt(0).toUpperCase() || 'C';
  }
  const triggerName = document.getElementById('account-trigger-name');
  if (triggerName) triggerName.textContent = nombre.split(' ')[0];
  const accountName = document.getElementById('account-name');
  if (accountName) accountName.textContent = nombre;
  const role = document.getElementById('account-role');
  if (role) role.textContent = usuarioActivo?.rol === 'ADMIN' ? 'Administrador' : 'Cliente';
  const mobileBtn = document.getElementById('mobile-account-button');
  if (mobileBtn) {
    mobileBtn.querySelector('small').textContent = autenticado ? 'Mi cuenta' : 'Iniciar sesión';
    mobileBtn.querySelector('span').textContent = autenticado ? '♙' : '♡';
  }
  guardarSesionActiva();
  actualizarIndicadoresSesion();
}

function actualizarIndicadoresSesion() {
  const autenticado = Boolean(usuarioActivo);
  document.querySelectorAll('.session-indicator').forEach(indicator => {
    indicator.classList.toggle('hidden', !autenticado);
    const name = indicator.querySelector('[data-session-name]');
    const roleLabel = indicator.querySelector('[data-session-role]');
    if (name) name.textContent = usuarioActivo?.nombre || 'Cliente Capri';
    if (roleLabel) roleLabel.textContent = usuarioActivo?.rol === 'ADMIN' ? 'Administrador' : 'Cliente';
  });
  document.querySelectorAll('.session-login-trigger').forEach(button => button.classList.toggle('hidden', autenticado));
}

function guardarSesionActiva() {
  if (!usuarioActivo) return;
  if (apiConectada) {
    localStorage.removeItem('capri-session');
    return;
  }
  localStorage.setItem('capri-session', JSON.stringify({ nombre: usuarioActivo.nombre, email: usuarioActivo.email || '', rol: usuarioActivo.rol }));
}

async function restaurarSesion() {
  let sesion = null;
  if (apiConectada) {
    try {
      const respuesta = await solicitarAPI('session');
      if (respuesta.authenticated) sesion = respuesta;
      localStorage.removeItem('capri-session');
    } catch (error) {
      console.warn('No se pudo recuperar la sesión Capri:', error.message);
    }
  } else {
    try { sesion = JSON.parse(localStorage.getItem('capri-session') || 'null'); }
    catch (_) { localStorage.removeItem('capri-session'); }
  }
  if (!sesion?.rol) return;
  usuarioActivo = { nombre: sesion.usuario || sesion.nombre || 'Cliente Capri', email: sesion.email || '', rol: sesion.rol, foto: localStorage.getItem('capri-profile-photo') || FOTO_PERFIL_DEFAULT };
  adminAutenticado = sesion.rol === 'ADMIN';
  actualizarPanelCuenta();
  if (adminAutenticado && document.getElementById('vista-admin')) {
    document.getElementById('vista-cliente')?.classList.add('hidden');
    document.getElementById('vista-admin').classList.remove('hidden');
    irAdmin('adm-catalogo');
  }
}

function toggleAccountPanel(forceOpen) {
  const panel = document.getElementById('account-panel');
  const button = document.getElementById('btn-cuenta');
  if (!panel) return;
  const open = typeof forceOpen === 'boolean' ? forceOpen : panel.classList.contains('hidden');
  panel.classList.toggle('hidden', !open);
  button?.setAttribute('aria-expanded', String(open));
}

function abrirConfiguraciones() {
  document.querySelector('.account-links')?.classList.add('hidden');
  document.querySelector('.account-settings')?.classList.remove('hidden');
}

function cerrarConfiguraciones() {
  document.querySelector('.account-settings')?.classList.add('hidden');
  document.querySelector('.account-links')?.classList.remove('hidden');
}

function actualizarFotoPerfil(event) {
  const file = event.target.files?.[0];
  if (!file) return;
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 3 * 1024 * 1024) {
    toast('Elige una foto JPG, PNG o WebP de máximo 3 MB.');
    event.target.value = '';
    return;
  }
  const reader = new FileReader();
  reader.onload = () => {
    usuarioActivo.foto = reader.result;
    localStorage.setItem('capri-profile-photo', reader.result);
    actualizarPanelCuenta();
    toast('Foto de perfil actualizada.');
  };
  reader.readAsDataURL(file);
}

function aplicarTema(tema) {
  const claro = tema === 'light';
  document.body.classList.toggle('light-mode', claro);
  document.querySelectorAll('#theme-toggle, #mobile-theme-toggle').forEach(button => {
    button.textContent = claro ? '☀' : '☾';
    button.setAttribute('aria-label', claro ? 'Activar modo oscuro' : 'Activar modo claro');
    button.setAttribute('aria-pressed', String(claro));
  });
}

function toggleTheme() {
  const tema = document.body.classList.contains('light-mode') ? 'dark' : 'light';
  localStorage.setItem('capri-theme', tema);
  aplicarTema(tema);
}

function mostrarLogin() {
  document.getElementById('pantalla-login').classList.remove('hidden');
  cambiarPestanaLogin('login');
  document.getElementById('adm-usuario').focus();
}

function cerrarLogin() {
  document.getElementById('pantalla-login').classList.add('hidden');
}

function cerrarLoginSiFondo(event) {
  if (event.target.id === 'pantalla-login') cerrarLogin();
}

function cambiarPestanaLogin(pestana) {
  const registro = pestana === 'registro';
  document.getElementById('panel-login').classList.toggle('hidden', registro);
  document.getElementById('panel-registro').classList.toggle('hidden', !registro);
  document.getElementById('tab-login').classList.toggle('active', !registro);
  document.getElementById('tab-registro').classList.toggle('active', registro);
  document.getElementById('tab-login').setAttribute('aria-selected', String(!registro));
  document.getElementById('tab-registro').setAttribute('aria-selected', String(registro));
}

async function registrarCliente(event) {
  event.preventDefault();
  const nombre = document.getElementById('reg-nombre').value.trim();
  const email = document.getElementById('reg-email').value.trim().toLowerCase();
  const password = document.getElementById('reg-password').value;
  if (apiConectada) {
    try {
      await solicitarAPI('clientes', { nombre, email, password }, 'POST');
    } catch (error) {
      toast(error.message);
      return;
    }
    event.target.reset();
    usuarioActivo = { nombre, email, rol: 'CLIENTE', foto: localStorage.getItem('capri-profile-photo') || FOTO_PERFIL_DEFAULT };
    cerrarLogin();
    actualizarPanelCuenta();
    toast('Cuenta de cliente guardada en MariaDB.');
    return;
  }
  if (DB.clientes.some(cliente => cliente.email === email)) {
    toast('Ya existe una cuenta con ese correo.');
    return;
  }
  DB.clientes.push({ nombre, email, password });
  usuarioActivo = { nombre, email, rol: 'CLIENTE', foto: localStorage.getItem('capri-profile-photo') || FOTO_PERFIL_DEFAULT };
  event.target.reset();
  cerrarLogin();
  actualizarPanelCuenta();
  toast('Cuenta de cliente creada correctamente.');
}

function volverAlCliente() {
  irCliente('cli-catalogo');
}

function navegarInicio() {
  const inicio = document.getElementById('inicio');
  if (inicio && document.getElementById('win-cli-inicio')) {
    irCliente('cli-inicio');
    document.getElementById('inicio').scrollIntoView({ behavior: 'smooth', block: 'start' });
    return;
  }
  window.location.href = window.location.pathname.split('/').includes('pages') ? '../index.html#inicio' : 'index.html#inicio';
}

function navegarCatalogo() {
  const grid = document.getElementById('catalogo-grid-cli');
  if (grid) {
    grid.scrollIntoView({ behavior: 'smooth', block: 'start' });
    return;
  }
  window.location.href = window.location.pathname.split('/').includes('pages') ? 'catalogo.html' : 'pages/catalogo.html';
}

function navegarInicioSesion() {
  if (usuarioActivo) {
    if (document.getElementById('account-panel')) toggleAccountPanel();
    else window.location.href = window.location.pathname.split('/').includes('pages') ? '../index.html?cuenta=1' : 'index.html?cuenta=1';
    return;
  }
  if (document.getElementById('pantalla-login')) {
    mostrarLogin();
    return;
  }
  window.location.href = window.location.pathname.split('/').includes('pages') ? '../index.html?login=1' : 'index.html?login=1';
}

function navegarContacto() {
  const contacto = document.getElementById('contacto');
  if (contacto) {
    contacto.scrollIntoView({ behavior: 'smooth', block: 'start' });
    return;
  }
  window.location.href = window.location.pathname.split('/').includes('pages') ? 'contacto.html' : 'pages/contacto.html';
}

function enviarFormularioContacto(event) {
  event.preventDefault();
  const estado = document.getElementById('contact-form-status');
  if (!CONTACT_EMAIL) {
    if (estado) estado.textContent = 'El mensaje no se envió porque todavía falta configurar el correo de destino de Capri.';
    return;
  }
  const form = new FormData(event.currentTarget);
  const asunto = String(form.get('asunto') || 'Consulta desde Capri');
  const cuerpo = `Nombre: ${form.get('nombre')}\nCorreo: ${form.get('correo')}\n\n${form.get('mensaje')}`;
  window.location.href = `mailto:${CONTACT_EMAIL}?subject=${encodeURIComponent(asunto)}&body=${encodeURIComponent(cuerpo)}`;
  if (estado) estado.textContent = 'Se abrió tu aplicación de correo para enviar el mensaje.';
}

function abrirCarrito() {
  document.getElementById('carrito-overlay').classList.remove('hidden');
  document.body.classList.add('cart-open');
  document.querySelector('.cart-drawer-close').focus();
}

function cerrarCarrito() {
  document.getElementById('carrito-overlay').classList.add('hidden');
  document.body.classList.remove('cart-open');
}

function cerrarCarritoSiFondo(event) {
  if (event.target.id === 'carrito-overlay') cerrarCarrito();
}

async function verificarAccesoAdmin() {
  const u = document.getElementById('adm-usuario').value.trim();
  const p = document.getElementById('adm-password').value.trim();
  let sesion;
  if (apiConectada) {
    try {
      sesion = await solicitarAPI('login', { usuario: u, password: p }, 'POST');
      usuarioActivo = { nombre: sesion.usuario || u, rol: sesion.rol || 'ADMIN', foto: localStorage.getItem('capri-profile-photo') || FOTO_PERFIL_DEFAULT };
    } catch (error) {
      toast(error.message);
      return;
    }
    if (sesion.rol === 'CLIENTE') {
      usuarioActivo = { nombre: sesion.usuario || u, email: sesion.email || u, rol: 'CLIENTE', foto: localStorage.getItem('capri-profile-photo') || FOTO_PERFIL_DEFAULT };
      adminAutenticado = false;
      cerrarLogin();
      actualizarPanelCuenta();
      irCliente('cli-inicio');
      toast('Bienvenido, ' + usuarioActivo.nombre + '.');
      return;
    }
    adminAutenticado = true;
    cerrarLogin();
    actualizarPanelCuenta();
    window.location.href = 'dashboard.html';
    toast('Acceso concedido. Sesión segura con MariaDB.');
    return;
  }
  const cliente = DB.clientes.find(x => x.email === u.toLowerCase() && x.password === p);
  if (cliente) {
    usuarioActivo = { nombre: cliente.nombre, email: cliente.email, rol: 'CLIENTE', foto: localStorage.getItem('capri-profile-photo') || FOTO_PERFIL_DEFAULT };
    adminAutenticado = false;
    cerrarLogin();
    actualizarPanelCuenta();
    irCliente('cli-inicio');
    toast('Bienvenido, ' + usuarioActivo.nombre + '.');
    return;
  }
  const ok = DB.usuarios.some(x => x.user === u && x.pass === p);
  if (!ok) {
    toast('Credenciales inválidas');
    return;
  }
  adminAutenticado = true;
  usuarioActivo = { nombre: u, rol: 'ADMIN', foto: localStorage.getItem('capri-profile-photo') || FOTO_PERFIL_DEFAULT };
  cerrarLogin();
  actualizarPanelCuenta();
  window.location.href = 'dashboard.html';
  toast('Acceso concedido. Bienvenido Admin.');
}

async function cerrarSesionAdmin() {
  if (apiConectada) await solicitarAPI('logout', {}, 'POST').catch(() => {});
  toggleAccountPanel(false);
  cerrarConfiguraciones();
  usuarioActivo = null;
  adminAutenticado = false;
  localStorage.removeItem('capri-session');
  actualizarPanelCuenta();
  if (document.getElementById('win-cli-inicio')) irCliente('cli-inicio');
  else if (document.body.classList.contains('dashboard-page')) window.location.href = 'index.html';
  toast('Sesión de administrador cerrada');
}

function irAdmin(winId) {
  if (!adminAutenticado) { mostrarLogin(); return; }
  document.querySelectorAll('.win-admin').forEach(el => el.classList.add('hidden'));
  document.getElementById('win-' + winId).classList.remove('hidden');
  document.querySelectorAll('#vista-admin .sub-nav button').forEach(b => {
    b.classList.toggle('active', b.id === 'btn-' + winId);
  });
  if (winId === 'adm-oc') actualizarCostoOC();
}

// ===================== CATÁLOGO =====================
function renderCatalogo(modo = 'cli') {
  const esCli = modo === 'cli';
  const campoBusqueda = document.getElementById(esCli ? 'filtro-busqueda' : 'filtro-busqueda-admin');
  const campoCategoria = document.getElementById(esCli ? 'filtro-categoria' : 'filtro-categoria-admin');
  const grid = document.getElementById(esCli ? 'catalogo-grid-cli' : 'catalogo-grid-admin');
  if (!grid) return;
  const q = (campoBusqueda?.value || '').toLowerCase();
  const cat = campoCategoria?.value || '';

  const filtrados = DB.productos.filter(p => {
    const texto = `${p.nombre} ${p.caracteristicas} ${p.marca || ''} ${p.modelo || ''}`.toLowerCase();
    const matchQ = texto.includes(q);
    const matchCat = !cat || p.categoria === cat;
    return matchQ && matchCat;
  });
  const orden = document.getElementById('filtro-orden')?.value || 'relevancia';
  if (orden === 'nombre') filtrados.sort((a, b) => a.nombre.localeCompare(b.nombre, 'es'));
  if (orden === 'precio-asc') filtrados.sort((a, b) => a.precio - b.precio);
  if (orden === 'precio-desc') filtrados.sort((a, b) => b.precio - a.precio);
  const contadorResultados = document.getElementById('catalogo-resultados');
  if (contadorResultados) contadorResultados.textContent = `${filtrados.length} ${filtrados.length === 1 ? 'producto' : 'productos'}`;

  if (!filtrados.length) {
    grid.innerHTML = `<div style="grid-column:1/-1;text-align:center;padding:30px;color:var(--muted);">No se encontraron productos.</div>`;
  } else {
    grid.innerHTML = filtrados.map(p => {
      const imagenes = Array.isArray(p.imagenes) ? p.imagenes : [];
      const indice = imagenes.length ? ((indiceImagenProducto[p.id] || 0) % imagenes.length) : 0;
      const imagen = imagenes[indice];
      return `
      <article class="product-card ${p.disponible === false ? 'product-card-disabled' : ''}">
        <div class="product-gallery ${imagen ? '' : 'product-gallery-empty'}">
          ${imagen ? `<img src="${escaparHTML(urlImagenProducto(imagen))}" alt="${escaparHTML(p.nombre)}" loading="lazy">` : `<div class="product-image-placeholder"><span>CAPRI</span><small>${escaparHTML(p.categoria)}</small></div>`}
          ${imagenes.length > 1 ? `<button class="gallery-arrow gallery-prev" aria-label="Foto anterior" onclick="cambiarImagenProducto('${escaparHTML(p.id)}',${(indice + imagenes.length - 1) % imagenes.length})">‹</button><button class="gallery-arrow gallery-next" aria-label="Foto siguiente" onclick="cambiarImagenProducto('${escaparHTML(p.id)}',${(indice + 1) % imagenes.length})">›</button><span class="gallery-count">${indice + 1} / ${imagenes.length}</span>` : ''}
          <span class="product-cat">${escaparHTML(p.categoria)} · ${escaparHTML(p.id)}</span>
        </div>
        <div class="product-info">
          <h3>${escaparHTML(p.nombre)}</h3>
          <div class="product-desc">${escaparHTML(p.caracteristicas || 'Consulta disponibilidad y detalles.')}</div>
          <div class="product-meta">${escaparHTML(p.marca || 'Marca Capri')} · ${escaparHTML(p.modelo || 'Modelo por confirmar')}</div>
          <div class="product-stock ${p.stock > 0 ? 'in-stock' : 'out-stock'}">${p.stock > 0 ? `Disponible · ${p.stock} en existencia` : 'Sin stock'}</div>
        </div>
        <div class="product-footer">
          <span class="price">$${Number(p.precio || 0).toLocaleString('es-MX')}</span>
          ${esCli
            ? `<div class="product-actions"><button class="btn-whatsapp" onclick="cotizarPorWhatsApp('${escaparHTML(p.id)}')"><span aria-hidden="true">💬</span> Cotizar por WhatsApp</button><button class="btn btn-primary btn-sm" ${p.stock <= 0 ? 'disabled' : ''} onclick="agregarAlCarrito('${escaparHTML(p.id)}')">+ Agregar al carrito</button></div>`
            : `<div class="product-admin-actions">
                <span class="pill ${p.disponible === false ? 'pill-warn' : 'pill-ok'}">${p.disponible === false ? 'Baja' : 'Activo'}</span>
                <button class="btn btn-outline btn-sm" type="button" onclick="abrirEdicionProductoAdmin('${escaparHTML(p.id)}')">Editar</button>
                <button class="btn ${p.disponible === false ? 'btn-outline' : 'btn-danger'} btn-sm" type="button" onclick="cambiarDisponibilidadProductoAdmin('${escaparHTML(p.id)}', this)">${p.disponible === false ? 'Reactivar' : 'Dar de baja'}</button>
              </div>`}
        </div>
      </article>`;
    }).join('');
  }

  if (!esCli) renderTablaInventario();
}

function renderTablaInventario() {
  const tbl = document.getElementById('tabla-inventario-admin');
  tbl.innerHTML = `
    <thead>
      <tr>
        <th>SKU</th><th>Producto</th><th>Categoría</th><th>Marca/Modelo</th>
        <th>Costo</th><th>Precio</th><th>Margen</th><th>Stock</th><th>Mín.</th><th>Proveedor</th><th>Estado</th>
      </tr>
    </thead>
    <tbody>
      ${DB.productos.map(p => {
        const prov = DB.proveedores.find(x => x.id === p.proveedorId);
        const margen = p.precio > 0 ? Math.round(((p.precio - p.costo) / p.precio) * 100) : 0;
        return `<tr>
          <td><strong>${p.id}</strong></td>
          <td>${p.nombre}</td>
          <td>${p.categoria}</td>
          <td>${p.marca || '—'} / ${p.modelo || '—'}</td>
          <td>$${(p.costo || 0).toLocaleString()}</td>
          <td>$${p.precio.toLocaleString()}</td>
          <td>${margen}%</td>
          <td><span class="pill ${p.stock <= p.stockMin ? 'pill-warn' : 'pill-ok'}">${p.stock}</span></td>
          <td>${p.stockMin || 0}</td>
          <td>${prov ? prov.nombre : '—'}</td>
          <td><span class="pill ${p.disponible === false ? 'pill-warn' : 'pill-ok'}">${p.disponible === false ? 'Baja' : 'Activo'}</span></td>
        </tr>`;
      }).join('')}
    </tbody>`;
}

// ===================== CARRITO / PEDIDO CLIENTE =====================
function agregarAlCarrito(id) {
  const prod = DB.productos.find(p => p.id === id);
  if (!prod) return;
  const existente = carrito.find(i => i.id === id);
  if (existente) {
    if (existente.cant >= prod.stock) { toast('Stock máximo alcanzado'); return; }
    existente.cant++;
  } else {
    carrito.push({ ...prod, cant: 1 });
  }
  actualizarCarritoUI();
  toast(`Agregado: ${prod.nombre}`);
}

function actualizarCarritoUI() {
  const totalItems = carrito.reduce((s, i) => s + i.cant, 0);
  localStorage.setItem('capri-carrito', JSON.stringify(carrito));
  ['cart-count', 'mobile-cart-count'].forEach(id => {
    const contador = document.getElementById(id);
    if (contador) contador.textContent = totalItems;
  });
  const contenedores = [document.getElementById('carrito-lista'), document.getElementById('carrito-preview-lista')].filter(Boolean);
  if (!carrito.length) {
    contenedores.forEach(cont => { cont.innerHTML = '<p class="cart-empty">Tu carrito está vacío. Agrega productos desde el catálogo.</p>'; });
    return;
  }
  const subtotal = carrito.reduce((s, i) => s + i.precio * i.cant, 0);
  const iva = subtotal * 0.16;
  const total = subtotal + iva;
  const filas = carrito.map(i => `
    <div class="cart-item-row">
      <div><strong>${i.nombre}</strong><div class="cart-item-price">$${i.precio.toLocaleString()} c/u</div></div>
      <div class="cart-item-controls">
        <button class="btn btn-outline btn-sm" onclick="cambiarCantidad('${i.id}', -1)" aria-label="Quitar una unidad">−</button>
        <span>${i.cant}</span>
        <button class="btn btn-outline btn-sm" onclick="cambiarCantidad('${i.id}', 1)" aria-label="Agregar una unidad">+</button>
        <button class="btn btn-outline btn-sm cart-remove" onclick="quitarDelCarrito('${i.id}')" aria-label="Eliminar producto">×</button>
      </div>
    </div>
  `).join('');
  const resumen = `
    <div class="cart-summary">
      <div><span>Subtotal:</span><strong>$${subtotal.toLocaleString()}</strong></div>
      <div><span>IVA (16%):</span><strong>$${iva.toLocaleString()}</strong></div>
      <div class="cart-total"><span>Total:</span><strong>$${total.toLocaleString()}</strong></div>
    </div>`;
  contenedores.forEach(cont => {
    const esDrawer = cont.id === 'carrito-preview-lista';
    cont.innerHTML = filas + resumen;
    if (esDrawer) cont.querySelectorAll('.cart-item-controls button').forEach(button => button.remove());
  });
}
function cambiarCantidad(id, delta) {
  const item = carrito.find(i => i.id === id);
  if (!item) return;
  const prod = DB.productos.find(p => p.id === id);
  const nueva = item.cant + delta;
  if (nueva <= 0) { quitarDelCarrito(id); return; }
  if (nueva > prod.stock) { toast('Stock máximo alcanzado'); return; }
  item.cant = nueva;
  actualizarCarritoUI();
}

function quitarDelCarrito(id) {
  carrito = carrito.filter(i => i.id !== id);
  actualizarCarritoUI();
}

async function registrarPedidoMariaDB() {
  const datos = {
    cliente: document.getElementById('cli-nombre').value.trim() || 'Cliente Capri',
    rfc: document.getElementById('cli-rfc').value.trim(),
    correo: document.getElementById('cli-correo').value.trim(),
    telefono: document.getElementById('cli-telefono').value.trim(),
    direccion: document.getElementById('cli-direccion').value.trim(),
    metodoPago: document.getElementById('cli-metodo-pago').value,
    fechaEntrega: document.getElementById('cli-fecha-entrega').value || fechaHoy(),
    observaciones: document.getElementById('cli-observaciones').value.trim(),
    items: carrito.map(item => ({ id: item.id, cant: item.cant }))
  };
  try {
    const resultado = await solicitarAPI('pedidos', datos, 'POST');
    DB.pedidos.push(resultado.pedido);
    carrito = [];
    actualizarCarritoUI();
    toast(`Pedido ${resultado.pedido.id} guardado en MariaDB.`);
    try {
      const inventario = await solicitarAPI('productos');
      DB.productos = inventario.productos;
      DB.proveedores = inventario.proveedores;
    } catch (_) { /* El pedido ya quedó guardado; refrescar el inventario es opcional. */ }
    if (!document.getElementById('vista-cliente')) {
      document.getElementById('pedido-confirmado').classList.remove('hidden');
      document.getElementById('win-cli-carrito').classList.add('hidden');
      return;
    }
    refrescarTodo();
    irCliente('cli-elaborar');
  } catch (error) {
    toast(error.message);
  }
}

async function registrarPedidoCliente() {
  if (!carrito.length) { toast('Agrega al menos un producto al carrito.'); return; }
  if (apiConectada) {
    await registrarPedidoMariaDB();
    return;
  }
  const subtotal = carrito.reduce((s, i) => s + i.precio * i.cant, 0);
  const iva = subtotal * 0.16;
  const total = subtotal + iva;

  const pedido = {
    id: 'PED-' + String(DB.pedidos.length + 1).padStart(3, '0'),
    fecha: fechaHoy(),
    cliente: document.getElementById('cli-nombre').value.trim() || 'Cliente Capri',
    rfc: document.getElementById('cli-rfc').value.trim() || 'CAPR900101ABC',
    correo: document.getElementById('cli-correo').value.trim(),
    telefono: document.getElementById('cli-telefono').value.trim(),
    direccion: document.getElementById('cli-direccion').value.trim(),
    metodoPago: document.getElementById('cli-metodo-pago').value,
    fechaEntrega: document.getElementById('cli-fecha-entrega').value || fechaHoy(),
    observaciones: document.getElementById('cli-observaciones').value.trim(),
    items: carrito.map(i => ({ id: i.id, nombre: i.nombre, cant: i.cant, precio: i.precio })),
    subtotal, iva, total,
    facturado: false
  };

  carrito.forEach(i => {
    const prod = DB.productos.find(p => p.id === i.id);
    if (prod) prod.stock = Math.max(0, prod.stock - i.cant);
  });

  DB.pedidos.push(pedido);
  carrito = [];
  actualizarCarritoUI();
  toast(`Pedido ${pedido.id} registrado correctamente.`);
  if (!document.getElementById('vista-cliente')) {
    document.getElementById('pedido-confirmado').classList.remove('hidden');
    document.getElementById('win-cli-carrito').classList.add('hidden');
    return;
  }
  refrescarTodo();
  irCliente('cli-elaborar');
}

// ===================== FACTURACIÓN CLIENTE =====================
function datosFacturaFormulario(prefijo, pedido) {
  return {
    pedidoId: pedido?.id || '',
    rfc: document.getElementById(`${prefijo}-fact-rfc`).value.trim() || pedido?.rfc || '',
    razon: document.getElementById(`${prefijo}-fact-razon`).value.trim(),
    regimen: document.getElementById(`${prefijo}-fact-regimen`).value,
    cp: document.getElementById(`${prefijo}-fact-cp`).value.trim(),
    uso: document.getElementById(`${prefijo}-fact-uso`).value,
    formaPago: document.getElementById(`${prefijo}-fact-forma`).value,
    metodoPago: prefijo === 'cli' ? 'PUE' : document.getElementById('adm-fact-metodo').value,
    correo: document.getElementById(`${prefijo}-fact-correo`).value.trim()
  };
}

async function elaborarFacturaCliente() {
  const pedidoId = document.getElementById('cli-pedido-facturar').value;
  if (!pedidoId) { toast('No hay pedidos pendientes de facturar.'); return; }
  const pedido = DB.pedidos.find(p => p.id === pedidoId);
  if (!pedido) return;
  const datos = datosFacturaFormulario('cli', pedido);

  if (apiConectada) {
    try {
      const resultado = await solicitarAPI('facturas', datos, 'POST');
      DB.facturas.push(resultado.factura);
      pedido.facturado = true;
      toast(`Factura ${resultado.factura.id} registrada.`);
      await cargarColeccionesAPI();
      refrescarTodo();
    } catch (error) {
      toast(error.message);
    }
    return;
  }

  const factura = {
    id: 'FAC-' + String(DB.facturas.length + 1).padStart(3, '0'),
    fecha: fechaHoy(),
    pedidoId: pedido.id,
    rfc: datos.rfc,
    razon: datos.razon,
    regimen: datos.regimen,
    cp: datos.cp,
    uso: datos.uso,
    formaPago: datos.formaPago,
    metodoPago: 'PUE - Pago en una sola exhibición',
    correo: datos.correo,
    subtotal: pedido.subtotal,
    iva: pedido.iva,
    total: pedido.total,
    estado: 'Timbrada'
  };
  pedido.facturado = true;
  DB.facturas.push(factura);
  toast(`Factura ${factura.id} elaborada y timbrada.`);
  refrescarTodo();
}

function renderResultadoFacturasCliente(encontradas, cont) {
  if (!cont) return;
  if (!encontradas.length) {
    cont.innerHTML = '<span class="pill pill-warn">Sin resultados</span> No se encontraron facturas.';
    return;
  }
  cont.innerHTML = encontradas.map(f => `
    <div style="background:var(--surface-2);padding:12px;border-radius:10px;border:1px solid var(--border);margin-bottom:10px;">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
        <strong style="color:#f87171;">${escaparHTML(f.id)}</strong>
        <span class="pill pill-ok">${escaparHTML(f.estado)}</span>
      </div>
      <div style="font-size:0.84rem;color:var(--muted);line-height:1.5;">
        <div>Pedido: <strong>${escaparHTML(f.pedidoId)}</strong> · Fecha: ${escaparHTML(f.fecha)}</div>
        <div>RFC: <strong>${escaparHTML(f.rfc)}</strong> · Razón: ${escaparHTML(f.razon)}</div>
        <div>Régimen: ${escaparHTML(f.regimen)} · CP: ${escaparHTML(f.cp)}</div>
        <div>Uso CFDI: ${escaparHTML(f.uso)} · Forma pago: ${escaparHTML(f.formaPago)}</div>
        <div>Subtotal: $${Number(f.subtotal || 0).toLocaleString()} · IVA: $${Number(f.iva || 0).toLocaleString()} · <strong style="color:#f87171;">Total: $${Number(f.total || 0).toLocaleString()}</strong></div>
      </div>
    </div>
  `).join('');
}

async function consultarFacturaCliente() {
  const q = (document.getElementById('cli-buscar-factura').value || '').trim();
  const cont = document.getElementById('cli-resultado-facturas');
  if (!cont) return;
  if (apiConectada) {
    try {
      const resultado = await solicitarAPI('facturas', null, 'GET', { q });
      DB.facturas = resultado.facturas || [];
      renderResultadoFacturasCliente(DB.facturas, cont);
    } catch (error) {
      cont.innerHTML = `<span class="pill pill-warn">Error</span> ${escaparHTML(error.message)}`;
    }
    return;
  }
  const busqueda = q.toLowerCase();
  const encontradas = DB.facturas.filter(f =>
    f.rfc.toLowerCase().includes(busqueda) || f.pedidoId.toLowerCase().includes(busqueda) || f.id.toLowerCase().includes(busqueda) || f.razon.toLowerCase().includes(busqueda)
  );
  renderResultadoFacturasCliente(encontradas, cont);
}

// ===================== ADMIN: ALTA PRODUCTO =====================
function abrirEdicionProductoAdmin(id) {
  const producto = DB.productos.find(p => p.id === id);
  const modal = document.getElementById('modal-editar-producto');
  if (!producto || !modal) return;

  document.getElementById('editar-prod-id').value = producto.id;
  document.getElementById('editar-prod-nombre').value = producto.nombre || '';
  poblarSelectOpciones(document.getElementById('editar-prod-cat'), DB.categorias);
  document.getElementById('editar-prod-cat').value = producto.categoria || '';
  const proveedor = document.getElementById('editar-prod-proveedor');
  proveedor.innerHTML = `<option value="">Sin proveedor</option>` + DB.proveedores.map(p =>
    `<option value="${escaparHTML(p.id)}">${escaparHTML(p.nombre)}</option>`
  ).join('');
  proveedor.value = producto.proveedorId || '';
  document.getElementById('editar-prod-marca').value = producto.marca || '';
  document.getElementById('editar-prod-modelo').value = producto.modelo || '';
  document.getElementById('editar-prod-carac').value = producto.caracteristicas || '';
  document.getElementById('editar-prod-costo').value = Number(producto.costo || 0);
  document.getElementById('editar-prod-precio').value = Number(producto.precio || 0);
  document.getElementById('editar-prod-stock').value = Number(producto.stock || 0);
  document.getElementById('editar-prod-stock-min').value = Number(producto.stockMin || 0);
  modal.showModal();
}

function cerrarEdicionProductoAdmin() {
  document.getElementById('modal-editar-producto')?.close();
}

async function guardarEdicionProductoAdmin(event) {
  event.preventDefault();
  const form = event.currentTarget;
  if (!form.reportValidity()) return;

  const datos = {
    id: document.getElementById('editar-prod-id').value,
    nombre: document.getElementById('editar-prod-nombre').value.trim(),
    categoria: document.getElementById('editar-prod-cat').value,
    proveedorId: document.getElementById('editar-prod-proveedor').value,
    marca: document.getElementById('editar-prod-marca').value.trim(),
    modelo: document.getElementById('editar-prod-modelo').value.trim(),
    caracteristicas: document.getElementById('editar-prod-carac').value.trim(),
    costo: Number(document.getElementById('editar-prod-costo').value),
    precio: Number(document.getElementById('editar-prod-precio').value),
    stock: Number(document.getElementById('editar-prod-stock').value),
    stockMin: Number(document.getElementById('editar-prod-stock-min').value)
  };
  const producto = DB.productos.find(p => p.id === datos.id);
  if (!producto) { toast('No se encontró el producto seleccionado.'); return; }

  try {
    let actualizado = {...producto, ...datos};
    if (apiConectada) {
      const resultado = await solicitarAPI('productos', datos, 'PUT');
      if (resultado.producto?.id !== datos.id) throw new Error('La API no confirmó la actualización del producto.');
      actualizado = {...producto, ...resultado.producto, disponible: producto.disponible !== false};
    }
    DB.productos = DB.productos.map(p => p.id === datos.id ? actualizado : p);
    cerrarEdicionProductoAdmin();
    toast(`Producto ${datos.id} actualizado.`);
    refrescarTodo();
  } catch (error) {
    toast(error.message);
  }
}

async function cambiarDisponibilidadProductoAdmin(id, boton) {
  const producto = DB.productos.find(p => p.id === id);
  if (!producto) { toast('No se encontró el producto seleccionado.'); return; }
  const activo = producto.disponible !== false;
  const accion = activo ? 'dar de baja' : 'reactivar';
  if (!window.confirm(`¿Deseas ${accion} el producto ${producto.nombre}?`)) return;

  if (boton) boton.disabled = true;
  try {
    if (apiConectada) {
      if (activo) {
        const resultado = await solicitarAPI('productos', {id}, 'DELETE');
        if (resultado.disponible !== false) throw new Error('La API no confirmó la baja del producto.');
      } else {
        const resultado = await solicitarAPI('productos', {id, disponible: true}, 'PUT');
        if (resultado.producto?.id !== id) throw new Error('La API no confirmó la reactivación del producto.');
      }
    }
    producto.disponible = !activo;
    toast(`Producto ${id} ${activo ? 'dado de baja' : 'reactivado'}.`);
    refrescarTodo();
  } catch (error) {
    if (boton) boton.disabled = false;
    toast(error.message);
  }
}

async function altaProductoAdmin() {
  const id = document.getElementById('adm-prod-id').value.trim() || ('P' + String(DB.productos.length + 1).padStart(3, '0'));
  const nombre = document.getElementById('adm-prod-nombre').value.trim();
  const cat = document.getElementById('adm-prod-cat').value;
  const marca = document.getElementById('adm-prod-marca').value.trim();
  const modelo = document.getElementById('adm-prod-modelo').value.trim();
  const carac = document.getElementById('adm-prod-carac').value.trim();
  const costo = parseFloat(document.getElementById('adm-prod-costo').value) || 0;
  const precio = parseFloat(document.getElementById('adm-prod-precio').value) || 0;
  const stock = parseInt(document.getElementById('adm-prod-stock').value, 10) || 0;
  const stockMin = parseInt(document.getElementById('adm-prod-stock-min').value, 10) || 0;
  const proveedorId = document.getElementById('adm-prod-proveedor').value;
  const inputImagenes = document.getElementById('adm-prod-images');
  const archivos = Array.from(inputImagenes?.files || []);

  if (!nombre) { toast('Ingresa el nombre del producto.'); return; }
  if (DB.productos.some(p => p.id === id)) { toast('Ese SKU ya existe.'); return; }
  if (archivos.length > 8 || archivos.some(f => !['image/jpeg','image/png','image/webp'].includes(f.type) || f.size > 5 * 1024 * 1024)) {
    toast('Selecciona hasta 8 imágenes JPG, PNG o WebP de máximo 5 MB cada una.'); return;
  }

  const nuevo = {
    id, nombre, categoria: cat, marca, modelo, caracteristicas: carac,
    costo, precio, stock, stockMin, proveedorId
  };
  try {
    if (apiConectada) {
      const form = new FormData();
      Object.entries({id,nombre,categoria:cat,marca,modelo,caracteristicas:carac,costo,precio,stock,stockMin,proveedorId}).forEach(([k,v]) => form.append(k, v));
      archivos.forEach(file => form.append('imagenes[]', file));
      const response = await fetch(`${API_URL}?ruta=productos`, {method:'POST', credentials:'same-origin', body:form});
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'No se pudo guardar el producto.');
      DB.productos.push(result.producto);
    } else {
      nuevo.imagenes = archivos.map(file => URL.createObjectURL(file));
      DB.productos.push(nuevo);
    }
  } catch (error) { toast(error.message); return; }
  document.getElementById('adm-prod-id').value = '';
  document.getElementById('adm-prod-nombre').value = '';
  document.getElementById('adm-prod-marca').value = '';
  document.getElementById('adm-prod-modelo').value = '';
  document.getElementById('adm-prod-carac').value = '';
  if (inputImagenes) inputImagenes.value = '';
  const preview = document.getElementById('adm-prod-images-preview');
  if (preview) preview.innerHTML = '';
  toast(`Producto ${nuevo.id} dado de alta.`);
  refrescarTodo();
}

// ===================== ADMIN: ORDEN DE COMPRA =====================
function actualizarCostoOC() {
  const prodId = document.getElementById('adm-oc-producto').value;
  const prod = DB.productos.find(p => p.id === prodId);
  if (prod) {
    document.getElementById('adm-oc-costo').value = prod.costo || 0;
  }
  calcularTotalOC();
}

function calcularTotalOC() {
  if (!document.getElementById('adm-oc-cantidad')) return;
  const cant = parseInt(document.getElementById('adm-oc-cantidad').value, 10) || 0;
  const costo = parseFloat(document.getElementById('adm-oc-costo').value) || 0;
  const subtotal = cant * costo;
  const iva = subtotal * 0.16;
  const total = subtotal + iva;
  document.getElementById('adm-oc-subtotal').textContent = '$' + subtotal.toLocaleString();
  document.getElementById('adm-oc-iva').textContent = '$' + iva.toLocaleString();
  document.getElementById('adm-oc-total').textContent = '$' + total.toLocaleString();
}

async function confirmarOCAdmin() {
  const prodId = document.getElementById('adm-oc-producto').value;
  const provId = document.getElementById('adm-oc-proveedor').value;
  const cant = parseInt(document.getElementById('adm-oc-cantidad').value, 10) || 0;
  const costo = parseFloat(document.getElementById('adm-oc-costo').value) || 0;
  const prod = DB.productos.find(p => p.id === prodId);
  const prov = DB.proveedores.find(p => p.id === provId);
  if (!prod || !prov || cant <= 0) { toast('Completa los datos de la orden.'); return; }

  const datos = {
    proveedorId: provId,
    productoId: prodId,
    cantidad: cant,
    costoUnitario: costo,
    fechaEntrega: document.getElementById('adm-oc-fecha-entrega').value || fechaHoy(),
    moneda: document.getElementById('adm-oc-moneda').value,
    condiciones: document.getElementById('adm-oc-condiciones').value,
    observaciones: document.getElementById('adm-oc-obs').value.trim()
  };

  if (apiConectada) {
    try {
      const resultado = await solicitarAPI('ordenes-compra', datos, 'POST');
      DB.ordenesCompra.push(resultado.orden);
      document.getElementById('adm-oc-obs').value = '';
      toast(`Orden ${resultado.orden.id} guardada por $${Number(resultado.orden.total).toLocaleString()}.`);
      refrescarTodo();
    } catch (error) {
      toast(error.message);
    }
    return;
  }

  const subtotal = cant * costo;
  const iva = subtotal * 0.16;
  const total = subtotal + iva;
  const oc = {
    id: 'OC-' + String(DB.ordenesCompra.length + 1).padStart(3, '0'),
    fechaEmision: document.getElementById('adm-oc-fecha-emision').value || fechaHoy(),
    fechaEntrega: datos.fechaEntrega,
    productoId: prod.id,
    producto: prod.nombre,
    proveedor: prov.nombre,
    cantidad: cant,
    costoUnitario: costo,
    moneda: datos.moneda,
    condiciones: datos.condiciones,
    observaciones: datos.observaciones,
    subtotal, iva, total,
    estado: 'CONFIRMADA'
  };
  DB.ordenesCompra.push(oc);
  document.getElementById('adm-oc-obs').value = '';
  toast(`Orden ${oc.id} elaborada por $${total.toLocaleString()}.`);
  refrescarTodo();
}

async function cambiarEstadoOC(id, estado) {
  if (!apiConectada) { toast('El cambio de estado requiere MariaDB.'); return; }
  try {
    const resultado = await solicitarAPI('ordenes-compra', { id, estado }, 'PUT');
    const indice = DB.ordenesCompra.findIndex(o => o.id === id);
    if (indice >= 0) DB.ordenesCompra[indice] = resultado.orden;
    toast(`Orden ${id}: ${estado}.`);
    if (estado === 'RECIBIDA') {
      const inventario = await solicitarAPI('productos', null, 'GET', { todos: '1' });
      DB.productos = inventario.productos || DB.productos;
    }
    refrescarTodo();
  } catch (error) {
    toast(error.message);
  }
}

// ===================== ADMIN: FACTURACIÓN =====================
async function elaborarFacturaAdmin() {
  const pedidoId = document.getElementById('adm-fact-pedido').value;
  if (!pedidoId) { toast('No hay pedidos disponibles.'); return; }
  const pedido = DB.pedidos.find(p => p.id === pedidoId);
  if (!pedido) return;
  if (pedido.facturado) { toast('Ese pedido ya fue facturado.'); return; }
  const datos = datosFacturaFormulario('adm', pedido);

  if (apiConectada) {
    try {
      const resultado = await solicitarAPI('facturas', datos, 'POST');
      DB.facturas.push(resultado.factura);
      pedido.facturado = true;
      toast(`Factura ${resultado.factura.id} registrada por Admin.`);
      await cargarColeccionesAPI();
      refrescarTodo();
    } catch (error) {
      toast(error.message);
    }
    return;
  }

  const factura = {
    id: 'FAC-' + String(DB.facturas.length + 1).padStart(3, '0'),
    fecha: fechaHoy(),
    pedidoId: pedido.id,
    rfc: datos.rfc,
    razon: datos.razon,
    regimen: datos.regimen,
    cp: datos.cp,
    uso: datos.uso,
    metodoPago: datos.metodoPago,
    formaPago: datos.formaPago,
    correo: datos.correo,
    subtotal: pedido.subtotal,
    iva: pedido.iva,
    total: pedido.total,
    estado: 'Timbrada'
  };
  pedido.facturado = true;
  DB.facturas.push(factura);
  toast(`Factura ${factura.id} elaborada por Admin.`);
  refrescarTodo();
}

function renderResultadoFacturasAdmin(encontradas, cont) {
  if (!cont) return;
  if (!encontradas.length) {
    cont.innerHTML = '<span class="pill pill-warn">Sin resultados</span>';
    return;
  }
  cont.innerHTML = encontradas.map(f => `
    <div style="margin-bottom:10px;padding-bottom:8px;border-bottom:1px solid var(--border);">
      <strong style="color:#f87171;">${escaparHTML(f.id)}</strong> · Pedido ${escaparHTML(f.pedidoId)} · RFC ${escaparHTML(f.rfc)} · ${escaparHTML(f.razon)}
      <div style="font-size:0.8rem;color:var(--muted);">Subtotal $${Number(f.subtotal || 0).toLocaleString()} · IVA $${Number(f.iva || 0).toLocaleString()} · <strong style="color:#f87171;">Total $${Number(f.total || 0).toLocaleString()}</strong> · ${escaparHTML(f.estado)}</div>
    </div>
  `).join('');
}

async function consultarFacturaAdmin() {
  const q = (document.getElementById('adm-buscar-criterio').value || '').trim();
  const estado = document.getElementById('adm-buscar-estado').value;
  const cont = document.getElementById('adm-buscar-resultado');
  if (!cont) return;
  if (apiConectada) {
    try {
      const parametros = {};
      if (q) parametros.q = q;
      if (estado) parametros.estado = estado.toUpperCase();
      const resultado = await solicitarAPI('facturas', null, 'GET', parametros);
      DB.facturas = resultado.facturas || [];
      renderResultadoFacturasAdmin(DB.facturas, cont);
    } catch (error) {
      cont.innerHTML = `<span class="pill pill-warn">Error</span> ${escaparHTML(error.message)}`;
    }
    return;
  }
  const busqueda = q.toLowerCase();
  const encontradas = DB.facturas.filter(f => {
    const matchQ = f.rfc.toLowerCase().includes(busqueda) || f.pedidoId.toLowerCase().includes(busqueda) || f.id.toLowerCase().includes(busqueda) || f.razon.toLowerCase().includes(busqueda);
    const matchEstado = !estado || f.estado.toLowerCase() === estado.toLowerCase();
    return matchQ && matchEstado;
  });
  renderResultadoFacturasAdmin(encontradas, cont);
}

// ===================== REFRESCAR SELECTS Y TABLAS =====================
function poblarSelectOpciones(select, opciones, placeholder = '') {
  if (!select) return;
  const inicio = placeholder ? `<option value="">${escaparHTML(placeholder)}</option>` : '';
  select.innerHTML = inicio + opciones.map(op =>
    `<option value="${escaparHTML(op)}">${escaparHTML(op)}</option>`
  ).join('');
}

function refrescarTodo() {
  // Fechas por defecto
  const fechaEntregaCliente = document.getElementById('cli-fecha-entrega');
  if (fechaEntregaCliente && !fechaEntregaCliente.value) {
    const d = new Date(); d.setDate(d.getDate() + 3);
    fechaEntregaCliente.value = d.toISOString().split('T')[0];
  }
  const fechaEmisionOC = document.getElementById('adm-oc-fecha-emision');
  const fechaEntregaOC = document.getElementById('adm-oc-fecha-entrega');
  if (fechaEmisionOC && !fechaEmisionOC.value) fechaEmisionOC.value = fechaHoy();
  if (fechaEntregaOC && !fechaEntregaOC.value) {
    const d = new Date(); d.setDate(d.getDate() + 5);
    fechaEntregaOC.value = d.toISOString().split('T')[0];
  }

  // Catálogos dinámicos (categorías y formas de pago desde MariaDB)
  poblarSelectOpciones(document.getElementById('filtro-categoria'), DB.categorias, 'Todas las categorías');
  poblarSelectOpciones(document.getElementById('filtro-categoria-admin'), DB.categorias, 'Todas las categorías');
  poblarSelectOpciones(document.getElementById('adm-prod-cat'), DB.categorias);
  poblarSelectOpciones(document.getElementById('cli-metodo-pago'), DB.metodosPago);

  // Selects cliente
  const pedidosPendientes = DB.pedidos.filter(p => !p.facturado);
  const selectorPedidoCliente = document.getElementById('cli-pedido-facturar');
  if (selectorPedidoCliente) selectorPedidoCliente.innerHTML = pedidosPendientes.length
    ? pedidosPendientes.map(p => `<option value="${p.id}">${p.id} — ${p.cliente} ($${p.total.toLocaleString()})</option>`).join('')
    : `<option value="">(No hay pedidos pendientes)</option>`;

  // Selects admin
  const selectorProductoOC = document.getElementById('adm-oc-producto');
  if (selectorProductoOC) selectorProductoOC.innerHTML = DB.productos.map(p =>
    `<option value="${p.id}">${p.nombre} (Stock: ${p.stock})</option>`
  ).join('');
  const selectorProveedorOC = document.getElementById('adm-oc-proveedor');
  if (selectorProveedorOC) selectorProveedorOC.innerHTML = DB.proveedores.map(pr =>
    `<option value="${pr.id}">${pr.nombre}</option>`
  ).join('');
  const selectorProveedorProducto = document.getElementById('adm-prod-proveedor');
  if (selectorProveedorProducto) selectorProveedorProducto.innerHTML = DB.proveedores.map(pr =>
    `<option value="${pr.id}">${pr.nombre}</option>`
  ).join('');
  const selectorPedidoAdmin = document.getElementById('adm-fact-pedido');
  if (selectorPedidoAdmin) selectorPedidoAdmin.innerHTML = DB.pedidos.length
    ? DB.pedidos.map(p => `<option value="${p.id}">${p.id} — ${p.cliente} (${p.facturado ? 'Facturado' : 'Pendiente'})</option>`).join('')
    : `<option value="">(Sin pedidos)</option>`;

  // Tablas de almacenes (cada tabla se renderiza de forma independiente)
  const tablaPedidos = document.getElementById('tabla-pedidos');
  if (tablaPedidos) {
    tablaPedidos.innerHTML = `
      <thead>
        <tr>
          <th>ID</th><th>Fecha</th><th>Cliente</th><th>RFC</th><th>Teléfono</th>
          <th>Método pago</th><th>Entrega</th><th>Subtotal</th><th>IVA</th><th>Total</th><th>Estado</th>
        </tr>
      </thead>
      <tbody>${DB.pedidos.length ? DB.pedidos.map(p => `
        <tr>
          <td><strong>${escaparHTML(p.id)}</strong></td>
          <td>${escaparHTML(p.fecha)}</td>
          <td>${escaparHTML(p.cliente)}</td>
          <td>${escaparHTML(p.rfc)}</td>
          <td>${escaparHTML(p.telefono || '—')}</td>
          <td>${escaparHTML(p.metodoPago)}</td>
          <td>${escaparHTML(p.fechaEntrega)}</td>
          <td>$${Number(p.subtotal || 0).toLocaleString()}</td>
          <td>$${Number(p.iva || 0).toLocaleString()}</td>
          <td>$${Number(p.total || 0).toLocaleString()}</td>
          <td><span class="pill ${p.facturado ? 'pill-ok' : 'pill-warn'}">${p.facturado ? 'Facturado' : 'Pendiente'}</span></td>
        </tr>`).join('') : `<tr><td colspan="11" style="color:var(--muted);">Sin pedidos registrados.</td></tr>`}
      </tbody>`;
  }

  const tablaFacturas = document.getElementById('tabla-facturas');
  if (tablaFacturas) {
    tablaFacturas.innerHTML = `
      <thead>
        <tr>
          <th>ID Factura</th><th>Fecha</th><th>Pedido</th><th>RFC</th><th>Razón Social</th>
          <th>Régimen</th><th>Uso CFDI</th><th>Forma pago</th><th>Subtotal</th><th>IVA</th><th>Total</th><th>Estado</th>
        </tr>
      </thead>
      <tbody>${DB.facturas.length ? DB.facturas.map(f => `
        <tr>
          <td><strong>${escaparHTML(f.id)}</strong></td>
          <td>${escaparHTML(f.fecha)}</td>
          <td>${escaparHTML(f.pedidoId)}</td>
          <td>${escaparHTML(f.rfc)}</td>
          <td>${escaparHTML(f.razon)}</td>
          <td>${escaparHTML(f.regimen)}</td>
          <td>${escaparHTML(f.uso)}</td>
          <td>${escaparHTML(f.formaPago)}</td>
          <td>$${Number(f.subtotal || 0).toLocaleString()}</td>
          <td>$${Number(f.iva || 0).toLocaleString()}</td>
          <td>$${Number(f.total || 0).toLocaleString()}</td>
          <td><span class="pill pill-ok">${escaparHTML(f.estado)}</span></td>
        </tr>`).join('') : `<tr><td colspan="12" style="color:var(--muted);">Sin facturas emitidas.</td></tr>`}
      </tbody>`;
  }

  const tablaOC = document.getElementById('tabla-oc');
  if (tablaOC) {
    tablaOC.innerHTML = `
      <thead>
        <tr>
          <th>ID OC</th><th>Emisión</th><th>Entrega</th><th>Producto</th><th>Proveedor</th>
          <th>Cant.</th><th>Costo Unit.</th><th>Moneda</th><th>Condiciones</th><th>Subtotal</th><th>IVA</th><th>Total</th><th>Estado</th><th>Acciones</th>
        </tr>
      </thead>
      <tbody>${DB.ordenesCompra.length ? DB.ordenesCompra.map(o => {
        const claseEstado = o.estado === 'RECIBIDA' ? 'pill-ok' : (o.estado === 'CANCELADA' ? 'pill-red' : 'pill-warn');
        const acciones = apiConectada
          ? ['CONFIRMADA', 'RECIBIDA', 'CANCELADA'].filter(e => e !== o.estado)
              .map(e => `<button class="btn btn-outline btn-sm" onclick="cambiarEstadoOC('${escaparHTML(o.id)}','${e}')">${e}</button>`).join(' ')
          : '—';
        return `
        <tr>
          <td><strong>${escaparHTML(o.id)}</strong></td>
          <td>${escaparHTML(o.fechaEmision)}</td>
          <td>${escaparHTML(o.fechaEntrega)}</td>
          <td>${escaparHTML(o.producto)}</td>
          <td>${escaparHTML(o.proveedor)}</td>
          <td>${Number(o.cantidad || 0)}</td>
          <td>$${Number(o.costoUnitario || 0).toLocaleString()}</td>
          <td>${escaparHTML(o.moneda)}</td>
          <td>${escaparHTML(o.condiciones)}</td>
          <td>$${Number(o.subtotal || 0).toLocaleString()}</td>
          <td>$${Number(o.iva || 0).toLocaleString()}</td>
          <td>$${Number(o.total || 0).toLocaleString()}</td>
          <td><span class="pill ${claseEstado}">${escaparHTML(o.estado)}</span></td>
          <td>${acciones}</td>
        </tr>`;
      }).join('') : `<tr><td colspan="14" style="color:var(--muted);">Sin órdenes de compra.</td></tr>`}
      </tbody>`;
  }

  renderCatalogo('cli');
  renderCatalogo('admin');
  renderInicio();
  actualizarCarritoUI();
  calcularTotalOC();
}

// Inicialización
async function iniciarAplicacion() {
  aplicarTema(localStorage.getItem('capri-theme') || 'dark');
  actualizarPanelCuenta();
  document.getElementById('adm-prod-images')?.addEventListener('change', event => {
    const files = Array.from(event.target.files || []);
    const preview = document.getElementById('adm-prod-images-preview');
    if (!preview) return;
    preview.innerHTML = files.slice(0, 8).map(file => `<img src="${URL.createObjectURL(file)}" alt="Vista previa: ${escaparHTML(file.name)}">`).join('');
  });
  try {
    await cargarDatosMariaDB();
  } catch (error) {
    console.info('Capri continúa con el catálogo de demostración:', error.message);
    toast('MariaDB no está conectada; se muestran datos de demostración.');
  }
  await restaurarSesion();
  if (document.body.classList.contains('dashboard-page') && !adminAutenticado) {
    window.location.replace('index.html?login=1');
    return;
  }
  if (document.getElementById('vista-admin')) {
    await cargarColeccionesAPI();
    refrescarTodo();
  } else if (document.getElementById('vista-cliente')) {
    await cargarColeccionesAPI();
    refrescarTodo();
  } else if (document.getElementById('catalogo-grid-cli')) {
    poblarSelectOpciones(document.getElementById('filtro-categoria'), DB.categorias, 'Todas las categorías');
    renderCatalogo('cli');
    actualizarCarritoUI();
  } else {
    actualizarCarritoUI();
  }
  if (new URLSearchParams(window.location.search).get('login') === '1' && document.getElementById('pantalla-login')) mostrarLogin();
  if (new URLSearchParams(window.location.search).get('cuenta') === '1' && usuarioActivo) toggleAccountPanel(true);
}

iniciarAplicacion();
