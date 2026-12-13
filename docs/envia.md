# Integración con Envia.com

Guías de paquetería desde el **panel de Lunar**. El checkout **no** usa Envia: sigue cobrando con las tarifas de "Ajustes de envío".

Documentación oficial: https://docs.envia.com/docs/getting-started

## Estado por etapas

| Etapa | Contenido | Estado |
|---|---|---|
| 1 | Auditoría y arquitectura | ✅ |
| 2 | Configuración y cliente HTTP (`EnviaClient`) | ✅ |
| 3 | Cotizaciones (peso por producto, catálogo de cajas, historial) | ✅ |
| 4 | Generación de guías (anti-duplicados, solo sandbox) | ✅ Infraestructura lista; falta la primera guía real de prueba en sandbox |
| 5 | Selección automática al confirmarse el pago (caja, cotización, paquetería) | ✅ |
| 6 | Compra de guías: interruptor en el panel (Tienda en línea → Envia), también en producción | ✅ Reemplaza la compra automática: las guías se compran a mano desde el pedido |
| 7 | Rastreo (webhook oficial + respaldo programado), estados "Enviado" y "Entregado" | ✅ Probado en sandbox con el respaldo; el aviso firmado se confirma en producción |
| 8 | Avisos al cliente por correo ("Va en camino" y "Fue entregado") | ✅ Interruptor apagado por defecto; con guías de sandbox nunca se escribe al cliente |
| 9 | Bloque "Envío" en "Mis pedidos" y en el detalle del pedido | ✅ Guías de sandbox solo visibles en local |
| 10 | Página "Envíos" del panel (listado, costos, rentabilidad, CSV) | ✅ Solo lectura |
| 11 | Prueba completa en sandbox y documentación final | Pendiente |

## Decisiones

- **A.** El checkout sigue cobrando las tarifas de IFIX (sin cambios). Envia calcula el costo real después de confirmarse el pago, para medir la rentabilidad de cada envío.
- **B.** Peso capturado por producto + catálogo de cajas en el panel; el personal elige la caja al cotizar. No se cotiza con datos incompletos sin advertirlo.
- **C.** La dirección se corrige y confirma en el panel antes de generar la guía (calle, número, colonia, estado por C.P.). El formulario de checkout no cambia.
- **D.** El pedido pasa a "Enviado" cuando el rastreo confirma que la paquetería recogió el paquete, no al generar la guía.

## Variables de entorno

| Variable | Por omisión | Descripción |
|---|---|---|
| `ENVIA_TOKEN` | — | API key de Envia. Pruebas: crearla en https://shipping-test.envia.com/settings/developers. Real: https://shipping.envia.com/settings/developers. **Nunca** se manda al navegador ni se registra en los logs. |
| `ENVIA_BASE_URL` | `https://api.envia.com` (real) | API de envíos (cotizar, guías, rastreo, cancelar). Pruebas (solo local): `https://api-test.envia.com`. |
| `ENVIA_QUERIES_URL` | `https://queries.envia.com` (real) | API de administración (paqueterías, webhooks). Pruebas (solo local): `https://queries.test.envia.com`. |
| `ENVIA_GEOCODES_URL` | `https://geocodes.envia.com` | Códigos postales. Sin token y sin ambiente de pruebas. Normalmente no se cambia. |
| ~~`ENVIA_LABELS_ENABLED`~~ | — | **Ya no se usa.** La compra de guías se prende y apaga en el panel: Tienda en línea → Envia → botón "Encender / Apagar compra de guías" (ver "Compra de guías: interruptor del panel"). |
| `ENVIA_TIMEOUT` | `20` | Segundos de espera para consultas. |
| `ENVIA_LABEL_TIMEOUT` | `60` | Segundos de espera para generar o cancelar una guía. |
| `ENVIA_PRINT_SIZE` | `STOCK_4X6` | Tamaño de la etiqueta: `STOCK_4X6` (térmica 4×6), `PAPER_4X6`, `PAPER_7X4.75` o `PAPER_LETTER` (hoja carta). Formato siempre PDF. |
| `ENVIA_QUOTE_VALID_HOURS` | `24` | Horas que vale una cotización para comprar la guía con ella. |
| `ENVIA_AUTO_PREPARE` | `true` | Preparar el envío (caja, cotización, paquetería) al confirmarse el pago. También hay un interruptor en el panel. No compra guías. |
| `ENVIA_WEBHOOK_SECRET` | — | "Signing secret" (64 caracteres) del webhook `simpleTracking` de Envia. Sin él, `/webhooks/envia` rechaza todo (503). **Nunca** se registra en los logs ni se pega en el chat. Sandbox y producción tienen webhooks (y secretos) distintos. |
| `ENVIA_TRACKING_INTERVAL_HOURS` | `2` | Horas entre consultas de respaldo de una guía no entregada (`envia:rastrear`). |

⚠️ El token de pruebas solo funciona con los hosts de pruebas, y el real solo con los reales. Cambiar de ambiente = cambiar las **tres** variables juntas (`ENVIA_TOKEN`, `ENVIA_BASE_URL`, `ENVIA_QUERIES_URL`) y correr `php artisan config:clear`.

## Verificar la conexión

```
php artisan envia:verificar
php artisan envia:verificar --cp=64060
```

Revisa el ambiente, el token (lista las paqueterías de México) y un código postal. **No cotiza ni genera guías.**

## Arquitectura

```
config/envia.php                                   configuración
app/Services/Shipping/Envia/EnviaClient.php        única clase que llama a la API
app/Exceptions/Shipping/EnviaException.php         errores con mensaje en español para el panel
app/Console/Commands/EnviaCheck.php                envia:verificar
app/Services/Shipping/Envia/EnviaRateService.php   cotiza un pedido (todas las paqueterías en paralelo) y lo guarda
app/Services/Shipping/Envia/OrderPackageWeight.php peso de los productos del pedido (peso de la variante en Lunar)
app/Services/Shipping/Envia/EnviaAddressResolver.php ciudad/estado oficiales de un C.P. (caché 30 días)
app/Models/Shipping/{ShippingBox,EnviaSetting,EnviaQuote}.php
app/Filament/Resources/ShippingBoxResource.php     panel: Cajas de envío
app/Filament/Pages/EnviaSettingsPage.php           panel: Envia (remitente, paqueterías, costo de manejo)
app/Services/Shipping/Envia/EnviaLabelService.php  compra de guías, candado, verificación de intentos y etiqueta PDF
app/Models/Shipping/EnviaShipment.php              cada intento de guía (historial de operaciones)
app/Http/Controllers/Admin/EnviaLabelController.php etiqueta PDF (solo personal con permiso de pedidos)
app/Filament/Extensions/ManageOrderExtension.php   botones del pedido: cotizar, generar guía, verificar, etiqueta, guías
```

### EnviaClient

| Método | Endpoint (docs.envia.com) | Reintenta | Nota |
|---|---|---|---|
| `rate($payload)` | `POST {base}/ship/rate/` | Sí | Una paquetería por petición. `data` vacío = sin cobertura. |
| `rateMany([carrier => payload])` | `POST {base}/ship/rate/` × N | No | En paralelo (`Http::pool`). Devuelve opciones o `EnviaException` por paquetería. |
| `generate($payload)` | `POST {base}/ship/generate/` | **Nunca** | Cobra saldo. Bloqueado si el interruptor del panel "Compra de guías" está apagado. |
| `track($numbers)` | `POST {base}/ship/generaltrack/` | Sí | |
| `cancel($carrier, $tracking, $folio)` | `POST {base}/ship/cancel/` | **Nunca** | Bloqueado si el interruptor del panel está apagado. |
| `carriers($country)` | `GET {queries}/carrier?country_code=MX` | Sí | |
| `shipments($query)` | `GET {queries}/shipments?date_from=&date_to=&limit=` | Sí | Solo lectura. Verifica si una guía se creó tras un tiempo agotado. |
| `zipcode($cp, $country)` | `GET {geocodes}/zipcode/MX/{cp}` | Sí | Sin token. `state.code.2digit` = clave de estado (JA). |

### Manejo de errores

La API de envíos responde **HTTP 200 aunque falle**. `EnviaClient` lanza `EnviaException` cuando:

- `meta` es `"error"` → `apiCode` = `error.code` de Envia (p. ej. `1125` sin cobertura, `1110` saldo insuficiente, `1172` servicio solo de cotización).
- No viene `meta` (excepción no controlada de Envia) o viene uno inesperado.
- HTTP 401 (token rechazado o de otro ambiente), 429, 5xx, respuesta que no es JSON, tiempo agotado.

`EnviaException::$ambiguous = true` significa que **no se sabe si la operación se hizo**: generar o cancelar una guía que agotó el tiempo o devolvió una página de error. Envia documenta que en ese caso la guía puede existir y estar cobrada. **No se reintenta**: se verifica primero (etapa 4).

Los logs (`envia.request_failed`) guardan operación, motivo, código, estado HTTP y duración. **Nunca** el token ni el cuerpo de la petición, que lleva datos personales del cliente.

## Cotizaciones (etapa 3)

Solo en el panel. **El checkout y sus tarifas no cambian.** Cotizar no genera guías ni gasta saldo.

### Antes de cotizar (una vez)

1. **Tienda en línea → Cajas de envío**: las cajas que usan, con medidas exteriores reales y peso vacía. Sin medidas no se guardan: nunca se cotiza con dimensiones inventadas.
2. **Tienda en línea → Envia**: paqueterías a cotizar (identificador de Envia: `fedex`, `dhl`, `estafeta`…; con token aparecen sugerencias), contenido del paquete, **costo de manejo** y remitente. Al guardar, la ciudad y la clave del estado se llenan solas con el C.P. Para cotizar basta el C.P. (si falta, se usa el de *Ajustes de envío*); los demás datos del remitente se exigirán al generar guías.
3. **Peso de cada producto**: Producto → Envío en Lunar (el mismo campo que ya usa el checkout).

### En el pedido

**Cotizar envío** → elegir caja → peso sugerido (productos + caja vacía, editable si pesaron el paquete) → **Cotizar**. Se muestra la tabla comparativa:

| Paquetería | Servicio | Tiempo estimado | Costo Envia | Costo real (+ manejo) | Cliente pagó | Diferencia |
|---|---|---|---|---|---|---|

- *Diferencia* = lo que pagó el cliente de envío − (precio de Envia + costo de manejo). Verde: el envío deja margen; rojo: la tienda pone la diferencia.
- Paquetería sin precio → aparece en "Sin precio" con el motivo (sin cobertura, error de Envia…).
- Ciudad/estado del destino salen del C.P. (Envia geocodes), no de lo que capturó el cliente; si no coinciden se avisa.
- Insignia **Pruebas** cuando se cotizó en sandbox (precios no reales).

**Peso volumétrico:** Laravel manda el peso real (productos + caja) y las medidas de la caja; **Envia** aplica el divisor volumétrico de cada servicio (docs.envia.com/docs/volumetric-factor: "configured per service") y devuelve el peso que cobra en `packageDetails`. La comparativa muestra ese "Peso cobrado" (y si fue volumétrico); Laravel no lo recalcula.

**Servicios que solo cotizan:** la cotización de Envia no los marca ("The quote does not mark these services. Estafeta `ground` is one."). Se marcan "Solo cotiza (sin guía)" los documentados (Estafeta `ground`) y los que Envia rechace con el código 1172 al generar (se guardan en `envia_settings.quote_only_services`). Esos no se ofrecen al generar la guía.

**Columnas:** precio de Envia, costo de manejo, costo total para IFIX (Envia + manejo), lo que pagó el cliente y la diferencia (margen o pérdida). Se guardan por separado; el checkout no cambia.

**Origen:** ciudad y estado oficiales del C.P. del remitente (Envia geocodes); los capturados solo se usan si Envia no reconoce el C.P.

**Advertencias** (se guardan con la cotización):
- Productos sin peso: se usó el *peso por pieza* de Ajustes de envío y se listan cuáles.
- Peso cotizado menor que productos + caja.
- Peso mayor que el máximo de la caja.

Si faltan paqueterías, caja, C.P. de destino o Envia no reconoce el C.P., **no se cotiza** y se explica el motivo.

**Cotizaciones de envío** (aparece cuando ya hay alguna) → historial del pedido, la más reciente abierta.

### Tablas

| Tabla | Contenido |
|---|---|
| `shipping_boxes` | Cajas: medidas (cm), peso vacía, peso máximo, disponible, orden. |
| `envia_settings` | Una fila: remitente, paqueterías (`carriers` JSON), contenido, costo de manejo. |
| `envia_quotes` | Historial: pedido, quién cotizó, copia de la caja, pesos, origen/destino, opciones, errores por paquetería, advertencias, lo que pagó el cliente, costo de manejo, sandbox. |

## Guías (etapa 4)

**Ambiente:** con el token de pruebas (`api-test`) las guías son de prueba; con el token real, **son reales y se cobran del saldo**. En ambos casos solo se compran con el interruptor del panel encendido.

### Configurar el sandbox

1. Crear la cuenta de pruebas: https://accounts-sandbox.envia.com/signup
2. Crear la API key: https://shipping-test.envia.com/settings/developers → *Developer → API Keys* → *Add*. La llave de pruebas no sirve en producción ni al revés.
3. Revisar el saldo de pruebas en el panel de sandbox. La documentación no dice si se recarga solo: si falta, Envia responde 1110 (saldo insuficiente) y el panel lo muestra.
4. En el `.env` del servidor (nunca en el código ni en el chat):
   ```
   ENVIA_TOKEN=<llave de pruebas>
   ENVIA_BASE_URL=https://api-test.envia.com
   ENVIA_QUERIES_URL=https://queries.test.envia.com
   # ENVIA_PRINT_SIZE=STOCK_4X6
   ```
   y luego `php artisan config:clear` y `php artisan migrate`. Después enciende la compra en Tienda en línea → Envia.
5. `php artisan envia:verificar --cp=44720`: debe decir *PRUEBAS*, listar paqueterías y reconocer el C.P.
6. En el panel: **Tienda en línea → Envia** con **todos** los datos del remitente (nombre, teléfono, correo, calle, número, colonia, C.P.), y al menos una caja en **Cajas de envío**.

### Generar una guía

En el pedido: **Cotizar envío** → **Generar guía**. El formulario muestra:
- la opción de la última cotización vigente (paquetería, servicio, precio, tiempo); se compra **exactamente** ese servicio, con la caja y el peso cotizados;
- el destinatario para confirmar o corregir (calle y número separados, colonia con sugerencias del C.P.); ciudad, estado y C.P. son los oficiales con los que se cotizó; **el pedido no se modifica**;
- **lo que se va a cobrar** y una casilla obligatoria "Confirmo la compra de esta guía por $X".

Si algo lo impide (sin token, interruptor apagado, fuera de sandbox, remitente incompleto, sin cotización vigente o guía activa) se explica en lugar del botón de compra.

Al generar se guardan número de guía, paquetería, servicio, folio, `shipmentId` de Envia, URL de rastreo, precio cotizado y cobrado, saldo restante, quién autorizó y una **copia privada del PDF** (`storage/app/private/envia/labels/`). La etiqueta se abre o descarga con el botón **Etiqueta** o desde **Guías** (ruta `/lunar/envia/guias/{id}/etiqueta`, solo personal con permiso de pedidos; nunca pública).

### Protección contra duplicados

1. **Candado por pedido** (`Cache::lock`) durante la compra: un segundo clic o pestaña recibe "Ya se está generando una guía".
2. **Índice único** `envia_shipments.active_order_id`: la base de datos no admite dos guías activas (pendiente, por verificar o generada) del mismo pedido.
3. **Nunca se reintenta.** Si Envia no contesta, responde HTML o una respuesta sin número de guía, el intento queda **Por verificar** y bloquea nuevos intentos.

### Verificar un intento

Botón **Verificar intento de guía** (aparece solo cuando hace falta). Siguiendo la recomendación de Envia ("list the shipments created since your request … Retry only when it is not there"), busca en `GET /shipments` los envíos de ese día ±1 y los muestra (guía, servicio, estado, fecha, total, destinatario y si coincide la referencia del pedido). El personal elige:
- **Es esta guía**: queda como generada con ese número (la etiqueta se baja del panel de Envia).
- **Ninguno: no se creó**: libera el pedido para un nuevo intento. Exige una búsqueda exitosa de los últimos 30 minutos y confirmar que también se revisó el panel de Envia.

Un intento que se quedó en *Generando…* más de 3 minutos (proceso interrumpido) también pide verificación.

### Errores

| Caso | Resultado |
|---|---|
| Saldo insuficiente (1110) | No generada; mensaje "Saldo insuficiente". Se puede reintentar tras recargar. |
| Servicio solo de cotización (1172) | No generada; elegir otra opción. |
| HTTP 200 con `meta: "error"` | No generada; mensaje y código de Envia. |
| Token rechazado (401) | No generada; revisar token y ambiente. |
| Tiempo agotado, HTML, respuesta sin número de guía | **Por verificar**; sin reintento. |
| No se pudo guardar el PDF | La guía queda generada; el PDF se vuelve a pedir al abrir la etiqueta. |

Historial: cada intento queda en **Guías** con su bitácora (quién autorizó, respuesta, verificaciones) y como comentario en la línea de tiempo del pedido. Los logs no guardan token, URL de etiqueta ni datos del cliente.

### Tabla

| Tabla | Contenido |
|---|---|
| `envia_shipments` | Un registro por intento: estado (`pending`, `ambiguous`, `generated`, `failed`), opción y precio cotizados, caja, peso, origen, destino confirmado, referencia, guía, folio, id de Envia, URL de rastreo y etiqueta, copia del PDF, precio cobrado, saldo, error, verificación, bitácora, quién autorizó. |

Pendiente para etapas siguientes: cancelar guías y habilitar producción. El rastreo es la etapa 7.

## Selección automática (etapa 5)

Cuando un pedido pasa a **pagado** (`payment-received`: webhook de Mercado Pago, reconciliación o cambio manual en el panel), se prepara su envío en la **cola actual**. **No compra guías.**

```
Order "saved" (status → payment-received)
  → OrderShippingObserver (encola DESPUÉS del commit del pago; si se revierte, nada)
  → PrepareEnviaShipment (cola, único por pedido, 3 intentos solo por fallos de Envia)
  → ShipmentPreparer
       OrderPackageWeight  peso de productos (solo pesos capturados)
       BoxSelector         caja más chica (por volumen) que soporta el peso
       EnviaRateService    cotización en paralelo (queda en el historial)
       CarrierSelector     opción según el criterio del panel
  → envia_preparations (una por pedido) + registro de la decisión
```

El flujo de pagos no se modificó: el observer escucha el cambio de estado del pedido.

### Estados de la preparación

| Estado | Significado |
|---|---|
| Listo para generar guía | **Solo con datos verificados y caja real**: caja, cotización y opción elegida. La guía se genera en la etapa 6 (o a mano con "Generar guía", que ya preselecciona esta opción). |
| Requiere verificación física | Algún producto tiene peso/medidas **estimados** (ver *Pesos de producto*). **No se cotiza**: dice qué pesar y medir (y si faltan cajas reales). |
| Requiere revisión | Faltan datos o no hay opción válida; se explica el motivo. **No se cotiza** con datos poco confiables. |
| Error, se reintentará | Envia falló (token, conexión); la cola reintenta. |
| No aplica | No pagado, cancelado, sin productos físicos o ya tiene guía. |

**Va a revisión** cuando: algún producto no tiene peso capturado (el peso por omisión **no** se toma como real), su unidad de peso es inválida (vacía, desconocida o de longitud), ninguna caja **real** activa soporta el paquete o no tiene "peso máximo" capturado, el C.P. no existe, no hay token o paqueterías, ninguna opción cumple los criterios, o la cotización trae advertencias.

Cada preparación y cotización guarda la **confianza de los datos** (`data_trust`, `PackageTrust`): `verificado` (pesos reales y caja real), `estimado` (algún peso/medida estimado o caja SIMULADA) o `incompleto` (falta un peso, unidad inválida o sin caja). Se muestra como insignia en el panel.

### Caja

La más chica (largo × ancho × alto) entre las **reales** activas **con peso máximo capturado** cuyo máximo ≥ productos + caja vacía. Sin peso máximo no se puede saber si aguanta: se descarta (no se supone). Si todos los productos tienen medidas, además: cada producto debe caber (sus lados, de mayor a menor, contra los de la caja) y el volumen de los productos no puede pasar el 80 % de la caja (espacio para relleno). Un paquete por pedido. Las cajas SIMULADAS nunca se usan en pedidos reales.

### Criterios (Tienda en línea → Envia → Selección automática)

| Ajuste | Por omisión | Descripción |
|---|---|---|
| Preparar al confirmarse el pago | Encendido | Además, `ENVIA_AUTO_PREPARE` en el `.env` (por omisión `true`; `false` en pruebas). |
| Criterio | Menor precio | Menor precio · Menor tiempo (días según la fecha estimada de Envia o el mayor número de "1-2 días"; empate → precio) · Equilibrio (50 % precio + 50 % días, normalizados; empate → precio). |
| No elegir entregas en sucursal | Encendido | Descarta servicios donde el **cliente** recoge ("Puerta a sucursal", "Door - Branch", "Domicilio - ocurre"). |
| No elegir servicios que requieren llevar el paquete a sucursal | Encendido | Servicios "Sucursal a puerta" ("Branch - Door", "Ocurre - domicilio"). Apagado, se usan **solo** en las paqueterías con sucursal de origen configurada; sin sucursal nunca se compran (ver abajo). |
| Precio máximo por guía | — | Opciones más caras se descartan. |
| Excluidos | — | `dhl` (toda la paquetería) o `paquetexpress:ground_do` (un servicio). |

Siempre se descartan los servicios que **solo cotizan** (Envia no deja comprar la guía, código 1172) y los que **requieren sucursal de origen** sin tenerla configurada. El motivo queda en el registro de la preparación ("Descartada: …").

### Servicios con sucursal de origen ("Sucursal a puerta")

En la prueba en sandbox, Paquetexpress "Ocurre - domicilio" (`ground_od`, "Sucursal a puerta") rechazó la guía sin sucursal con el error **1127** ("Origin branch code is required for branch to home service"): IFIX lleva el paquete a una sucursal y Envia necesita su código.

**Cómo lo pide Envia** (https://docs.envia.com/docs/drop-off-points, https://docs.envia.com/reference/create-shipping-label, https://docs.envia.com/reference/carrier-branches):

- Al generar la guía: `origin.branchCode` (código de la sucursal donde se deja el paquete).
- Lista de sucursales: `GET {queries}/branches/{paquetería}/MX?zipcode=…&type=1` (sin token). `type=1` = sucursales de admisión (reciben paquetes); se descartan las que tienen `address.admission = false`. `branch_code` es el código que espera la guía. En sandbox (13/12/2026) Paquetexpress devolvió GDL04, GDL01, GDL08… cerca del C.P. 44720; el horario (`hours`) vino vacío.
- La cotización trae el código numérico `dropOff`: 0 puerta a puerta, **1 sucursal de origen**, 2 sucursal de destino (3 = ambas). Se guarda como `dropOffType` en cada opción y `ServiceModality` lo usa antes que el texto.
- **Confirmado en sandbox (13/12/2026):** con `origin.branchCode` = `GDL01`, Paquetexpress `ground_od` generó la guía `11168702760` (pedido local #3, ver "Prueba en sandbox") sin el error 1127.

**Configuración** (Tienda en línea → Envia → **Sucursales de origen**): una sucursal por paquetería, elegida de la lista de Envia (de la más cercana al C.P. del remitente). Al guardar se comprueba que el código siga en la lista y se guarda una copia (código, nombre, dirección, horario) en `envia_settings.origin_branches`.

**Reglas** (`EnviaSetting::branchPickupBlocker()`):

| Paquetería con sucursal | Interruptor "No elegir servicios que requieren llevar el paquete a sucursal" | "Sucursal a puerta" |
|---|---|---|
| No | cualquiera | **Nunca se compra** (selección y manual): "…no tiene sucursal de origen configurada para esta paquetería." |
| Sí | Encendido (por omisión) | Excluido en selección y en generación manual ("excluido en el panel") |
| Sí | Apagado | Se puede elegir y comprar; la guía lleva `origin.branchCode` |

- **Generación:** solo los servicios que requieren sucursal llevan `origin.branchCode`; los puerta a puerta nunca. La guía guarda la sucursal usada (`envia_shipments.origin_branch`).
- **Aprendizaje del 1127:** sin sucursal, un 1127 cuyo mensaje habla de sucursal de origen guarda solo esa `paquetería:servicio` en `branch_required_services` (nunca la paquetería completa; otros 1127 no). Con sucursal enviada, el 1127 no se aprende: la guía queda fallida con "Envia rechazó la sucursal de origen X… Revísala en Tienda en línea → Envia → Sucursales de origen" y no se reintenta.
- **En el panel:** la selección automática muestra "Llevar a sucursal GDL01" en la opción; la generación manual, "— Llevar a sucursal GDL01 (GUADALAJARA)" (o "No disponible: …" si está bloqueada); el pedido y la ventana **Guías** muestran **Entrega a la paquetería** ("Llevar a sucursal Paquetexpress GDL01 · … · Horario: …" o "Recolección a domicilio: coordínala con la paquetería").

### Instrucciones por correo a los colaboradores

Al generarse una guía (o al confirmarse una guía que quedó por verificar), `ShipmentInstructionsNotifier` manda **un correo por persona**, en la cola y después del commit, a los mismos destinatarios del aviso de pedido pagado: personal con permiso de pedidos (o administradores) y `ORDER_NOTIFY_EMAILS`. Nunca detiene la guía si el correo falla. Contenido (`StaffShipmentInstructions`):

1. **Empaca:** caja, peso y productos (cantidad, nombre, SKU).
2. **Etiqueta:** PDF **adjunto** (si ya se guardó la copia) y enlace al panel.
3. **Entrega:** sucursal (código, nombre, dirección y horario; si Envia no da horario: "confírmalo con la sucursal antes de ir") o, en puerta a puerta, coordinar la recolección.

Asunto: "Pedido X: llevar a sucursal Paquetexpress GDL01" o "Pedido X: guía lista, espera la recolección"; en sandbox empieza con **[PRUEBA]** y el cuerpo avisa que no se lleve el paquete. La bitácora de la guía registra a cuántas personas se envió. Si la guía falla, no se manda nada.

### Impacto económico (sandbox, 13/12/2026)

⚠️ Precios del **sandbox** (no son reales) hacia C.P. 44720 (Guadalajara), con el costo de manejo local en $0. Sirven para comparar, no como tarifa definitiva.

| Escenario | Paquete | "Sucursal a puerta" (no comprable) | Puerta a puerta más barato | Cobra el checkout | Margen puerta a puerta |
|---|---|---|---|---|---|
| Un producto chico | 0.103 kg | $11.60 | $124.72 (Estafeta Metropolitano) | $79 | **−$45.72** |
| Un producto de 500 ml | 0.7 kg | $11.60 | $124.72 | $79 | **−$45.72** |
| Un producto de 1 L | 1.41 kg | $24.36 | $124.72 | $79 | **−$45.72** |
| Dos de 1 L | 2.51 kg | $37.12 | $124.72 | $79 | **−$45.72** |
| Pedido mixto | 2.28 kg | $37.12 | $124.72 | $79 | **−$45.72** |
| Pedido grande | 6.18 kg | $88.16 | $124.72 | $169 | $44.28 |

Otras opciones puerta a puerta en la misma ruta: Paquetexpress terrestre $191.40–$236.64, Estafeta Siguiente Día $191.72–$323.72, DHL Economy $305.30–$605.79. Las opciones "Puerta a sucursal" (el cliente recoge) cuestan $13.92–$90.48 pero se excluyen por omisión.

Conclusión: con la tarifa de $79, **cada pedido local de hasta ~2.5 kg perdería unos $46 de envío** con el servicio puerta a puerta más barato. Las cotizaciones de prueba anteriores mostraban márgenes positivos porque elegían "Sucursal a puerta", que no se puede comprar. Para recuperar esos precios habría que llevar los paquetes a una sucursal (configurar la sucursal de origen) o revisar las tarifas del checkout; ambas son decisiones pendientes, fuera de esta corrección. Las tarifas del sandbox deben confirmarse con cotizaciones reales.

### Caché de la configuración

`EnviaSetting::current()` guarda la fila en caché sin vencimiento. Si a la copia guardada le falta una columna (porque se guardó antes de una migración), se vuelve a leer de la base: antes, `exclude_branch_delivery` se leía como vacío y las entregas en sucursal no se excluían.

### Registro

`envia_preparations.decision` guarda: peso de productos, cajas evaluadas (y por qué no sirvieron), caja, peso del paquete, criterio, candidatas con precio/días/puntuación, descartadas con su motivo, errores por paquetería y advertencias. El log `envia.preparation` registra pedido, estado, paquetería, servicio, precio y duración (sin datos del cliente).

### En el panel

- Bloque **"Envío"** en el pedido (ver "Pedido en el panel: bloque Envío"): qué sigue, qué falta y la paquetería elegida.
- **Más de envío → "Cómo se eligió la paquetería"** (o "Preparar envío"): muestra la decisión completa y permite **volver a preparar** (por ejemplo, después de capturar pesos).

### Comandos

```
php artisan envia:preparar 12            # prepara (o repite) el pedido 12 ahora
php artisan envia:preparar --pendientes  # encola pagados de 14 días sin preparar (programado cada 15 min)
```

### Pesos de producto

**Unidades.** Solo se aceptan las unidades de masa que Lunar permite capturar (`config/lunar/shipping.php`): **kg, g y lbs** (mayúsculas y espacios no importan). Lunar crea la columna `weight_unit` con **`mm` por omisión** (su macro `dimensions()` pone `mm` a todas las unidades), así que al capturar un peso en *Producto → Envío* hay que **elegir g o kg a mano**. Una unidad vacía, desconocida o de longitud (`mm`, `cm`, `m`, `in`…) **nunca** se interpreta como kg:

| Dónde | Qué pasa con una unidad inválida |
|---|---|
| Checkout (`CartWeightCalculator::forCart`) | Se usa el peso por pieza de Ajustes de envío (1 kg), igual que un producto sin peso. Tarifas sin cambios. Queda un aviso `shipping.weight.invalid_unit` en el log (variante, SKU y unidad). |
| Preparación Envia | El pedido va a **revisión** con el motivo (p. ej. *"IFX-GLOSS-500: unidad 'mm' es de longitud, no de masa"*), **sin cotizar**. |
| Cotización manual | Se advierte en la tabla y en el resumen del paquete. |
| Panel, pestaña *Envío* (producto o variante) | No deja guardar un peso mayor a 0 con una unidad que no es de masa: pide elegir kg, g o lbs (`ProductWeightUnitExtension`). Sin peso se guarda igual; la unidad guardada nunca se cambia sin que el personal la elija. |

**Variantes nuevas en gramos.** La migración `2026_12_15_000000_change_default_weight_unit_on_product_variants` cambia **solo el valor por omisión** de `weight_unit` de `mm` a `g` (`alter table lunar_product_variants modify weight_unit varchar(255) null default 'g'`). No modifica registros existentes ni las unidades de largo, ancho, alto o volumen; el `down()` regresa el valor por omisión a `mm`. Las variantes ya creadas conservan su unidad (las que tengan `mm` siguen así hasta que el personal elija una unidad de masa). Al duplicar una variante (opciones de producto), Lunar copia la unidad de la original.

**Pesos estimados.** `config/product_weights.php` lista por SKU el peso (gramos, producto + envase), las medidas (`[largo, ancho, alto]` en cm, producto parado) y un estado que vale para ambos: `verificado` (pesado y medido), `estimado` (sacado del título y la foto) o `por_verificar` (estimación con poca confianza). Hoy los 26 productos están como `estimado` (21) o `por_verificar` (5), con estimaciones del 13/12/2026; ninguno está verificado. El comando nunca cambia el estado: se pone `verificado` a mano. Mientras una variante tenga **exactamente** un peso no verificado de esa lista, la preparación de un pedido real queda en **"Requiere verificación física"** sin cotizar: una estimación nunca entra a una cotización real, nunca deja un pedido listo ni habilita guías. Los estimados solo se usan en cotizaciones de prueba (ver *Pruebas con datos estimados*). Al pesar un producto, cambia su valor y pon `verificado`; si el personal captura otro peso en el panel, deja de coincidir y se toma como dato capturado.

```
php artisan productos:pesos --simular    # muestra peso y medidas actuales → nuevos por SKU, sin tocar nada
php artisan productos:pesos              # aplica (solo peso en g, medidas en cm y su volumen en l; pide confirmación)
php artisan productos:pesos --sku=IFX-AXID-1L --simular
```

## Rastreo (etapa 7)

Envia avisa cada cambio de estado de una guía; IFIX lo guarda como historial de la guía y, cuando se entrega, pasa el pedido a **"Entregado"**. Una tarea programada consulta a Envia por si algún aviso se perdió. Fuentes: https://docs.envia.com/docs/webhooks, https://docs.envia.com/reference/webhook-types y https://docs.envia.com/reference/track-shipments.

### Configurar el webhook en Envia

1. Envia → Configuración → Webhooks → agregar. **Tipo: `simpleTracking`** (v2, firmado). No usar `onShipmentStatusUpdate` ni `statusUpdateWithEcommerceInfo` (versiones antiguas, sin firma).
2. **URL:** `https://<dominio>/webhooks/envia` (pública, https; `localhost` no sirve). En local, con el túnel de cloudflared. Sandbox y producción usan webhooks distintos.
3. Copiar el "Signing secret" a `ENVIA_WEBHOOK_SECRET` en el `.env` y correr `php artisan config:clear`. El secreto no se puede cambiar: si se borra y recrea el webhook, hay que actualizar el `.env`.

El botón **Probar** de Envia manda un aviso **sin firma**: `/webhooks/envia` lo rechaza con 401. Es lo correcto (solo comprueba que la URL responde).

### Recepción (`POST /webhooks/envia`, `EnviaWebhookController`)

- Sin sesión ni CSRF (`bootstrap/app.php`), límite de 120 avisos por minuto (`envia-webhook`).
- Firma: `X-Webhook-Signature` = `v1=` + HMAC-SHA256 hex de `"<X-Webhook-Timestamp>.<X-Webhook-Event>.<cuerpo>"` con el secreto, sobre el cuerpo tal cual llega; comparación en tiempo constante. Si viene `Authorization: Bearer`, debe ser el mismo secreto. `X-Webhook-Timestamp` (milisegundos) no puede tener más de 10 minutos de diferencia.
- Respuestas: sin firma válida → **401** (no se guarda nada); sin secreto configurado → **503**; error al procesar → **500** (Envia reintenta). Firmado pero de otro tipo (p. ej. `surcharge`) o incompleto → 200 e ignorado. Procesado → 200 `{"received": true, "duplicate": false}`.
- Envia reintenta hasta 8 veces con el mismo `X-Webhook-Id`: se procesa una sola vez (`event_key` único).
- Los registros (`envia.webhook.*`, `envia.tracking.*`) nunca incluyen el secreto, la firma, el cuerpo ni el número de guía.

### Reglas (`EnviaTrackingService`, `TrackingStatus`)

- El estado se guarda tal como llega, con el nombre oficial del catálogo de Envia (28 estados) y su etiqueta en español.
- **Nunca retrocede:** un aviso más viejo que el estado actual se guarda como historial ("llegó tarde") sin cambiar la guía. Nada reemplaza "Entregado".
- **Cambios al pedido** (decisión D):
  - `Picked Up` o cualquier estado posterior en tránsito (`Shipped`, `Out for Delivery`, intentos de entrega…) → **"Enviado"** (`dispatched`), solo desde "Pago recibido". Así una recolección cuyo aviso se perdió queda cubierta por el siguiente. `Created`, `Pending` y `Out for Pickup` no cambian el pedido.
  - `Delivered` → **"Entregado"** (`delivered`), desde "Pago recibido" o "Enviado".
  - Con el pedido en otro estado (p. ej. cancelado o en revisión de pago) se registra el aviso y la guía queda **en revisión**, sin cambiar el pedido.
  - Cuando el rastreo hace uno de estos cambios avisa al cliente por correo (ver "Avisos al cliente (etapa 8)"). No vuelve a preparar el envío.
- **Revisión** (`tracking_review`, aviso en el pedido): `Canceled`, `Lost`, `Returned`, `Pickup at Office`, `Delivered at Origin`, `Damaged`, `Return problem`, `Address error`, `Undeliverable`, `Rejected`, `Partially Delivered` y cualquier estado fuera del catálogo. No tocan el pedido, pagos ni reembolsos. Se limpia cuando llega un estado normal.
- Guías que no son de IFIX (o no generadas): el aviso se guarda como "sin envío asociado" y se responde 200.

### Respaldo (`envia:rastrear`)

```bash
php artisan envia:rastrear                      # guías no entregadas sin consultar en 2 h (máx. 20)
php artisan envia:rastrear --guia=7000000001    # una guía, sin esperar el intervalo
```

El scheduler lo corre cada hora. Consulta `POST /ship/generaltrack/` (solo lectura) en lotes de 10 guías y aplica el estado con las mismas reglas. Si el estado no cambió no registra nada. De la respuesta solo se guardan estado, fechas e historial de la paquetería: **no** se copian nombre, teléfono, correo ni dirección del destinatario. La hora de un estado consultado es la de la consulta (las fechas del historial vienen en la zona de cada paquetería).

### En el panel

El bloque **Envío** del pedido muestra el estado de rastreo y el aviso de revisión (el detalle, en el recuadro plegado **Guía de envío**); **Más de envío → Historial de guías y rastreo** muestra la línea de tiempo (aviso de Envia o consulta, ubicación, avisos tardíos) y la fecha de entrega.

### Tablas

| Tabla | Contenido |
|---|---|
| `envia_tracking_events` | Un registro por aviso o consulta con cambio: clave única (`wh:<X-Webhook-Id>` o `track:<guía>:<estado>`), guía, origen (`webhook`/`consulta`), estado, descripción, ubicación, fecha, resultado (`applied`, `old`, `review`, `unmatched`), nota y aviso original. |
| `envia_shipments` (columnas nuevas) | `tracking_status`, `tracking_status_at`, `delivered_at`, `tracked_at` (última consulta), `tracking_review`. |

### Probar en local

Los avisos firmados se simulan con el secreto (`tests/Feature/EnviaTrackingTest.php`).

### Prueba en sandbox (13/12/2026)

Prueba autorizada de punta a punta con una guía de sandbox (Estafeta Metropolitano, guía `6200000000112T00024735`, pedido local #4, caja SIMULADA: excepción única, fuera del flujo normal). Resultados:

- `POST /ship/webhooktest/` (`{carrier, trackingNumber, status}`) responde `{"meta":"webhooktest","data":{"message":"success"}}` y manda el aviso **sin firma ni encabezados `X-Webhook-*`**: `/webhooks/envia` lo rechaza (401), como debe.
- Con el webhook `simpleTracking` activo y la URL correcta, **no llegó ningún aviso firmado** en sandbox tras cambiar el estado (más de un minuto de espera). El aviso firmado solo se podrá observar en producción.
- El estado sí cambia en Envia: `envia:rastrear` vio `Created` → `Picked Up` (pedido → "Enviado") → `Delivered` (pedido → "Entregado"), sin correos ni trabajos en cola, y sin guardar datos del destinatario. **En sandbox, el respaldo es el camino que funciona.**
- `/ship/generaltrack/` devuelve las fechas (`deliveredAt`) en hora del centro de México, no en UTC (p. ej. `12:18:50` para un cambio hecho a las `18:18:50` UTC). Por eso la hora del estado consultado es la de la consulta.
- Paquetexpress "Ocurre - domicilio" (`ground_od`) rechaza la guía sin sucursal con el error 1127 ("Origin branch code is required for branch to home service").
- Segunda excepción autorizada: con la sucursal de origen GDL01 configurada solo durante la prueba, Envia **aceptó** `origin.branchCode` y generó la guía `11168702760` (pedido local #3, caja SIMULADA Mediana, 0.85 kg, $24.36 de saldo de prueba, etiqueta PDF guardada). La guía guardó la sucursal y su bitácora; el correo de instrucciones ("[PRUEBA] Pedido 00000003: llevar a sucursal Paquetexpress GDL01", con la etiqueta adjunta) se generó pero no se envió (capturado en la prueba). Después se restauró la configuración local: sin sucursal y con la exclusión encendida.

## Avisos al cliente (etapa 8)

Correos automáticos al cliente cuando el **rastreo** cambia el estado del pedido (`CustomerShipmentNotifier`, llamado desde `EnviaTrackingService`):

| Cambio | Correo | Contenido |
|---|---|---|
| "Pago recibido" → "Enviado" (la paquetería recogió el paquete, decisión D) | `OrderDispatched`: "Tu pedido X va en camino" | Paquetería, número de guía y botón "Rastrear mi paquete" con el enlace de Envia (`track_url`, solo si es https; si no, indica rastrear con el número de guía en la página de la paquetería), más el resumen del pedido. |
| → "Entregado" | `OrderDelivered`: "Tu pedido X fue entregado" | Confirmación, ayuda si no lo recibió o llegó mal y resumen del pedido. |

Reglas:

- **Interruptor "Avisar al cliente por correo"** (Tienda en línea → Envia → Avisos al cliente, `envia_settings.notify_customers`): **apagado por defecto**. Apagado, la bitácora de la guía dice "no enviado: … está apagado".
- **Sandbox:** con guías de pruebas (`envia_shipments.sandbox`) **nunca** se escribe al cliente, aunque el interruptor esté encendido. La bitácora dice "no enviado: guía de pruebas (sandbox)".
- **Un solo correo de cada tipo por guía:** `customer_dispatched_notified_at` y `customer_delivered_notified_at`. El mismo estado por el webhook y por la consulta, o reintentos, no repiten el correo.
- Solo cuando **el rastreo hizo el cambio**: si alguien ya puso el pedido en "Enviado" desde el panel, el rastreo no lo cambia y no manda "Va en camino". Si el pedido pasa directo de "Pago recibido" a "Entregado", solo sale "Fue entregado".
- **Incidencias** (estados de revisión: dirección errónea, dañado, devuelto, extraviado…) **no se avisan al cliente**: quedan en revisión para que el equipo decida qué decirle.
- Destinatario: el mismo que el aviso de pago (correo de facturación, si no el de envío, si no el de la cuenta). Sin correo: se registra en la bitácora y el pedido se actualiza igual.
- En cola y después del commit. Si el correo falla, el rastreo se aplica igual y la bitácora dice "No se pudo mandar el aviso al cliente…"; los logs (`envia.customer_notice.*`) no incluyen el correo del cliente.
- Desde el panel: "Entregado" también tiene su correo para mandarlo a mano al cambiar el estado, igual que los demás (solo sale si se marca). "Va en camino" mandado desde el panel también muestra la guía si existe.
- **En el panel:** el pedido y la ventana **Guías** muestran "Avisos al cliente: Enviado: fecha · Entregado: no".
- Para encenderlo en producción: primero confirmar con la primera guía real que el rastreo llega bien; luego encender el interruptor.

## Envío en la cuenta del cliente (etapa 9)

En **Mis pedidos** (`/mis-pedidos`) y en el **detalle del pedido** (`/checkout/confirmacion/{pedido}`) cada pedido muestra un bloque **"Envío"** (`CustomerShipmentView`, vista `checkout/partials/shipment`). Solo lee lo que guardó el rastreo: **no consulta a Envia**.

- **Pagado y sin guía:** "Preparando tu pedido".
- **Con guía:** paquetería, número de guía (con botón para copiarlo) y "Rastrear mi paquete" con el enlace de Envia (solo https; si no, indica rastrear con el número de guía).
- **Avance en 4 pasos:** Preparando tu pedido → En camino (recolectado o en tránsito) → En reparto → Entregado, con fecha (hora del centro de México) y la ciudad cuando Envia la informa. Un paso posterior marca los anteriores aunque su aviso se haya perdido.
- **Incidencia** (estado de revisión o guía en revisión): "Revisando tu envío" con el mensaje "Estamos revisando tu envío y te contactaremos." Nunca el detalle.
- Solo pedidos en "Pago recibido", "Enviado" o "Entregado". Si un pedido se envió sin guía de Envia, basta su estado.
- **El cliente nunca ve:** costos ni saldo, caja, peso, sucursal de origen, notas de revisión, bitácora, quién autorizó, intentos fallidos ni los textos de la paquetería.
- **Seguridad:** el detalle ya verifica que el pedido sea del cliente (si no, 404); "Mis pedidos" solo lista los suyos.
- **Sandbox:** en producción las guías de pruebas nunca se muestran; en local sí, con la marca "Guía de prueba".
- Las clases nuevas de Tailwind requieren `npm run build` al desplegar (como siempre).

## Página "Envíos" del panel (etapa 10)

*Tienda en línea → Envíos* (`/lunar/envios`, `EnviaShipmentResource`). **Solo lectura**: no genera, no cancela y no consulta a Envia; lee lo guardado (`ShipmentReport`). Al abrir una fila se va al pedido.

- **Columnas:** fecha (hora del centro de México), pedido, paquetería y servicio, guía, estado de la guía, rastreo (con "En revisión"), entrega (sucursal o recolección), **cobrado al cliente**, **costo Envia**, manejo (oculta por omisión), **costo real** y **margen** (verde/rojo). Las guías de sandbox dicen "Pruebas".
- **Cálculo:**
  - Cobrado al cliente = el envío **actual** del pedido (si se quitó el envío, -e).
  - Costo Envia = lo que cobró Envia (`total_price`); si no se guardó, el precio cotizado, marcado "cotizado".
  - Manejo = el costo de manejo guardado en la cotización de esa guía.
  - Margen = cobrado − (Envia + manejo). Solo guías generadas.
- **Filtros:** ambiente (por omisión el activo: en sandbox las de pruebas, en producción solo las reales), estado de la guía (por omisión "Generadas"; también "Por verificar en Envia" y "No generadas"), rastreo (sin recolectar, en tránsito, entregado, en revisión), paquetería y fechas.
- **Resumen** (con los mismos filtros): guías generadas, gasto en Envia (+ manejo), cobrado a clientes, margen total y promedio, guías con pérdida, en revisión / por verificar (estos últimos en el ambiente elegido aunque el filtro de estado los oculte) y totales **por paquetería**.
- **Descargar CSV:** lo filtrado, con BOM para Excel. Solo la referencia del pedido: **sin** nombre, dirección, teléfono ni correo del cliente.
- **Permisos:** administradores y personal con `sales:manage-orders` o `settings` (los mismos que ven costos en el pedido).

## Peso y medidas verificados en el panel

En *Producto → Envío* (o *Variante → Envío*) el botón **"Marcar peso y medidas como verificados"** registra quién y cuándo los pesó y midió (`variant_shipping_verifications`). Debajo del título se ve el estado: verificado por quién y cuándo, "ESTIMADOS (no verificados)" o "la verificación anterior ya no cuenta".

- Se marcan los datos **guardados**; si cambiaste algo en el formulario, guárdalo primero (la confirmación muestra el peso y las medidas que se marcan).
- Solo con un peso válido (kg, g o lbs). Requiere el permiso `catalog:manage-products` (o administrador).
- La marca guarda una "firma" del peso, las medidas y sus unidades: si después cambian, **deja de contar sola** y el producto vuelve a "estimado" si su peso coincide con el del catálogo de estimaciones. "Quitar verificación" la borra.
- Un producto verificado ya no sale como estimado (`ProductWeightCatalog::unverified`): la preparación automática puede seguir y las cotizaciones quedan con datos verificados. `config/product_weights.php` queda solo como punto de partida de las estimaciones.

### Botones para corregir los avisos

Junto a los avisos de envío del pedido (ventana *Cotizar*, *Cotizaciones*, *Preparación*, el resumen de la preparación y *Generar guía* cuando no se puede) hay botones que abren, en otra pestaña, la página donde se corrige (`ShippingFixLinks`). Se calculan con el estado **actual** del pedido, no con el texto del aviso:

| Problema | Botón | Abre |
|---|---|---|
| Producto sin peso | "Capturar peso: …" | Producto → Envío (o Variante → Envío) |
| Unidad de peso inválida | "Corregir unidad de peso: …" | Producto → Envío |
| Peso estimado | "Verificar peso y medidas: …" | Producto → Envío |
| Ninguna caja real sirve o se cotizó con caja SIMULADA | "Revisar cajas de envío" | Cajas de envío |
| Faltan remitente o paqueterías, o el aviso menciona Tienda en línea → Envia | "Abrir configuración de Envia" | Tienda en línea → Envia |

Solo aparecen los que el personal puede abrir (productos: `catalog:manage-products`; cajas: `settings` o `sales:manage-orders`; configuración: `settings`). Lo que vive en el `.env` del servidor (token) no tiene botón; si la compra de guías está apagada, el aviso lleva a "Abrir configuración de Envia".

## Compra de guías: interruptor del panel

*Tienda en línea → Envia*, botón **"Encender compra de guías" / "Apagar compra de guías"** (personal con permiso `settings`). Reemplaza a `ENVIA_LABELS_ENABLED`.

- **Apagado (por omisión):** solo se cotiza; "Comprar guía" muestra el motivo con el botón "Abrir configuración de Envia". Ni el servicio ni el cliente llaman a `/ship/generate/` ni a `/ship/cancel/`.
- **Encendido:** el personal con permiso de pedidos compra guías desde el pedido. Ya **no hay bloqueo de producción**: con el token real, la guía es real y se cobra del saldo. La confirmación al encender lo dice en rojo, y la ventana "Comprar guía" marca "(guía REAL: se cobra de tu saldo)".
- Se guarda quién lo cambió y cuándo (`labels_enabled`, `labels_toggled_at`, `labels_toggled_by` en `envia_settings`) y se muestra en la página.
- La migración conservó el valor que tenía `ENVIA_LABELS_ENABLED` en el `.env` (en local quedó encendido, "Migración (.env)"). La variable ya puede borrarse del `.env`.
- Los demás candados siguen: cotización de prueba, caja SIMULADA o pesos no verificados nunca compran, y solo una guía activa por pedido. El "precio máximo por guía" solo descarta opciones en la elección automática; no bloquea una compra a mano.

## Pedido en el panel: bloque "Envío"

Pensado para que cualquier persona sepa qué hacer sin conocer Envia (`OrderShippingOverview` + `filament/envia/order-overview.blade.php`). Solo lee lo guardado: no consulta a Envia.

- **Qué sigue:** una frase y **un botón** con el siguiente paso: *Preparar envío* → *Comprar guía* → *Imprimir etiqueta* (con dónde entregar el paquete) → *En camino* → *Entregado*. Si algo falla: *Revisar en Envia* (guía sin confirmar), *Intentar de nuevo*, *Volver a preparar*.
- **Qué falta:** los motivos de revisión con sus botones para corregir (`ShippingFixLinks`).
- **Datos clave:** número de guía (clic para copiar), paquetería, costo, rastreo y correos al cliente.
- **Pasos:** Pago recibido · Paquetería elegida · Guía comprada · Entregado a la paquetería · En camino · Entregado al cliente.

Arriba quedan a la vista solo *Comprar guía*, *Imprimir etiqueta* y *Revisar si la guía se compró*; lo de consulta o a mano va en el menú **"Más de envío"** (*Preparar envío / Cómo se eligió la paquetería*, *Cotizar a mano*, *Ver cotizaciones*, *Historial de guías y rastreo*). El recuadro **Guía de envío** quedó plegado, como detalle.

En las ventanas, primero va el resumen en lenguaje simple (paquetería elegida, "la más barata es… y la tienda pone/sobran $…") y lo técnico en desplegables (cajas evaluadas, puntuación, bitácora). La página **Envíos** tiene pestañas: *Por entregar a la paquetería*, *En camino*, *Entregadas* y *Con problema*.

## Pruebas con datos estimados (sandbox)

Para seguir desarrollando sin productos ni cajas físicas. **El mismo flujo** que un pedido real (`OrderPackageWeight` → `BoxSelector` → `EnviaRateService` → `CarrierSelector`), pero a partir de un **escenario** (SKUs + cantidades + C.P.) en vez de un pedido (`PackageRequest`), y solo en el sandbox.

**Cajas SIMULADAS** (`shipping_boxes.is_test`). Se marcan en *Tienda en línea → Cajas de envío* ("Caja SIMULADA (solo pruebas)"); en el panel llevan la insignia roja **SIMULADA** y su nombre se muestra como "SIMULADA · …". Las tres propuestas (22×15×10 cm / 0.15 kg / máx. 2 kg, 30×20×15 / 0.30 / 5, 40×30×20 / 0.50 / 10) se crean con `php artisan envia:cajas-simuladas` (`--simular` para ver sin crear; no duplica ni toca cajas reales). Medidas y pesos **supuestos**.

```
php artisan envia:cotizar-prueba --sku=IFX-AXID-1L:2 --sku=IFX-NANO-500 --cp=44720
php artisan envia:cotizar-prueba --matriz --cp=44720 --cp=64000   # pedidos típicos
php artisan envia:cotizar-prueba --todos-los-sku --cp=44720       # cada SKU solo
php artisan envia:cotizar-prueba --matriz --estrategia=fastest    # otro criterio, sin cambiar el panel
```

Por escenario muestra y guarda: estado ("Listo para cotización de prueba" o qué falta; nunca inventa pesos), caja elegida (reales y simuladas) y por qué se descartaron las otras, comparación de paqueterías con precio/días/puntuación y descartadas con su motivo, errores por paquetería, y **costos**: precio de Envia + manejo contra **lo que cobraría el checkout** por ese peso y C.P. (`ShippingRateCalculator`, solo lectura) → margen. Máximo `--max` (30) escenarios × C.P. por corrida.

**Registro:** `envia_quotes` con `purpose = test`, sin pedido, `data_trust`, `scenario` (SKUs, cantidades, C.P.) y `decision` (cajas, criterio, candidatas, descartadas, costos).

**Tres candados contra guías** (`EnviaLabelService::guard()` + `EnviaQuote::labelBlocker()`, además del interruptor del panel "Compra de guías"):

1. Una cotización de prueba nunca es vigente para un pedido (`validQuotes()` solo toma `purpose = order`) ni se puede comprar.
2. Una cotización con caja SIMULADA se rechaza.
3. Una cotización con datos no verificados (`estimado`, `incompleto` o sin dato) se rechaza, también al **generar a mano** desde el panel; el motivo aparece en los bloqueos del pedido.

El modo prueba se niega a correr si `ENVIA_BASE_URL` no es el sandbox. No genera guías ni gasta saldo.

## Pruebas

`tests/Feature/EnviaClientTest.php` (cliente), `tests/Feature/EnviaQuoteTest.php` (cajas, configuración, peso, cotización), `tests/Feature/EnviaLabelTest.php` (guías, duplicados, errores, verificación, etiqueta, panel) y `tests/Feature/EnviaPreparationTest.php` (disparo al pagar, caja, criterios, revisión, unidades y pesos estimados, cola, panel) y `tests/Feature/WeightUnitTest.php` (conversión de unidades, checkout, catálogo y `productos:pesos`) y `tests/Feature/EnviaTestQuoteTest.php` (cajas simuladas, cotización de prueba, costos, candados) y `tests/Feature/EnviaBranchPickupTest.php` (modalidad por `dropOff` y código numérico, sucursales de Envia, configuración en el panel, interruptor por paquetería, caché de la configuración) y `tests/Feature/EnviaTrackingTest.php` (firma del webhook, duplicados, avisos tardíos, "Entregado", revisión, respaldo, panel) simulan la API (`Http::fake` + `Http::preventStrayRequests`): ninguna prueba sale a internet ni genera guías. `phpunit.xml` fija `ENVIA_TOKEN` vacío y `ENVIA_AUTO_PREPARE=false`; el interruptor de compra viene apagado en la base de pruebas.

## Puntos de la documentación por confirmar en sandbox

- Formato exacto del campo `label` al generar (URL o base64): no documentado. Se aceptan ambos si el resultado es un PDF; se confirma con la primera guía de prueba.
- Campos de `GET /shipments` para reconocer una guía (nombres `consignee_*`, formato de `created_at`, si `tracking_number` viene arriba o en `packages`): se confirman con la primera verificación real.
- Si el saldo de sandbox se cobra y cómo se recarga: la documentación se contradice.
- Valor de `meta` al generar una guía (no documentado); hoy se acepta cualquiera distinto de `"error"` con `data`.
- Rastreo: si el webhook firmado también manda `Authorization: Bearer` (la guía dice que sí; si no llega, se acepta solo con la firma), qué valores de `status` manda en la práctica y si `created_at` siempre viene. **En sandbox no llegan avisos firmados** (ver "Prueba en sandbox"): se confirma con la primera guía real en producción.
- Rastreo: qué responde `/ship/generaltrack/` para una guía inexistente y cuántas guías acepta por consulta (se usan lotes de 10; el error 1129 indica demasiadas).
