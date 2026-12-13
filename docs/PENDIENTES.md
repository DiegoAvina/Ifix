# Pendientes

Marca cada casilla (`[x]`) al terminarla.

---

## Subir Envia a producción (rama `envia-etapas-2-5`)

> El código ya está probado (todas las pruebas pasan y el frontend compila). La compra de guías llega **apagada** a producción: nada se compra hasta encender el interruptor del panel. Detalle técnico en [envia.md](envia.md).

### 1. Antes de subir
- [ ] Respaldo de la base de datos de producción (hay 12 migraciones nuevas de Envia)
- [ ] Unir la rama `envia-etapas-2-5` a `main` (pull request en GitHub) y subir `main`

### 2. En el servidor, en este orden
- [ ] `php artisan down` (modo mantenimiento)
- [ ] `git pull`
- [ ] `composer install --no-dev --optimize-autoloader`
- [ ] `npm ci && npm run build` (agrega la librería `three` para la vista 3D del envío)
- [ ] `php artisan migrate --force`
- [ ] `php artisan optimize:clear` y luego `php artisan optimize` (config, rutas y vistas en caché)
- [ ] `php artisan filament:optimize` (caché de componentes del panel)
- [ ] `php artisan up`

### 3. `.env` de producción (nuevas variables)
- [ ] `ENVIA_TOKEN=` llave **real** de Envia (Envia → Configuración → API)
- [ ] `ENVIA_BASE_URL=https://api.envia.com` y `ENVIA_QUERIES_URL=https://queries.envia.com`
- [ ] `ENVIA_WEBHOOK_SECRET=` el "Signing secret" del webhook de producción (paso 4)
- [ ] Si existe, borrar `ENVIA_LABELS_ENABLED` (ya no se usa: ahora es el botón del panel)
- [ ] `php artisan config:clear` y `php artisan optimize` después de cualquier cambio al `.env`
- [ ] `php artisan envia:verificar` → token configurado, ambiente REAL, compra de guías "desactivado (panel)"

### 4. En Envia (producción)
- [ ] Recargar saldo
- [ ] Webhooks → agregar tipo `simpleTracking` con URL `https://tudominio.com/webhooks/envia`; copiar su "Signing secret" al `.env`
- [ ] Confirmar que el scheduler corre cada minuto (lo mismo que necesitan los correos, sección siguiente): rastrea las guías cada hora y prepara los pedidos pagados

### 5. En el panel (Tienda en línea → Envia y Cajas de envío)
- [ ] Remitente completo, paqueterías a cotizar y costo de manejo
- [ ] Dar de alta las **cajas reales** con medidas y peso máximo
- [ ] Pesar y medir los productos y marcarlos como verificados (Producto → Envío)
- [ ] Sucursal de origen de Paquetexpress (ver sección "Envíos con Envia" más abajo)
- [ ] Hacer una cotización de un pedido real ("Más de envío → Cotizar a mano") y revisar que los precios tengan sentido
- [ ] Cuando todo lo anterior esté listo: **"Encender compra de guías"** (la confirmación avisa en rojo que serán REALES)
- [ ] Primera guía real: comprobar el rastreo ("Historial de guías y rastreo" debe mostrar "aviso de Envia") y luego encender "Avisar al cliente por correo"

---

## Correos en producción (no se están enviando) ⚠️

> Al pagar un pedido se manda "pago recibido" al cliente y "pedido nuevo" al personal de Lunar con permiso de pedidos (y a `ORDER_NOTIFY_EMAILS`). Los correos van en cola: sin el scheduler, no sale ninguno.

- [ ] Subir el código nuevo a producción
- [ ] En el servidor de producción: `php artisan correos:diagnostico` y anotar las líneas con ✗
- [ ] `.env`: `MAIL_MAILER=smtp`, datos SMTP de Hostinger, `MAIL_FROM_ADDRESS=ifixnotificaciones@tiendaifix.com`, `QUEUE_CONNECTION=database`
- [ ] `.env`: `ORDER_NOTIFY_EMAILS=` con el buzón de ventas (recibe todos los avisos aunque no haya personal)
- [ ] `php artisan config:clear`
- [ ] Cron cada minuto: `* * * * * cd /ruta/del/proyecto && php artisan schedule:run >> /dev/null 2>&1` (o dejar corriendo `php artisan schedule:work` si es una PC/servidor propio)
- [ ] `php artisan correos:diagnostico --enviar=tu@correo.com` → que llegue el correo de prueba
- [ ] Si hay correos fallidos: corregir la causa y `php artisan queue:retry all`
- [ ] En Lunar → Personal: a cada persona nueva que atienda pedidos, darle el permiso de pedidos (o admin) para que reciba los avisos
- [ ] Hacer un pedido real de prueba y confirmar que llegan los dos correos (cliente y personal)

---

## SEO: que Google encuentre a IFIX (búsquedas "ifix detallado", etc.)

> El código ya está listo (schema de marca, H1, títulos, sitemap, robots). Lo que falta es configuración y altas en herramientas externas. Detalles en [config/seo.php](../config/seo.php).

### 1. `.env` del sitio público (hacer primero) ⚠️

Mientras esto no esté, `robots.txt` responde `Disallow: /` y **Google no indexa nada**.

- [ X] `APP_ENV=production`
- [ X] `APP_DEBUG=false` (también es seguridad: con `true` los errores se muestran a cualquier visitante)
- [ X] `APP_URL=https://tudominio.com` (dominio real, con https, sin `/` al final; hoy está `http://127.0.0.1:8000`)
- [X ] Ejecutar `php artisan config:clear`
- [ ] Comprobar `https://tudominio.com/robots.txt`: debe listar `Disallow: /carrito`, etc. y terminar con `Sitemap: https://tudominio.com/sitemap.xml`
- [ ] Comprobar que `https://tudominio.com/sitemap.xml` abre y muestra URLs con el dominio real
- [ ] Decidir si la tienda pública seguirá corriendo desde la PC de desarrollo (túnel Cloudflare) o desde otro servidor

### 2. Google Search Console

- [ ] Entrar a https://search.google.com/search-console con la cuenta de Google del negocio
- [ ] Agregar propiedad → "Prefijo de URL" → `https://tudominio.com`
- [ ] Método "Etiqueta HTML": copiar solo el valor de `content="..."` en `GOOGLE_SITE_VERIFICATION=` del `.env`
- [ ] `php artisan config:clear` y pulsar "Verificar"
- [ ] Sitemaps → enviar `sitemap.xml`
- [ ] Inspección de URLs → "Solicitar indexación" de la home y 3–4 productos principales
- [ ] Revisar en 2–4 semanas: Rendimiento (búsquedas con las que aparecemos) y Páginas (errores de indexación)

### 3. Bing Webmaster Tools (también alimenta DuckDuckGo, Yahoo y ChatGPT Search)

- [ ] Entrar a https://www.bing.com/webmasters
- [ ] "Importar desde Google Search Console" (no requiere código)
- [ ] Solo si se verifica manualmente: valor de `msvalidate.01` en `BING_SITE_VERIFICATION=`

### 4. Redes sociales oficiales (`SEO_SAME_AS`)

Ayuda a que aparezca el panel de marca de IFIX en Google.

- [ ] Juntar las URLs oficiales: Facebook, Instagram, TikTok, YouTube, Mercado Libre, etc.
- [ ] Ponerlas en el `.env`, en una línea, separadas por coma y sin espacios:
      `SEO_SAME_AS=https://facebook.com/...,https://instagram.com/...`
- [ ] En cada red, poner el enlace a la tienda en la bio / "sitio web"

### 5. Google Business Profile

- [ ] Crear perfil en https://business.google.com con el nombre **IFIX Detallado Automotriz**
- [ ] Categoría: tienda de accesorios / productos para el cuidado de automóviles
- [ ] Sin local abierto al público → ocultar dirección y poner área de servicio: México
- [ ] Sitio web, teléfono +52 55 4169 8230, horario, logo y fotos de productos
- [ ] Completar la verificación que pida Google

### 6. Continuo (mejora con el tiempo)

- [ ] Pedir reseñas en Google Business a clientes satisfechos
- [ ] Conseguir enlaces hacia la tienda: distribuidores, talleres de detallado, blogs y grupos de autos
- [ ] Usar siempre el mismo nombre, "IFIX Detallado Automotriz", en redes, marketplaces y empaques
- [ ] Descripciones propias (no copiadas) en cada producto
- [ ] Escribir los datos para una sección visible "Sobre IFIX" en la home (qué es la marca, origen, qué la distingue) y pasárselos a Claude para maquetarla

---

## Vista de producto en móvil

- [ ] Probar en un teléfono real (o DevTools a 375 px) con un producto de descripción larga y varias imágenes: galería con swipe, lightbox y botón "atrás", barra de compra fija, "Ver descripción completa" y "Ver todas" en especificaciones
- [ ] Mandar capturas para una revisión de diseño visual (jerarquía, contraste, ritmo)

---

## Envíos con Envia: costo puerta a puerta vs. lo que cobra el checkout

- [ ] Decidir cómo cubrir el envío: en sandbox, el servicio puerta a puerta más barato a Guadalajara cuesta $124.72 y el checkout cobra $79 (pérdida de ~$46 por pedido de hasta ~2.5 kg). Detalle en docs/envia.md, "Impacto económico"
- [x] Opción A elegida: alguien de IFIX lleva los paquetes a una sucursal de Paquetexpress ("Sucursal a puerta", desde $11.60). Ya se configura en Tienda en línea → Envia → Sucursales de origen
- [ ] Elegir la sucursal (p. ej. GDL01) y confirmar su horario por teléfono: Envia no lo informa
- [x] Validado en sandbox (13/12/2026): con `origin.branchCode` GDL01, Envia generó la guía Paquetexpress "Ocurre - domicilio" sin el error 1127 ($24.36 de prueba)
- [ ] Al pasar a producción: configurar la sucursal elegida y apagar "Excluir servicios que requieren llevar el paquete a sucursal" (en local quedó encendido y sin sucursal)
- [ ] Al pasar a producción: cuando la primera guía real confirme que el rastreo llega bien, encender "Avisar al cliente por correo" (Tienda en línea → Envia → Avisos al cliente; viene apagado)
- [ ] Al pasar a producción: correr `php artisan migrate`, poner el token real y, cuando todo esté listo, pulsar "Encender compra de guías" en Tienda en línea → Envia (la confirmación avisa en rojo que las guías serán REALES). Borrar `ENVIA_LABELS_ENABLED` del `.env` (ya no se usa)
- [ ] Opción B: revisar las tarifas del checkout
- [ ] Confirmar las tarifas con cotizaciones reales (las del sandbox no son reales)
