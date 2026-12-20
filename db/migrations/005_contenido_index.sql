-- Capri: contenido editable del index (mensajes, imágenes y noticias).
-- Idempotente: conserva el contenido existente.
USE capri;

CREATE TABLE IF NOT EXISTS CONTENIDO_INDEX (
  CLAVE VARCHAR(40) NOT NULL PRIMARY KEY,
  VALOR JSON NOT NULL,
  FECHA_ACTUALIZACION DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT IGNORE INTO CONTENIDO_INDEX (CLAVE, VALOR) VALUES
  ('hero', JSON_OBJECT(
    'slides', JSON_ARRAY(
      JSON_OBJECT('eyebrow','CAPRI · SOBRE NOSOTROS','titulo','Refacciones que acompañan cada camino.','mensaje','Conoce la historia, el equipo y el compromiso detrás de cada pieza que entregamos.','imagen','assets/hero-nosotros.svg','cta','Conoce Capri','enlace','pages/nosotros.html'),
      JSON_OBJECT('eyebrow','CAPRI · CATÁLOGO','titulo','Encuentra la pieza correcta para tu vehículo.','mensaje','Explora refacciones, compara opciones y elige con confianza para cada proyecto.','imagen','assets/hero-catalogo.svg','cta','Explorar catálogo','enlace','pages/catalogo.html'),
      JSON_OBJECT('eyebrow','CAPRI · CONTACTO','titulo','Hablemos de lo que necesitas.','mensaje','¿No encuentras una refacción? Escríbenos y te ayudamos a identificarla.','imagen','assets/hero-contacto.svg','cta','Contáctanos','enlace','pages/contacto.html')
    )
  )),
  ('mensajes', JSON_OBJECT(
    'bienvenida', 'Piezas más vendidas',
    'descripcion', 'Encuentra rápido algunas de las piezas favoritas de nuestros clientes.',
    'kicker', 'SELECCIÓN CAPRI'
  )),
  ('noticias', JSON_ARRAY(
    JSON_OBJECT('titulo','Nuevo catálogo disponible','mensaje','Ya puedes consultar refacciones, marcas y existencias desde nuestro catálogo en línea.','fecha','2026-01-15'),
    JSON_OBJECT('titulo','Atención personalizada','mensaje','Nuestro equipo te ayuda a identificar la pieza correcta para tu vehículo.','fecha','2026-02-02')
  ));
