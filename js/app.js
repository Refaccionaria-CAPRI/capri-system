// ===================== ALMACENES DE DATOS =====================
const METODOS_PAGO_PERMITIDOS = ['Tarjeta de crédito', 'Tarjeta de débito', 'Pago en establecimientos autorizados'];
const DB = {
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
  metodosPago: ['Tarjeta de crédito', 'Tarjeta de débito', 'Pago en establecimientos autorizados'],
  pedidos: [],
  clientes: [],
  facturas: [{
    id: 'FAC-MUESTRA-001',
    idInterno: 1,
    fecha: fechaHoy(),
    pedidoId: 'PED-MUESTRA-001',
    pedidoIdInterno: 1,
    rfc: 'CAPR900101ABC',
    razon: 'Cliente Capri S.A. de C.V.',
    regimen: '601',
    cp: '64000',
    uso: 'G03',
    formaPago: '03',
    metodoPago: 'PUE',
    correo: 'facturacion@clientecapri.mx',
    subtotal: 1200,
    iva: 192,
    total: 1392,
    estado: 'MUESTRA',
    cliente: 'Cliente de demostración',
    esMuestra: true,
    conceptos: [{
      codigo: 'P001',
      descripcion: 'Bomba de agua 1HP',
      cantidad: 1,
      precioUnitario: 1200,
      descuento: 0,
      importe: 1200
    }]
  }],
  ordenesCompra: []
};

let carrito = JSON.parse(localStorage.getItem('capri-carrito') || '[]');
let productoDetalleActivoId = null;
let adminAutenticado = false;
let usuarioActivo = null;
let apiConectada = false;
let csrfToken = null;
let operacionPedidoEnCurso = false;
let operacionFacturaEnCurso = false;
let operacionOCEnCurso = false;
let pagoEnLinea = { habilitado: false, proveedor: '', metodos: [] };
let operacionPagoEnCurso = false;
let pagoRetorno = { pedidoId: '', correo: '', sesion: '', metodoPago: '', intentos: 0, temporizador: null };
let ultimoCorreoPedido = '';
let siguientePartidaOC = 0;
const MAX_PARTIDAS_OC = 100;
let focoAnteriorLogin = null;
let captchaRegistroWidget = null;
let captchaRegistroToken = '';
let captchaRegistroOpcional = false;
let promesaCargaRecaptcha = null;
let preparandoCaptchaRegistro = false;
let correoRegistroPendiente = '';
const erroresCargaColeccion = {};

const TRANSICIONES_PEDIDO = {
  PENDIENTE: ['CONFIRMADO', 'CANCELADO'],
  CONFIRMADO: ['ENTREGADO', 'CANCELADO'],
  FACTURADO: ['ENTREGADO', 'CANCELADO'],
  ENTREGADO: [],
  CANCELADO: []
};
const ETIQUETAS_ESTADO_PEDIDO = {
  PENDIENTE: 'Pendiente',
  CONFIRMADO: 'Confirmado',
  FACTURADO: 'Facturado',
  ENTREGADO: 'Entregado',
  CANCELADO: 'Cancelado'
};
const ETIQUETAS_ACCION_PEDIDO = {
  CONFIRMADO: 'Confirmar pedido',
  ENTREGADO: 'Marcar entregado',
  CANCELADO: 'Cancelar pedido'
};
const ETIQUETAS_ESTADO_PAGO = {
  PENDIENTE: 'Pago pendiente',
  PAGADO: 'Pagado',
  FALLIDO: 'Pago fallido',
  EXPIRADO: 'Pago expirado',
  CANCELADO: 'Pago cancelado',
  REEMBOLSO_PENDIENTE: 'Reembolso pendiente'
};
const CLASES_ESTADO_PAGO = {
  PENDIENTE: 'pill-warn',
  PAGADO: 'pill-ok',
  FALLIDO: 'pill-red',
  EXPIRADO: 'pill-red',
  CANCELADO: 'pill-red',
  REEMBOLSO_PENDIENTE: 'pill-red'
};
function etiquetaEstadoPago(estado) {
  return ETIQUETAS_ESTADO_PAGO[String(estado || '').toUpperCase()] || 'Sin pago en línea';
}
function claseEstadoPago(estado) {
  return CLASES_ESTADO_PAGO[String(estado || '').toUpperCase()] || 'pill-warn';
}
function esMetodoPagoEnLinea(metodo) {
  const buscado = String(metodo || '').trim().toLowerCase();
  return Boolean(pagoEnLinea.habilitado) && buscado !== ''
    && pagoEnLinea.metodos.some(m => String(m || '').trim().toLowerCase() === buscado);
}
function esMetodoPagoOxxo(metodo) {
  return /oxxo|establecimientos autorizados/i.test(String(metodo || ''));
}
const FOTO_PERFIL_DEFAULT = 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"%3E%3Crect width="96" height="96" rx="48" fill="%233f3f46"/%3E%3Ccircle cx="48" cy="35" r="17" fill="%23a1a1aa"/%3E%3Cpath d="M16 88c2-20 14-30 32-30s30 10 32 30" fill="%23a1a1aa"/%3E%3C/svg%3E';
const API_URL = window.location.pathname.split('/').includes('pages') ? '../api/index.php' : 'api/index.php';
const indiceImagenProducto = {};
const WHATSAPP_NUMBER = '525635909090';

function escaparHTML(valor) {
  return String(valor ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
function urlImagenProducto(ruta) {
  if (/^(data:|https?:\/\/|\/)/i.test(String(ruta || ''))) return ruta;
  return `${window.location.pathname.split('/').includes('pages') ? '../' : ''}${ruta}`;
}
function urlFotoPerfil(ruta) {
  const valor = String(ruta || '').trim();
  if (!valor) return FOTO_PERFIL_DEFAULT;
  if (/^(data:|https?:\/\/|\/)/i.test(valor)) return valor;
  return `${window.location.pathname.split('/').includes('pages') ? '../' : ''}${valor}`;
}

function cambiarImagenProducto(id, indice) {
  indiceImagenProducto[id] = indice;
  renderCatalogo('cli');
}

const CONTENIDO_INDEX_DEFAULT = {
  hero: {
    slides: [
      { eyebrow: 'CAPRI · SOBRE NOSOTROS', titulo: 'Refacciones que acompañan cada camino.', mensaje: 'Conoce la historia, el equipo y el compromiso detrás de cada pieza que entregamos.', imagen: 'assets/hero-nosotros.svg', cta: 'Conoce Capri', enlace: 'pages/nosotros.html' },
      { eyebrow: 'CAPRI · CATÁLOGO', titulo: 'Encuentra la pieza correcta para tu vehículo.', mensaje: 'Explora refacciones, compara opciones y elige con confianza para cada proyecto.', imagen: 'assets/hero-catalogo.svg', cta: 'Explorar catálogo', enlace: 'pages/catalogo.html' },
      { eyebrow: 'CAPRI · CONTACTO', titulo: 'Hablemos de lo que necesitas.', mensaje: '¿No encuentras una refacción? Escríbenos y te ayudamos a identificarla.', imagen: 'assets/hero-contacto.svg', cta: 'Contáctanos', enlace: 'pages/contacto.html' }
    ]
  },
  mensajes: {
    kicker: 'SELECCIÓN CAPRI',
    bienvenida: 'Piezas más vendidas',
    descripcion: 'Encuentra rápido algunas de las piezas favoritas de nuestros clientes.'
  },
  noticias: [
    { titulo: 'Nuevo catálogo disponible', mensaje: 'Ya puedes consultar refacciones, marcas y existencias desde nuestro catálogo en línea.', fecha: '2026-01-15' },
    { titulo: 'Atención personalizada', mensaje: 'Nuestro equipo te ayuda a identificar la pieza correcta para tu vehículo.', fecha: '2026-02-02' }
  ]
};
let contenidoIndex = structuredClone(CONTENIDO_INDEX_DEFAULT);
let publicacionesMercadoLibre = [];
const PLATAFORMAS_PUBLICACION = {
  amazon: { nombre: 'Amazon', url: 'https://sellercentral.amazon.com.mx' },
  shopify: { nombre: 'Shopify', url: 'https://admin.shopify.com' },
  tiktok: { nombre: 'TikTok', url: 'https://www.tiktok.com/business' },
  facebook: { nombre: 'Facebook Marketplace', url: 'https://www.facebook.com/marketplace' }
};
let publicacionesCanales = { amazon: [], shopify: [], tiktok: [], facebook: [] };
let canalPublicacionActual = '';

function urlContenidoIndex(ruta) {
  const valor = String(ruta || '').trim();
  if (!valor || /^(data:|https?:\/\/|\/)/i.test(valor)) return valor;
  return `${window.location.pathname.split('/').includes('pages') ? '../' : ''}${valor}`;
}

async function cargarContenidoIndex() {
  try {
    const respuesta = await solicitarAPI('contenido-index');
    contenidoIndex = {
      hero: respuesta.contenido?.hero || contenidoIndex.hero,
      mensajes: respuesta.contenido?.mensajes || contenidoIndex.mensajes,
      noticias: respuesta.contenido?.noticias || contenidoIndex.noticias
    };
    publicacionesMercadoLibre = Array.isArray(respuesta.contenido?.mercadolibre) ? respuesta.contenido.mercadolibre : publicacionesMercadoLibre;
    Object.keys(PLATAFORMAS_PUBLICACION).forEach(canal => {
      if (Array.isArray(respuesta.contenido?.[canal])) publicacionesCanales[canal] = respuesta.contenido[canal];
    });
  } catch (error) {
    console.info('Capri usa el contenido predeterminado del index:', error.message);
  }
  aplicarContenidoIndex();
}

function aplicarContenidoIndex() {
  document.querySelectorAll('#hero-track .hero-slide').forEach((slide, i) => {
    const datos = contenidoIndex.hero?.slides?.[i];
    if (!datos) return;
    const eyebrow = slide.querySelector('.hero-eyebrow');
    const titulo = slide.querySelector('h1, h2');
    const mensaje = slide.querySelector('.hero-slide-content p');
    const imagen = slide.querySelector('.hero-background');
    const cta = slide.querySelector('.hero-cta');
    if (eyebrow) eyebrow.textContent = datos.eyebrow || '';
    if (titulo) titulo.textContent = datos.titulo || '';
    if (mensaje) mensaje.textContent = datos.mensaje || '';
    if (imagen && datos.imagen) imagen.src = urlContenidoIndex(datos.imagen);
    if (cta) {
      if (datos.cta) cta.childNodes[0].nodeValue = datos.cta;
      if (datos.enlace) cta.href = datos.enlace;
    }
  });
  const kicker = document.querySelector('#home-best-title')?.closest('.home-section-heading')?.querySelector('.home-kicker');
  const bienvenida = document.getElementById('home-best-title');
  const descripcion = bienvenida?.parentElement?.querySelector('p');
  if (kicker) kicker.textContent = contenidoIndex.mensajes?.kicker || '';
  if (bienvenida) bienvenida.textContent = contenidoIndex.mensajes?.bienvenida || '';
  if (descripcion) descripcion.textContent = contenidoIndex.mensajes?.descripcion || '';
  const noticias = document.getElementById('home-noticias-track');
  if (noticias) {
    noticias.innerHTML = (contenidoIndex.noticias || []).map(noticia => `
      <article class="review-card">
        <div class="review-person"><div class="review-avatar" aria-hidden="true">${escaparHTML((noticia.titulo || 'N').slice(0, 2).toUpperCase())}</div><div><strong>${escaparHTML(noticia.titulo)}</strong><span>${escaparHTML(noticia.fecha || 'Capri')}</span></div></div>
        <p>${escaparHTML(noticia.mensaje)}</p><span class="review-source">Noticias Capri</span>
      </article>`).join('');
  }
}

function cargarContenidoIndexAdmin() {
  const formulario = document.getElementById('form-contenido-index');
  if (!formulario) return;
  const heroAdmin = document.getElementById('contenido-hero-admin');
  if (heroAdmin) {
    heroAdmin.innerHTML = (contenidoIndex.hero?.slides || []).map((slide, i) => `
      <div class="contenido-banner">
        <h4>Banner ${i + 1}</h4>
        <label class="form-group">Etiqueta<input id="hero-${i}-eyebrow" type="text" maxlength="60" value="${escaparHTML(slide.eyebrow || '')}"></label>
        <label class="form-group">Título<input id="hero-${i}-titulo" type="text" maxlength="120" value="${escaparHTML(slide.titulo || '')}"></label>
        <label class="form-group">Mensaje<textarea id="hero-${i}-mensaje" rows="2" maxlength="250">${escaparHTML(slide.mensaje || '')}</textarea></label>
        <label class="form-group">Imagen (ruta o URL)<input id="hero-${i}-imagen" type="text" maxlength="255" value="${escaparHTML(slide.imagen || '')}"></label>
        <div class="grid-2">
          <label class="form-group">Texto del botón<input id="hero-${i}-cta" type="text" maxlength="60" value="${escaparHTML(slide.cta || '')}"></label>
          <label class="form-group">Enlace<input id="hero-${i}-enlace" type="text" maxlength="255" value="${escaparHTML(slide.enlace || '')}"></label>
        </div>
      </div>`).join('');
  }
  ['kicker', 'bienvenida', 'descripcion'].forEach(campo => {
    const input = document.getElementById(`mensaje-${campo}`);
    if (input) input.value = contenidoIndex.mensajes?.[campo] || '';
  });
  const noticias = document.getElementById('noticias-admin');
  if (noticias) {
    noticias.innerHTML = (contenidoIndex.noticias || []).map((noticia, i) => `
      <div class="contenido-noticia">
        <label>Título<input type="text" data-noticia-titulo="${i}" value="${escaparHTML(noticia.titulo || '')}" maxlength="100"></label>
        <label>Mensaje<textarea data-noticia-mensaje="${i}" rows="3" maxlength="300">${escaparHTML(noticia.mensaje || '')}</textarea></label>
        <label>Fecha<input type="date" data-noticia-fecha="${i}" value="${escaparHTML(noticia.fecha || '')}"></label>
        <button type="button" class="btn btn-outline btn-sm" onclick="this.closest('.contenido-noticia').remove()">Quitar</button>
      </div>`).join('');
  }
}

function agregarNoticiaAdmin() {
  const noticias = document.getElementById('noticias-admin');
  if (!noticias) return;
  const i = noticias.querySelectorAll('.contenido-noticia').length;
  noticias.insertAdjacentHTML('beforeend', `
    <div class="contenido-noticia">
      <label>Título<input type="text" data-noticia-titulo="${i}" maxlength="100" required></label>
      <label>Mensaje<textarea data-noticia-mensaje="${i}" rows="3" maxlength="300" required></textarea></label>
      <label>Fecha<input type="date" data-noticia-fecha="${i}" value="${fechaHoy()}"></label>
      <button type="button" class="btn btn-outline btn-sm" onclick="this.closest('.contenido-noticia').remove()">Quitar</button>
    </div>`);
}

async function guardarContenidoIndexAdmin(event) {
  event.preventDefault();
  const slides = contenidoIndex.hero?.slides?.map((_, i) => {
    const valor = campo => document.getElementById(`hero-${i}-${campo}`)?.value || '';
    return { eyebrow: valor('eyebrow'), titulo: valor('titulo'), mensaje: valor('mensaje'), imagen: valor('imagen'), cta: valor('cta'), enlace: valor('enlace') };
  }) || [];
  const mensajes = {};
  ['kicker', 'bienvenida', 'descripcion'].forEach(campo => {
    mensajes[campo] = document.getElementById(`mensaje-${campo}`)?.value || '';
  });
  const noticias = Array.from(document.querySelectorAll('#noticias-admin .contenido-noticia')).map((bloque, i) => ({
    titulo: bloque.querySelector(`[data-noticia-titulo]`)?.value || '',
    mensaje: bloque.querySelector(`[data-noticia-mensaje]`)?.value || '',
    fecha: bloque.querySelector(`[data-noticia-fecha]`)?.value || fechaHoy()
  }));
  try {
    await solicitarAPI('contenido-index', { hero: { slides }, mensajes, noticias, mercadolibre: publicacionesMercadoLibre }, 'PUT');
    contenidoIndex = { hero: { slides }, mensajes, noticias };
    aplicarContenidoIndex();
    toast('Contenido del index guardado correctamente.');
  } catch (error) {
    toast(error.message);
  }
}

function renderTablaMercadoLibre() {
  const tabla = document.getElementById('tabla-mercadolibre');
  if (!tabla) return;
  const filas = publicacionesMercadoLibre.length ? publicacionesMercadoLibre.map((p, i) => `
    <tr>
      <td>${escaparHTML(p.sku || '—')}</td>
      <td>${escaparHTML(p.titulo || '')}</td>
      <td>$${Number(p.precio || 0).toLocaleString('es-MX')}</td>
      <td><span class="pill ${p.estado === 'activa' ? 'pill-ok' : p.estado === 'pausada' ? 'pill-warn' : ''}">${escaparHTML(p.estado || 'borrador')}</span></td>
      <td>
        <button class="btn btn-outline btn-sm" type="button" onclick="editarPublicacionMercadoLibre(${i})">Editar</button>
        <button class="btn btn-outline btn-sm" type="button" onclick="eliminarPublicacionMercadoLibre(${i})">Eliminar</button>
      </td>
    </tr>`).join('') : '<tr><td colspan="5">No hay publicaciones guardadas.</td></tr>';
  tabla.innerHTML = `<thead><tr><th>SKU</th><th>Título</th><th>Precio</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>${filas}</tbody>`;
}

function editarPublicacionMercadoLibre(index) {
  const item = publicacionesMercadoLibre[index];
  if (!item) return;
  document.getElementById('ml-titulo').value = item.titulo || '';
  document.getElementById('ml-precio').value = item.precio ?? '';
  document.getElementById('ml-sku').value = item.sku || '';
  document.getElementById('ml-estado').value = item.estado || 'borrador';
  document.getElementById('ml-descripcion').value = item.descripcion || '';
  document.getElementById('ml-titulo').dataset.editIndex = String(index);
}

async function eliminarPublicacionMercadoLibre(index) {
  if (!confirm('¿Eliminar esta publicación guardada?')) return;
  publicacionesMercadoLibre.splice(index, 1);
  await guardarPublicacionesMercadoLibre();
}

async function guardarPublicacionMercadoLibre() {
  const titulo = document.getElementById('ml-titulo');
  if (!titulo) return;
  const payload = {
    titulo: titulo.value.trim(),
    precio: Number(document.getElementById('ml-precio').value || 0),
    sku: document.getElementById('ml-sku').value.trim(),
    estado: document.getElementById('ml-estado').value,
    descripcion: document.getElementById('ml-descripcion').value.trim(),
    actualizado: new Date().toISOString(),
  };
  if (!payload.titulo) { toast('El título de la publicación es obligatorio.'); return; }
  const index = titulo.dataset.editIndex;
  if (index !== undefined && index !== '') publicacionesMercadoLibre[Number(index)] = payload;
  else publicacionesMercadoLibre.unshift(payload);
  delete titulo.dataset.editIndex;
  ['ml-titulo','ml-precio','ml-sku','ml-descripcion'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
  document.getElementById('ml-estado').value = 'borrador';
  await guardarPublicacionesMercadoLibre();
}

async function guardarPublicacionesMercadoLibre() {
  try {
    await solicitarAPI('contenido-index', { hero: contenidoIndex.hero, mensajes: contenidoIndex.mensajes, noticias: contenidoIndex.noticias, mercadolibre: publicacionesMercadoLibre }, 'PUT');
    renderTablaMercadoLibre();
    toast('Publicaciones de Mercado Libre guardadas.');
  } catch (error) {
    toast(error.message);
  }
}

function prepararPublicacionesCanal(canal) {
  const plataforma = PLATAFORMAS_PUBLICACION[canal];
  if (!plataforma) return;
  if (canalPublicacionActual !== canal) {
    limpiarFormularioCanal();
    canalPublicacionActual = canal;
  }
  document.getElementById('marketplace-titulo').textContent = plataforma.nombre;
  const enlace = document.getElementById('marketplace-enlace');
  enlace.href = plataforma.url;
  enlace.textContent = `Abrir ${plataforma.nombre}`;
  renderTablaPublicacionesCanal();
}

function limpiarFormularioCanal() {
  const titulo = document.getElementById('marketplace-titulo-input');
  if (titulo) {
    delete titulo.dataset.editIndex;
    titulo.value = '';
  }
  ['marketplace-precio', 'marketplace-sku', 'marketplace-descripcion'].forEach(id => {
    const campo = document.getElementById(id);
    if (campo) campo.value = '';
  });
  const estado = document.getElementById('marketplace-estado');
  if (estado) estado.value = 'borrador';
}

function renderTablaPublicacionesCanal() {
  const tabla = document.getElementById('tabla-publicaciones-marketplace');
  if (!tabla || !PLATAFORMAS_PUBLICACION[canalPublicacionActual]) return;
  const publicaciones = publicacionesCanales[canalPublicacionActual];
  const filas = publicaciones.length ? publicaciones.map((publicacion, index) => `
    <tr>
      <td>${escaparHTML(publicacion.sku || '—')}</td>
      <td>${escaparHTML(publicacion.titulo || '')}</td>
      <td>$${Number(publicacion.precio || 0).toLocaleString('es-MX')}</td>
      <td><span class="pill ${publicacion.estado === 'activa' ? 'pill-ok' : publicacion.estado === 'pausada' ? 'pill-warn' : ''}">${escaparHTML(publicacion.estado || 'borrador')}</span></td>
      <td>
        <button class="btn btn-outline btn-sm" type="button" onclick="editarPublicacionCanal(${index})">Editar</button>
        <button class="btn btn-outline btn-sm" type="button" onclick="eliminarPublicacionCanal(${index})">Eliminar</button>
      </td>
    </tr>`).join('') : '<tr><td colspan="5">No hay publicaciones guardadas.</td></tr>';
  tabla.innerHTML = `<thead><tr><th>SKU</th><th>Título</th><th>Precio</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>${filas}</tbody>`;
}

function editarPublicacionCanal(index) {
  const publicacion = publicacionesCanales[canalPublicacionActual]?.[index];
  if (!publicacion) return;
  document.getElementById('marketplace-titulo-input').value = publicacion.titulo || '';
  document.getElementById('marketplace-precio').value = publicacion.precio ?? '';
  document.getElementById('marketplace-sku').value = publicacion.sku || '';
  document.getElementById('marketplace-estado').value = publicacion.estado || 'borrador';
  document.getElementById('marketplace-descripcion').value = publicacion.descripcion || '';
  document.getElementById('marketplace-titulo-input').dataset.editIndex = String(index);
}

async function eliminarPublicacionCanal(index) {
  if (!confirm('¿Eliminar esta publicación guardada?')) return;
  const publicaciones = [...(publicacionesCanales[canalPublicacionActual] || [])];
  publicaciones.splice(index, 1);
  if (await guardarPublicacionesCanal(publicaciones)) {
    const titulo = document.getElementById('marketplace-titulo-input');
    const valorIndiceEdicion = titulo?.dataset.editIndex;
    if (valorIndiceEdicion !== undefined && valorIndiceEdicion !== '') {
      const indiceEdicion = Number(valorIndiceEdicion);
      if (indiceEdicion === index) limpiarFormularioCanal();
      else if (Number.isInteger(indiceEdicion) && indiceEdicion > index) {
        titulo.dataset.editIndex = String(indiceEdicion - 1);
      }
    }
  }
}

async function guardarPublicacionCanal() {
  const titulo = document.getElementById('marketplace-titulo-input');
  if (!titulo || !PLATAFORMAS_PUBLICACION[canalPublicacionActual]) return;
  const publicacion = {
    titulo: titulo.value.trim(),
    precio: Number(document.getElementById('marketplace-precio').value || 0),
    sku: document.getElementById('marketplace-sku').value.trim(),
    estado: document.getElementById('marketplace-estado').value,
    descripcion: document.getElementById('marketplace-descripcion').value.trim(),
    actualizado: new Date().toISOString()
  };
  if (!publicacion.titulo) { toast('El título de la publicación es obligatorio.'); return; }
  const publicaciones = [...(publicacionesCanales[canalPublicacionActual] || [])];
  const indice = titulo.dataset.editIndex;
  if (indice !== undefined && indice !== '') publicaciones[Number(indice)] = publicacion;
  else publicaciones.unshift(publicacion);
  if (await guardarPublicacionesCanal(publicaciones)) limpiarFormularioCanal();
}

async function guardarPublicacionesCanal(publicaciones) {
  const canal = canalPublicacionActual;
  try {
    await solicitarAPI('contenido-index', { [canal]: publicaciones }, 'PUT');
    publicacionesCanales[canal] = publicaciones;
    renderTablaPublicacionesCanal();
    toast(`Publicaciones de ${PLATAFORMAS_PUBLICACION[canal].nombre} guardadas.`);
    return true;
  } catch (error) {
    toast(error.message);
    return false;
  }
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

// ===================== CARRUSEL PRINCIPAL =====================
let heroTimer = null;
let heroIndex = 0;
let heroDrag = null;

function obtenerHeroTrack() {
  return document.getElementById('hero-track');
}

function obtenerHeroSlides() {
  return Array.from(document.querySelectorAll('#hero-track .hero-slide'));
}

function actualizarHeroUI() {
  const track = obtenerHeroTrack();
  const slides = obtenerHeroSlides();
  if (!track || !slides.length) return;
  const ancho = Math.max(1, track.clientWidth);
  const indice = Math.max(0, Math.min(slides.length - 1, Math.round(track.scrollLeft / ancho)));
  heroIndex = indice;
  slides.forEach((slide, i) => slide.classList.toggle('active', i === indice));
  document.querySelectorAll('.hero-dots button').forEach((dot, i) => {
    dot.classList.toggle('active', i === indice);
    if (i === indice) dot.setAttribute('aria-current', 'true');
    else dot.removeAttribute('aria-current');
  });
}

function irHero(indice, reiniciarTemporizador = true) {
  const track = obtenerHeroTrack();
  const slides = obtenerHeroSlides();
  if (!track || !slides.length) return;
  const destino = (indice + slides.length) % slides.length;
  heroIndex = destino;
  track.scrollTo({ left: destino * track.clientWidth, behavior: 'smooth' });
  actualizarHeroUI();
  if (reiniciarTemporizador) {
    const carrusel = track.closest('.hero-carousel');
    if (carrusel) carrusel.dataset.heroPausado = 'false';
    reiniciarHeroTimer();
  }
}

function moverHero(direccion) {
  irHero(heroIndex + direccion);
}

function detenerHeroTimer() {
  if (heroTimer) {
    clearInterval(heroTimer);
    heroTimer = null;
  }
}

function reiniciarHeroTimer() {
  detenerHeroTimer();
  const carrusel = document.querySelector('.hero-carousel');
  if (!carrusel || carrusel.dataset.heroPausado === 'true') return;
  heroTimer = setInterval(() => irHero(heroIndex + 1, false), 15000);
}

function configurarHero() {
  const track = obtenerHeroTrack();
  if (!track || track.dataset.heroListo === 'true') return;
  track.dataset.heroListo = 'true';
  const carrusel = track.closest('.hero-carousel');

  carrusel.addEventListener('mouseenter', () => {
    carrusel.dataset.heroPausado = 'true';
    detenerHeroTimer();
  });
  carrusel.addEventListener('mouseleave', () => {
    carrusel.dataset.heroPausado = 'false';
    reiniciarHeroTimer();
  });
  carrusel.addEventListener('focusin', () => {
    carrusel.dataset.heroPausado = 'true';
    detenerHeroTimer();
  });
  carrusel.addEventListener('focusout', (event) => {
    if (!carrusel.contains(event.relatedTarget)) {
      carrusel.dataset.heroPausado = 'false';
      reiniciarHeroTimer();
    }
  });

  track.addEventListener('scroll', () => {
    clearTimeout(track._heroScrollTimer);
    track._heroScrollTimer = setTimeout(actualizarHeroUI, 80);
  }, { passive: true });

  track.addEventListener('pointerdown', (event) => {
    if (event.pointerType === 'mouse' && event.button !== 0) return;
    heroDrag = { id: event.pointerId, x: event.clientX, left: track.scrollLeft };
    track.classList.add('dragging');
    track.setPointerCapture?.(event.pointerId);
    detenerHeroTimer();
  });
  track.addEventListener('pointermove', (event) => {
    if (!heroDrag || heroDrag.id !== event.pointerId) return;
    const desplazamiento = event.clientX - heroDrag.x;
    if (Math.abs(desplazamiento) > 4) event.preventDefault();
    track.scrollLeft = heroDrag.left - desplazamiento;
  }, { passive: false });

  const terminarArrastre = (event) => {
    if (!heroDrag || heroDrag.id !== event.pointerId) return;
    const desplazamiento = event.clientX - heroDrag.x;
    track.classList.remove('dragging');
    track.releasePointerCapture?.(event.pointerId);
    heroDrag = null;
    const ancho = Math.max(1, track.clientWidth);
    let destino = Math.round(track.scrollLeft / ancho);
    if (desplazamiento > ancho * 0.18) destino = heroIndex - 1;
    if (desplazamiento < -ancho * 0.18) destino = heroIndex + 1;
    irHero(destino);
  };
  track.addEventListener('pointerup', terminarArrastre);
  track.addEventListener('pointercancel', terminarArrastre);
  track.addEventListener('dragstart', (event) => event.preventDefault());
  window.addEventListener('resize', () => irHero(heroIndex, false));

  actualizarHeroUI();
  reiniciarHeroTimer();
}

function cotizarPorWhatsApp(id) {
  const producto = DB.productos.find(p => p.id === id);
  if (!/^\d{10,15}$/.test(WHATSAPP_NUMBER)) { toast('El número de WhatsApp está pendiente de configurar.'); return; }
  const texto = `Hola, quisiera solicitar por WhatsApp esta pieza:\nProducto: ${producto?.nombre || id}\nCódigo: ${id}\nCantidad solicitada: 1`;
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

async function obtenerCsrfToken(forzar = false) {
  if (csrfToken && !forzar) return csrfToken;
  const response = await fetch(`${API_URL}?ruta=session`, {
    credentials: 'same-origin',
    headers: { 'Accept': 'application/json' }
  });
  let data;
  try {
    data = await response.json();
  } catch (_) {
    throw new Error('La API devolvió una respuesta de sesión no válida.');
  }
  if (!data || typeof data !== 'object' || Array.isArray(data)) {
    throw new Error('La API devolvió una respuesta de sesión no válida.');
  }
  if (!response.ok) throw new Error(data.error || 'No se pudo preparar la sesión segura.');
  if (typeof data.csrfToken !== 'string' || data.csrfToken === '') {
    throw new Error('La API no proporcionó un token CSRF válido.');
  }
  csrfToken = data.csrfToken;
  return csrfToken;
}

async function solicitarAPI(ruta, datos, metodo = 'GET', parametros = {}) {
  const metodoNormal = String(metodo || 'GET').toUpperCase();
  const esMutacion = !['GET', 'HEAD'].includes(metodoNormal);
  const ejecutar = async () => {
    const opciones = { method: metodoNormal, credentials: 'same-origin', headers: {} };
    if (datos) {
      opciones.headers['Content-Type'] = 'application/json';
      opciones.body = JSON.stringify(datos);
    }
    if (esMutacion) {
      if (!csrfToken) await obtenerCsrfToken();
      opciones.headers['X-CSRF-Token'] = csrfToken || '';
    }
    const query = new URLSearchParams({ ruta, ...parametros });
    const response = await fetch(`${API_URL}?${query}`, opciones);
    const texto = await response.text();
    let resultado;
    try {
      resultado = texto ? JSON.parse(texto) : {};
    } catch (_) {
      throw new Error('La API devolvió una respuesta no válida.');
    }
    if (!resultado || typeof resultado !== 'object' || Array.isArray(resultado)) {
      throw new Error('La API devolvió una respuesta no válida.');
    }
    return { response, resultado };
  };
  let salida = await ejecutar();
  if (salida.response.status === 419 && esMutacion) {
    await obtenerCsrfToken(true);
    salida = await ejecutar();
  }
  if (!salida.response.ok) {
    const error = new Error(salida.resultado.error || 'No se pudo completar la solicitud.');
    error.status = salida.response.status;
    error.details = salida.resultado;
    throw error;
  }
  return salida.resultado;
}

async function cargarDatosMariaDB() {
  let rol = '';
  try {
    const sesion = await solicitarAPI('session');
    if (sesion.csrfToken) csrfToken = sesion.csrfToken;
    if (sesion.authenticated) rol = sesion.rol || '';
  } catch (_) { /* La sesión pública no impide mostrar el catálogo. */ }
  const [catalogos, inventario] = await Promise.all([
    solicitarAPI('catalogos'),
    solicitarAPI('productos', null, 'GET', rol === 'ADMIN' ? { todos: '1' } : {})
  ]);
  DB.categorias = catalogos.categorias?.length ? catalogos.categorias : DB.categorias;
  const metodosPagoActivos = Array.isArray(catalogos.metodosPago)
    ? catalogos.metodosPago.filter(metodo => METODOS_PAGO_PERMITIDOS.includes(String(metodo)))
    : [];
  DB.metodosPago = metodosPagoActivos.length ? metodosPagoActivos : METODOS_PAGO_PERMITIDOS;
  DB.proveedores = catalogos.proveedores?.length ? catalogos.proveedores : (inventario.proveedores || DB.proveedores);
  DB.productos = inventario.productos || DB.productos;
  DB.facturas = [];
  pagoEnLinea = {
    habilitado: Boolean(catalogos.pagoEnLinea?.habilitado),
    proveedor: catalogos.pagoEnLinea?.proveedor || '',
    metodos: Array.isArray(catalogos.pagoEnLinea?.metodos) ? catalogos.pagoEnLinea.metodos : []
  };
  apiConectada = true;
  await cargarContenidoIndex();
  const avisoLogin = document.getElementById('login-hint');
  if (avisoLogin) avisoLogin.textContent = 'Acceso con la base de datos MariaDB.';
}

async function cargarColeccion(ruta, claveRespuesta, claveDB = claveRespuesta) {
  try {
    const respuesta = await solicitarAPI(ruta);
    DB[claveDB] = respuesta[claveRespuesta] || [];
    delete erroresCargaColeccion[ruta];
  } catch (error) {
    erroresCargaColeccion[ruta] = error.message;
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
  if (winId === 'cli-catalogo') {
    navegarCatalogo();
    return;
  }
  if (winId === 'cli-carrito') {
    abrirCarrito();
    return;
  }
  document.getElementById('pantalla-login').classList.add('hidden');
  document.getElementById('vista-admin')?.classList.add('hidden');
  document.getElementById('vista-cliente').classList.remove('hidden');
  actualizarPanelCuenta();

  document.querySelectorAll('.win-cliente').forEach(el => el.classList.add('hidden'));
  const ventana = document.getElementById('win-' + winId);
  if (ventana) ventana.classList.remove('hidden');
  document.querySelectorAll('#vista-cliente .sub-nav button').forEach(b => {
    b.classList.toggle('active', b.id === 'btn-' + winId);
  });
  if (winId === 'cli-pedidos') renderMisPedidos();
  if (winId === 'cli-perfil') cargarPerfilCliente();
}

function irDashboard() {
  toggleAccountPanel(false);
  if (!adminAutenticado) { mostrarLogin(); return; }
  if (document.getElementById('vista-admin')) return;
  window.location.href = 'dashboard.php';
}

function seleccionarHerramienta(winId) {
  toggleAccountPanel(false);
  if (winId.startsWith('adm-')) {
    if (!adminAutenticado) { mostrarLogin(); return; }
    if (!document.getElementById('vista-admin')) {
      window.location.href = `dashboard.php?seccion=${encodeURIComponent(winId)}`;
      return;
    }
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
    if (foto !== FOTO_PERFIL_DEFAULT) triggerAvatar.innerHTML = `<img src="${escaparHTML(foto)}" alt="">`;
    else triggerAvatar.textContent = nombre.trim().charAt(0).toUpperCase() || 'C';
  }
  const triggerName = document.getElementById('account-trigger-name');
  if (triggerName) triggerName.textContent = nombre.split(' ')[0];
  const accountName = document.getElementById('account-name');
  if (accountName) accountName.textContent = nombre;
  const role = document.getElementById('account-role');
  if (role) role.textContent = usuarioActivo?.rol === 'ADMIN' ? 'Administrador' : 'Cliente';
  document.querySelectorAll('.settings-avatar').forEach(avatar => { avatar.src = foto; });
  document.querySelectorAll('[data-settings-account-name]').forEach(elemento => {
    elemento.textContent = usuarioActivo?.nombre || '—';
  });
  document.querySelectorAll('[data-settings-account-role]').forEach(elemento => {
    elemento.textContent = usuarioActivo?.rol === 'ADMIN' ? 'Administrador' : 'Cliente';
  });
  document.querySelectorAll('.admin-settings-only').forEach(elemento => {
    elemento.classList.toggle('hidden', usuarioActivo?.rol !== 'ADMIN');
  });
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
  document.querySelectorAll('.client-orders-link').forEach(link => {
    link.classList.toggle('hidden', usuarioActivo?.rol !== 'CLIENTE');
  });
  document.querySelectorAll('.customer-account-link').forEach(link => {
    link.classList.toggle('hidden', usuarioActivo?.rol !== 'CLIENTE');
  });
  document.querySelectorAll('.admin-account-link').forEach(link => {
    link.classList.toggle('hidden', usuarioActivo?.rol !== 'ADMIN');
  });
}

function guardarSesionActiva() {
  // La sesión vive únicamente en la cookie HttpOnly del servidor.
  localStorage.removeItem('capri-session');
}

function mostrarAvisoModoDemo() {
  if (document.getElementById('aviso-modo-demo')) return;
  const banner = document.createElement('div');
  banner.id = 'aviso-modo-demo';
  banner.className = 'demo-banner';
  banner.setAttribute('role', 'alert');
  banner.innerHTML = '<strong>Sin conexión con MariaDB.</strong> Solo se muestra un catálogo de ejemplo de lectura. No se pueden iniciar sesión, registrar pedidos, facturar ni administrar el sistema.';
  document.body.prepend(banner);
  const avisoLogin = document.getElementById('login-hint');
  if (avisoLogin) avisoLogin.textContent = 'Sin conexión con MariaDB: el inicio de sesión no está disponible.';
}

function aplicarDatosSesion(sesion) {
  if (!sesion?.rol) return false;
  usuarioActivo = {
    nombre: sesion.usuario || sesion.nombre || 'Cliente Capri',
    email: sesion.email || '',
    rol: sesion.rol,
    telefono: sesion.telefono || '',
    direccion: sesion.direccion || '',
    rfc: sesion.rfc || '',
    foto: urlFotoPerfil(sesion.foto),
    fiscal: null,
    actividad: null,
    correoPendiente: null
  };
  adminAutenticado = sesion.rol === 'ADMIN';
  if (sesion.csrfToken) csrfToken = sesion.csrfToken;
  return true;
}

function precargarDatosPedido() {
  if (!usuarioActivo) return;
  const nombre = document.getElementById('cli-nombre');
  const correo = document.getElementById('cli-correo');
  const telefono = document.getElementById('cli-telefono');
  const direccion = document.getElementById('cli-direccion');
  const rfc = document.getElementById('cli-rfc');
  if (nombre && !nombre.value) nombre.value = usuarioActivo.nombre || '';
  if (correo && !correo.value) correo.value = usuarioActivo.email || '';
  if (telefono && !telefono.value) telefono.value = usuarioActivo.telefono || '';
  if (direccion && !direccion.value) direccion.value = usuarioActivo.direccion || '';
  if (rfc && !rfc.value) rfc.value = usuarioActivo.rfc || '';
}

function formatearFechaPerfil(fecha) {
  const valor = String(fecha || '').trim().slice(0, 10);
  if (!valor) return '';
  const partes = valor.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if (!partes) return valor;
  const fechaObj = new Date(Number(partes[1]), Number(partes[2]) - 1, Number(partes[3]));
  if (Number.isNaN(fechaObj.getTime())) return valor;
  return fechaObj.toLocaleDateString('es-MX', { day: '2-digit', month: 'long', year: 'numeric' });
}

function formatearFechaHoraPerfil(valor) {
  const texto = String(valor || '').trim();
  const partes = texto.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
  if (!partes) return texto;
  const fechaObj = new Date(
    Number(partes[1]), Number(partes[2]) - 1, Number(partes[3]),
    Number(partes[4] || 0), Number(partes[5] || 0)
  );
  if (Number.isNaN(fechaObj.getTime())) return texto;
  return fechaObj.toLocaleString('es-MX', {
    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
  });
}

function aplicarPerfilAUsuario(perfil) {
  if (!perfil || typeof perfil !== 'object') return;
  const anterior = usuarioActivo || {};
  const fiscal = perfil.fiscal && typeof perfil.fiscal === 'object' ? perfil.fiscal : {};
  const actividad = perfil.actividad && typeof perfil.actividad === 'object' ? perfil.actividad : {};
  usuarioActivo = {
    ...anterior,
    nombre: perfil.nombre || anterior.nombre || 'Cliente Capri',
    email: perfil.email || anterior.email || '',
    telefono: perfil.telefono || '',
    direccion: perfil.direccion || '',
    rfc: perfil.rfc || '',
    rol: perfil.rol || anterior.rol || '',
    foto: perfil.foto ? urlFotoPerfil(perfil.foto) : (anterior.foto || FOTO_PERFIL_DEFAULT),
    fiscal: {
      rfc: fiscal.rfc || perfil.rfc || '',
      razonSocial: fiscal.razonSocial || '',
      regimen: fiscal.regimen || '',
      cp: fiscal.cp || '',
      calle: fiscal.calle || '',
      colonia: fiscal.colonia || '',
      correoFiscal: fiscal.correoFiscal || ''
    },
    actividad: {
      pedidos: Number(actividad.pedidos || 0),
      pedidosPendientes: Number(actividad.pedidosPendientes || 0),
      facturas: Number(actividad.facturas || 0),
      gastoTotal: Number(actividad.gastoTotal || 0),
      ultimoPedido: actividad.ultimoPedido || '',
      miembroDesde: actividad.miembroDesde || ''
    },
    correoPendiente: perfil.correoPendiente?.correo
      ? { correo: perfil.correoPendiente.correo, expira: perfil.correoPendiente.expira || '' }
      : null
  };
}

function renderResumenPerfil() {
  if (!usuarioActivo) return;
  const avatar = document.getElementById('perfil-avatar');
  if (avatar) avatar.src = usuarioActivo.foto || FOTO_PERFIL_DEFAULT;
  const nombre = document.getElementById('perfil-hero-nombre');
  if (nombre) nombre.textContent = usuarioActivo.nombre || 'Cliente Capri';
  const email = document.getElementById('perfil-hero-email');
  if (email) email.textContent = usuarioActivo.email || 'Sin correo registrado';
  const rol = document.getElementById('perfil-hero-rol');
  if (rol) rol.textContent = usuarioActivo.rol === 'ADMIN' ? 'Administrador' : 'Cliente';

  const actividad = usuarioActivo.actividad || {};
  const miembro = document.getElementById('perfil-hero-miembro');
  if (miembro) {
    const fechaMiembro = formatearFechaPerfil(actividad.miembroDesde);
    miembro.textContent = fechaMiembro ? `Miembro desde ${fechaMiembro}` : 'Cuenta Capri';
  }
  const pedidos = document.getElementById('perfil-stat-pedidos');
  if (pedidos) pedidos.textContent = String(Number(actividad.pedidos || 0));
  const pendientes = document.getElementById('perfil-stat-pendientes');
  if (pendientes) pendientes.textContent = String(Number(actividad.pedidosPendientes || 0));
  const facturas = document.getElementById('perfil-stat-facturas');
  if (facturas) facturas.textContent = String(Number(actividad.facturas || 0));
  const gasto = document.getElementById('perfil-stat-gasto');
  if (gasto) gasto.textContent = formatearMonedaFactura(Number(actividad.gastoTotal || 0));
  const ultimo = document.getElementById('perfil-stat-ultimo');
  if (ultimo) {
    const fechaUltimo = formatearFechaPerfil(actividad.ultimoPedido);
    ultimo.textContent = fechaUltimo ? `Último pedido: ${fechaUltimo}` : 'Aún sin pedidos';
  }
}

function renderCorreoPendiente() {
  const actual = document.getElementById('perfil-correo-actual');
  if (actual) actual.textContent = usuarioActivo?.email || '—';
  const pendiente = document.getElementById('perfil-correo-pendiente');
  if (!pendiente) return;
  const datos = usuarioActivo?.correoPendiente;
  if (datos?.correo) {
    const expira = datos.expira
      ? ` Vence el ${formatearFechaHoraPerfil(datos.expira).replace(/\.+$/, '')}.`
      : '';
    pendiente.innerHTML = `<strong>Cambio pendiente de verificación</strong><span>Enviamos un enlace de confirmación a <strong>${escaparHTML(datos.correo)}</strong>.${escaparHTML(expira)}</span>`;
    pendiente.classList.remove('hidden');
  } else {
    pendiente.innerHTML = '';
    pendiente.classList.add('hidden');
  }
}

function poblarFormularioPerfil() {
  if (!usuarioActivo) return;
  const fiscal = usuarioActivo.fiscal || {};
  const asignar = (id, valor) => {
    const campo = document.getElementById(id);
    if (campo) campo.value = valor || '';
  };
  asignar('perfil-nombre', usuarioActivo.nombre);
  asignar('perfil-email', usuarioActivo.email);
  asignar('perfil-telefono', usuarioActivo.telefono);
  asignar('perfil-direccion', usuarioActivo.direccion);
  asignar('perfil-rfc', usuarioActivo.rfc || fiscal.rfc);
  asignar('perfil-fiscal-razon', fiscal.razonSocial);
  asignar('perfil-fiscal-cp', fiscal.cp);
  asignar('perfil-fiscal-correo', fiscal.correoFiscal);
  asignar('perfil-fiscal-calle', fiscal.calle);
  asignar('perfil-fiscal-colonia', fiscal.colonia);
  const regimen = document.getElementById('perfil-fiscal-regimen');
  if (regimen) {
    const valorRegimen = String(fiscal.regimen || '').trim();
    if (valorRegimen && !Array.from(regimen.options).some(opcion => opcion.value === valorRegimen)) {
      const opcion = document.createElement('option');
      opcion.value = valorRegimen;
      opcion.textContent = `${valorRegimen} - Otro régimen`;
      regimen.appendChild(opcion);
    }
    regimen.value = valorRegimen;
  }
  renderResumenPerfil();
  renderCorreoPendiente();
}

function mostrarEstadoPerfil(mensaje, error = false) {
  const estado = document.getElementById('perfil-status');
  if (!estado) return;
  estado.textContent = mensaje;
  estado.classList.toggle('pill-red', Boolean(error));
  estado.classList.toggle('profile-status-ok', Boolean(mensaje) && !error);
}

function limpiarPerfilUI() {
  const asignarTexto = (id, texto) => {
    const elemento = document.getElementById(id);
    if (elemento) elemento.textContent = texto;
  };
  asignarTexto('perfil-hero-nombre', 'Cliente Capri');
  asignarTexto('perfil-hero-email', '');
  asignarTexto('perfil-hero-rol', 'Cliente');
  asignarTexto('perfil-hero-miembro', 'Cuenta Capri');
  asignarTexto('perfil-stat-pedidos', '0');
  asignarTexto('perfil-stat-pendientes', '0');
  asignarTexto('perfil-stat-facturas', '0');
  asignarTexto('perfil-stat-gasto', '$0.00');
  asignarTexto('perfil-stat-ultimo', 'Aún sin pedidos');
  asignarTexto('perfil-correo-actual', '—');
  const avatar = document.getElementById('perfil-avatar');
  if (avatar) avatar.src = FOTO_PERFIL_DEFAULT;
  const pendiente = document.getElementById('perfil-correo-pendiente');
  if (pendiente) {
    pendiente.innerHTML = '';
    pendiente.classList.add('hidden');
  }
  const estado = document.getElementById('perfil-status');
  if (estado) {
    estado.textContent = '';
    estado.classList.remove('pill-red', 'profile-status-ok');
  }
}

async function cargarPerfilCliente() {
  const estado = document.getElementById('perfil-status');
  if (!usuarioActivo) {
    if (estado) estado.textContent = 'Inicia sesión con una cuenta de cliente para consultar o editar tu perfil.';
    return;
  }
  if (!apiConectada) {
    if (estado) estado.textContent = 'El perfil no está disponible en modo de demostración.';
    poblarFormularioPerfil();
    return;
  }
  try {
    const respuesta = await solicitarAPI('perfil');
    const perfil = respuesta.perfil || {};
    aplicarPerfilAUsuario(perfil);
    poblarFormularioPerfil();
    actualizarPanelCuenta();
    precargarDatosPedido();
    if (usuarioActivo.rol !== 'CLIENTE') {
      if (estado) estado.textContent = 'Las cuentas administrativas solo pueden actualizar su foto de perfil.';
    } else {
      mostrarEstadoPerfil('');
    }
  } catch (error) {
    console.warn('No se pudo cargar el perfil:', error.message);
    if (estado) estado.textContent = `No se pudo cargar el perfil: ${error.message}`;
    poblarFormularioPerfil();
  }
}

async function guardarPerfilCliente(event) {
  event.preventDefault();
  if (!apiConectada || usuarioActivo?.rol !== 'CLIENTE') {
    mostrarEstadoPerfil('Inicia sesión con una cuenta de cliente para guardar cambios.', true);
    return;
  }
  const formulario = event.currentTarget;
  const boton = formulario.querySelector('button[type="submit"]');
  if (boton) boton.disabled = true;
  try {
    const rfc = document.getElementById('perfil-rfc').value.trim().toUpperCase();
    const respuesta = await solicitarAPI('perfil', {
      nombre: document.getElementById('perfil-nombre').value.trim(),
      telefono: document.getElementById('perfil-telefono').value.trim(),
      direccion: document.getElementById('perfil-direccion').value.trim(),
      rfc,
      fiscal: {
        rfc,
        razonSocial: document.getElementById('perfil-fiscal-razon').value.trim(),
        regimen: document.getElementById('perfil-fiscal-regimen').value.trim(),
        cp: document.getElementById('perfil-fiscal-cp').value.trim(),
        calle: document.getElementById('perfil-fiscal-calle').value.trim(),
        colonia: document.getElementById('perfil-fiscal-colonia').value.trim(),
        correoFiscal: document.getElementById('perfil-fiscal-correo').value.trim().toLowerCase()
      }
    }, 'PATCH');
    const perfil = respuesta.perfil;
    if (!perfil) throw new Error('La API no confirmó la actualización del perfil.');
    aplicarPerfilAUsuario(perfil);
    poblarFormularioPerfil();
    actualizarPanelCuenta();
    precargarDatosPedido();
    mostrarEstadoPerfil('Perfil actualizado.');
  } catch (error) {
    mostrarEstadoPerfil(error.message, true);
  } finally {
    if (boton) boton.disabled = false;
  }
}

function mostrarAvisoGlobal(mensaje, tipo = 'info') {
  let aviso = document.getElementById('aviso-global');
  if (!aviso) {
    aviso = document.createElement('div');
    aviso.id = 'aviso-global';
    aviso.className = 'global-notice';
    aviso.innerHTML = '<span></span><button type="button" aria-label="Cerrar aviso">&times;</button>';
    aviso.querySelector('button').addEventListener('click', () => aviso.remove());
    document.body.appendChild(aviso);
  }
  aviso.classList.toggle('global-notice-ok', tipo === 'ok');
  aviso.classList.toggle('global-notice-error', tipo === 'error');
  aviso.setAttribute('role', tipo === 'error' ? 'alert' : 'status');
  aviso.querySelector('span').textContent = mensaje;
  return aviso;
}

async function solicitarCambioCorreo(event) {
  event.preventDefault();
  if (!apiConectada || usuarioActivo?.rol !== 'CLIENTE') {
    mostrarEstadoPerfil('Inicia sesión con una cuenta de cliente para cambiar tu correo.', true);
    return;
  }
  const input = document.getElementById('perfil-nuevo-correo');
  const correo = String(input?.value || '').trim().toLowerCase();
  if (!correo || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(correo)) {
    mostrarEstadoPerfil('Escribe un correo electrónico válido.', true);
    return;
  }
  const formulario = event.currentTarget;
  const boton = document.getElementById('perfil-correo-submit') || formulario.querySelector('button[type="submit"]');
  if (boton) boton.disabled = true;
  try {
    const respuesta = await solicitarAPI('perfil/correo', { correo }, 'POST');
    if (respuesta.perfil) aplicarPerfilAUsuario(respuesta.perfil);
    renderResumenPerfil();
    renderCorreoPendiente();
    actualizarPanelCuenta();
    if (input) input.value = '';
    mostrarEstadoPerfil(respuesta.mensaje || `Te enviamos un enlace de verificación a ${correo}.`);
    toast('Revisa tu correo para confirmar el cambio.');
  } catch (error) {
    mostrarEstadoPerfil(error.message, true);
  } finally {
    if (boton) boton.disabled = false;
  }
}

async function procesarConfirmacionCorreo(token) {
  const tokenLimpio = /^[a-f0-9]{64}$/i.test(String(token || '').trim())
    ? String(token).trim().toLowerCase()
    : '';
  const quitarParametros = () => {
    try {
      const url = new URL(window.location.href);
      url.searchParams.delete('cambiar-correo');
      url.searchParams.delete('token');
      history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
    } catch (_) { /* No se pudo actualizar la URL. */ }
  };
  if (!apiConectada) {
    mostrarAvisoGlobal('Sin conexión con MariaDB no es posible confirmar el cambio de correo.', 'error');
    quitarParametros();
    return;
  }
  if (!tokenLimpio) {
    mostrarAvisoGlobal('El enlace de verificación no es válido o ya expiró. Solicita uno nuevo.', 'error');
    quitarParametros();
    return;
  }
  mostrarAvisoGlobal('Confirmando tu nuevo correo electrónico...', 'info');
  try {
    const respuesta = await solicitarAPI('perfil/correo/confirmar', { token: tokenLimpio }, 'POST');
    if (respuesta.csrfToken) csrfToken = respuesta.csrfToken;
    const mensaje = respuesta.mensaje || `Tu correo de acceso se actualizó correctamente a ${respuesta.email || ''}.`;
    if (respuesta.perfil) {
      aplicarPerfilAUsuario(respuesta.perfil);
      poblarFormularioPerfil();
      actualizarPanelCuenta();
      precargarDatosPedido();
    } else if (usuarioActivo?.rol === 'CLIENTE' && respuesta.email && usuarioActivo.email === respuesta.email) {
      usuarioActivo.email = respuesta.email;
      poblarFormularioPerfil();
      actualizarPanelCuenta();
    }
    quitarParametros();
    mostrarAvisoGlobal(mensaje, 'ok');
    if (!usuarioActivo && document.getElementById('pantalla-login')) {
      mostrarLogin();
      const usuarioInput = document.getElementById('adm-usuario');
      if (usuarioInput && respuesta.email) usuarioInput.value = respuesta.email;
      const passwordInput = document.getElementById('adm-password');
      if (passwordInput) passwordInput.focus();
      const hint = document.getElementById('login-hint');
      if (hint) hint.textContent = mensaje;
    } else {
      toast(mensaje);
    }
  } catch (error) {
    quitarParametros();
    mostrarAvisoGlobal(error.message || 'No se pudo confirmar el cambio de correo.', 'error');
  }
}

async function cambiarPasswordCliente(event) {
  event.preventDefault();
  if (!apiConectada || usuarioActivo?.rol !== 'CLIENTE') {
    mostrarEstadoPerfil('Inicia sesión con una cuenta de cliente para cambiar tu contraseña.', true);
    return;
  }
  const formulario = event.currentTarget;
  const actual = document.getElementById('perfil-password-actual').value;
  const nueva = document.getElementById('perfil-password-nueva').value;
  const confirmar = document.getElementById('perfil-password-confirmar').value;
  if (nueva !== confirmar) {
    mostrarEstadoPerfil('La confirmación no coincide con la nueva contraseña.', true);
    return;
  }
  const boton = formulario.querySelector('button[type="submit"]');
  if (boton) boton.disabled = true;
  try {
    const respuesta = await solicitarAPI('password', { actual, nueva }, 'PATCH');
    if (!respuesta.ok) throw new Error('La API no confirmó el cambio de contraseña.');
    if (respuesta.csrfToken) csrfToken = respuesta.csrfToken;
    formulario.reset();
    mostrarEstadoPerfil('Contraseña actualizada.');
  } catch (error) {
    mostrarEstadoPerfil(error.message, true);
  } finally {
    if (boton) boton.disabled = false;
  }
}

async function cambiarPasswordAdmin(event) {
  event.preventDefault();
  const formulario = event.currentTarget;
  const estado = formulario.querySelector('[data-settings-feedback]');
  const boton = formulario.querySelector('button[type="submit"]');
  const mostrarEstado = (mensaje, error = false) => {
    if (!estado) return;
    estado.textContent = mensaje;
    estado.classList.toggle('settings-feedback-error', Boolean(error));
    estado.classList.toggle('settings-feedback-success', Boolean(mensaje) && !error);
  };
  if (!apiConectada || usuarioActivo?.rol !== 'ADMIN') {
    mostrarEstado('Inicia sesión como administrador para cambiar la contraseña.', true);
    return;
  }
  const actual = formulario.elements.namedItem('actual').value;
  const nueva = formulario.elements.namedItem('nueva').value;
  const confirmar = formulario.elements.namedItem('confirmar').value;
  if (nueva !== confirmar) {
    mostrarEstado('La confirmación no coincide con la nueva contraseña.', true);
    return;
  }
  if (nueva.length < 8 || nueva.length > 200) {
    mostrarEstado('La nueva contraseña debe tener entre 8 y 200 caracteres.', true);
    return;
  }
  if (boton) boton.disabled = true;
  mostrarEstado('Actualizando contraseña…');
  try {
    const respuesta = await solicitarAPI('password', { actual, nueva }, 'PATCH');
    if (!respuesta.ok) throw new Error('La API no confirmó el cambio de contraseña.');
    if (respuesta.csrfToken) csrfToken = respuesta.csrfToken;
    formulario.reset();
    mostrarEstado('Contraseña actualizada.');
  } catch (error) {
    mostrarEstado(error.message || 'No se pudo actualizar la contraseña.', true);
  } finally {
    if (boton) boton.disabled = false;
  }
}

async function renderMisPedidos() {
  const contenedor = document.getElementById('cli-mis-pedidos');
  if (!contenedor) return;
  if (usuarioActivo?.rol !== 'CLIENTE') {
    contenedor.innerHTML = usuarioActivo
      ? '<p>El historial de pedidos está disponible únicamente para cuentas de cliente.</p>'
      : '<p>Inicia sesión con una cuenta de cliente para consultar tus pedidos.</p><a class="btn btn-primary" href="index.html?login=1">Iniciar sesión</a>';
    return;
  }
  if (!apiConectada) {
    contenedor.textContent = 'El historial de pedidos no está disponible en modo de demostración.';
    return;
  }
  contenedor.textContent = 'Cargando tus pedidos...';
  try {
    const respuesta = await solicitarAPI('mis-pedidos');
    DB.pedidos = Array.isArray(respuesta.pedidos) ? respuesta.pedidos : [];
    if (!DB.pedidos.length) {
      contenedor.innerHTML = '<p>Aún no tienes pedidos registrados.</p>';
      return;
    }
    contenedor.innerHTML = DB.pedidos.map(pedido => {
      const estado = String(pedido.estado || 'PENDIENTE').toUpperCase();
      const claseEstado = estado === 'CANCELADO' ? 'pill-red' : (estado === 'ENTREGADO' || estado === 'FACTURADO' ? 'pill-ok' : 'pill-warn');
      const pagoEstado = String(pedido.pagoEstado || '').toUpperCase();
      const pillPago = pagoEstado
        ? ` · <strong>Pago:</strong> <span class="pill ${claseEstadoPago(pagoEstado)}">${escaparHTML(etiquetaEstadoPago(pagoEstado))}</span>`
        : '';
      const puedePagar = estado === 'PENDIENTE' && apiConectada && esMetodoPagoEnLinea(pedido.metodoPago)
        && !['PAGADO', 'REEMBOLSO_PENDIENTE'].includes(pagoEstado);
      const partidas = Array.isArray(pedido.items) ? pedido.items : [];
      const detalle = partidas.length
        ? `<details class="order-lines"><summary>Ver ${partidas.length} ${partidas.length === 1 ? 'partida' : 'partidas'}</summary><ul>${partidas.map(item => `<li>${escaparHTML(item.nombre || item.id)} × ${Number(item.cantidad || 0)} · ${formatearMonedaFactura(item.importe)}</li>`).join('')}</ul></details>`
        : '<span>Sin partidas</span>';
      return `<article class="invoice-result-card">
        <div class="invoice-result-heading"><strong>${escaparHTML(pedido.id)}</strong><span>${escaparHTML(pedido.fecha)}</span></div>
        <p><strong>Estado:</strong> <span class="pill ${claseEstado}">${escaparHTML(ETIQUETAS_ESTADO_PEDIDO[estado] || estado)}</span>${pillPago}</p>
        <p><strong>Entrega:</strong> ${escaparHTML(pedido.fechaEntrega || 'Por confirmar')} · <strong>Pago:</strong> ${escaparHTML(pedido.metodoPago || 'Por confirmar')}</p>
        ${detalle}
        <p><strong>Total:</strong> ${formatearMonedaFactura(pedido.total)}</p>
        ${puedePagar ? `<p><button class="btn btn-primary btn-sm" type="button" onclick="pagarPedidoDesdeMisPedidos('${escaparHTML(pedido.id)}', this)">Pagar en línea</button></p>` : ''}
      </article>`;
    }).join('');
  } catch (error) {
    contenedor.innerHTML = `<p role="alert">No se pudo cargar el historial: ${escaparHTML(error.message)}</p>`;
  }
}

async function restaurarSesion() {
  if (!apiConectada) return;
  try {
    const respuesta = await solicitarAPI('session');
    if (respuesta.csrfToken) csrfToken = respuesta.csrfToken;
    if (!aplicarDatosSesion(respuesta)) return;
  } catch (error) {
    console.warn('No se pudo recuperar la sesión Capri:', error.message);
    return;
  }
  actualizarPanelCuenta();
  precargarDatosPedido();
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
  if (!open) cerrarConfiguraciones();
  panel.classList.toggle('hidden', !open);
  button?.setAttribute('aria-expanded', String(open));
}

function abrirConfiguraciones() {
  if (document.getElementById('dashboard-session-menu')) {
    document.querySelector('.dashboard-settings-panel')?.classList.remove('hidden');
    document.querySelector('.dashboard-menu-items')?.classList.add('hidden');
    const menu = document.getElementById('dashboard-session-menu');
    const button = document.getElementById('dashboard-menu-toggle');
    document.getElementById('dashboard-settings-toggle')?.setAttribute('aria-expanded', 'true');
    menu?.classList.remove('hidden');
    button?.setAttribute('aria-expanded', 'true');
    posicionarMenuDashboard();
    return;
  }
  document.querySelector('.account-links')?.classList.add('hidden');
  document.querySelector('.account-settings')?.classList.remove('hidden');
  document.getElementById('account-settings-toggle')?.setAttribute('aria-expanded', 'true');
}

function cerrarConfiguraciones() {
  document.querySelector('.account-settings')?.classList.add('hidden');
  document.querySelector('.account-links')?.classList.remove('hidden');
  document.getElementById('account-settings-toggle')?.setAttribute('aria-expanded', 'false');
  document.getElementById('dashboard-settings-toggle')?.setAttribute('aria-expanded', 'false');
  const dashboardSettings = document.querySelector('.dashboard-settings-panel');
  if (dashboardSettings) {
    dashboardSettings.classList.add('hidden');
    document.querySelector('.dashboard-menu-items')?.classList.remove('hidden');
    const menu = document.getElementById('dashboard-session-menu');
    const button = document.getElementById('dashboard-menu-toggle');
    menu?.classList.remove('hidden');
    button?.setAttribute('aria-expanded', 'true');
    posicionarMenuDashboard();
  }
}

function posicionarMenuDashboard() {
  const menu = document.getElementById('dashboard-session-menu');
  const button = document.getElementById('dashboard-menu-toggle');
  if (!menu || !button || menu.classList.contains('hidden')) return;
  const rect = button.getBoundingClientRect();
  const ancho = Math.min(280, window.innerWidth - 24);
  const left = Math.min(Math.max(12, rect.right - ancho), window.innerWidth - ancho - 12);
  menu.style.width = `${ancho}px`;
  menu.style.left = `${left}px`;
  menu.style.top = `${Math.max(12, Math.min(rect.bottom + 8, window.innerHeight - menu.offsetHeight - 12))}px`;
}

function toggleDashboardMenu(forceOpen) {
  const menu = document.getElementById('dashboard-session-menu');
  const button = document.getElementById('dashboard-menu-toggle');
  if (!menu) return;
  const settings = menu.querySelector('.dashboard-settings-panel');
  const open = typeof forceOpen === 'boolean' ? forceOpen : menu.classList.contains('hidden');
  if (settings && !settings.classList.contains('hidden') && !open) {
    settings.classList.add('hidden');
    menu.querySelector('.dashboard-menu-items')?.classList.remove('hidden');
    document.getElementById('dashboard-settings-toggle')?.setAttribute('aria-expanded', 'false');
  }
  menu.classList.toggle('hidden', !open);
  button?.setAttribute('aria-expanded', String(open));
  button?.setAttribute('aria-label', open ? 'Cerrar menú de sesión' : 'Abrir menú de sesión');
  if (open) posicionarMenuDashboard();
}

function manejarTeclaConfiguracion(event) {
  if (event.key !== 'Escape' || document.body.classList.contains('login-modal-open')) return;
  const dashboardSettings = document.querySelector('.dashboard-settings-panel');
  if (dashboardSettings && !dashboardSettings.classList.contains('hidden')) {
    cerrarConfiguraciones();
    document.getElementById('dashboard-settings-toggle')?.focus();
    return;
  }
  const dashboardMenu = document.getElementById('dashboard-session-menu');
  if (dashboardMenu && !dashboardMenu.classList.contains('hidden')) {
    toggleDashboardMenu(false);
    document.getElementById('dashboard-menu-toggle')?.focus();
    return;
  }
  const accountPanel = document.getElementById('account-panel');
  if (accountPanel && !accountPanel.classList.contains('hidden')) {
    toggleAccountPanel(false);
    document.getElementById('btn-cuenta')?.focus();
  }
}

document.addEventListener('keydown', manejarTeclaConfiguracion);

document.addEventListener('click', event => {
  const menu = document.getElementById('dashboard-session-menu');
  const button = document.getElementById('dashboard-menu-toggle');
  if (!menu || menu.classList.contains('hidden')) return;
  if (menu.contains(event.target) || button?.contains(event.target)) return;
  toggleDashboardMenu(false);
});
window.addEventListener('resize', posicionarMenuDashboard);
window.addEventListener('scroll', posicionarMenuDashboard, true);

async function subirFotoPerfil(archivo) {
  const ejecutar = async () => {
    if (!csrfToken) await obtenerCsrfToken();
    const datos = new FormData();
    datos.append('foto', archivo);
    const response = await fetch(`${API_URL}?ruta=perfil/foto`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-CSRF-Token': csrfToken || '' },
      body: datos
    });
    const texto = await response.text();
    let resultado;
    try {
      resultado = texto ? JSON.parse(texto) : {};
    } catch (_) {
      throw new Error('La API devolvió una respuesta no válida.');
    }
    if (!resultado || typeof resultado !== 'object' || Array.isArray(resultado)) {
      throw new Error('La API devolvió una respuesta no válida.');
    }
    return { response, resultado };
  };
  let salida = await ejecutar();
  if (salida.response.status === 419) {
    await obtenerCsrfToken(true);
    salida = await ejecutar();
  }
  if (!salida.response.ok) {
    const error = new Error(salida.resultado.error || 'No se pudo actualizar la foto de perfil.');
    error.status = salida.response.status;
    throw error;
  }
  return salida.resultado;
}

async function actualizarFotoPerfil(event) {
  const input = event.target;
  const file = input.files?.[0];
  if (!file) return;
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 3 * 1024 * 1024) {
    toast('Elige una foto JPG, PNG o WebP de máximo 3 MB.');
    input.value = '';
    return;
  }
  if (!apiConectada || !usuarioActivo) {
    toast('Inicia sesión para actualizar tu foto de perfil.');
    input.value = '';
    return;
  }
  input.disabled = true;
  try {
    toast('Subiendo foto de perfil...');
    const respuesta = await subirFotoPerfil(file);
    const rutaFoto = respuesta.foto || respuesta.perfil?.foto || '';
    if (respuesta.perfil) aplicarPerfilAUsuario(respuesta.perfil);
    else if (rutaFoto) usuarioActivo.foto = urlFotoPerfil(rutaFoto);
    renderResumenPerfil();
    actualizarPanelCuenta();
    toast('Foto de perfil actualizada.');
  } catch (error) {
    toast(error.message || 'No se pudo actualizar la foto de perfil.');
  } finally {
    input.disabled = false;
    input.value = '';
  }
}

function aplicarTema(tema) {
  const claro = tema === 'light';
  document.body.classList.toggle('light-mode', claro);
  document.querySelectorAll('[data-logo-light][data-logo-dark]').forEach(logo => {
    const rutaLogo = claro ? logo.dataset.logoLight : logo.dataset.logoDark;
    if (rutaLogo && logo.getAttribute('src') !== rutaLogo) logo.setAttribute('src', rutaLogo);
  });
  document.querySelectorAll('#theme-toggle, #mobile-theme-toggle').forEach(button => {
    button.textContent = claro ? '☀' : '☾';
    button.setAttribute('aria-label', claro ? 'Activar modo oscuro' : 'Activar modo claro');
    button.setAttribute('aria-pressed', String(claro));
  });
  document.querySelectorAll('#dashboard-theme-toggle, #account-theme-toggle').forEach(button => {
    const icon = button.querySelector('span:first-child');
    const label = button.querySelector('.dashboard-theme-label, .settings-theme-label');
    if (icon) icon.textContent = claro ? '☀' : '☾';
    if (label) label.textContent = claro ? 'Activar modo oscuro' : 'Activar modo claro';
    button.setAttribute('aria-pressed', String(claro));
  });
}

function toggleTheme() {
  const tema = document.body.classList.contains('light-mode') ? 'dark' : 'light';
  localStorage.setItem('capri-theme', tema);
  aplicarTema(tema);
}

function mostrarLogin() {
  const pantalla = document.getElementById('pantalla-login');
  if (!pantalla) return;
  if (pantalla.classList.contains('hidden')) focoAnteriorLogin = document.activeElement;
  pantalla.classList.remove('hidden');
  pantalla.setAttribute('aria-hidden', 'false');
  document.body.classList.add('login-modal-open');
  cambiarPestanaLogin('login');
  document.getElementById('adm-usuario').focus();
}

function cerrarLogin() {
  const pantalla = document.getElementById('pantalla-login');
  if (!pantalla || pantalla.classList.contains('hidden')) return;
  pantalla.classList.add('hidden');
  pantalla.setAttribute('aria-hidden', 'true');
  document.body.classList.remove('login-modal-open');
  const password = document.getElementById('adm-password');
  if (password) {
    password.value = '';
    const controlVisibilidad = document.getElementById('adm-password-toggle');
    if (controlVisibilidad) actualizarVisibilidadContrasena(password, controlVisibilidad, false);
  }
  if (focoAnteriorLogin instanceof HTMLElement && focoAnteriorLogin.isConnected) focoAnteriorLogin.focus();
  focoAnteriorLogin = null;
}

function cerrarLoginSiFondo(event) {
  if (event.target.id === 'pantalla-login') cerrarLogin();
}

function manejarTeclaLogin(event) {
  const pantalla = document.getElementById('pantalla-login');
  if (!pantalla || pantalla.classList.contains('hidden')) return;
  if (event.key === 'Escape') {
    event.preventDefault();
    cerrarLogin();
    return;
  }
  if (event.key !== 'Tab') return;

  const dialogo = pantalla.querySelector('[role="dialog"]');
  const elementosEnfocables = Array.from(dialogo.querySelectorAll(
    'button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), a[href], [tabindex]:not([tabindex="-1"])'
  )).filter(elemento => elemento.getClientRects().length > 0);
  if (!elementosEnfocables.length) {
    event.preventDefault();
    return;
  }

  const primero = elementosEnfocables[0];
  const ultimo = elementosEnfocables[elementosEnfocables.length - 1];
  const actual = document.activeElement;
  if (!dialogo.contains(actual)) {
    event.preventDefault();
    (event.shiftKey ? ultimo : primero).focus();
  } else if (event.shiftKey && actual === primero) {
    event.preventDefault();
    ultimo.focus();
  } else if (!event.shiftKey && actual === ultimo) {
    event.preventDefault();
    primero.focus();
  }
}

document.addEventListener('keydown', manejarTeclaLogin);

function actualizarVisibilidadContrasena(input, boton, visible) {
  input.type = visible ? 'text' : 'password';
  boton.setAttribute('aria-pressed', String(visible));
  boton.setAttribute('aria-label', `${visible ? 'Ocultar' : 'Mostrar'} contraseña`);
  const texto = boton.querySelector('.password-toggle-text');
  if (texto) texto.textContent = visible ? 'Ocultar' : 'Mostrar';
}

function alternarVisibilidadContrasena(inputId, boton) {
  const input = document.getElementById(inputId);
  if (!input || !boton) return;
  actualizarVisibilidadContrasena(input, boton, input.type === 'password');
}

function actualizarRequisitosPasswordRegistro() {
  const input = document.getElementById('reg-password');
  const requisitos = document.getElementById('reg-password-requirements');
  if (!input || !requisitos) return;
  const password = input.value;
  requisitos.classList.toggle('hidden', password.length === 0);
  const validaciones = {
    length: password.length >= 8,
    uppercase: /[A-ZÁÉÍÓÚÜÑ]/.test(password),
    number: /[0-9]/.test(password)
  };
  requisitos.querySelectorAll('[data-password-rule]').forEach(regla => {
    regla.classList.toggle('is-valid', Boolean(validaciones[regla.dataset.passwordRule]));
  });
}

function validarConfirmacionPasswordRegistro() {
  const password = document.getElementById('reg-password');
  const confirmacion = document.getElementById('reg-password-confirm');
  const mensaje = document.getElementById('reg-password-confirm-hint');
  if (!password || !confirmacion) return false;
  const tieneValor = confirmacion.value.length > 0;
  const coincide = confirmacion.value === password.value;
  const textoError = tieneValor && !coincide ? 'Las contraseñas no coinciden.' : '';
  confirmacion.setCustomValidity(textoError);
  if (mensaje) {
    mensaje.textContent = textoError;
    mensaje.classList.toggle('hidden', !textoError);
  }
  return coincide;
}

function mostrarEstadoLogin(mensaje, esError = false) {
  const estado = document.getElementById('login-hint');
  if (!estado) return;
  estado.textContent = mensaje;
  estado.classList.toggle('is-error', esError);
}

function mostrarPanelLogin(panel) {
  const paneles = { login: 'panel-login', registro: 'panel-registro', recuperar: 'panel-recuperar', restablecer: 'panel-restablecer' };
  Object.entries(paneles).forEach(([clave, id]) => {
    document.getElementById(id)?.classList.toggle('hidden', clave !== panel);
  });
  const esLogin = panel === 'login';
  const esRegistro = panel === 'registro';
  document.querySelector('#pantalla-login .login-tabs')?.classList.toggle('hidden', !esLogin && !esRegistro);
  document.getElementById('tab-login')?.classList.toggle('active', esLogin);
  document.getElementById('tab-registro')?.classList.toggle('active', esRegistro);
  document.getElementById('tab-login')?.setAttribute('aria-selected', String(esLogin));
  document.getElementById('tab-registro')?.setAttribute('aria-selected', String(esRegistro));
  const titulos = {
    login: ['Bienvenido de nuevo', 'Ingresa con tu usuario y contraseña para continuar.'],
    registro: ['Crea tu cuenta', 'Registra tus datos para realizar tus pedidos en Capri.'],
    recuperar: ['Recupera tu contraseña', 'Escribe el correo de tu cuenta Capri y te enviaremos un enlace para crear una nueva contraseña.'],
    restablecer: ['Crea una nueva contraseña', 'Escribe la nueva contraseña de tu cuenta Capri. El enlace solo puede usarse una vez.']
  };
  const [titulo, descripcion] = titulos[panel] || titulos.login;
  document.getElementById('login-titulo').textContent = titulo;
  document.getElementById('login-descripcion').textContent = descripcion;
  document.querySelector('#pantalla-login [role="dialog"]')
    ?.setAttribute('aria-labelledby', 'login-titulo');
  if (esLogin) {
    const estado = document.getElementById('login-hint');
    if (estado?.classList.contains('is-error')) {
      mostrarEstadoLogin('Inicia sesión con las credenciales configuradas para tu cuenta Capri.');
    }
  }
  if (esRegistro) prepararCaptchaRegistro();
}

function cambiarPestanaLogin(pestana) {
  mostrarPanelLogin(pestana === 'registro' ? 'registro' : 'login');
}

function mostrarRecuperarPassword() {
  mostrarPanelLogin('recuperar');
  const estado = document.getElementById('recuperar-status');
  if (estado) estado.textContent = 'Te enviaremos un enlace si el correo está registrado.';
  document.querySelector('#panel-recuperar form')?.reset();
  document.getElementById('recup-email')?.focus();
}

function volverALogin() {
  cambiarPestanaLogin('login');
  document.getElementById('adm-usuario')?.focus();
}

function mostrarRestablecerPassword(token) {
  const limpio = /^[a-f0-9]{64}$/i.test(String(token || '')) ? String(token).toLowerCase() : '';
  mostrarPanelLogin('restablecer');
  const form = document.querySelector('#panel-restablecer form');
  if (form) form.reset();
  const input = document.getElementById('reset-token');
  if (input) input.value = limpio;
  const estado = document.getElementById('restablecer-status');
  if (estado) {
    estado.textContent = limpio
      ? 'El enlace vence 30 minutos después de solicitarlo y solo puede usarse una vez.'
      : 'El enlace de recuperación no es válido. Solicita uno nuevo.';
  }
  document.getElementById('reset-password')?.focus();
}

async function prepararCaptchaRegistro() {
  const contenedor = document.getElementById('reg-captcha');
  const estado = document.getElementById('reg-captcha-status');
  const boton = document.getElementById('reg-submit');
  if (!contenedor || !estado || !boton) return;
  captchaRegistroOpcional = false;
  const etiquetaCaptcha = contenedor.previousElementSibling;
  etiquetaCaptcha?.classList.remove('hidden');
  contenedor.classList.remove('hidden');
  if (!apiConectada) {
    estado.textContent = 'Conecta la API Capri para cargar la verificación de seguridad.';
    boton.disabled = true;
    return;
  }
  if (captchaRegistroWidget !== null || preparandoCaptchaRegistro) return;

  preparandoCaptchaRegistro = true;
  estado.textContent = 'Preparando verificación de seguridad…';
  try {
    const configuracion = await solicitarAPI('registro/config');
    captchaRegistroOpcional = configuracion.captcha?.localSinCaptcha === true;
    if (captchaRegistroOpcional) {
      contenedor.replaceChildren();
      etiquetaCaptcha?.classList.add('hidden');
      contenedor.classList.add('hidden');
      estado.textContent = 'CAPTCHA omitido únicamente en esta instalación local.';
      boton.disabled = false;
      return;
    }
    if (!configuracion.captcha?.habilitado || !configuracion.captcha.siteKey) {
      estado.textContent = 'Google reCAPTCHA no está configurado. El registro solo está habilitado en localhost.';
      boton.disabled = true;
      return;
    }
    if (!window.grecaptcha) {
      if (!promesaCargaRecaptcha) {
        promesaCargaRecaptcha = new Promise((resolve, reject) => {
          const script = document.createElement('script');
          script.src = 'https://www.google.com/recaptcha/api.js?render=explicit';
          script.async = true;
          script.defer = true;
          script.onload = resolve;
          script.onerror = () => reject(new Error('No se pudo cargar Google reCAPTCHA.'));
          document.head.appendChild(script);
        });
      }
      await promesaCargaRecaptcha;
    }
    captchaRegistroWidget = window.grecaptcha.render(contenedor, {
      sitekey: configuracion.captcha.siteKey,
      callback: token => {
        captchaRegistroToken = token;
        boton.disabled = false;
        estado.textContent = 'Verificación completada.';
      },
      'expired-callback': () => {
        captchaRegistroToken = '';
        boton.disabled = true;
        estado.textContent = 'La verificación venció. Complétala de nuevo.';
      },
      'error-callback': () => {
        captchaRegistroToken = '';
        boton.disabled = true;
        estado.textContent = 'No se pudo completar reCAPTCHA. Revisa tu conexión e inténtalo de nuevo.';
      }
    });
    estado.textContent = 'Completa la verificación para continuar.';
    boton.disabled = true;
  } catch (error) {
    promesaCargaRecaptcha = null;
    estado.textContent = error.message || 'No se pudo preparar la verificación de seguridad.';
    boton.disabled = true;
  } finally {
    preparandoCaptchaRegistro = false;
  }
}

function reiniciarCaptchaRegistro() {
  captchaRegistroToken = '';
  if (captchaRegistroWidget !== null && window.grecaptcha) {
    window.grecaptcha.reset(captchaRegistroWidget);
  }
  const boton = document.getElementById('reg-submit');
  if (boton) boton.disabled = !captchaRegistroOpcional;
}

async function solicitarRecuperacionPassword(event) {
  event.preventDefault();
  if (!apiConectada) {
    toast('Sin conexión con MariaDB no es posible recuperar la contraseña.');
    return;
  }
  const email = document.getElementById('recup-email').value.trim().toLowerCase();
  const estado = document.getElementById('recuperar-status');
  const boton = event.target.querySelector('button[type="submit"]');
  if (boton) boton.disabled = true;
  try {
    const respuesta = await solicitarAPI('password/recuperar', { correo: email }, 'POST');
    if (estado) estado.textContent = respuesta.mensaje || 'Si el correo está registrado, recibirás un enlace para restablecer tu contraseña.';
    event.target.reset();
  } catch (error) {
    if (estado) estado.textContent = error.message;
  } finally {
    if (boton) boton.disabled = false;
  }
}

async function restablecerPassword(event) {
  event.preventDefault();
  if (!apiConectada) {
    toast('Sin conexión con MariaDB no es posible actualizar la contraseña.');
    return;
  }
  const token = document.getElementById('reset-token')?.value || '';
  const password = document.getElementById('reset-password').value;
  const confirmacion = document.getElementById('reset-password-confirm').value;
  const estado = document.getElementById('restablecer-status');
  if (password !== confirmacion) {
    if (estado) estado.textContent = 'Las contraseñas no coinciden.';
    return;
  }
  const boton = event.target.querySelector('button[type="submit"]');
  if (boton) boton.disabled = true;
  try {
    const respuesta = await solicitarAPI('password/restablecer', { token, password }, 'POST');
    if (estado) estado.textContent = respuesta.mensaje || 'Tu contraseña se actualizó correctamente. Ya puedes iniciar sesión.';
    event.target.reset();
    const input = document.getElementById('reset-token');
    if (input) input.value = '';
    toast('Contraseña actualizada. Inicia sesión con tu nueva contraseña.');
  } catch (error) {
    if (estado) estado.textContent = error.message;
  } finally {
    if (boton) boton.disabled = false;
  }
}

async function registrarCliente(event) {
  event.preventDefault();
  const formulario = event.currentTarget;
  const estado = document.getElementById('registro-status');
  const boton = formulario.querySelector('button[type="submit"]');
  if (!apiConectada) {
    if (estado) {
      estado.textContent = 'Sin conexión con MariaDB no es posible crear cuentas.';
      estado.classList.remove('hidden');
    }
    return;
  }
  const nombre = document.getElementById('reg-nombre').value.trim();
  const apellido = document.getElementById('reg-apellido').value.trim();
  const email = document.getElementById('reg-email').value.trim().toLowerCase();
  const password = document.getElementById('reg-password').value;
  const confirmacion = document.getElementById('reg-password-confirm').value;
  const emailInput = document.getElementById('reg-email');
  const confirmacionInput = document.getElementById('reg-password-confirm');
  if (!emailInput.checkValidity()) {
    emailInput.reportValidity();
    return;
  }
  if (password !== confirmacion) {
    validarConfirmacionPasswordRegistro();
    confirmacionInput.reportValidity();
    return;
  }
  if (password.length < 8 || password.length > 200 || !/[A-ZÁÉÍÓÚÜÑ]/.test(password) || !/[0-9]/.test(password)) {
    if (estado) {
      estado.textContent = 'La contraseña debe tener entre 8 y 200 caracteres, incluir una mayúscula y un número.';
      estado.classList.remove('hidden');
    }
    return;
  }
  if (!captchaRegistroOpcional && !captchaRegistroToken) {
    if (estado) {
      estado.textContent = 'Completa reCAPTCHA antes de crear tu cuenta.';
      estado.classList.remove('hidden');
    }
    return;
  }
  correoRegistroPendiente = email;
  if (boton) boton.disabled = true;
  const botonReenvio = document.getElementById('reg-resend');
  if (botonReenvio) botonReenvio.classList.add('hidden');
  try {
    const respuesta = await solicitarAPI('clientes', {
      nombre, apellido, email, password, confirmacion, captchaToken: captchaRegistroToken
    }, 'POST');
    formulario.reset();
    actualizarRequisitosPasswordRegistro();
    validarConfirmacionPasswordRegistro();
    document.getElementById('reg-email').value = email;
    if (estado) {
      estado.textContent = respuesta.mensaje || 'Cuenta creada. Revisa tu correo para activarla antes de iniciar sesión.';
      estado.classList.remove('hidden');
    }
    if (botonReenvio) botonReenvio.classList.remove('hidden');
  } catch (error) {
    if (estado) {
      estado.textContent = error.message;
      estado.classList.remove('hidden');
    }
    if (botonReenvio && (error.status === 409 || error.details?.verificationPending === true)) {
      botonReenvio.classList.remove('hidden');
    }
  } finally {
    reiniciarCaptchaRegistro();
  }
}

async function reenviarVerificacionRegistro() {
  const email = (document.getElementById('reg-email')?.value || correoRegistroPendiente).trim().toLowerCase();
  const estado = document.getElementById('registro-status');
  const boton = document.getElementById('reg-resend');
  if (!apiConectada) {
    if (estado) {
      estado.textContent = 'Conecta la API Capri para reenviar el correo.';
      estado.classList.remove('hidden');
    }
    return;
  }
  const emailInput = document.getElementById('reg-email');
  if (!email || !emailInput.checkValidity()) {
    if (estado) {
      estado.textContent = !email ? 'Escribe el correo de la cuenta.' : 'Escribe un correo electrónico válido.';
      estado.classList.remove('hidden');
    }
    return;
  }
  if (!captchaRegistroOpcional && !captchaRegistroToken) {
    if (estado) {
      estado.textContent = 'Completa reCAPTCHA antes de reenviar.';
      estado.classList.remove('hidden');
    }
    return;
  }
  if (boton) boton.disabled = true;
  try {
    const respuesta = await solicitarAPI('email/verificacion/reenviar', {
      email, captchaToken: captchaRegistroToken
    }, 'POST');
    if (estado) {
      estado.textContent = respuesta.mensaje || 'Si la cuenta necesita verificación, enviaremos un nuevo enlace.';
      estado.classList.remove('hidden');
    }
  } catch (error) {
    if (estado) {
      estado.textContent = error.message;
      estado.classList.remove('hidden');
    }
  } finally {
    reiniciarCaptchaRegistro();
    if (boton) boton.disabled = false;
  }
}

async function procesarVerificacionEmail(token) {
  mostrarLogin();
  const estado = document.getElementById('login-hint');
  if (estado) estado.textContent = 'Verificando tu correo…';
  try {
    const respuesta = await solicitarAPI('email/verificar', { token }, 'POST');
    if (estado) estado.textContent = respuesta.mensaje || 'Correo verificado. Ya puedes iniciar sesión.';
  } catch (error) {
    if (estado) estado.textContent = error.details?.mensaje || error.message;
  }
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
  if (!/^\d{10,15}$/.test(WHATSAPP_NUMBER)) {
    if (estado) estado.textContent = 'No se pudo abrir WhatsApp porque el número de contacto no está configurado correctamente.';
    return;
  }
  const form = new FormData(event.currentTarget);
  const cuerpo = [
    'Solicitud de refacción Capri',
    `Nombre: ${String(form.get('nombre') || '').trim()}`,
    `Teléfono: ${String(form.get('telefono') || '').trim()}`,
    `Pieza solicitada: ${String(form.get('pieza') || '').trim()}`,
    `Número de serie del auto (VIN): ${String(form.get('serie') || '').trim()}`,
    '',
    `Mensaje: ${String(form.get('mensaje') || '').trim()}`
  ].join('\n');
  if (estado) estado.textContent = 'Abriendo WhatsApp con tu mensaje listo para enviar...';
  window.location.assign(`https://wa.me/${WHATSAPP_NUMBER}?text=${encodeURIComponent(cuerpo)}`);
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
  const usuarioInput = document.getElementById('adm-usuario');
  const passwordInput = document.getElementById('adm-password');
  const boton = document.querySelector('#panel-login button[type="submit"]');
  const u = usuarioInput.value.trim();
  const p = passwordInput.value;
  if (!apiConectada) {
    mostrarEstadoLogin('Sin conexión con MariaDB: el inicio de sesión no está disponible.', true);
    return;
  }
  if (u.includes('@') && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(u)) {
    mostrarEstadoLogin('Escribe un correo electrónico válido o el nombre de usuario configurado.', true);
    usuarioInput.focus();
    return;
  }
  if (!u || u.length > 100 || !p || p.length > 200) {
    mostrarEstadoLogin('Revisa el usuario y la contraseña e inténtalo de nuevo.', true);
    return;
  }
  let sesion;
  if (boton) boton.disabled = true;
  mostrarEstadoLogin('Validando tus credenciales…');
  try {
    sesion = await solicitarAPI('login', { usuario: u, password: p }, 'POST');
    aplicarDatosSesion(sesion);
  } catch (error) {
    mostrarEstadoLogin(error.message || 'No se pudo iniciar sesión. Inténtalo de nuevo.', true);
    if (boton) boton.disabled = false;
    return;
  }
  if (boton) boton.disabled = false;
  if (sesion.rol === 'CLIENTE') {
    cerrarLogin();
    actualizarPanelCuenta();
    precargarDatosPedido();
    await cargarPerfilCliente();
    await cargarColeccionesAPI();
    refrescarTodo();
    const destino = new URLSearchParams(window.location.search).get('pedidos') === '1' ? 'cli-pedidos' : 'cli-inicio';
    irCliente(destino);
    toast('Bienvenido, ' + usuarioActivo.nombre + '.');
    return;
  }
  adminAutenticado = true;
  cerrarLogin();
  actualizarPanelCuenta();
  window.location.href = 'dashboard.php';
}

async function cerrarSesionAdmin() {
  if (apiConectada) {
    try {
      await solicitarAPI('logout', {}, 'POST');
    } catch (error) {
      toast(`No se pudo cerrar la sesión en el servidor: ${error.message}`);
      return;
    }
  }
  csrfToken = null;
  toggleAccountPanel(false);
  cerrarConfiguraciones();
  usuarioActivo = null;
  adminAutenticado = false;
  DB.pedidos = [];
  DB.facturas = [];
  DB.ordenesCompra = [];
  DB.productos = DB.productos.filter(producto => producto.disponible !== false).map(producto => {
    const { costo, stockMin, proveedorId, ...datosPublicos } = producto;
    return datosPublicos;
  });
  DB.proveedores = [];
  ['perfil-nombre', 'perfil-email', 'perfil-telefono', 'perfil-direccion', 'perfil-rfc',
    'perfil-fiscal-razon', 'perfil-fiscal-cp', 'perfil-fiscal-correo', 'perfil-fiscal-calle', 'perfil-fiscal-colonia',
    'perfil-nuevo-correo', 'perfil-password-actual', 'perfil-password-nueva', 'perfil-password-confirmar',
    'cli-nombre', 'cli-correo', 'cli-telefono', 'cli-direccion', 'cli-rfc'].forEach(id => {
    const campo = document.getElementById(id);
    if (campo) campo.value = '';
  });
  const regimenPerfil = document.getElementById('perfil-fiscal-regimen');
  if (regimenPerfil) regimenPerfil.value = '';
  limpiarPerfilUI();
  localStorage.removeItem('capri-session');
  const esDashboard = document.body.classList.contains('dashboard-page');
  if (apiConectada && !esDashboard) {
    try {
      await cargarDatosMariaDB();
    } catch (error) {
      toast(`Sesión cerrada, pero no se pudo actualizar el catálogo: ${error.message}`);
    }
  }
  actualizarPanelCuenta();
  if (esDashboard) { window.location.href = 'index.html'; return; }
  if (document.getElementById('win-cli-inicio')) {
    refrescarTodo();
    irCliente('cli-inicio');
  } else {
    actualizarCarritoUI();
  }
  toast('Sesión cerrada');
}

function irAdmin(winId) {
  if (!adminAutenticado) { mostrarLogin(); return; }
  const canalPublicacion = winId.startsWith('adm-') ? winId.slice(4) : '';
  const esCanalPublicacion = Boolean(PLATAFORMAS_PUBLICACION[canalPublicacion]);
  document.querySelectorAll('.win-admin').forEach(el => el.classList.add('hidden'));
  const ventana = document.getElementById(esCanalPublicacion ? 'win-adm-publicaciones' : 'win-' + winId);
  if (ventana) ventana.classList.remove('hidden');
  const botonActivo = document.getElementById('btn-' + winId);
  const grupoActivo = botonActivo?.closest('.admin-nav-group');
  if (grupoActivo) grupoActivo.open = true;
  document.querySelectorAll('#vista-admin .sub-nav button').forEach(b => {
    const activo = b.id === 'btn-' + winId;
    b.classList.toggle('active', activo);
    if (activo) b.setAttribute('aria-current', 'page');
    else b.removeAttribute('aria-current');
  });
  if (winId === 'adm-oc') actualizarCostoOC();
  if (winId === 'adm-historico-oc') renderTablaOC();
  if (winId === 'adm-pedidos') renderTablaPedidos();
  if (winId === 'adm-modificar') cargarContenidoIndexAdmin();
  if (winId === 'adm-almacenes') actualizarAlmacenAdmin();
  if (winId === 'adm-mercadolibre') renderTablaMercadoLibre();
  if (esCanalPublicacion) prepararPublicacionesCanal(canalPublicacion);
}

function actualizarAlmacenAdmin() {
  renderTablaPedidos('tabla-pedidos-almacen');
  renderTablaFacturas(DB.facturas, 'No hay facturas registradas.', 'tabla-facturas-almacen');
  renderTablaOC('tabla-oc-almacen');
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
    const texto = `${p.nombre} ${p.caracteristicas} ${p.compatibilidades || ''} ${p.marca || ''} ${p.modelo || ''}`.toLowerCase();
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
      const tieneStock = Number(p.stock) > 0;
      const cardClick = esCli
        ? `onclick="if (!event.target.closest('button,a')) abrirDetalleProducto('${escaparHTML(p.id)}')"`
        : '';
      return `
      <article class="product-card ${p.disponible === false ? 'product-card-disabled' : ''}" ${cardClick}>
        <div class="product-gallery ${imagen ? '' : 'product-gallery-empty'}">
          ${imagen ? `<img src="${escaparHTML(urlImagenProducto(imagen))}" alt="${escaparHTML(p.nombre)}" loading="lazy">` : `<div class="product-image-placeholder"><span>CAPRI</span><small>${escaparHTML(p.categoria)}</small></div>`}
          ${imagenes.length > 1 ? `<button class="gallery-arrow gallery-prev" aria-label="Foto anterior" onclick="event.stopPropagation();cambiarImagenProducto('${escaparHTML(p.id)}',${(indice + imagenes.length - 1) % imagenes.length})">‹</button><button class="gallery-arrow gallery-next" aria-label="Foto siguiente" onclick="event.stopPropagation();cambiarImagenProducto('${escaparHTML(p.id)}',${(indice + 1) % imagenes.length})">›</button><span class="gallery-count">${indice + 1} / ${imagenes.length}</span>` : ''}
          <span class="product-cat">${escaparHTML(p.categoria)} · ${escaparHTML(p.id)}</span>
        </div>
        <div class="product-info ${esCli ? 'product-info-with-price' : ''}">
          <div class="product-info-copy">
            <h3>${esCli ? `<button class="product-title-button" type="button" onclick="event.stopPropagation();abrirDetalleProducto('${escaparHTML(p.id)}')">${escaparHTML(p.nombre)}</button>` : escaparHTML(p.nombre)}</h3>
            <div class="product-meta">${escaparHTML(p.marca || 'Marca Capri')} · ${escaparHTML(p.modelo || 'Modelo por confirmar')}</div>
            <div class="product-stock ${tieneStock ? 'in-stock' : 'out-stock'}">${tieneStock ? 'Disponible' : 'Sin existencias'}</div>
          </div>
          ${esCli ? `<span class="price product-info-price">$${Number(p.precio || 0).toLocaleString('es-MX')}</span>` : ''}
        </div>
        <div class="product-footer">
          ${esCli ? '' : `<span class="price">$${Number(p.precio || 0).toLocaleString('es-MX')}</span>`}
          ${esCli
            ? `<div class="product-actions">${tieneStock
              ? `<button class="btn btn-primary btn-sm" onclick="event.stopPropagation();comprarAhora('${escaparHTML(p.id)}')">Comprar ahora</button><button class="btn btn-outline btn-sm" onclick="event.stopPropagation();agregarAlCarrito('${escaparHTML(p.id)}')">+ Agregar al carrito</button>`
              : `<button class="btn-whatsapp" onclick="event.stopPropagation();cotizarPorWhatsApp('${escaparHTML(p.id)}')"><span aria-hidden="true">💬</span> Solicitar por WhatsApp</button><button class="btn btn-primary btn-sm" onclick="event.stopPropagation();agregarAlCarrito('${escaparHTML(p.id)}')">+ Añadir al carrito</button>`}</div>`
            : `<div class="product-admin-actions">
                <span class="pill ${p.disponible === false ? 'pill-warn' : 'pill-ok'}">${p.disponible === false ? 'Baja' : 'Activo'}</span>
                <button class="btn btn-outline btn-sm" type="button" onclick="event.stopPropagation();abrirEdicionProductoAdmin('${escaparHTML(p.id)}')">Editar</button>
                <button class="btn ${p.disponible === false ? 'btn-outline' : 'btn-danger'} btn-sm" type="button" onclick="event.stopPropagation();cambiarDisponibilidadProductoAdmin('${escaparHTML(p.id)}', this)">${p.disponible === false ? 'Reactivar' : 'Dar de baja'}</button>
              </div>`}
        </div>
      </article>`;
    }).join('');
  }

  if (!esCli) renderTablaInventario();
}

function abrirDetalleProducto(id) {
  const producto = DB.productos.find(p => p.id === id);
  const modal = document.getElementById('modal-detalle-producto');
  const contenido = document.getElementById('detalle-producto-contenido');
  const titulo = document.getElementById('detalle-producto-titulo');
  if (!producto || !modal || !contenido || !titulo) return;

  productoDetalleActivoId = id;
  titulo.textContent = producto.nombre;
  const imagenes = Array.isArray(producto.imagenes) ? producto.imagenes : [];
  const tieneStock = Number(producto.stock) > 0;
  const descripcion = producto.caracteristicas || 'Sin descripción disponible.';
  const compatibilidades = producto.compatibilidades || 'Compatibilidades por confirmar.';
  contenido.innerHTML = `
    <div class="product-detail-gallery">
      ${imagenes.length
        ? `<img id="detalle-producto-imagen-principal" src="${escaparHTML(urlImagenProducto(imagenes[0]))}" alt="${escaparHTML(producto.nombre)}">`
        : `<div class="product-detail-placeholder"><strong>CAPRI</strong><span>Imagen no disponible</span></div>`}
      ${imagenes.length > 1 ? `<div class="product-detail-thumbnails">${imagenes.map((imagen, indice) => `<button type="button" class="${indice === 0 ? 'active' : ''}" aria-label="Ver imagen ${indice + 1}" aria-pressed="${indice === 0}" onclick="cambiarImagenDetalleProducto(${indice})"><img src="${escaparHTML(urlImagenProducto(imagen))}" alt=""></button>`).join('')}</div>` : ''}
    </div>
    <div class="product-detail-copy">
      <div class="product-detail-price">$${Number(producto.precio || 0).toLocaleString('es-MX')}</div>
      <div class="product-detail-facts">
        <div class="product-detail-fact"><small>Código</small><strong>${escaparHTML(producto.id)}</strong></div>
        <div class="product-detail-fact"><small>Categoría</small><strong>${escaparHTML(producto.categoria || 'Sin categoría')}</strong></div>
        <div class="product-detail-fact"><small>Marca</small><strong>${escaparHTML(producto.marca || 'Por confirmar')}</strong></div>
        <div class="product-detail-fact"><small>Modelo</small><strong>${escaparHTML(producto.modelo || 'Por confirmar')}</strong></div>
        <div class="product-detail-fact"><small>Existencias</small><strong>${tieneStock ? `${Number(producto.stock)} disponibles` : 'Agotado'}</strong></div>
      </div>
      <section class="product-detail-section"><h3>Descripción</h3><p>${escaparHTML(descripcion)}</p></section>
      <section class="product-detail-section"><h3>Compatibilidades</h3><p>${escaparHTML(compatibilidades)}</p></section>
      <div class="product-detail-actions">${tieneStock
        ? `<button class="btn btn-primary" type="button" onclick="comprarAhora('${escaparHTML(producto.id)}')">Comprar ahora</button><button class="btn btn-outline" type="button" onclick="agregarAlCarrito('${escaparHTML(producto.id)}')">Agregar al carrito</button>`
        : `<button class="btn-whatsapp" type="button" onclick="cotizarPorWhatsApp('${escaparHTML(producto.id)}')">Solicitar por WhatsApp</button><button class="btn btn-primary" type="button" onclick="agregarAlCarrito('${escaparHTML(producto.id)}')">Añadir al carrito</button>`}
      </div>
    </div>`;
  modal.showModal();
}

function cambiarImagenDetalleProducto(indice) {
  const producto = DB.productos.find(p => p.id === productoDetalleActivoId);
  const imagenes = Array.isArray(producto?.imagenes) ? producto.imagenes : [];
  const imagen = imagenes[indice];
  const principal = document.getElementById('detalle-producto-imagen-principal');
  if (!imagen || !principal) return;
  principal.src = urlImagenProducto(imagen);
  document.querySelectorAll('.product-detail-thumbnails button').forEach((boton, i) => {
    boton.classList.toggle('active', i === indice);
    boton.setAttribute('aria-pressed', String(i === indice));
  });
}

function cerrarDetalleProducto() {
  document.getElementById('modal-detalle-producto')?.close();
  productoDetalleActivoId = null;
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
          <td><strong>${escaparHTML(p.id)}</strong></td>
          <td>${escaparHTML(p.nombre)}</td>
          <td>${escaparHTML(p.categoria)}</td>
          <td>${escaparHTML(p.marca || '—')} / ${escaparHTML(p.modelo || '—')}</td>
          <td>$${(p.costo || 0).toLocaleString()}</td>
          <td>$${p.precio.toLocaleString()}</td>
          <td>${margen}%</td>
          <td><span class="pill ${p.stock <= p.stockMin ? 'pill-warn' : 'pill-ok'}">${p.stock}</span></td>
          <td>${p.stockMin || 0}</td>
          <td>${prov ? escaparHTML(prov.nombre) : '—'}</td>
          <td><span class="pill ${p.disponible === false ? 'pill-warn' : 'pill-ok'}">${p.disponible === false ? 'Baja' : 'Activo'}</span></td>
        </tr>`;
      }).join('')}
    </tbody>`;
}

function renderTablaPedidos(tablaId = 'tabla-pedidos') {
  const tabla = document.getElementById(tablaId);
  if (!tabla) return;
  const encabezado = `<thead><tr>
    <th>Pedido</th><th>Fecha</th><th>Cliente y contacto</th><th>Detalle de partidas</th>
    <th>Subtotal</th><th>IVA</th><th>Total</th><th>Estado</th><th>Acciones</th>
  </tr></thead>`;
  if (erroresCargaColeccion.pedidos) {
    tabla.innerHTML = `${encabezado}<tbody><tr><td colspan="9" role="alert">No se pudieron cargar los pedidos: ${escaparHTML(erroresCargaColeccion.pedidos)}</td></tr></tbody>`;
    return;
  }
  if (!DB.pedidos.length) {
    tabla.innerHTML = `${encabezado}<tbody><tr><td colspan="9" style="color:var(--muted);">Sin pedidos registrados.</td></tr></tbody>`;
    return;
  }
  const filas = DB.pedidos.map(pedido => {
    const estado = String(pedido.estado || (pedido.facturado ? 'FACTURADO' : 'PENDIENTE')).toUpperCase();
    const estadoClase = estado === 'CANCELADO' ? 'pill-red' : (estado === 'ENTREGADO' || estado === 'FACTURADO' ? 'pill-ok' : 'pill-warn');
    const partidas = Array.isArray(pedido.items) ? pedido.items : [];
    const detalle = partidas.length
      ? `<details class="order-lines"><summary>${partidas.length} ${partidas.length === 1 ? 'partida' : 'partidas'}</summary><ul>${partidas.map(item => `<li>
          <strong>${escaparHTML(item.nombre || item.id)}</strong> · SKU ${escaparHTML(item.id || '—')} · ${Number(item.cantidad || 0)} × ${formatearMonedaFactura(item.precioUnitario)}
          ${Number(item.descuento || 0) ? ` · Descuento ${formatearMonedaFactura(item.descuento)}` : ''} · ${formatearMonedaFactura(item.importe)}
        </li>`).join('')}</ul>${pedido.direccion ? `<p><strong>Envío:</strong> ${escaparHTML(pedido.direccion)}</p>` : ''}${pedido.observaciones ? `<p><strong>Observaciones:</strong> ${escaparHTML(pedido.observaciones)}</p>` : ''}</details>`
      : '<span>Sin partidas disponibles</span>';
    const transiciones = apiConectada
      ? (TRANSICIONES_PEDIDO[estado] || []).filter(destino => destino !== 'CANCELADO' || !pedido.facturado)
      : [];
    const acciones = transiciones.length
      ? transiciones.map(destino => `<button class="btn ${destino === 'CANCELADO' ? 'btn-danger' : 'btn-outline'} btn-sm" type="button" onclick="cambiarEstadoPedido('${escaparHTML(pedido.id)}','${destino}',this)">${escaparHTML(ETIQUETAS_ACCION_PEDIDO[destino] || destino)}</button>`).join(' ')
      : '—';
    const avisoFactura = estado === 'FACTURADO' && pedido.facturado
      ? `<br><small>Cancela primero la factura ${escaparHTML(pedido.facturaId || '')} para cancelar este pedido.</small>`
      : '';
    const pagoEstado = String(pedido.pagoEstado || '').toUpperCase();
    const pagoBadge = pagoEstado
      ? `<br><span class="pill ${claseEstadoPago(pagoEstado)}" title="${escaparHTML(pedido.pagoProveedor || 'Pago en línea')}${pedido.pagoFecha ? ' · ' + escaparHTML(pedido.pagoFecha) : ''}">${escaparHTML(etiquetaEstadoPago(pagoEstado))}</span>`
      : '';
    const contacto = [pedido.correo, pedido.telefono, pedido.rfc].filter(Boolean).map(escaparHTML).join('<br>') || '—';
    return `<tr>
      <td><strong>${escaparHTML(pedido.id)}</strong><br><small>${escaparHTML(pedido.fechaEntrega || 'Entrega por confirmar')}</small></td>
      <td>${escaparHTML(pedido.fecha)}</td>
      <td>${escaparHTML(pedido.cliente)}<br><small>${contacto}</small></td>
      <td>${detalle}</td>
      <td>${formatearMonedaFactura(pedido.subtotal)}</td>
      <td>${formatearMonedaFactura(pedido.iva)}</td>
      <td><strong>${formatearMonedaFactura(pedido.total)}</strong></td>
      <td><span class="pill ${estadoClase}">${escaparHTML(ETIQUETAS_ESTADO_PEDIDO[estado] || estado)}</span><br><small>${escaparHTML(pedido.metodoPago || '')}</small>${pagoBadge}</td>
      <td>${acciones}${avisoFactura}</td>
    </tr>`;
  }).join('');
  tabla.innerHTML = `${encabezado}<tbody>${filas}</tbody>`;
}

async function cambiarEstadoPedido(id, estado, boton) {
  if (!apiConectada || usuarioActivo?.rol !== 'ADMIN') {
    toast('La gestión de pedidos requiere una sesión de administrador y conexión con MariaDB.');
    return;
  }
  if (estado === 'CANCELADO') {
    const pedidoActual = DB.pedidos.find(pedido => pedido.id === id);
    const pagoEstado = String(pedidoActual?.pagoEstado || '').toUpperCase();
    let aviso = `¿Cancelar el pedido ${id}? Se repondrán las existencias de sus partidas.`;
    if (pagoEstado === 'PAGADO' || pagoEstado === 'REEMBOLSO_PENDIENTE') {
      aviso += ' El pedido tiene un pago en línea registrado; el reembolso debe gestionarse en Stripe.';
    } else if (pagoEstado === 'PENDIENTE') {
      aviso += esMetodoPagoOxxo(pedidoActual?.metodoPago)
        ? ' También se cancelará el intento de pago pendiente; si el cliente ya generó una referencia OXXO, no se puede anular en Stripe y un pago posterior quedará como reembolso pendiente.'
        : ' También se cancelará el intento de pago en línea pendiente.';
    }
    if (!window.confirm(aviso)) return;
  }
  if (boton) boton.disabled = true;
  try {
    const respuesta = await solicitarAPI('pedidos', { id, estado }, 'PATCH');
    if (!respuesta.pedido?.id) throw new Error('La API no confirmó el cambio de estado del pedido.');
    const indice = DB.pedidos.findIndex(pedido => pedido.id === id);
    if (indice >= 0) DB.pedidos[indice] = respuesta.pedido;
    if (estado === 'CANCELADO') {
      try {
        const inventario = await solicitarAPI('productos', null, 'GET', { todos: '1' });
        if (!Array.isArray(inventario.productos)) throw new Error('La API devolvió un inventario no válido.');
        DB.productos = inventario.productos;
      } catch (error) {
        refrescarTodo();
        toast(`Pedido cancelado, pero no se pudo actualizar el inventario en pantalla: ${error.message}`);
        return;
      }
    }
    refrescarTodo();
    toast(`Pedido ${id}: ${ETIQUETAS_ESTADO_PEDIDO[estado] || estado}.`);
  } catch (error) {
    if (boton) boton.disabled = false;
    toast(error.message);
  }
}

// ===================== CARRITO / PEDIDO CLIENTE =====================
function distribuirExistenciasCarrito() {
  return carrito.map(item => {
    const producto = DB.productos.find(p => p.id === item.id);
    const inventarioDisponible = producto && producto.disponible !== false
      ? Math.max(0, Math.floor(Number(producto.stock) || 0))
      : 0;
    const solicitadas = Math.max(0, Math.floor(Number(item.cant) || 0));
    const disponibles = Math.min(solicitadas, inventarioDisponible);
    return {
      item,
      producto,
      stock: inventarioDisponible,
      solicitadas,
      disponibles,
      faltantes: solicitadas - disponibles
    };
  });
}

function urlWhatsAppFaltantes(entradas) {
  if (!/^\d{10,15}$/.test(WHATSAPP_NUMBER)) return '';
  const faltantes = entradas.filter(entrada => entrada.faltantes > 0);
  if (!faltantes.length) return '';
  const cuerpo = [
    'Hola, quisiera solicitar estas piezas que no tienen existencias:',
    ...faltantes.map(({ item, faltantes: cantidad }) =>
      `- ${item.nombre || item.id} | Código: ${item.id} | Cantidad a solicitar: ${cantidad}`
    )
  ].join('\n');
  return `https://wa.me/${WHATSAPP_NUMBER}?text=${encodeURIComponent(cuerpo)}`;
}

function mostrarConfirmacionStock(entradas) {
  const modal = document.getElementById('modal-stock-confirmation');
  const lista = document.getElementById('stock-confirmation-items');
  const mensaje = document.getElementById('stock-confirmation-message');
  const enlace = document.getElementById('stock-confirmation-whatsapp');
  const faltantes = entradas.filter(entrada => entrada.faltantes > 0);
  const url = urlWhatsAppFaltantes(entradas);
  if (!modal || !lista || !mensaje || !enlace) {
    mostrarErrorPedido('Hay productos sin existencias y no se pudo abrir la confirmación de solicitud.');
    return;
  }
  if (!url) {
    mostrarErrorPedido('Hay productos sin existencias. Configura un número de WhatsApp válido para solicitar las piezas faltantes.');
    return;
  }
  mensaje.textContent = entradas.some(entrada => entrada.disponibles > 0)
    ? 'Se abrirá WhatsApp con las cantidades faltantes. El pedido y el pago incluirán únicamente las unidades disponibles.'
    : 'Se abrirá WhatsApp con todas las piezas solicitadas. Como no hay unidades disponibles, no se enviará un pedido ni se cobrará.';
  lista.innerHTML = faltantes.map(({ item, stock, faltantes: cantidad }) => `
    <li><strong>${escaparHTML(item.nombre || item.id)}</strong> · Código ${escaparHTML(item.id)}
      <small>${stock > 0 ? `${stock} disponible(s); faltan ${cantidad} de ${Number(item.cant || 0)}.` : `Sin existencias; solicitar ${cantidad}.`}</small>
    </li>`).join('');
  enlace.href = url;
  modal.showModal();
}

function cerrarConfirmacionStock() {
  document.getElementById('modal-stock-confirmation')?.close();
}

function confirmarSolicitudStock(event) {
  const entradas = distribuirExistenciasCarrito();
  const url = urlWhatsAppFaltantes(entradas);
  if (!url) {
    event.preventDefault();
    cerrarConfirmacionStock();
    mostrarErrorPedido('No se pudo preparar la solicitud de las piezas faltantes. Revisa el número de WhatsApp configurado.');
    return;
  }
  event.currentTarget.href = url;
  carrito = entradas
    .filter(entrada => entrada.disponibles > 0 && entrada.producto)
    .map(entrada => ({ ...entrada.item, ...entrada.producto, cant: entrada.disponibles }));
  cerrarConfirmacionStock();
  actualizarCarritoUI();
  if (!carrito.length) {
    mostrarErrorPedido('La solicitud se abrió en WhatsApp. No hay unidades disponibles para continuar con el pedido.');
    return;
  }
  const boton = document.querySelector('#checkout-form button[type="submit"]');
  registrarPedidoCliente(boton);
}

function agregarAlCarrito(id) {
  const prod = DB.productos.find(p => p.id === id);
  if (!prod) return false;
  const existente = carrito.find(i => i.id === id);
  const stock = prod.disponible === false ? 0 : Math.max(0, Number(prod.stock) || 0);
  if (existente) {
    if (stock > 0 && existente.cant >= stock) { toast('Stock máximo alcanzado'); return false; }
    if (stock <= 0 && existente.cant >= 10000) { toast('Se alcanzó el máximo de piezas por producto.'); return false; }
    existente.cant++;
  } else {
    carrito.push({ ...prod, cant: 1 });
  }
  actualizarCarritoUI();
  toast(`Agregado: ${prod.nombre}`);
  return true;
}

function comprarAhora(id) {
  if (!agregarAlCarrito(id)) return;
  window.location.href = window.location.pathname.split('/').includes('pages') ? 'carrito.html' : 'pages/carrito.html';
}

function actualizarCarritoUI() {
  const totalItems = carrito.reduce((s, i) => s + i.cant, 0);
  localStorage.setItem('capri-carrito', JSON.stringify(carrito));
  ['cart-count', 'mobile-cart-count', 'cart-fab-count'].forEach(id => {
    const contador = document.getElementById(id);
    if (contador) contador.textContent = totalItems;
  });
  const contenedores = [document.getElementById('carrito-lista'), document.getElementById('carrito-preview-lista')].filter(Boolean);
  if (!carrito.length) {
    contenedores.forEach(cont => { cont.innerHTML = '<p class="cart-empty">Tu carrito está vacío. Agrega productos desde el catálogo.</p>'; });
    return;
  }
  const existencias = distribuirExistenciasCarrito();
  const hayFaltantes = existencias.some(entrada => entrada.faltantes > 0);
  const subtotal = existencias.reduce((s, entrada) => s + Number(entrada.item.precio || 0) * entrada.disponibles, 0);
  const iva = subtotal * 0.16;
  const total = subtotal + iva;
  const filas = existencias.map(({ item, disponibles, faltantes }) => `
    <div class="cart-item-row">
      <div><strong>${escaparHTML(item.nombre)}</strong><div class="cart-item-price">$${Number(item.precio || 0).toLocaleString()} c/u</div>
        <div class="cart-stock-notice ${faltantes ? 'cart-stock-missing' : ''}">${disponibles > 0 ? `${disponibles} disponible(s) para pago` : 'Sin unidades disponibles para pago'}${faltantes ? ` · ${faltantes} por solicitar en WhatsApp` : ''}</div>
      </div>
      <div class="cart-item-controls">
        <button class="btn btn-outline btn-sm" onclick="cambiarCantidad('${escaparHTML(item.id)}', -1)" aria-label="Quitar una unidad">−</button>
        <span>${Number(item.cant || 0)}</span>
        <button class="btn btn-outline btn-sm" onclick="cambiarCantidad('${escaparHTML(item.id)}', 1)" aria-label="Agregar una unidad">+</button>
        <button class="btn btn-outline btn-sm cart-remove" onclick="quitarDelCarrito('${escaparHTML(item.id)}')" aria-label="Eliminar producto">×</button>
      </div>
    </div>
  `).join('');
  const resumen = `
    <div class="cart-summary">
      ${hayFaltantes ? '<p class="cart-stock-summary-note">Las unidades sin existencias se solicitarán por WhatsApp y no se incluyen en el importe.</p>' : ''}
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
  const stock = prod && prod.disponible !== false ? Math.max(0, Number(prod.stock) || 0) : 0;
  if (stock > 0 && nueva > stock) { toast('Stock máximo alcanzado'); return; }
  if (stock <= 0 && nueva > 10000) { toast('Se alcanzó el máximo de piezas por producto.'); return; }
  item.cant = nueva;
  actualizarCarritoUI();
}

function quitarDelCarrito(id) {
  carrito = carrito.filter(i => i.id !== id);
  actualizarCarritoUI();
}

function ocultarErrorPedido() {
  const box = document.getElementById('pedido-error');
  if (!box) return;
  box.classList.add('hidden');
  box.innerHTML = '';
}

function mostrarErrorPedido(mensaje) {
  const box = document.getElementById('pedido-error');
  if (box) {
    const enPages = window.location.pathname.split('/').includes('pages');
    const loginUrl = `${enPages ? '../index.html' : 'index.html'}?login=1`;
    box.classList.remove('hidden');
    box.innerHTML = `<strong>No se pudo registrar el pedido.</strong> ${escaparHTML(mensaje)}`
      + (/inicia sesión/i.test(mensaje) ? ` <a href="${loginUrl}">Iniciar sesión</a>` : '');
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
  toast(mensaje);
}

function renderConfirmacionPedido(pedido, pagoError = '') {
  const cont = document.getElementById('pedido-confirmado');
  if (!cont) return;
  const enPages = window.location.pathname.split('/').includes('pages');
  const indexUrl = enPages ? '../index.html' : 'index.html';
  const catalogoUrl = enPages ? 'catalogo.html' : 'pages/catalogo.html';
  const items = Array.isArray(pedido.items) ? pedido.items : [];
  const filas = items.map(item => `
    <li><span>${escaparHTML(item.nombre || item.id)} × ${Number(item.cantidad || 0)}</span><strong>${formatearMonedaFactura(item.importe)}</strong></li>
  `).join('');
  const esCliente = usuarioActivo?.rol === 'CLIENTE';
  const destinoMisPedidos = esCliente ? `${indexUrl}?pedidos=1` : `${indexUrl}?login=1`;
  const estadoPedido = String(pedido.estado || 'PENDIENTE').toUpperCase();
  const requierePagoEnLinea = estadoPedido === 'PENDIENTE'
    && esMetodoPagoEnLinea(pedido.metodoPago);
  const pendienteConfirmacion = estadoPedido === 'PENDIENTE' && !requierePagoEnLinea;
  const mensajeEstado = requierePagoEnLinea
    ? ' Aún falta completar el pago en línea.'
    : pendienteConfirmacion
      ? ' Tu pedido quedó pendiente de confirmación por Capri; te contactaremos para coordinar el pago y la entrega.'
      : ' Guárdalo para cualquier aclaración.';
  cont.innerHTML = `
    <h2>Pedido ${escaparHTML(pedido.id)} registrado</h2>
    <p>Tu pedido se guardó correctamente.${mensajeEstado}</p>
    <div id="pedido-confirmado-error" class="order-error ${pagoError ? '' : 'hidden'}" role="alert">${escaparHTML(pagoError)}</div>
    <div class="order-summary">
      <p><strong>Folio:</strong> ${escaparHTML(pedido.id)} · <strong>Fecha:</strong> ${escaparHTML(pedido.fecha)}</p>
      <p><strong>Entrega estimada:</strong> ${escaparHTML(pedido.fechaEntrega || 'Por confirmar')} · <strong>Pago:</strong> ${escaparHTML(pedido.metodoPago || 'Por confirmar')}</p>
      <ul class="order-summary-items">${filas}</ul>
      <div class="order-summary-totals">
        <span>Subtotal: ${formatearMonedaFactura(pedido.subtotal)}</span>
        <span>IVA: ${formatearMonedaFactura(pedido.iva)}</span>
        <strong>Total: ${formatearMonedaFactura(pedido.total)}</strong>
      </div>
    </div>
    <div class="order-confirm-actions">
      ${requierePagoEnLinea ? `<button class="btn btn-primary" type="button" onclick="reintentarPagoConfirmacion('${escaparHTML(pedido.id)}', this)">Continuar al pago seguro</button>` : ''}
      <a class="btn ${requierePagoEnLinea ? 'btn-outline' : 'btn-primary'}" href="${destinoMisPedidos}">${esCliente ? 'Ver mis pedidos' : 'Iniciar sesión para ver mis pedidos'}</a>
      <a class="btn btn-outline" href="${catalogoUrl}">Volver al catálogo</a>
    </div>`;
  cont.classList.remove('hidden');
  document.getElementById('win-cli-carrito')?.classList.add('hidden');
  document.getElementById('pago-retorno')?.classList.add('hidden');
  cont.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

// ===================== PAGOS EN LÍNEA (STRIPE CHECKOUT) =====================
const CLAVE_PAGO_PENDIENTE = 'capri-pago-pendiente';

function seleccionarMetodoPagoCheckout(metodo) {
  const select = document.getElementById('cli-metodo-pago');
  if (!select || !Array.from(select.options).some(option => option.value === metodo)) return;
  select.value = metodo;
  actualizarAvisoPago();
}

function actualizarAvisoPago() {
  const select = document.getElementById('cli-metodo-pago');
  const aviso = document.getElementById('aviso-pago-seguro');
  const boton = document.getElementById('checkout-form')?.querySelector('button[type="submit"]');
  const nota = document.getElementById('checkout-submit-note');
  const metodo = select?.value || '';
  const esOxxo = esMetodoPagoOxxo(metodo);
  const enLinea = Boolean(select && esMetodoPagoEnLinea(metodo));
  const hint = document.getElementById('checkout-payment-hint');
  if (hint) {
    hint.textContent = pagoEnLinea.habilitado
      ? 'Elige cómo pagar. Stripe procesa el pago de forma segura; los datos de tarjeta se ingresan directamente en su plataforma.'
      : 'Elige el método de pago. El pago en línea no está disponible por el momento; tu pedido quedará pendiente de confirmación por Capri.';
  }
  document.querySelectorAll('.checkout-payment-choice').forEach(choice => {
    const input = choice.querySelector('input[name="cli-metodo-pago-visual"]');
    const detalle = choice.querySelector('.checkout-payment-copy small');
    if (!input || !detalle) return;
    detalle.textContent = pagoEnLinea.habilitado
      ? (esMetodoPagoOxxo(input.value) ? 'Referencia en OXXO y establecimientos autorizados' : 'Pago en línea seguro')
      : 'Pago coordinado con Capri';
  });
  document.querySelectorAll('input[name="cli-metodo-pago-visual"]').forEach(radio => {
    radio.checked = radio.value === metodo;
  });
  if (aviso) {
    aviso.classList.toggle('hidden', !enLinea);
    if (enLinea) {
      aviso.innerHTML = esOxxo
        ? '<span class="checkout-security-icon" aria-hidden="true">🏪</span><span><strong>Pago en efectivo.</strong> Stripe generará tu referencia. Tu pedido se confirma cuando se acredite el pago.</span>'
        : '<span class="checkout-security-icon" aria-hidden="true">🔒</span><span><strong>Pago seguro con Stripe.</strong> Te dirigiremos a Stripe para ingresar los datos de tu tarjeta. Capri no almacena los datos de tu tarjeta.</span>';
    }
  }
  if (nota) {
    nota.textContent = !enLinea
      ? 'Tu pedido quedará pendiente de confirmación por Capri.'
      : esOxxo
        ? 'Paga tu referencia antes de su vencimiento para confirmar el pedido.'
        : 'Stripe procesa el pago de forma segura; Capri no almacena los datos de tu tarjeta.';
  }
  if (boton && !operacionPedidoEnCurso) {
    boton.textContent = !enLinea ? 'Confirmar pedido'
      : esOxxo ? 'Generar referencia de pago'
        : 'Continuar al pago seguro';
  }
}

function guardarPagoPendiente(datos) {
  try {
    sessionStorage.setItem(CLAVE_PAGO_PENDIENTE, JSON.stringify(datos));
  } catch (_) { /* El almacenamiento de sesión puede estar deshabilitado. */ }
}

function leerPagoPendiente() {
  try {
    const datos = JSON.parse(sessionStorage.getItem(CLAVE_PAGO_PENDIENTE) || 'null');
    if (!datos || typeof datos !== 'object') return null;
    return {
      pedido: String(datos.pedido || '').toUpperCase(),
      correo: String(datos.correo || ''),
      compra: datos.compra && typeof datos.compra === 'object' ? datos.compra : null,
      sessionId: String(datos.sessionId || ''),
      fecha: Number(datos.fecha || 0)
    };
  } catch (_) {
    return null;
  }
}

function limpiarPagoPendiente() {
  try { sessionStorage.removeItem(CLAVE_PAGO_PENDIENTE); } catch (_) { /* Sin almacenamiento. */ }
}

async function iniciarCheckoutStripe(pedidoId, correo, boton) {
  if (operacionPagoEnCurso) throw new Error('Ya hay un pago en curso. Espera a que termine.');
  operacionPagoEnCurso = true;
  const textoOriginal = boton?.textContent || '';
  if (boton) { boton.disabled = true; boton.textContent = 'Conectando con Stripe...'; }
  try {
    const datos = { pedidoId };
    if (correo) datos.correo = correo;
    const respuesta = await solicitarAPI('pagos/stripe/checkout', datos, 'POST');
    if (typeof respuesta?.url !== 'string' || !/^https:\/\//i.test(respuesta.url)) {
      throw new Error('La API no devolvió una dirección de pago válida.');
    }
    guardarPagoPendiente({ pedido: pedidoId, correo: correo || '', fecha: Date.now() });
    window.location.assign(respuesta.url);
  } finally {
    operacionPagoEnCurso = false;
    if (boton) { boton.disabled = false; boton.textContent = textoOriginal; }
  }
}

async function reintentarPagoConfirmacion(pedidoId, boton) {
  const box = document.getElementById('pedido-confirmado-error');
  if (box) { box.classList.add('hidden'); box.textContent = ''; }
  try {
    await iniciarCheckoutStripe(pedidoId, ultimoCorreoPedido, boton);
  } catch (error) {
    const mensaje = `No se pudo iniciar el pago en línea: ${error.message}`;
    if (box) { box.textContent = mensaje; box.classList.remove('hidden'); }
    toast(error.message);
  }
}

async function pagarPedidoDesdeMisPedidos(pedidoId, boton) {
  if (!apiConectada) {
    toast('Sin conexión con MariaDB no es posible iniciar el pago en línea.');
    return;
  }
  try {
    await iniciarCheckoutStripe(pedidoId, '', boton);
  } catch (error) {
    toast(error.message);
  }
}

function botonesRetornoPagoHTML(conPrimario = false) {
  const enPages = window.location.pathname.split('/').includes('pages');
  const indexUrl = enPages ? '../index.html' : 'index.html';
  const catalogoUrl = enPages ? 'catalogo.html' : 'pages/catalogo.html';
  const esCliente = usuarioActivo?.rol === 'CLIENTE';
  const destino = esCliente ? `${indexUrl}?pedidos=1` : (usuarioActivo ? indexUrl : `${indexUrl}?login=1`);
  const etiqueta = esCliente ? 'Ver mis pedidos' : (usuarioActivo ? 'Volver al inicio' : 'Iniciar sesión');
  return `<a class="btn ${conPrimario ? 'btn-primary' : 'btn-outline'}" href="${destino}">${etiqueta}</a>
    <a class="btn btn-outline" href="${catalogoUrl}">Volver al catálogo</a>`;
}

function campoCorreoRetornoHTML() {
  if (usuarioActivo) return '';
  if (pagoRetorno.correo) {
    return `<input type="hidden" id="pago-retorno-correo" value="${escaparHTML(pagoRetorno.correo)}">`;
  }
  return `<div class="form-group payment-return-email">
    <label for="pago-retorno-correo">Correo con el que registraste el pedido</label>
    <input type="email" id="pago-retorno-correo" placeholder="correo@ejemplo.com" autocomplete="email" maxlength="100">
  </div>`;
}

function mostrarPanelRetornoPago(html) {
  const panel = document.getElementById('pago-retorno');
  if (!panel) return;
  panel.innerHTML = html;
  panel.classList.remove('hidden');
  document.getElementById('win-cli-carrito')?.classList.add('hidden');
  document.getElementById('pedido-confirmado')?.classList.add('hidden');
  panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function renderErrorConsultaPago(mensaje, conReintento = false) {
  const reconsultar = conReintento && pagoRetorno.sesion
    ? '<button class="btn btn-primary" type="button" onclick="consultarEstadoPagoRetorno(true)">Reintentar consulta</button>'
    : '';
  mostrarPanelRetornoPago(`
    <div class="payment-return-icon payment-return-warn" aria-hidden="true">!</div>
    <h2>No se pudo verificar el pago</h2>
    <p>${escaparHTML(mensaje)}</p>
    <p>Si ya pagaste, no vuelvas a pagar: consulta el estado en Mis pedidos o contacta a Capri con tu folio.</p>
    <div class="order-confirm-actions">
      ${reconsultar}
      ${botonesRetornoPagoHTML(!reconsultar)}
    </div>`);
}

function renderPagoCancelado() {
  const folio = pagoRetorno.pedidoId ? escaparHTML(pagoRetorno.pedidoId) : '';
  const puedeReintentar = Boolean(pagoRetorno.pedidoId && pagoEnLinea.habilitado);
  const mensajePedido = folio
    ? ` Tu pedido <strong>${folio}</strong> sigue registrado y pendiente de pago.`
    : ' No se generó ningún pedido porque el pago no fue confirmado.';
  mostrarPanelRetornoPago(`
    <div class="payment-return-icon payment-return-warn" aria-hidden="true">!</div>
    <h2>Pago cancelado</h2>
    <p>No se realizó ningún cargo.${mensajePedido}</p>
    ${puedeReintentar ? `<div id="pago-retorno-error" class="order-error hidden" role="alert"></div>${campoCorreoRetornoHTML()}` : ''}
    <div class="order-confirm-actions">
      ${puedeReintentar ? '<button class="btn btn-primary" type="button" onclick="reintentarPagoRetorno(this)">Reintentar pago en línea</button>' : ''}
      ${botonesRetornoPagoHTML(!puedeReintentar)}
    </div>`);
}

function renderEstadoPagoRetorno(respuesta) {
  const pago = respuesta?.pago || null;
  const pedido = respuesta?.pedido || {};
  if (pedido.id) {
    pagoRetorno.pedidoId = String(pedido.id).toUpperCase();
    if (pedido.metodoPago) pagoRetorno.metodoPago = String(pedido.metodoPago);
  }
  if (!pago) {
    renderErrorConsultaPago('Todavía no hay un pago registrado para esta sesión.', false);
    return;
  }
  const estadoPago = String(pago.estado || '').toUpperCase();
  const estadoPedido = String(pedido.estado || 'PENDIENTE').toUpperCase();
  const folio = escaparHTML(pedido.id || pago.pedidoId || pagoRetorno.pedidoId);
  const monto = formatearMonedaFactura(Number(pago.monto || pedido.total || 0));
  const detalle = pago.detalle ? `<p class="payment-return-detail">${escaparHTML(pago.detalle)}</p>` : '';
  const pedidoPendiente = estadoPedido === 'PENDIENTE';
  const metodoEnLinea = pagoRetorno.metodoPago ? esMetodoPagoEnLinea(pagoRetorno.metodoPago) : pagoEnLinea.habilitado;
  let icono = '!';
  let clase = 'payment-return-warn';
  let titulo = '';
  let mensaje = '';
  let extras = '';
  let acciones = '';

  if (estadoPago === 'PAGADO') {
    limpiarPagoPendiente();
    if (pedidoPendiente) {
      titulo = 'Pago recibido; pedido pendiente de confirmación';
      mensaje = `Recibimos tu pago de ${monto} para el pedido ${folio}. El pedido sigue pendiente porque no se pudo confirmar automáticamente; el equipo de Capri lo revisará y te contactará.`;
    } else {
      icono = '✓';
      clase = 'payment-return-ok';
      titulo = '¡Pago confirmado!';
      mensaje = `Recibimos tu pago de ${monto} para el pedido ${folio}. El pedido quedó como ${escaparHTML(ETIQUETAS_ESTADO_PEDIDO[estadoPedido] || estadoPedido)}.`;
    }
    acciones = botonesRetornoPagoHTML(true);
  } else if (estadoPago === 'REEMBOLSO_PENDIENTE') {
    limpiarPagoPendiente();
    titulo = 'Pago recibido con el pedido cancelado';
    mensaje = `Stripe confirmó un pago de ${monto} para el pedido ${folio}, pero el pedido fue cancelado. El reembolso queda pendiente de gestión por Capri.`;
    acciones = botonesRetornoPagoHTML(true);
  } else if (estadoPago === 'PENDIENTE') {
    icono = '…';
    clase = 'payment-return-info';
    if (esMetodoPagoOxxo(pagoRetorno.metodoPago)) {
      titulo = 'Pago en proceso en OXXO';
      mensaje = `El pedido ${folio} sigue pendiente de pago. Si ya generaste tu referencia en Stripe, paga en un establecimiento autorizado antes de que venza; Stripe envía el comprobante a tu correo. Cuando se acredite el pago de ${monto}, el pedido se confirmará automáticamente.`;
    } else {
      titulo = 'Estamos confirmando tu pago';
      const seRevisaraSolo = pagoRetorno.intentos < 3;
      if (seRevisaraSolo) {
        pagoRetorno.intentos += 1;
        if (pagoRetorno.temporizador) clearTimeout(pagoRetorno.temporizador);
        pagoRetorno.temporizador = setTimeout(() => consultarEstadoPagoRetorno(false), 3000);
      }
      mensaje = seRevisaraSolo
        ? `Stripe todavía no confirma el pago de ${monto} para el pedido ${folio}. Esta página se actualizará automáticamente en unos segundos.`
        : `Stripe todavía no confirma el pago de ${monto} para el pedido ${folio}. Puedes actualizar el estado manualmente o revisar Mis pedidos más tarde.`;
    }
    acciones = `<button class="btn btn-primary" type="button" data-pago-accion="actualizar" onclick="consultarEstadoPagoRetorno(true)">Actualizar estado</button>${botonesRetornoPagoHTML(false)}`;
  } else {
    titulo = 'El pago no se completó';
    mensaje = `El pago de ${monto} para el pedido ${folio} quedó en estado ${escaparHTML(etiquetaEstadoPago(estadoPago).toLowerCase())}.`;
    const puedeReintentar = pedidoPendiente && Boolean(metodoEnLinea && pagoEnLinea.habilitado);
    if (puedeReintentar) {
      mensaje += esMetodoPagoOxxo(pagoRetorno.metodoPago)
        ? ' Tu pedido sigue pendiente y puedes generar una nueva referencia de pago.'
        : ' Tu pedido sigue pendiente y puedes intentarlo de nuevo.';
      extras = `<div id="pago-retorno-error" class="order-error hidden" role="alert"></div>${campoCorreoRetornoHTML()}`;
      acciones = `<button class="btn btn-primary" type="button" onclick="reintentarPagoRetorno(this)">Reintentar pago en línea</button>${botonesRetornoPagoHTML(false)}`;
    } else {
      acciones = botonesRetornoPagoHTML(true);
    }
  }
  mostrarPanelRetornoPago(`
    <div class="payment-return-icon ${clase}" aria-hidden="true">${icono}</div>
    <h2>${escaparHTML(titulo)}</h2>
    <p>${mensaje}</p>
    ${detalle}
    ${extras}
    <div class="order-confirm-actions">${acciones}</div>`);
}

async function consultarEstadoPagoRetorno(manual = false) {
  const panel = document.getElementById('pago-retorno');
  if (!panel || !pagoRetorno.sesion) return;
  if (pagoRetorno.temporizador) { clearTimeout(pagoRetorno.temporizador); pagoRetorno.temporizador = null; }
  if (manual) {
    pagoRetorno.intentos = 0;
    const boton = panel.querySelector('[data-pago-accion="actualizar"]');
    if (boton) { boton.disabled = true; boton.textContent = 'Consultando...'; }
  }
  try {
    const respuesta = await solicitarAPI('pagos/estado', null, 'GET', { sesion: pagoRetorno.sesion, verificar: '1' });
    renderEstadoPagoRetorno(respuesta);
  } catch (error) {
    if (error.status === 404) {
      renderErrorConsultaPago('No se encontró la sesión de pago indicada. Revisa el enlace o consulta Mis pedidos.', false);
    } else {
      renderErrorConsultaPago(error.message || 'No se pudo consultar el estado del pago.', true);
    }
  }
}

async function reintentarPagoRetorno(boton) {
  const input = document.getElementById('pago-retorno-correo');
  const correo = input ? input.value.trim() : (pagoRetorno.correo || '');
  const box = document.getElementById('pago-retorno-error');
  if (!pagoRetorno.pedidoId) return;
  if (box) { box.classList.add('hidden'); box.textContent = ''; }
  if (!usuarioActivo && !correo) {
    if (box) { box.textContent = 'Escribe el correo con el que registraste el pedido.'; box.classList.remove('hidden'); }
    input?.focus();
    return;
  }
  if (!usuarioActivo && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(correo)) {
    if (box) { box.textContent = 'Escribe un correo electrónico válido.'; box.classList.remove('hidden'); }
    input?.focus();
    return;
  }
  pagoRetorno.correo = correo;
  try {
    await iniciarCheckoutStripe(pagoRetorno.pedidoId, correo, boton);
  } catch (error) {
    const mensaje = `No se pudo iniciar el pago en línea: ${error.message}`;
    if (box) { box.textContent = mensaje; box.classList.remove('hidden'); }
    toast(error.message);
  }
}

async function procesarRetornoPago(parametros) {
  const panel = document.getElementById('pago-retorno');
  const tipo = String(parametros.get('pago') || '').toLowerCase();
  if (!panel || !['exito', 'cancelado'].includes(tipo)) return;
  const pedidoId = String(parametros.get('pedido') || '').trim().toUpperCase();
  const sesionId = String(parametros.get('sesion') || '').trim();
  const pendiente = leerPagoPendiente();
  const coincide = pendiente && (!pedidoId || pendiente.pedido === pedidoId);
  pagoRetorno = {
    pedidoId,
    correo: coincide ? pendiente.correo : '',
    sesion: sesionId,
    metodoPago: '',
    intentos: 0,
    temporizador: null
  };
  if (tipo === 'cancelado') {
    renderPagoCancelado();
    return;
  }
  if (!sesionId || !/^cs_[A-Za-z0-9_]{5,240}$/.test(sesionId)) {
    renderErrorConsultaPago('El enlace de retorno no incluye una sesión de pago válida de Stripe.', false);
    return;
  }
  if (pendiente?.compra) {
    limpiarPagoPendiente();
    renderErrorConsultaPago('Este pago se inició con un flujo anterior y no tiene un pedido asociado en Capri. Si completaste el pago, no vuelvas a pagar; contacta a Capri para verificarlo.', false);
    return;
  }
  mostrarPanelRetornoPago(`
    <div class="payment-return-icon payment-return-info" aria-hidden="true">…</div>
    <h2>Verificando tu pago...</h2>
    <p>Estamos consultando con Stripe el estado de tu pago. No cierres esta página.</p>`);
  await consultarEstadoPagoRetorno(false);
}

async function registrarPedidoMariaDB(datos) {
  const resultado = await solicitarAPI('pedidos', datos, 'POST');
  DB.pedidos.push(resultado.pedido);
  return resultado.pedido;
}

async function registrarPedidoCliente(boton) {
  if (operacionPedidoEnCurso) return;
  ocultarErrorPedido();
  if (!apiConectada) {
    mostrarErrorPedido('Sin conexión con MariaDB no es posible registrar el pedido. No se guardó nada.');
    return;
  }
  if (!carrito.length) { mostrarErrorPedido('Agrega al menos un producto al carrito.'); return; }
  const datos = {
    cliente: document.getElementById('cli-nombre').value.trim(),
    rfc: document.getElementById('cli-rfc').value.trim(),
    correo: document.getElementById('cli-correo').value.trim(),
    telefono: document.getElementById('cli-telefono').value.trim(),
    direccion: document.getElementById('cli-direccion').value.trim(),
    metodoPago: document.getElementById('cli-metodo-pago').value,
    fechaEntrega: document.getElementById('cli-fecha-entrega').value || '',
    observaciones: document.getElementById('cli-observaciones').value.trim(),
    items: carrito.map(item => ({ id: item.id, cant: item.cant }))
  };
  if (!datos.cliente || !datos.correo || !datos.telefono || !datos.direccion) {
    mostrarErrorPedido('Completa nombre, correo, teléfono y dirección de envío.');
    return;
  }
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(datos.correo)) {
    mostrarErrorPedido('Escribe un correo electrónico válido.');
    return;
  }
  if (datos.rfc && !/^[A-ZÑ&0-9]{12,13}$/i.test(datos.rfc)) {
    mostrarErrorPedido('El RFC debe tener 12 o 13 caracteres válidos.');
    return;
  }
  if (datos.fechaEntrega && !/^\d{4}-\d{2}-\d{2}$/.test(datos.fechaEntrega)) {
    mostrarErrorPedido('La fecha de entrega no es válida.');
    return;
  }
  const existencias = distribuirExistenciasCarrito();
  if (existencias.some(entrada => entrada.faltantes > 0)) {
    mostrarConfirmacionStock(existencias);
    return;
  }
  const pagoEnLinea = esMetodoPagoEnLinea(datos.metodoPago);
  operacionPedidoEnCurso = true;
  if (boton) {
    boton.disabled = true;
    boton.textContent = pagoEnLinea
      ? esMetodoPagoOxxo(datos.metodoPago) ? 'Generando referencia...' : 'Conectando con Stripe...'
      : 'Registrando pedido...';
  }
  try {
    if (pagoEnLinea) {
      const pedido = await registrarPedidoMariaDB(datos);
      carrito = [];
      actualizarCarritoUI();
      ultimoCorreoPedido = datos.correo;
      renderConfirmacionPedido(pedido);
      try {
        await iniciarCheckoutStripe(pedido.id, datos.correo, boton);
      } catch (error) {
        renderConfirmacionPedido(pedido, `El pedido se registró, pero no se pudo iniciar el pago: ${error.message}`);
      }
      return;
    }
    const pedido = await registrarPedidoMariaDB(datos);
    carrito = [];
    actualizarCarritoUI();
    ultimoCorreoPedido = datos.correo;
    renderConfirmacionPedido(pedido);
    toast(`Pedido ${pedido.id} registrado.`);
  } catch (error) {
    mostrarErrorPedido(error.message);
  } finally {
    operacionPedidoEnCurso = false;
    if (boton) boton.disabled = false;
    actualizarAvisoPago();
  }
}

// ===================== FACTURACIÓN CLIENTE =====================
const FORMAS_PAGO_POR_METODO = {
  'transferencia bancaria': '03',
  'efectivo contra entrega': '01',
  'pago en oxxo o tiendas de servicio': '01',
  'pago en establecimientos autorizados': '01',
  'tarjeta de credito': '04',
  'tarjeta de credito o debito': '04',
  'tarjeta de debito': '28'
};

function formaPagoSatDesdeMetodo(metodo) {
  const clave = String(metodo || '')
    .trim()
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '');
  return FORMAS_PAGO_POR_METODO[clave] || '';
}

function sincronizarFormaPagoFactura(prefijo, pedidoId) {
  const selectForma = document.getElementById(`${prefijo}-fact-forma`);
  if (!selectForma) return;
  const pedido = DB.pedidos.find(p => p.id === pedidoId);
  const formaPago = formaPagoSatDesdeMetodo(pedido?.metodoPago);
  if (formaPago && [...selectForma.options].some(opcion => opcion.value === formaPago)) {
    selectForma.value = formaPago;
  }
  selectForma.disabled = prefijo === 'cli' && Boolean(formaPago);
}

function datosFacturaFormulario(prefijo, pedido) {
  const formaPagoPedido = prefijo === 'cli' ? formaPagoSatDesdeMetodo(pedido?.metodoPago) : '';
  return {
    pedidoId: pedido?.id || '',
    rfc: document.getElementById(`${prefijo}-fact-rfc`).value.trim() || pedido?.rfc || '',
    razon: document.getElementById(`${prefijo}-fact-razon`).value.trim(),
    regimen: document.getElementById(`${prefijo}-fact-regimen`).value,
    cp: document.getElementById(`${prefijo}-fact-cp`).value.trim(),
    uso: document.getElementById(`${prefijo}-fact-uso`).value,
    formaPago: formaPagoPedido || document.getElementById(`${prefijo}-fact-forma`).value,
    metodoPago: prefijo === 'cli' ? 'PUE' : document.getElementById('adm-fact-metodo').value,
    correo: document.getElementById(`${prefijo}-fact-correo`).value.trim()
  };
}

function conceptosFacturaDesdePedido(pedido) {
  return (pedido.items || []).map(item => ({
    codigo: item.id,
    descripcion: item.nombre,
    cantidad: item.cant,
    precioUnitario: item.precio,
    descuento: 0,
    importe: item.cant * item.precio
  }));
}

function estadoCfdiFactura(factura) {
  const estado = String(factura.estado || '').toUpperCase();
  const estadoCfdi = String(factura.estadoCfdi || (factura.uuidFiscal ? 'TIMBRADO' : 'NO_TIMBRADO')).toUpperCase();
  if (estado === 'CANCELADA') {
    return {
      etiqueta: factura.uuidFiscal ? 'CFDI cancelado' : 'CFDI sin timbrar',
      timbrado: false,
      clase: 'pill-red'
    };
  }
  if (estadoCfdi === 'TIMBRADO') {
    const simulado = String(factura.pacProveedor || '').toLowerCase() === 'simulado';
    return {
      etiqueta: simulado ? 'Timbrado simulado local (sin validez fiscal)' : 'CFDI timbrado',
      timbrado: true,
      clase: simulado ? 'pill-warn' : 'pill-ok'
    };
  }
  if (estadoCfdi === 'ERROR') {
    return { etiqueta: 'Error de timbrado (borrador XML disponible)', timbrado: false, clase: 'pill-red' };
  }
  return { etiqueta: 'Sin timbrar (borrador XML disponible)', timbrado: false, clase: 'pill-warn' };
}

function renderTarjetaFactura(factura, esAdmin = false) {
  const estado = String(factura.estado || 'PENDIENTE').toUpperCase();
  const estadoClase = estado === 'CANCELADA' ? 'pill-red' : (factura.esMuestra ? 'pill-warn' : 'pill-ok');
  const etiquetaEstado = factura.esMuestra
    ? `Factura de muestra${estado === 'CANCELADA' ? ' · CANCELADA' : ''}`
    : estado;
  const cfdi = estadoCfdiFactura(factura);
  return `
    <article class="invoice-result-card">
      <div class="invoice-result-heading">
        <div><strong>${escaparHTML(factura.id)}</strong> · Pedido ${escaparHTML(factura.pedidoId)}</div>
        <span class="pill ${estadoClase}">${escaparHTML(etiquetaEstado)}</span>
      </div>
      <div class="invoice-result-details">
        <div>Fecha: ${escaparHTML(factura.fecha)} · Cliente: <strong>${escaparHTML(factura.cliente || factura.razon)}</strong></div>
        ${estado === 'CANCELADA' && factura.fechaCancelacion ? `<div>Fecha de cancelación: ${escaparHTML(factura.fechaCancelacion)}</div>` : ''}
        <div>RFC: <strong>${escaparHTML(factura.rfc)}</strong> · Razón social: ${escaparHTML(factura.razon)}</div>
        <div>Subtotal: $${Number(factura.subtotal || 0).toLocaleString('es-MX')} · IVA: $${Number(factura.iva || 0).toLocaleString('es-MX')} · <strong>Total: $${Number(factura.total || 0).toLocaleString('es-MX')}</strong></div>
        <div>CFDI: <span class="pill ${cfdi.clase}">${escaparHTML(cfdi.etiqueta)}</span>${factura.uuidFiscal ? ` · UUID: <strong>${escaparHTML(factura.uuidFiscal)}</strong>` : ''}</div>
        ${factura.mensajeCfdi ? `<div>Estatus CFDI: ${escaparHTML(factura.mensajeCfdi)}</div>` : ''}
      </div>
      <div class="invoice-result-actions">
        <button class="btn btn-primary btn-sm" type="button" onclick="descargarFactura('${escaparHTML(factura.id)}')">Descargar factura (PDF)</button>
        ${!factura.esMuestra && estado !== 'CANCELADA' ? `<button class="btn btn-outline btn-sm" type="button" onclick="descargarXmlCfdi('${escaparHTML(factura.id)}')">${cfdi.timbrado ? 'Descargar XML CFDI' : 'Descargar XML CFDI (borrador)'}</button>` : ''}
        ${esAdmin && estado !== 'CANCELADA' ? `<button class="btn btn-danger btn-sm" type="button" onclick="cancelarFacturaAdmin('${escaparHTML(factura.id)}', this)">Cancelar factura</button>` : ''}
      </div>
    </article>`;
}

function mostrarFacturaGenerada(factura, prefijo) {
  const confirmacion = document.getElementById(`${prefijo}-factura-creada`);
  if (confirmacion) {
    confirmacion.classList.remove('hidden');
    confirmacion.innerHTML = `<h3>Factura ${escaparHTML(factura.id)} generada correctamente</h3>${renderTarjetaFactura(factura, prefijo === 'adm')}`;
  }

  if (prefijo === 'cli') {
    const busqueda = document.getElementById('cli-buscar-factura');
    if (busqueda) busqueda.value = factura.id;
    renderResultadoFacturasCliente([factura], document.getElementById('cli-resultado-facturas'));
  } else {
    const busqueda = document.getElementById('adm-buscar-criterio');
    if (busqueda) busqueda.value = factura.id;
  }
}

function urlLogoCapri() {
  const rutaLogo = window.location.pathname.split('/').includes('pages')
    ? '../assets/logo-capri.png'
    : 'assets/logo-capri.png';
  return new URL(rutaLogo, window.location.href).href;
}

function descargarFactura(id) {
  const factura = DB.facturas.find(f => f.id === id);
  if (!factura) { toast('No se encontró la factura para descargar.'); return; }

  const conceptos = Array.isArray(factura.conceptos) ? factura.conceptos : [];
  const avisoCancelada = String(factura.estado || '').toUpperCase() === 'CANCELADA'
    ? `<div class="notice notice-cancelled"><strong>FACTURA CANCELADA</strong>${factura.fechaCancelacion ? ` · ${escaparHTML(factura.fechaCancelacion)}` : ''}</div>`
    : '';
  const avisoMuestra = factura.esMuestra
    ? '<div class="notice"><strong>Factura de demostración; no corresponde a una transacción real.</strong></div>'
    : '';
  const cfdi = estadoCfdiFactura(factura);
  const filasConceptos = conceptos.length
    ? conceptos.map(concepto => `
        <tr>
          <td>${escaparHTML(concepto.codigo)}</td>
          <td>${escaparHTML(concepto.descripcion)}</td>
          <td class="number">${Number(concepto.cantidad || 0)}</td>
          <td class="number">${formatearMonedaFactura(concepto.precioUnitario)}</td>
          <td class="number">${formatearMonedaFactura(concepto.descuento)}</td>
          <td class="number">${formatearMonedaFactura(concepto.importe)}</td>
        </tr>`).join('')
    : '<tr><td colspan="6">Sin conceptos disponibles para esta factura.</td></tr>';
  const pagina = window.open('', '_blank');
  if (!pagina) { toast('Permite las ventanas emergentes para imprimir o guardar la factura como PDF.'); return; }

  const html = `<!doctype html>
    <html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Factura ${escaparHTML(factura.id)} - Capri</title>
      <style>
        *{box-sizing:border-box}body{margin:0;padding:24px;color:#18181b;font:14px/1.45 Arial,sans-serif;background:#f4f4f5}
        main{max-width:900px;margin:20px auto;padding:36px;background:#fff;border:1px solid #e4e4e7}
        header,.invoice-top,.invoice-columns,.totals{display:flex;justify-content:space-between;gap:24px}
        header{align-items:flex-start;padding-bottom:22px;border-bottom:2px solid #dc2626}
        h1{margin:0;color:#991b1b;font-size:26px}h2{margin:0 0 8px;font-size:15px}
        .brand{display:grid;justify-items:start;gap:6px;font-size:14px;font-weight:700}.brand img{display:block;width:150px;height:100px;border-radius:8px;background:transparent;object-fit:contain}.muted{color:#52525b}
        .folio{text-align:right}.folio strong{display:block;color:#991b1b;font-size:19px}
        .notice{margin:20px 0;padding:12px 14px;border:1px solid #f59e0b;background:#fffbeb;color:#78350f}
        .notice-cancelled{border-color:#dc2626;background:#fef2f2;color:#991b1b}
        .invoice-columns{margin:22px 0}.invoice-columns section{flex:1}
        table{width:100%;border-collapse:collapse;margin:22px 0}th,td{padding:9px 8px;border-bottom:1px solid #e4e4e7;text-align:left}
        th{background:#f4f4f5;font-size:12px;text-transform:uppercase}.number{text-align:right;white-space:nowrap}
        .totals{justify-content:flex-end}.totals table{width:min(330px,100%);margin:0}
        .totals td{border:0;padding:5px}.grand-total{color:#991b1b;font-size:17px;font-weight:800}
        footer{margin-top:30px;padding-top:14px;border-top:1px solid #e4e4e7;color:#52525b;font-size:12px}
        .print-toolbar{max-width:900px;margin:16px auto;text-align:right}
        .print-toolbar button{padding:10px 16px;border:0;border-radius:7px;background:#dc2626;color:#fff;font-weight:700;cursor:pointer}
        @page{size:auto;margin:16mm}
        @media print{body{padding:0;background:#fff}main{max-width:none;margin:0;padding:0;border:0}.print-toolbar{display:none}}
      </style>
    </head><body>
      <div class="print-toolbar"><button type="button" onclick="window.print()">Imprimir / Guardar como PDF</button></div>
      <main>
        <header><div><div class="brand"><img src="${escaparHTML(urlLogoCapri())}" alt="Capri Refacciones y Servicio">Factura informativa</div></div>
          <div class="folio"><h1>Factura</h1><strong>${escaparHTML(factura.id)}</strong><span>Fecha: ${escaparHTML(factura.fecha)}</span></div>
        </header>
        <div class="notice"><strong>Documento informativo; no es un CFDI timbrado y no tiene validez fiscal.</strong>
          Este resumen no sustituye el comprobante fiscal emitido por un proveedor autorizado.</div>
        ${avisoCancelada}
        ${avisoMuestra}
        <div class="invoice-columns">
          <section><h2>Datos del cliente</h2><div>${escaparHTML(factura.cliente || factura.razon)}</div>
            <div>Razón social: ${escaparHTML(factura.razon)}</div><div>RFC: ${escaparHTML(factura.rfc)}</div>
            <div>Régimen fiscal: ${escaparHTML(factura.regimen)}</div><div>Código postal: ${escaparHTML(factura.cp)}</div>
          </section>
          <section><h2>Datos de facturación</h2><div>Pedido: ${escaparHTML(factura.pedidoId)}</div>
            <div>Uso CFDI: ${escaparHTML(factura.uso)}</div><div>Forma de pago: ${escaparHTML(factura.formaPago)}</div>
            <div>Método de pago: ${escaparHTML(factura.metodoPago)}</div><div>Correo: ${escaparHTML(factura.correo)}</div>
            <div>CFDI: ${escaparHTML(cfdi.etiqueta)}</div>
            ${factura.uuidFiscal ? `<div>UUID: ${escaparHTML(factura.uuidFiscal)}${factura.fechaTimbrado ? ` · Timbrado: ${escaparHTML(factura.fechaTimbrado)}` : ''}</div>` : ''}
          </section>
        </div>
        <table><thead><tr><th>SKU</th><th>Descripción</th><th class="number">Cant.</th><th class="number">Precio unit.</th><th class="number">Descuento</th><th class="number">Importe</th></tr></thead>
          <tbody>${filasConceptos}</tbody></table>
        <div class="totals"><table>
          <tr><td>Subtotal</td><td class="number">${formatearMonedaFactura(factura.subtotal)}</td></tr>
          <tr><td>IVA</td><td class="number">${formatearMonedaFactura(factura.iva)}</td></tr>
          <tr class="grand-total"><td>Total</td><td class="number">${formatearMonedaFactura(factura.total)}</td></tr>
        </table></div>
        <footer>Capri · Representación informativa generada por el sistema. No sustituye una factura CFDI válida.</footer>
      </main>
      <script>window.addEventListener('load',()=>{window.focus();window.print();});</script>
    </body></html>`;
  pagina.opener = null;
  pagina.document.open();
  pagina.document.write(html);
  pagina.document.close();
}

async function descargarXmlCfdi(id) {
  if (!apiConectada) {
    toast('El modo de demostración es de solo lectura; no se puede descargar el XML CFDI.');
    return;
  }
  try {
    const response = await fetch(`${API_URL}?ruta=facturas/xml&id=${encodeURIComponent(id)}`, {
      method: 'GET',
      credentials: 'same-origin'
    });
    if (!response.ok) {
      let mensaje = 'No se pudo generar el XML CFDI.';
      try {
        const data = await response.json();
        if (data && data.error) mensaje = data.error;
      } catch (_) {}
      throw new Error(mensaje);
    }
    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = `${id}.xml`;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    toast(`XML CFDI de ${id} descargado.`);
  } catch (error) {
    toast(error.message);
  }
}

function formatearMonedaFactura(valor) {
  return '$' + Number(valor || 0).toLocaleString('es-MX', {minimumFractionDigits: 2, maximumFractionDigits: 2});
}

async function elaborarFacturaCliente(boton) {
  if (!apiConectada) {
    toast('El modo de demostración es de solo lectura; no se pueden elaborar facturas.');
    return;
  }
  if (operacionFacturaEnCurso) {
    toast('Ya hay una operación de facturación en curso. Espera a que termine.');
    return;
  }
  const pedidoId = document.getElementById('cli-pedido-facturar').value;
  if (!pedidoId) { toast('No hay pedidos confirmados o entregados pendientes de facturar.'); return; }
  const pedido = DB.pedidos.find(p => p.id === pedidoId);
  if (!pedido) return;
  if (pedido.facturado || !['CONFIRMADO', 'ENTREGADO'].includes(String(pedido.estado || '').toUpperCase())) {
    toast('Solo se pueden facturar pedidos confirmados o entregados.');
    return;
  }
  const datos = datosFacturaFormulario('cli', pedido);

  operacionFacturaEnCurso = true;
  if (boton) boton.disabled = true;
  try {
    const resultado = await solicitarAPI('facturas', datos, 'POST');
    DB.facturas.push(resultado.factura);
    pedido.facturado = true;
    toast(`Factura ${resultado.factura.id} registrada.`);
    await cargarColeccionesAPI();
    mostrarFacturaGenerada(resultado.factura, 'cli');
    refrescarTodo();
  } catch (error) {
    toast(error.message);
  } finally {
    operacionFacturaEnCurso = false;
    if (boton) boton.disabled = false;
  }
}

function renderResultadoFacturasCliente(encontradas, cont) {
  if (!cont) return;
  if (!encontradas.length) {
    cont.innerHTML = '<span class="pill pill-warn">Sin resultados</span> No se encontraron facturas.';
    return;
  }
  cont.innerHTML = encontradas.map(factura => renderTarjetaFactura(factura)).join('');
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
  document.getElementById('editar-prod-compatibilidades').value = producto.compatibilidades || '';
  document.getElementById('editar-prod-clave-prod-serv').value = producto.claveProdServ || '01010101';
  document.getElementById('editar-prod-clave-unidad').value = producto.claveUnidad || 'H87';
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
  if (!apiConectada) { toast('El modo de demostración es de solo lectura.'); return; }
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
    compatibilidades: document.getElementById('editar-prod-compatibilidades').value.trim(),
    claveProdServ: document.getElementById('editar-prod-clave-prod-serv').value.trim(),
    claveUnidad: document.getElementById('editar-prod-clave-unidad').value.trim().toUpperCase(),
    costo: Number(document.getElementById('editar-prod-costo').value),
    precio: Number(document.getElementById('editar-prod-precio').value),
    stock: Number(document.getElementById('editar-prod-stock').value),
    stockMin: Number(document.getElementById('editar-prod-stock-min').value)
  };
  const producto = DB.productos.find(p => p.id === datos.id);
  if (!producto) { toast('No se encontró el producto seleccionado.'); return; }

  try {
    const resultado = await solicitarAPI('productos', datos, 'PUT');
    if (resultado.producto?.id !== datos.id) throw new Error('La API no confirmó la actualización del producto.');
    const actualizado = {...producto, ...resultado.producto, disponible: producto.disponible !== false};
    DB.productos = DB.productos.map(p => p.id === datos.id ? actualizado : p);
    cerrarEdicionProductoAdmin();
    toast(`Producto ${datos.id} actualizado.`);
    refrescarTodo();
  } catch (error) {
    toast(error.message);
  }
}

async function cambiarDisponibilidadProductoAdmin(id, boton) {
  if (!apiConectada) { toast('El modo de demostración es de solo lectura.'); return; }
  const producto = DB.productos.find(p => p.id === id);
  if (!producto) { toast('No se encontró el producto seleccionado.'); return; }
  const activo = producto.disponible !== false;
  const accion = activo ? 'dar de baja' : 'reactivar';
  if (!window.confirm(`¿Deseas ${accion} el producto ${producto.nombre}?`)) return;

  if (boton) boton.disabled = true;
  try {
    if (activo) {
      const resultado = await solicitarAPI('productos', {id}, 'DELETE');
      if (resultado.disponible !== false) throw new Error('La API no confirmó la baja del producto.');
    } else {
      const resultado = await solicitarAPI('productos', {id, disponible: true}, 'PUT');
      if (resultado.producto?.id !== id) throw new Error('La API no confirmó la reactivación del producto.');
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
  if (!apiConectada) { toast('El modo de demostración es de solo lectura.'); return; }
  const id = document.getElementById('adm-prod-id').value.trim() || ('P' + String(DB.productos.length + 1).padStart(3, '0'));
  const nombre = document.getElementById('adm-prod-nombre').value.trim();
  const cat = document.getElementById('adm-prod-cat').value;
  const marca = document.getElementById('adm-prod-marca').value.trim();
  const modelo = document.getElementById('adm-prod-modelo').value.trim();
  const carac = document.getElementById('adm-prod-carac').value.trim();
  const compatibilidades = document.getElementById('adm-prod-compatibilidades').value.trim();
  const claveProdServ = document.getElementById('adm-prod-clave-prod-serv').value.trim() || '01010101';
  const claveUnidad = (document.getElementById('adm-prod-clave-unidad').value.trim() || 'H87').toUpperCase();
  const costo = parseFloat(document.getElementById('adm-prod-costo').value) || 0;
  const precio = parseFloat(document.getElementById('adm-prod-precio').value) || 0;
  const stock = parseInt(document.getElementById('adm-prod-stock').value, 10) || 0;
  const stockMin = parseInt(document.getElementById('adm-prod-stock-min').value, 10) || 0;
  const proveedorId = document.getElementById('adm-prod-proveedor').value;
  const inputImagenes = document.getElementById('adm-prod-images');
  const archivos = Array.from(inputImagenes?.files || []);

  if (!nombre) { toast('Ingresa el nombre del producto.'); return; }
  if (!/^[0-9]{8}$/.test(claveProdServ) || !/^[A-Z0-9]{1,20}$/.test(claveUnidad)) {
    toast('Las claves SAT del producto deben tener 8 dígitos (producto/servicio) y hasta 20 caracteres alfanuméricos (unidad).'); return;
  }
  if (DB.productos.some(p => p.id === id)) { toast('Ese SKU ya existe.'); return; }
  if (archivos.length > 8 || archivos.some(f => !['image/jpeg','image/png','image/webp'].includes(f.type) || f.size > 5 * 1024 * 1024)) {
    toast('Selecciona hasta 8 imágenes JPG, PNG o WebP de máximo 5 MB cada una.'); return;
  }

  const nuevo = { id, nombre, categoria: cat, marca, modelo, caracteristicas: carac, compatibilidades, claveProdServ, claveUnidad, costo, precio, stock, stockMin, proveedorId };
  try {
    const form = new FormData();
    Object.entries({id,nombre,categoria:cat,marca,modelo,caracteristicas:carac,compatibilidades,claveProdServ,claveUnidad,costo,precio,stock,stockMin,proveedorId}).forEach(([k,v]) => form.append(k, v));
    archivos.forEach(file => form.append('imagenes[]', file));
    if (!csrfToken) await obtenerCsrfToken();
    let response = await fetch(`${API_URL}?ruta=productos`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-CSRF-Token': csrfToken || '' },
      body: form
    });
    if (response.status === 419) {
      await obtenerCsrfToken(true);
      response = await fetch(`${API_URL}?ruta=productos`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-CSRF-Token': csrfToken || '' },
        body: form
      });
    }
    let result;
    try {
      result = await response.json();
    } catch (_) {
      throw new Error('La API devolvió una respuesta de producto no válida.');
    }
    if (!result || typeof result !== 'object' || Array.isArray(result)) {
      throw new Error('La API devolvió una respuesta de producto no válida.');
    }
    if (!response.ok) throw new Error(result.error || 'No se pudo guardar el producto.');
    if (!result.producto) throw new Error('La API no confirmó el alta del producto.');
    DB.productos.push(result.producto);
  } catch (error) { toast(error.message); return; }
  document.getElementById('adm-prod-id').value = '';
  document.getElementById('adm-prod-nombre').value = '';
  document.getElementById('adm-prod-marca').value = '';
  document.getElementById('adm-prod-modelo').value = '';
  document.getElementById('adm-prod-carac').value = '';
  document.getElementById('adm-prod-compatibilidades').value = '';
  document.getElementById('adm-prod-clave-prod-serv').value = '01010101';
  document.getElementById('adm-prod-clave-unidad').value = 'H87';
  if (inputImagenes) inputImagenes.value = '';
  const preview = document.getElementById('adm-prod-images-preview');
  if (preview) preview.innerHTML = '';
  toast(`Producto ${nuevo.id} dado de alta.`);
  refrescarTodo();
}

// ===================== ADMIN: ORDEN DE COMPRA =====================
function agregarPartidaOC(productoId = '', cantidad = 1, costoUnitario = null) {
  const contenedor = document.getElementById('adm-oc-partidas');
  if (!contenedor) return;
  const filas = contenedor.querySelectorAll('.oc-item-row');
  if (filas.length >= MAX_PARTIDAS_OC) {
    toast(`Una orden puede incluir hasta ${MAX_PARTIDAS_OC} productos.`);
    return;
  }

  const productos = DB.productos.filter(producto => producto.disponible !== false);
  const productosSeleccionados = new Set(Array.from(filas)
    .map(fila => fila.querySelector('.oc-product-select')?.value)
    .filter(Boolean));
  const productosDisponibles = productos.filter(producto => !productosSeleccionados.has(producto.id));
  if (productos.length && !productosDisponibles.length) {
    toast('Todos los productos disponibles ya están agregados a la orden.');
    return;
  }
  const primerProducto = productosDisponibles.find(producto => producto.id === productoId)
    || productosDisponibles[0]
    || productos[0];
  const idPartida = ++siguientePartidaOC;
  const idProducto = `adm-oc-producto-${idPartida}`;
  const opciones = productos.length
    ? productos.map(producto => `<option value="${escaparHTML(producto.id)}" ${producto.id === primerProducto?.id ? 'selected' : ''}>${escaparHTML(producto.nombre)} (${escaparHTML(producto.id)})</option>`).join('')
    : '<option value="">No hay productos disponibles</option>';
  const costo = costoUnitario === null ? Number(primerProducto?.costo || 0) : Number(costoUnitario);
  const fila = document.createElement('div');
  fila.className = 'oc-item-row';
  fila.innerHTML = `
    <div class="form-group">
      <label for="${idProducto}">Producto</label>
      <select id="${idProducto}" class="oc-product-select" onchange="actualizarCostoOC(this)" ${productos.length ? '' : 'disabled'}>${opciones}</select>
    </div>
    <div class="form-group">
      <label for="adm-oc-cantidad-${idPartida}">Cantidad</label>
      <input id="adm-oc-cantidad-${idPartida}" class="oc-quantity-input" type="number" min="1" step="1" value="${Math.max(1, Number(cantidad) || 1)}" oninput="calcularTotalOC()">
    </div>
    <div class="form-group">
      <label for="adm-oc-costo-${idPartida}">Costo unitario</label>
      <input id="adm-oc-costo-${idPartida}" class="oc-cost-input" type="number" min="0" step="0.01" value="${Number.isFinite(costo) ? costo : 0}" oninput="calcularTotalOC()">
    </div>
    <button class="btn btn-danger btn-sm oc-item-remove" type="button" aria-label="Quitar partida" onclick="eliminarPartidaOC(this)">Quitar</button>`;
  contenedor.appendChild(fila);
  actualizarOpcionesPartidasOC();
  calcularTotalOC();
}

function actualizarOpcionesPartidasOC() {
  const contenedor = document.getElementById('adm-oc-partidas');
  if (!contenedor) return;
  const filas = Array.from(contenedor.querySelectorAll('.oc-item-row'));
  const productosSeleccionados = new Set(filas.map(fila => fila.querySelector('.oc-product-select')?.value).filter(Boolean));
  filas.forEach(fila => {
    const select = fila.querySelector('.oc-product-select');
    if (select) {
      Array.from(select.options).forEach(opcion => {
        opcion.disabled = Boolean(opcion.value && opcion.value !== select.value && productosSeleccionados.has(opcion.value));
      });
    }
    const quitar = fila.querySelector('.oc-item-remove');
    if (quitar) quitar.disabled = filas.length <= 1;
  });
  const botonAgregar = document.getElementById('btn-agregar-partida-oc');
  const productosDisponibles = DB.productos.filter(producto => producto.disponible !== false);
  if (botonAgregar) {
    botonAgregar.disabled = filas.length >= MAX_PARTIDAS_OC
      || productosDisponibles.length === 0
      || productosSeleccionados.size >= productosDisponibles.length;
  }
}

function eliminarPartidaOC(boton) {
  const contenedor = document.getElementById('adm-oc-partidas');
  const fila = boton?.closest('.oc-item-row');
  if (!contenedor || !fila || contenedor.querySelectorAll('.oc-item-row').length <= 1) return;
  fila.remove();
  actualizarOpcionesPartidasOC();
  calcularTotalOC();
}

function actualizarCostoOC(select) {
  if (select) {
    const fila = select.closest('.oc-item-row');
    const producto = DB.productos.find(item => item.id === select.value);
    const costo = fila?.querySelector('.oc-cost-input');
    if (costo) costo.value = Number(producto?.costo || 0);
  }
  actualizarOpcionesPartidasOC();
  calcularTotalOC();
}

function calcularTotalOC() {
  const contenedor = document.getElementById('adm-oc-partidas');
  if (!contenedor) return;
  const filas = Array.from(contenedor.querySelectorAll('.oc-item-row'));
  const subtotal = filas.reduce((suma, fila) => {
    const cantidad = Number(fila.querySelector('.oc-quantity-input')?.value) || 0;
    const costo = Number(fila.querySelector('.oc-cost-input')?.value) || 0;
    return suma + Math.round(cantidad * costo * 100) / 100;
  }, 0);
  const iva = Math.round(subtotal * 0.16 * 100) / 100;
  const total = subtotal + iva;
  const moneda = document.getElementById('adm-oc-moneda')?.value || 'MXN';
  const formato = new Intl.NumberFormat('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  document.getElementById('adm-oc-subtotal').textContent = `${moneda} $${formato.format(subtotal)}`;
  document.getElementById('adm-oc-iva').textContent = `${moneda} $${formato.format(iva)}`;
  document.getElementById('adm-oc-total').textContent = `${moneda} $${formato.format(total)}`;
}

async function confirmarOCAdmin() {
  if (!apiConectada) { toast('El modo de demostración es de solo lectura.'); return; }
  const provId = document.getElementById('adm-oc-proveedor').value;
  const prov = DB.proveedores.find(proveedor => proveedor.id === provId);
  const filas = Array.from(document.querySelectorAll('#adm-oc-partidas .oc-item-row'));
  const items = filas.map(fila => ({
    productoId: fila.querySelector('.oc-product-select')?.value || '',
    cantidad: Number(fila.querySelector('.oc-quantity-input')?.value),
    costoUnitario: Number(fila.querySelector('.oc-cost-input')?.value)
  }));
  if (!prov || !items.length || items.some(item => (
    !DB.productos.some(producto => producto.id === item.productoId && producto.disponible !== false)
    || !Number.isInteger(item.cantidad) || item.cantidad < 1
    || !Number.isFinite(item.costoUnitario) || item.costoUnitario < 0
  ))) {
    toast('Revisa el proveedor y que cada partida tenga producto, cantidad y costo válidos.');
    return;
  }
  if (new Set(items.map(item => item.productoId)).size !== items.length) {
    toast('No repitas un producto; agrupa sus cantidades en una sola partida.');
    return;
  }

  const datos = {
    proveedorId: provId,
    items,
    fechaEntrega: document.getElementById('adm-oc-fecha-entrega').value || fechaHoy(),
    moneda: document.getElementById('adm-oc-moneda').value,
    condiciones: document.getElementById('adm-oc-condiciones').value,
    observaciones: document.getElementById('adm-oc-obs').value.trim()
  };
  const boton = document.querySelector('#win-adm-oc .oc-form-actions button');
  const resultadoOC = document.getElementById('adm-oc-resultado');
  if (resultadoOC) {
    resultadoOC.classList.add('hidden');
    resultadoOC.textContent = '';
  }
  if (boton) boton.disabled = true;
  try {
    const resultado = await solicitarAPI('ordenes-compra', datos, 'POST');
    if (!resultado.orden || !Array.isArray(resultado.orden.items) || resultado.orden.items.length !== items.length) {
      throw new Error('La API no confirmó todas las partidas de la orden.');
    }
    DB.ordenesCompra.unshift(resultado.orden);
    document.getElementById('adm-oc-partidas').replaceChildren();
    agregarPartidaOC();
    document.getElementById('adm-oc-obs').value = '';
    if (resultadoOC) {
      resultadoOC.innerHTML = `<span>Orden ${escaparHTML(resultado.orden.id)} guardada correctamente.</span><button class="btn btn-primary btn-sm" type="button" onclick="descargarOrdenCompra('${escaparHTML(resultado.orden.id)}')">Descargar PDF</button>`;
      resultadoOC.classList.remove('hidden');
    }
    toast(`Orden ${resultado.orden.id} guardada por ${Number(resultado.orden.total).toLocaleString('es-MX', { style: 'currency', currency: resultado.orden.moneda || 'MXN' })}.`);
    refrescarTodo();
  } catch (error) {
    toast(error.message);
  } finally {
    if (boton) boton.disabled = false;
  }
}

function descargarOrdenCompra(id) {
  const orden = DB.ordenesCompra.find(item => item.id === id);
  if (!orden) { toast('No se encontró la orden de compra para descargar.'); return; }
  const items = Array.isArray(orden.items) ? orden.items : [];
  if (!items.length) { toast('La orden no tiene partidas para generar el documento.'); return; }

  const moneda = ['MXN', 'USD'].includes(orden.moneda) ? orden.moneda : 'MXN';
  const formatoMoneda = new Intl.NumberFormat('es-MX', { style: 'currency', currency: moneda });
  const filas = items.map((item, indice) => `
    <tr>
      <td>${indice + 1}</td>
      <td><strong>${escaparHTML(item.producto)}</strong><small>${escaparHTML(item.productoId)}</small></td>
      <td class="number">${Number(item.cantidad || 0)}</td>
      <td class="number">${formatoMoneda.format(Number(item.costoUnitario || 0))}</td>
      <td class="number">${formatoMoneda.format(Number(item.importe ?? (Number(item.cantidad || 0) * Number(item.costoUnitario || 0))))}</td>
    </tr>`).join('');
  const pagina = window.open('', '_blank');
  if (!pagina) { toast('Permite ventanas emergentes para generar el PDF de la orden.'); return; }
  pagina.opener = null;
  const html = `<!doctype html>
    <html lang="es"><head><meta charset="utf-8"><title>Orden de compra ${escaparHTML(orden.id)}</title>
    <style>
      *{box-sizing:border-box}body{margin:0;padding:36px;color:#18181b;font:14px Arial,sans-serif}
      main{max-width:900px;margin:0 auto}.top{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:3px solid #b91c1c;padding-bottom:18px}
      .brand{display:flex;align-items:center;gap:12px}.brand img{display:block;width:132px;height:94px;border-radius:8px;background:transparent;object-fit:contain}
      .brand strong{display:block;font-size:20px;letter-spacing:2px}.brand small,.muted{color:#71717a}
      h1{margin:0;color:#991b1b;text-align:right;font-size:22px}.folio{text-align:right;margin-top:8px;font-size:15px;font-weight:700}
      .meta{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:22px 0}.box{border:1px solid #d4d4d8;border-radius:8px;padding:13px}
      .box h2{margin:0 0 9px;color:#991b1b;font-size:12px;text-transform:uppercase;letter-spacing:.6px}
      .line{display:flex;justify-content:space-between;gap:12px;margin:6px 0}.line span:first-child{color:#71717a}
      table{width:100%;border-collapse:collapse;margin:18px 0}th,td{padding:10px 9px;border-bottom:1px solid #e4e4e7;text-align:left;vertical-align:top}
      th{background:#f4f4f5;color:#3f3f46;font-size:11px;text-transform:uppercase}.number{text-align:right;white-space:nowrap}
      td small{display:block;margin-top:4px;color:#71717a}.totals{width:min(100%,340px);margin:18px 0 18px auto}
      .grand{padding-top:9px;border-top:2px solid #991b1b;font-size:17px;font-weight:700;color:#991b1b}
      .notes{margin-top:22px;border:1px solid #d4d4d8;border-radius:8px;padding:13px;white-space:pre-wrap;min-height:54px}
      .signatures{display:grid;grid-template-columns:1fr 1fr;gap:60px;margin-top:64px;text-align:center}
      .signature{padding-top:8px;border-top:1px solid #71717a}.footer{margin-top:36px;text-align:center;color:#71717a;font-size:11px}
      @page{size:A4;margin:14mm}@media print{body{padding:0}.no-print{display:none}}
    </style></head><body><main>
      <header class="top">
        <div class="brand"><img src="${escaparHTML(urlLogoCapri())}" alt="Capri Refacciones y Servicio"></div>
        <div><h1>ORDEN DE COMPRA</h1><div class="folio">${escaparHTML(orden.id)}</div><div class="muted" style="text-align:right">${escaparHTML(orden.estado)}</div></div>
      </header>
      <section class="meta">
        <div class="box"><h2>Proveedor</h2><strong>${escaparHTML(orden.proveedor)}</strong><div class="muted">Código: ${escaparHTML(orden.proveedorId)}</div></div>
        <div class="box"><h2>Datos de compra</h2>
          <div class="line"><span>Emisión</span><strong>${escaparHTML(orden.fechaEmision)}</strong></div>
          <div class="line"><span>Entrega estimada</span><strong>${escaparHTML(orden.fechaEntrega || 'Por definir')}</strong></div>
          <div class="line"><span>Condiciones</span><strong>${escaparHTML(orden.condiciones)}</strong></div>
          <div class="line"><span>Moneda</span><strong>${escaparHTML(moneda)}</strong></div>
        </div>
      </section>
      <table><thead><tr><th>#</th><th>Producto / SKU</th><th class="number">Cantidad</th><th class="number">Costo unitario</th><th class="number">Importe</th></tr></thead><tbody>${filas}</tbody></table>
      <section class="totals">
        <div class="line"><span>Subtotal</span><strong>${formatoMoneda.format(Number(orden.subtotal || 0))}</strong></div>
        <div class="line"><span>IVA (16%)</span><strong>${formatoMoneda.format(Number(orden.iva || 0))}</strong></div>
        <div class="line grand"><span>Total</span><strong>${formatoMoneda.format(Number(orden.total || 0))}</strong></div>
      </section>
      <section class="notes"><strong>Observaciones e instrucciones</strong><div>${escaparHTML(orden.observaciones || 'Sin observaciones.')}</div></section>
      <section class="signatures"><div class="signature">Autorizó</div><div class="signature">Recibió</div></section>
      <footer class="footer">Documento generado por Capri · Orden de compra ${escaparHTML(orden.id)}</footer>
    </main><script>window.addEventListener('load',()=>{window.focus();window.print();});</script></body></html>`;
  pagina.document.open();
  pagina.document.write(html);
  pagina.document.close();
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
async function elaborarFacturaAdmin(boton) {
  if (!apiConectada) {
    toast('El modo de demostración es de solo lectura; no se pueden elaborar facturas.');
    return;
  }
  if (operacionFacturaEnCurso) {
    toast('Ya hay una operación de facturación en curso. Espera a que termine.');
    return;
  }
  const pedidoId = document.getElementById('adm-fact-pedido').value;
  if (!pedidoId) { toast('No hay pedidos confirmados o entregados pendientes de facturar.'); return; }
  const pedido = DB.pedidos.find(p => p.id === pedidoId);
  if (!pedido) return;
  if (pedido.facturado) { toast('Ese pedido ya fue facturado.'); return; }
  if (!['CONFIRMADO', 'ENTREGADO'].includes(String(pedido.estado || '').toUpperCase())) {
    toast('Solo se pueden facturar pedidos confirmados o entregados.');
    return;
  }
  const datos = datosFacturaFormulario('adm', pedido);

  operacionFacturaEnCurso = true;
  if (boton) boton.disabled = true;
  try {
    const resultado = await solicitarAPI('facturas', datos, 'POST');
    DB.facturas.push(resultado.factura);
    pedido.facturado = true;
    toast(`Factura ${resultado.factura.id} registrada por Admin.`);
    await cargarColeccionesAPI();
    mostrarFacturaGenerada(resultado.factura, 'adm');
    refrescarTodo();
    await consultarFacturaAdmin();
  } catch (error) {
    toast(error.message);
  } finally {
    operacionFacturaEnCurso = false;
    if (boton) boton.disabled = false;
  }
}

function renderTablaFacturas(facturas = DB.facturas, mensajeVacio = 'No hay facturas que coincidan con los filtros.', tablaId = 'tabla-facturas') {
  const tabla = document.getElementById(tablaId);
  if (!tabla) return;
  const resumen = tablaId === 'tabla-facturas' ? document.getElementById('adm-buscar-resultado') : null;
  if (resumen) resumen.textContent = `Mostrando ${facturas.length} ${facturas.length === 1 ? 'factura' : 'facturas'}.`;
  tabla.innerHTML = `
    <thead>
      <tr>
        <th>ID Factura</th><th>Fecha</th><th>Pedido</th><th>RFC</th><th>Razón Social</th>
        <th>Régimen</th><th>Uso CFDI</th><th>Forma pago</th><th>Subtotal</th><th>IVA</th><th>Total</th><th>Estado</th><th>Acciones</th>
      </tr>
    </thead>
    <tbody>${facturas.length ? facturas.map(f => `
      <tr>
        <td><strong>${escaparHTML(f.id)}</strong></td>
        <td>${escaparHTML(f.fecha)}</td>
        <td>${escaparHTML(f.pedidoId)}</td>
        <td>${escaparHTML(f.rfc)}</td>
        <td>${escaparHTML(f.razon)}</td>
        <td>${escaparHTML(f.regimen)}</td>
        <td>${escaparHTML(f.uso)}</td>
        <td>${escaparHTML(f.formaPago)}</td>
        <td>$${Number(f.subtotal || 0).toLocaleString('es-MX')}</td>
        <td>$${Number(f.iva || 0).toLocaleString('es-MX')}</td>
        <td>$${Number(f.total || 0).toLocaleString('es-MX')}</td>
        <td><span class="pill ${String(f.estado || '').toUpperCase() === 'CANCELADA' ? 'pill-red' : (f.esMuestra ? 'pill-warn' : 'pill-ok')}">${f.esMuestra ? `Muestra${String(f.estado || '').toUpperCase() === 'CANCELADA' ? ' · Cancelada' : ''}` : escaparHTML(f.estado)}</span>${String(f.estado || '').toUpperCase() === 'CANCELADA' && f.fechaCancelacion ? `<br><small class="muted">${escaparHTML(f.fechaCancelacion)}</small>` : ''}<br><small class="muted">CFDI: ${escaparHTML(estadoCfdiFactura(f).etiqueta)}${f.uuidFiscal ? ` · ${escaparHTML(f.uuidFiscal)}` : ''}</small></td>
        <td>
          <div class="table-actions">
            <button class="btn btn-primary btn-sm" type="button" onclick="descargarFactura('${escaparHTML(f.id)}')">Descargar PDF</button>
            ${!f.esMuestra && String(f.estado || '').toUpperCase() !== 'CANCELADA' ? `<button class="btn btn-outline btn-sm" type="button" onclick="descargarXmlCfdi('${escaparHTML(f.id)}')">Descargar XML</button>` : ''}
            ${String(f.estado || '').toUpperCase() !== 'CANCELADA' ? `<button class="btn btn-danger btn-sm" type="button" onclick="cancelarFacturaAdmin('${escaparHTML(f.id)}', this)">Cancelar</button>` : ''}
          </div>
        </td>
      </tr>`).join('') : `<tr><td colspan="13" class="invoice-history-empty">${escaparHTML(mensajeVacio)}</td></tr>`}
    </tbody>`;
}

async function cancelarFacturaAdmin(id, boton) {
  if (!apiConectada) {
    toast('El modo de demostración es de solo lectura; no se pueden cancelar facturas.');
    return;
  }
  if (operacionFacturaEnCurso) {
    toast('Ya hay una operación de facturación en curso. Espera a que termine.');
    return;
  }
  const factura = DB.facturas.find(f => f.id === id);
  if (!factura) { toast('No se encontró la factura seleccionada.'); return; }
  if (String(factura.estado || '').toUpperCase() === 'CANCELADA') {
    toast('La factura ya está cancelada.');
    return;
  }
  if (!window.confirm(`¿Cancelar la factura ${id}? Se conservará en el historial y el pedido podrá facturarse nuevamente.`)) return;

  operacionFacturaEnCurso = true;
  if (boton) boton.disabled = true;
  try {
    const resultado = await solicitarAPI('facturas', {id}, 'PATCH');
    if (resultado.id !== id || resultado.estado !== 'CANCELADA') {
      throw new Error('La API no confirmó la cancelación de la factura.');
    }
    await cargarColeccionesAPI();
    const facturaActualizada = DB.facturas.find(f => f.id === id) || factura;
    facturaActualizada.estado = 'CANCELADA';
    const q = (document.getElementById('adm-buscar-criterio')?.value || '').trim().toLowerCase();
    const estadoFiltro = (document.getElementById('adm-buscar-estado')?.value || '').toUpperCase();
    const encontradas = DB.facturas.filter(f => {
      const matchQ = [f.rfc, f.pedidoId, f.id, f.razon]
        .some(valor => String(valor || '').toLowerCase().includes(q));
      const matchEstado = !estadoFiltro || String(f.estado || '').toUpperCase() === estadoFiltro;
      return matchQ && matchEstado;
    });
    const confirmacion = document.getElementById('adm-factura-creada');
    if (confirmacion && confirmacion.textContent.includes(id)) {
      confirmacion.innerHTML = `<h3>Factura ${escaparHTML(id)} cancelada</h3>${renderTarjetaFactura(facturaActualizada, true)}`;
    }
    refrescarTodo();
    renderTablaFacturas(encontradas);
    toast(`Factura ${id} cancelada y conservada en el historial.`);
  } catch (error) {
    toast(error.message);
  } finally {
    operacionFacturaEnCurso = false;
    if (boton) boton.disabled = false;
  }
}

async function consultarFacturaAdmin() {
  const q = (document.getElementById('adm-buscar-criterio')?.value || '').trim();
  const estado = document.getElementById('adm-buscar-estado')?.value || '';
  const cont = document.getElementById('adm-buscar-resultado');
  if (!cont) return;
  if (apiConectada) {
    cont.textContent = 'Buscando facturas...';
    try {
      const parametros = {};
      if (q) parametros.q = q;
      if (estado) parametros.estado = estado.toUpperCase();
      const resultado = await solicitarAPI('facturas', null, 'GET', parametros);
      DB.facturas = resultado.facturas || [];
      renderTablaFacturas(DB.facturas);
    } catch (error) {
      renderTablaFacturas([], 'No se pudo consultar el historial de facturas.');
      cont.textContent = `No se pudo consultar el historial: ${error.message}`;
    }
    return;
  }
  const encontradas = DB.facturas.filter(f => {
    const matchQ = [f.rfc, f.pedidoId, f.id, f.razon]
      .some(valor => String(valor || '').toLowerCase().includes(q.toLowerCase()));
    const matchEstado = !estado || String(f.estado || '').toUpperCase() === estado.toUpperCase();
    return matchQ && matchEstado;
  });
  renderTablaFacturas(encontradas);
}

function limpiarConsultaFacturaAdmin() {
  const busqueda = document.getElementById('adm-buscar-criterio');
  const estado = document.getElementById('adm-buscar-estado');
  if (busqueda) busqueda.value = '';
  if (estado) estado.value = '';
  void consultarFacturaAdmin();
}

// ===================== REFRESCAR SELECTS Y TABLAS =====================
function poblarSelectOpciones(select, opciones, placeholder = '') {
  if (!select) return;
  const inicio = placeholder ? `<option value="">${escaparHTML(placeholder)}</option>` : '';
  select.innerHTML = inicio + opciones.map(op =>
    `<option value="${escaparHTML(op)}">${escaparHTML(op)}</option>`
  ).join('');
}

function limpiarFiltrosHistorialOC() {
  ['historial-oc-busqueda', 'historial-oc-estado', 'historial-oc-desde', 'historial-oc-hasta'].forEach(id => {
    const control = document.getElementById(id);
    if (control) control.value = '';
  });
  renderTablaOC();
}

function renderTablaOC(tablaId = 'tabla-oc') {
  const tabla = document.getElementById(tablaId);
  if (!tabla) return;
  const esTablaHistorial = tablaId === 'tabla-oc';

  const busqueda = esTablaHistorial
    ? (document.getElementById('historial-oc-busqueda')?.value || '')
        .trim()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLocaleLowerCase('es-MX')
    : '';
  const estadoFiltro = esTablaHistorial ? (document.getElementById('historial-oc-estado')?.value || '') : '';
  const fechaDesde = esTablaHistorial ? (document.getElementById('historial-oc-desde')?.value || '') : '';
  const fechaHasta = esTablaHistorial ? (document.getElementById('historial-oc-hasta')?.value || '') : '';
  const resumen = esTablaHistorial ? document.getElementById('historial-oc-resumen') : null;
  const rangoInvalido = esTablaHistorial && Boolean(fechaDesde && fechaHasta && fechaDesde > fechaHasta);

  const ordenes = [...DB.ordenesCompra].sort((a, b) => {
    const diferenciaFecha = String(b.fechaEmision || '').localeCompare(String(a.fechaEmision || ''));
    return diferenciaFecha || Number(b.idInterno || 0) - Number(a.idInterno || 0);
  });
  const filtradas = !esTablaHistorial ? ordenes : ordenes.filter(orden => {
    const fechaOrden = String(orden.fechaEmision || '').slice(0, 10);
    const textoOrden = [
      orden.id,
      orden.proveedor,
      ...(Array.isArray(orden.items) ? orden.items.flatMap(item => [item.producto, item.productoId]) : [])
    ].filter(Boolean).join(' ').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es-MX');

    return (!busqueda || textoOrden.includes(busqueda))
      && (!estadoFiltro || String(orden.estado || '').toUpperCase() === estadoFiltro)
      && (!fechaDesde || fechaOrden >= fechaDesde)
      && (!fechaHasta || fechaOrden <= fechaHasta);
  });

  if (resumen) {
    resumen.textContent = rangoInvalido
      ? 'La fecha inicial no puede ser posterior a la fecha final.'
      : `Mostrando ${filtradas.length} de ${ordenes.length} ${ordenes.length === 1 ? 'orden' : 'órdenes'}.`;
  }

  const transicionesOC = { BORRADOR: ['CONFIRMADA', 'CANCELADA'], CONFIRMADA: ['RECIBIDA', 'CANCELADA'], RECIBIDA: [], CANCELADA: [] };
  tabla.innerHTML = `
    <thead>
      <tr>
        <th>ID OC</th><th>Emisión</th><th>Entrega</th><th>Proveedor</th><th>Partidas</th>
        <th>Moneda</th><th>Condiciones</th><th>Subtotal</th><th>IVA</th><th>Total</th><th>Estado</th><th>Acciones</th>
      </tr>
    </thead>
    <tbody>${!ordenes.length
      ? `<tr><td colspan="12" class="oc-history-empty">No hay órdenes de compra registradas.</td></tr>`
      : (rangoInvalido || !filtradas.length)
        ? `<tr><td colspan="12" class="oc-history-empty">No hay órdenes que coincidan con los filtros.</td></tr>`
        : filtradas.map(orden => {
          const itemsOC = Array.isArray(orden.items) ? orden.items : [];
          const monedaOC = ['MXN', 'USD'].includes(orden.moneda) ? orden.moneda : 'MXN';
          const formatoMonedaOC = new Intl.NumberFormat('es-MX', { style: 'currency', currency: monedaOC });
          const detallesOC = itemsOC.length
            ? itemsOC.map(item => `<div class="oc-order-item"><strong>${escaparHTML(item.producto || item.productoId)}</strong><small>${Number(item.cantidad || 0)} × ${formatoMonedaOC.format(Number(item.costoUnitario || 0))} = ${formatoMonedaOC.format(Number(item.importe ?? (Number(item.cantidad || 0) * Number(item.costoUnitario || 0))))}</small></div>`).join('')
            : '<span class="muted">Sin partidas</span>';
          const estadoOC = String(orden.estado || '').toUpperCase();
          const claseEstado = estadoOC === 'RECIBIDA' ? 'pill-ok' : (estadoOC === 'CANCELADA' ? 'pill-red' : 'pill-warn');
          const accionesEstado = apiConectada
            ? (transicionesOC[estadoOC] || [])
                .map(estado => `<button class="btn btn-outline btn-sm" type="button" onclick="cambiarEstadoOC('${escaparHTML(orden.id)}','${estado}')">${estado}</button>`).join(' ')
            : '';
          const acciones = `<div class="table-actions"><button class="btn btn-primary btn-sm oc-download-action" type="button" onclick="descargarOrdenCompra('${escaparHTML(orden.id)}')">Descargar PDF</button>${accionesEstado}</div>`;
          return `
          <tr>
            <td><strong>${escaparHTML(orden.id)}</strong></td>
            <td>${escaparHTML(orden.fechaEmision)}</td>
            <td>${escaparHTML(orden.fechaEntrega)}</td>
            <td>${escaparHTML(orden.proveedor)}</td>
            <td><div class="oc-order-items">${detallesOC}</div></td>
            <td>${escaparHTML(orden.moneda)}</td>
            <td>${escaparHTML(orden.condiciones)}</td>
            <td>${formatoMonedaOC.format(Number(orden.subtotal || 0))}</td>
            <td>${formatoMonedaOC.format(Number(orden.iva || 0))}</td>
            <td><strong>${formatoMonedaOC.format(Number(orden.total || 0))}</strong></td>
            <td><span class="pill ${claseEstado}">${escaparHTML(orden.estado)}</span></td>
            <td>${acciones}</td>
          </tr>`;
        }).join('')}
    </tbody>`;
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
  const estadosFacturables = ['CONFIRMADO', 'ENTREGADO'];
  const pedidosPendientes = DB.pedidos.filter(p =>
    !p.facturado && estadosFacturables.includes(String(p.estado || '').toUpperCase())
  );
  const selectorPedidoCliente = document.getElementById('cli-pedido-facturar');
  if (selectorPedidoCliente) selectorPedidoCliente.innerHTML = pedidosPendientes.length
    ? pedidosPendientes.map(p => `<option value="${escaparHTML(p.id)}">${escaparHTML(p.id)} — ${escaparHTML(p.cliente)} ($${Number(p.total || 0).toLocaleString('es-MX')})</option>`).join('')
    : `<option value="">(No hay pedidos confirmados o entregados pendientes de facturar)</option>`;

  // Selects admin
  const selectorProveedorOC = document.getElementById('adm-oc-proveedor');
  if (selectorProveedorOC) selectorProveedorOC.innerHTML = DB.proveedores.map(pr =>
    `<option value="${escaparHTML(pr.id)}">${escaparHTML(pr.nombre)}</option>`
  ).join('');
  const partidasOC = document.getElementById('adm-oc-partidas');
  if (partidasOC) {
    if (!partidasOC.querySelector('.oc-item-row')) agregarPartidaOC();
    else actualizarOpcionesPartidasOC();
  }
  const selectorProveedorProducto = document.getElementById('adm-prod-proveedor');
  if (selectorProveedorProducto) selectorProveedorProducto.innerHTML = DB.proveedores.map(pr =>
    `<option value="${escaparHTML(pr.id)}">${escaparHTML(pr.nombre)}</option>`
  ).join('');
  const pedidosFacturablesAdmin = DB.pedidos.filter(p =>
    !p.facturado && estadosFacturables.includes(String(p.estado || '').toUpperCase())
  );
  const selectorPedidoAdmin = document.getElementById('adm-fact-pedido');
  if (selectorPedidoAdmin) selectorPedidoAdmin.innerHTML = pedidosFacturablesAdmin.length
    ? pedidosFacturablesAdmin.map(p => `<option value="${escaparHTML(p.id)}">${escaparHTML(p.id)} — ${escaparHTML(p.cliente)} · ${escaparHTML(String(p.estado || ''))} ($${Number(p.total || 0).toLocaleString('es-MX')})</option>`).join('')
    : `<option value="">(No hay pedidos confirmados o entregados pendientes de facturar)</option>`;
  sincronizarFormaPagoFactura('cli', selectorPedidoCliente?.value || '');
  sincronizarFormaPagoFactura('adm', selectorPedidoAdmin?.value || '');

  renderTablaPedidos();

  renderTablaFacturas();

  renderTablaOC();

  actualizarAlmacenAdmin();

  renderCatalogo('cli');
  renderCatalogo('admin');
  renderInicio();
  actualizarCarritoUI();
  actualizarAvisoPago();
  calcularTotalOC();
}

// Inicialización
async function iniciarAplicacion() {
  aplicarTema(localStorage.getItem('capri-theme') || 'dark');
  actualizarPanelCuenta();
  const avatarPerfil = document.getElementById('perfil-avatar');
  if (avatarPerfil) avatarPerfil.src = usuarioActivo?.foto || FOTO_PERFIL_DEFAULT;
  configurarHero();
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
    mostrarAvisoModoDemo();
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
    actualizarAvisoPago();
  }
  if (!apiConectada) {
    const facturaMuestra = DB.facturas.find(f => f.esMuestra);
    if (facturaMuestra) {
      const busquedaCliente = document.getElementById('cli-buscar-factura');
      if (busquedaCliente) {
        busquedaCliente.value = facturaMuestra.id;
        renderResultadoFacturasCliente([facturaMuestra], document.getElementById('cli-resultado-facturas'));
      }
      const busquedaAdmin = document.getElementById('adm-buscar-criterio');
      if (busquedaAdmin) {
        busquedaAdmin.value = facturaMuestra.id;
        renderTablaFacturas([facturaMuestra]);
      }
    }
  }
  const parametrosURL = new URLSearchParams(window.location.search);
  const seccionAdmin = parametrosURL.get('seccion');
  if (adminAutenticado && document.getElementById('vista-admin') && seccionAdmin?.startsWith('adm-')) {
    history.replaceState({}, '', window.location.pathname);
    irAdmin(seccionAdmin);
  }
  if (parametrosURL.has('verificar') && document.getElementById('pantalla-login')) {
    const tokenVerificacion = parametrosURL.get('verificar') || '';
    history.replaceState({}, '', window.location.pathname);
    await procesarVerificacionEmail(tokenVerificacion);
  } else if (parametrosURL.get('cambiar-correo') === '1') {
    await procesarConfirmacionCorreo(parametrosURL.get('token') || '');
  } else if (parametrosURL.get('recuperar') === '1' && document.getElementById('pantalla-login')) {
    mostrarLogin();
    mostrarRestablecerPassword(parametrosURL.get('token') || '');
  } else if (parametrosURL.get('login') === '1' && document.getElementById('pantalla-login')) {
    mostrarLogin();
  }
  if (parametrosURL.get('cuenta') === '1' && usuarioActivo) toggleAccountPanel(true);
  if (parametrosURL.get('pedidos') === '1' && document.getElementById('vista-cliente')) {
    if (usuarioActivo?.rol === 'CLIENTE') {
      irCliente('cli-pedidos');
      document.getElementById('vista-cliente').scrollIntoView({ behavior: 'smooth', block: 'start' });
    } else if (!usuarioActivo && document.getElementById('pantalla-login')) {
      mostrarLogin();
    }
  }
  const retornoPago = (parametrosURL.get('pago') || '').toLowerCase();
  if (['exito', 'cancelado'].includes(retornoPago)) {
    await procesarRetornoPago(parametrosURL);
  }
}

iniciarAplicacion();

