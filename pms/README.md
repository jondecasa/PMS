# Kaku: backend por celdas

**Kaku** es el PMS para alojamientos en España. El nombre sale de `APP_NAME`; el icono (la K tricolor) está en `resources/js/brand.tsx` y en `docs/marca/kaku.svg`; las propuestas descartadas, en `docs/marca/propuestas/`.

Laravel 12. Cada **celda** es una instalación completa de Kaku (app, colas, Redis y PostgreSQL) que aloja a un grupo de clientes. Todas las celdas ejecutan este mismo código y solo cambia su configuración. El **directorio** es el plano de control global: sabe en qué celda vive cada cliente y decide dónde se crea uno nuevo.

```
                    ┌──────────────────────────┐
  login central ──► │ Directorio (control)     │  cells, tenants → celda
  webhooks OTA  ──► │ /directory/resolve/{slug}│
                    └────────────┬─────────────┘
                 alta de cliente │ POST /internal/tenants (token)
          ┌──────────────────────┼──────────────────────┐
  ┌───────▼────────┐    ┌────────▼───────┐    ┌─────────▼──────┐
  │ cell-eu-1      │    │ cell-eu-2      │    │ cell-cadena-x  │
  │ 200 clientes   │    │ 200 clientes   │    │ 1 cliente      │
  │ app+colas+PG   │    │ app+colas+PG   │    │ (dedicada)     │
  └────────────────┘    └────────────────┘    └────────────────┘
```

## Varios alojamientos por cliente

```
Cliente (cuenta, aislamiento fuerte)
 ├─ Sociedad fiscal (NIF): series de factura y Verifactu
 │    └─ Alojamiento: código SES, tasa turística, unidades y planning
 └─ Usuarios: todos los alojamientos (all_properties) o solo los asignados
```

- Un dueño con un hotel y unos apartamentos es **un solo cliente** con dos alojamientos, que pueden ser de dos sociedades distintas.
- Los gestiona juntos: el selector ofrece la vista «Todos», y en ella el planning tiene una banda por alojamiento y en «Hoy» cada huésped va etiquetado con el suyo.
- La separación dentro del cliente es **por permisos**. La aplica `PropertyAccess` junto con el middleware `property.access`, sobre toda la zona autenticada (web y API). Una reserva, unidad o cargo de un alojamiento ajeno responde 404.
- Un usuario nuevo no ve nada hasta que se le asignan alojamientos.
- No se puede mover una reserva a otro alojamiento: puede ser otra sociedad, con otras tarifas y otro registro en SES.
- En **Configuración** (solo para propietarios con acceso a todo) se gestionan sociedades, alojamientos, tipologías y unidades, y el equipo con sus accesos.
- **Invitar al equipo:** en «Configuración → Equipo → Invitar a alguien» se ponen el nombre, el email, el rol y los alojamientos, y le llega un email con un enlace personal para elegir su contraseña (`/invitation/{token}`). Hasta aceptarla, el usuario existe con sus accesos pero no puede entrar (su contraseña es aleatoria). El enlace sirve una vez y caduca a los 7 días; del enlace solo se guarda la huella SHA-256. En la lista se ve «Invitación pendiente» (o «caducada»), con «Reenviar invitación» (el enlace anterior deja de valer) y «Cancelar invitación» (se borra el usuario). Al aceptar entra directamente; si se le exige el doble factor, primero a activarlo. Queda en el registro de actividad. El email sale por el correo general de la plataforma (`MAIL_*`), en el idioma del usuario. Si el administrador prefiere, puede marcar «Poner yo la contraseña» y crear el usuario con una contraseña inicial, como antes.

### Tipologías y unidades

- **Tipologías comunes a la cuenta:** «Doble» o «Apartamento 4 pax» se crean una vez, con su capacidad, precio base y descripción, y se usan en cualquier alojamiento. El nombre es único en la cuenta. No se puede borrar una tipología que tenga unidades.
- **Unidades:** se dan de alta en un alojamiento eligiendo la tipología del catálogo, una o varias a la vez («101, 102, 103»). Desde la lista de cada alojamiento se puede:
  - editar el nombre (único dentro del alojamiento), la tipología y un **precio propio** opcional, que si existe manda sobre el de la tipología;
  - cambiar su orden en el planning;
  - borrarla, solo si nunca ha tenido reservas (se borran también sus fotos).
- **Fotos:** cada unidad puede tener hasta 20 fotos, en orden; la primera es la portada. Se suben varias a la vez (JPG, PNG o WebP, hasta 15 MB y 40 megapíxeles) y se guardan en el almacenamiento del cliente (`tenants/{id}/fotos/`) vueltas a codificar en WebP: grande de hasta 1600 px y miniatura de 480 px, giradas según su EXIF y sin metadatos (cámara, GPS). Se sirven en `/photos/{id}` y `/photos/{id}/mini`, públicas y con caché de un año (el motor de reservas las enseña), pero solo en el dominio de su cliente. En el motor de reservas, cada tipología muestra las fotos de sus unidades (como mucho 12) con portada y galería.
- **Mantenimiento:** una unidad en mantenimiento, con motivo opcional, **no admite reservas nuevas** por ninguna vía (recepción, API o mover una reserva a ella).
  - Las reservas que ya tenía se mantienen, y Configuración avisa de cuántas quedan pendientes para moverlas desde el planning.
  - Una reserva que ya está en esa unidad sí puede cambiar de fechas.
  - En el planning se ve marcada y no se puede reservar en ella.
- **Migración desde las tipologías por alojamiento:** las que tenían el mismo nombre se fusionan en una. Si el precio era distinto, cada unidad conserva el suyo como precio propio, así que ningún precio cambia.

## Precios (modelo ARI)

Todo sigue el modelo **ARI** (Availability, Rates, Inventory) de los PMS y channel managers: el precio de cada noche es de una **tipología**, en una **tarifa** (la base o la de un canal) y en una **fecha**, y es el mismo que se cobra en recepción, en el motor de reservas y el que se envía a Channex. Está en **Configuración → Precios** (permiso `rates.manage`: propietario y gerente, en sus alojamientos; el gerente entra directamente desde el menú), con cinco pestañas por alojamiento:

- **Temporadas** (`/settings/prices`): se crean con nombre y color (Baja, Media, Alta, Semana Santa…) y se **pintan** en el calendario del año arrastrando sobre los días. Cada día tiene como mucho una temporada (`price_season_days`): pintar encima sustituye; «Sin temporada» borra. Con el pincel **Precio manual** se eligen días sueltos o periodos y se les fija un precio por tipología (`daily_rates`), que se ve rayado en el calendario y manda sobre la temporada.
- **Tarifas** (`/settings/prices/rates`): la **tarifa base** pone el precio por noche de cada tipología en cada temporada, con el suplemento por **adulto o niño adicional** (vacío = el de la tipología). Cada canal (motor de reservas, Booking.com, Airbnb, Expedia, otros) tiene su tarifa (`channel_tariffs`): **enlazada a la base** con un % de recargo, para no repetirlo todo, o con **precios propios** por temporada (donde no haya, base + %). También lleva la **comisión** del canal. Sin configurar, un canal cobra la base.
- **Restricciones** (`/settings/prices/restrictions`): calendario del año en el que se elige un periodo arrastrando sobre los días y se le pone la **estancia mínima** (por ejemplo, 4 noches en unos 15 días concretos) y, si hace falta, cerrado a llegadas o a salidas, para todas las tipologías o una. Cada día se ve coloreado según su mínimo, con el número de noches y un borde rojo si está cerrado. «Quitar restricciones de estos días» borra o recorta los periodos que caen en ellos. Debajo, la lista de periodos para editarlos o borrarlos.
- **Costes** (`/settings/prices/costs`): lo que le cuesta al alojamiento cada estancia (`unit_costs`), por ejemplo «limpieza 10 € + 10 % de IVA», por estancia, por noche o por persona y noche, para todas las tipologías o una. Con ellos y la comisión, una tabla calcula el **margen** de una estancia de ejemplo en cada tarifa.
- **Comparador** (`/settings/prices/compare`): la misma estancia (llegada, noches, adultos y niños) en cada tipología, plan de tarifa y canal —recepción y directas, motor de reservas y cada OTA con tarifa—, calculada con `RateEngine::quote` igual que en el motor y en Channex (`app/Modules/Rates/PriceComparison.php`). Cada celda da el total, el precio por noche y lo que queda tras la comisión del canal; en verde lo más barato para el cliente y lo que más deja. **Paridad:** marca en rojo los canales con comisión que salen más baratos que el motor de reservas propio. Debajo, una tipología y un plan noche a noche durante 14 días en cada canal.
- **Calendario** (`/settings/prices/calendar`; la antigua `/rates` redirige aquí): la vista día a día de la tarifa base por tipología (14, 28 o 42 días), con el origen de cada precio y las restricciones. Fija precios manuales por rangos, tipologías y días de la semana («agosto, solo viernes y sábado, 140 €»).

El precio de cada noche se calcula en `app/Modules/Rates/RateEngine.php`:

0. **Precio manual:** si la tipología tiene precio fijado ese día, ese (sin temporada ni recargo de fin de semana).
1. **Temporada:** la pintada ese día; su precio en la tarifa base para la tipología.
2. **Sin temporada** (o sin precio en ella): el de la unidad o, si no tiene, el de su tipología.
3. **Fin de semana:** viernes y sábado, el % del alojamiento (por defecto +20 %; 0 = sin recargo).
4. **Personas de más:** por encima de las incluidas en la tipología, el suplemento de la temporada o el de la tipología. Primero cuentan los adultos.
5. **Canal:** la tarifa del canal de la reserva. Con precio propio para esa temporada, ese; si no, lo anterior más su %. Las reservas directas y de recepción van con la base; el motor de reservas, con la suya («Motor de reservas»).
6. **Plan de tarifa:** su % sobre todo lo anterior (−10 % un no reembolsable) y su suplemento por persona y noche (el desayuno). Se configuran en **Configuración → Planes de tarifa**, junto al recargo de fin de semana.

**Restricciones** (pestaña Restricciones de Precios, `rate_seasons`): estancia mínima y cerrado a llegadas, según el día de llegada; cerrado a salidas, según el de salida. Si se solapan periodos, manda la estancia mínima más alta y basta un cierre. Al reservar se avisa, y recepción puede reservar igualmente marcando «Reservar igualmente».

- **Channex:** cada tipología lleva un rate plan por plan y por tarifa: la base y la de cada OTA configurada (Booking.com, Airbnb, Expedia, otros; el motor de reservas es propio). Cada uno recibe sus precios, así que Booking.com puede ir un 15 % por encima de la base. Cualquier cambio (pintar, precios, tarifas de canal, precio manual) se apunta y se envía.
- La reserva guarda su plan y el precio de cada noche (`nightly`). Cambiar precios no toca las reservas hechas; mover una reserva directa la recalcula con su plan y su canal.
- Las reservas que llegan con importe (canales) lo conservan y no se les aplican restricciones.
- Un plan con reservas no se borra: se desactiva.
- El formulario de reserva pide el presupuesto al servidor (`GET /presupuesto`), con el total de cada plan en la tarifa del canal elegido.
- El formulario de reserva solo ofrece las unidades libres en las fechas elegidas (`GET /unidades-libres`: sin reservas que se solapen ni mantenimiento). Si al cambiar las fechas la unidad elegida queda ocupada, pasa a otra libre de la misma tipología.
- **Migración desde las temporadas con precio:** las antiguas temporadas con precio fijo o % pasan a temporadas pintadas (cada día, la que mandaba: la más corta) con su precio en la tarifa base (el % ya calculado sobre la base de cada tipología). Las que además tenían restricciones las conservan, sin precio.

## Channel manager (Channex)

Las reservas de Booking.com, Airbnb, Expedia y demás canales entran solas en el planning, y la disponibilidad, los precios y las restricciones se envían solos a todos los canales. Se configura en **Configuración → Canales**, por alojamiento.

- **Conectar:** crea la propiedad en Channex con un *room type* por tipología y un *rate plan* por tipología y plan de tarifa (o uno solo si no hay planes). Si la propiedad ya existe en Channex, se enlaza con su id y las correspondencias se rellenan a mano.
- **Qué se envía (ARI):**
  - **Disponibilidad:** unidades de cada tipología que no están en mantenimiento, menos las ocupadas cada noche.
  - **Precios:** el de la tipología (no el propio de cada unidad) para las personas que incluye, con temporadas, fin de semana y plan.
  - **Restricciones:** estancia mínima, cerrado a llegadas y a salidas. Un plan desactivado o borrado cierra la venta de su tarifa.
  - Días seguidos iguales se mandan como un solo rango. Se envían `CHANNEX_HORIZON_DAYS` días (365 por defecto).
- **Cuándo se envía:**
  - Cualquier cambio (reserva, cambio de fechas o unidad, cancelación, mantenimiento, tarifa, temporada…) apunta sus fechas en `channel_pending`.
  - `channex:sync` (cada minuto) agrupa lo apuntado y lo manda. Si Channex falla, queda pendiente para la siguiente pasada.
  - Desde la pantalla, **Enviar disponibilidad y precios** reenvía todo el horizonte.
- **Reservas que entran:**
  - El webhook `POST /directory/webhooks/channex` llega al directorio, que lo enruta al cliente por el id de propiedad (tabla `channex_properties`). Se protege con la cabecera `X-Channex-Secret` = `CHANNEX_WEBHOOK_SECRET`.
  - En el contexto del cliente se descarga el *feed* de revisiones; el aviso no se usa como dato. `channex:sync` también lo descarga, por si se pierde un webhook.
  - **Alta:** primera unidad libre de la tipología. Conserva el importe del canal y no se le aplican restricciones.
  - **Modificación:** cambia fechas o unidad, personas e importe.
  - **Cancelación:** la reserva pasa a cancelada. Si el huésped ya está en casa, se avisa en vez de cancelarla.
  - Cada revisión procesada se confirma (*ack*) a Channex.
  - **Si no queda unidad libre (overbooking):** no se confirma. Queda como error en el registro y se reintenta en cada pasada, así que entra sola en cuanto se libera una unidad.
- **Lo que se le dice al canal de una reserva de OTA** (`app/Modules/Channels/BookingActions.php`):
  - **Booking.com** (API de informes de Channex; las demás OTAs no la tienen), desde la ficha de la reserva:
    - **No presentado** (`POST bookings/{id}/no_show`): desde el día de llegada y durante 48 horas, con la opción de no cobrarle la penalización. Pasado el plazo se marca solo en el PMS.
    - **Tarjeta no válida** (`invalid_card`): hasta el día de llegada. Booking.com pide otra tarjeta al huésped.
    - **Cancelar por tarjeta no válida** (`cancel_due_invalid_card`): pasadas 24 horas desde el aviso (12 si se reservó en las 48 horas antes de la llegada). Cancela en Booking.com y en el PMS.
    - Cada aviso queda en el registro de Canales. Si Channex lo rechaza, no se cambia nada en el PMS.
  - **Cualquier otro cambio hecho en el PMS** (fechas, tipología, cancelación, no presentado en Airbnb o Expedia): Channex no deja enviarlo a la OTA. La reserva queda marcada con lo que el canal aún tiene distinto («Cambios por hacer en Booking.com: fechas…»), en su ficha y en Configuración → Canales. Se quita al pulsar «Ya está hecho en el canal», al deshacer el cambio o al llegar una revisión de la OTA (manda el canal). La disponibilidad sí se envía siempre.
  - El botón **No presentado** sirve también para las reservas directas, desde su día de llegada.
- **Canales de venta:** arriba de la pestaña, una ficha por canal (Booking.com, Expedia, Airbnb, Agoda, Vrbo) con su estado, la tarifa con la que se vende (recargo y comisión de Precios → Tarifas) y sus reservas del último año. Tabla `sales_channels`, `app/Modules/Channels/SalesChannels.php`.
  - **Conectar** da de alta el alojamiento en Channex si aún no lo estaba y abre dentro del PMS la página de conexión de Channex de ese canal (*Channel IFrame*: token de un solo uso con `POST auth/one_time_token`, filtrada con `channels=BDC`, `EXP`, `ABB`…). Ahí se introduce el id del alojamiento en la OTA y se asocian habitaciones y tarifas.
  - Al cerrarla se lee el estado de las conexiones (`GET channels?filter[property_id]=…`): el canal se reconoce por su nombre en Channex. **Desconectar** la desactiva en Channex; las reservas ya importadas se quedan.
  - En modo simulado no hay página de Channex: se pide el id del alojamiento en la OTA y el canal queda conectado.
- **Modo simulado** (sin `CHANNEX_API_KEY`): ids falsos, envíos que no salen y botones para simular reservas y cancelaciones de cada canal.
- **Para conectar de verdad:**
  1. Clave de API de socio de Channex en `CHANNEX_API_KEY`.
  2. `CHANNEX_BASE_URL`: staging o `https://app.channex.io/api/v1`.
  3. En Channex, un webhook de reservas hacia `https://<directorio>/directory/webhooks/channex` con la cabecera `X-Channex-Secret`.

### Google Hotel Ads

En Configuración → Canales, **Google Hotel Ads** es un canal más: los enlaces de reserva gratuitos de Google (búsqueda de hoteles y Maps) a través de Channex (canal «Google Hotel Search», código `GHA`), con la cuenta de Google de Channex. Sin comisión: la reserva se hace en el motor de reservas propio.

- **Antes de conectar** se comprueba lo que exige Google: dirección, localidad y código postal; coordenadas en el mapa; descripción; teléfono; alguna foto; motor de reservas activo; condiciones y un plan de tarifa (política de cancelación). Lo que falte sale en la tarjeta con un enlace para completarlo, y el botón no conecta hasta que esté. Dirección, coordenadas (se pueden pegar tal cual de Google Maps) y descripción están en la ficha del alojamiento.
- **Al conectar** se manda a Channex la ficha (`PUT properties/{id}`: dirección, coordenadas, teléfono, email, web, descripción y fotos) y se abre su página para asociar habitaciones y tarifas. Google tarda al menos una semana en publicarlo. Las políticas y servicios que Channex pida aparte se completan en esa misma página.
- **Enlace de reserva** (solo para quien tenga su propio Hotel Center): el motor con los marcadores de Channex, `…/booking-{slug}?arrival=(CHECKIN_DATE)&departure=(CHECKOUT_DATE)&adults=(ADULTS)&src=google`. Las reservas que llegan con `src=google` quedan como canal «Web propia» con origen «Google», y la tarjeta cuenta las del último año.

## Motor de reservas (web del alojamiento)

Cada alojamiento tiene su página pública de reservas, sin login ni comisiones. La dirección es `{cliente}.dominio/booking-{alojamiento}`, por ejemplo `olivar.kaku.com/booking-apartamentos-el-pajar`. Si el cliente tiene varios alojamientos, `/booking` muestra la lista.

1. **Búsqueda:** portada con el buscador (fechas, personas y, si el alojamiento tiene, código promocional).
   - Resultados con columna lateral: logo, contacto, resumen de la búsqueda («Modificar la búsqueda») y sello de pago seguro.
   - Cada tipología con alguna unidad libre sale con sus fotos, capacidad, m², servicios, «desde X € / noche» y cuántas quedan.
   - «Información y reserva» despliega sus **tarifas**: cada plan activo marcado «Se vende en el motor de reservas», con su régimen, su texto y su cancelación («No reembolsable» en rojo, «Cancelación gratuita hasta el sábado 9 de enero inclusive» en verde, o fuera de plazo). Si ningún plan va a la web, se ofrece el de por defecto; sin planes, el precio de la noche tal cual.
   - El precio lleva temporadas y fin de semana. Si una restricción no se cumple (estancia mínima, cerrado a llegadas), la tipología aparece con el motivo y no se puede reservar.
2. **Reserva:** elige tarifa, deja sus datos, añade extras y acepta las condiciones. La reserva nace **pendiente de pago** (canal «Web propia») con el plan elegido.
   - Ocupa la unidad 30 minutos: no se ofrece a nadie más, recepción no puede usarla y se descuenta de la disponibilidad que va a Channex.
   - En PostgreSQL, la restricción de solapamiento incluye `pending`.
3. **Pago:** con tarjeta, en Stripe o Redsys, por el % que fije el alojamiento. El resto se cobra en el alojamiento. Las tarifas no reembolsables se pagan enteras.
   - Si se rechaza, puede reintentarlo mientras dure el plazo.
   - Al confirmarse el pago, la reserva pasa a confirmada y aparece en el planning. El huésped recibe un email con localizador, fechas, tipología, importes y sus comentarios.
4. **Sin pagar a tiempo:** `booking:expire` (cada minuto) cancela la reserva y libera la unidad.
   - Si un pago llega tarde y la unidad sigue libre, la reserva se recupera.
   - Si la unidad ya está ocupada, el pago se devuelve solo.

**Configuración → Motor de reservas**, por alojamiento:
- **Activación:** solo se puede activar con una cuenta de cobro activa.
- **Opciones:** el final de la dirección, el % que se paga al reservar y las condiciones. Si hay condiciones, el huésped tiene que aceptarlas.
- **Para la web:** enlace, botón HTML y un buscador HTML (fechas y adultos) que abre los resultados, listos para copiar.
- **Aspecto de la página** (`properties.booking_design`, `BookingDesign`), con vista previa al momento:
  - logo y imagen de portada, que se suben, se pasan a WebP sin metadatos y se sirven en `/booking-media/{alojamiento}/{fichero}`;
  - color principal, de los botones y de fondo; letra moderna o clásica; resultados en lista o en cuadrícula;
  - titular y subtítulo de la portada, teléfono, email, web y si se ve el sello de pago seguro.
- **Códigos promocionales** (`promo_codes`): % de descuento sobre la estancia (no sobre los extras), opcionalmente para estancias entre dos fechas y con noches mínimas. El huésped ve el precio tachado y el rebajado. Si el código no vale, se busca igualmente sin descuento y se le dice por qué. La reserva guarda el código (`reservations.promo_code`) y se cuentan los usos.
- En **Tarifas**, cada plan dice si se vende en la web, su texto para el huésped y hasta cuántos días antes de la llegada se cancela gratis. En **Alojamientos**, cada tipología lleva sus m² y sus servicios (wifi, bañera de hidromasaje, terraza…).

**Estilo por cliente:** desde **Plataforma → ficha del cliente → Estilo del motor de reservas** se pone CSS propio para sus páginas de reserva.
- Se guarda en el directorio (`tenants.booking_css`).
- La página usa las variables `--bk-primary`, `--bk-accent`, `--bk-bg`, `--brand`, `--bg` y `--ink` y las clases `.booking-page` y `.bk`.
- Se neutraliza cualquier `</style` para que el CSS no pueda cerrar la etiqueta.

En la demo, el motor está activo en los dos alojamientos de `olivar` con una cuenta de cobro simulada (solo si no hay `STRIPE_SECRET`). Trae tres tarifas (Estándar, No reembolsable y Con desayuno), m² y servicios en las tipologías y el código `BIENVENIDA` (−10 %, desde 2 noches).

## Emails al huésped

En **Configuración → Emails**, por alojamiento, se activan y se redactan los emails que recibe el huésped sin que nadie tenga que acordarse:

| Email | Cuándo | Por defecto |
|---|---|---|
| Confirmación | Al crear la reserva | Solo reservas directas (las OTAs ya envían la suya) |
| Recordatorio y check-in online | N días antes de la llegada | 3 días; no sale si ya hizo el check-in online |
| Instrucciones de llegada | N días antes de la llegada | 1 día |
| Petición de reseña | N días después de la salida | 1 día; necesita el enlace de reseña |
| Encuesta de satisfacción | N días después de la salida | 1 día; con `{enlace_encuesta}`. No sale si ya la contestó |

- **Todos salen desactivados** hasta que el alojamiento los activa.
- **Textos:** cada uno tiene asunto y texto propios por idioma (español e inglés) con marcadores como `{nombre}`, `{llegada}`, `{enlace_checkin}` o `{enlace_resena}`.
  - Si el texto es igual al de por defecto no se guarda, y así le llegan las mejoras futuras.
  - Un marcador que no existe da error al guardar.
  - La vista previa usa la próxima reserva del alojamiento y no genera enlaces de check-in de verdad.
- **Idioma:** se elige al crear la reserva y se puede cambiar en su ficha. En las reservas de Channex sale del idioma o el país del huésped.
- **Remitente y respuestas:** el remitente lleva el nombre del alojamiento. Las respuestas van al email de «Las respuestas llegan a».
- **Envío programado:** `guest-emails:send` se lanza cada hora. Cada alojamiento envía a partir de su hora, en su zona horaria.
  - Cada email automático sale una sola vez por reserva.
  - Si falla, se reintenta en la siguiente pasada, hasta 3 veces.
  - Una reserva hecha tarde (p. ej. 2 días antes de llegar) también recibe el recordatorio.
- **Envío manual:** desde la ficha de la reserva se envía cualquiera de los cuatro a mano.
- **Registro:** cada envío y cada fallo queda en `guest_email_logs`, y se ve en la ficha de la reserva.
- **Demo:** al regenerar las cuentas de demostración no se envía nada.
- **Correo de verdad:** hay que configurar `MAIL_MAILER` (SMTP, SES, Postmark…) y `MAIL_FROM_ADDRESS`. Con `MAIL_MAILER=log` los emails solo se escriben en el registro, y la pantalla lo avisa.

## WhatsApp al huésped

Con la API oficial de WhatsApp Business (WhatsApp Cloud API de Meta). Se configura en «Configuración → WhatsApp», por alojamiento.

- **Número:** el identificador del número de teléfono y un token de acceso permanente (usuario del sistema con `whatsapp_business_messaging`). Al guardar se comprueba con Meta. El token se guarda cifrado con la clave del cliente.
- **Plantillas:** WhatsApp solo deja escribir primero con plantillas aprobadas en Meta. Para cada tipo de mensaje (los mismos que los emails) se indica el nombre de la plantilla y qué dato va en cada `{{1}}`, `{{2}}`… (`{nombre}`, `{llegada}`, `{enlace_checkin}`…). Se envía en el idioma de la reserva (`es` o `en`), así que la plantilla tiene que estar aprobada en los dos.
- **Automáticos:** con «Enviar automáticamente», salen con los días y la hora del email del mismo tipo (aunque el email esté desactivado), desde el mismo comando `guest-emails:send`. Cada uno una sola vez por reserva; un fallo se reintenta hasta 3 veces.
- **Desde la reserva:** se ve la conversación con el estado de cada mensaje (enviado, entregado, leído, no entregado), se envía una plantilla a mano y, durante 24 horas desde el último mensaje del huésped, se le contesta con texto libre.
- **Sin API:** «Abrir en WhatsApp» abre WhatsApp en el equipo de recepción (enlace `wa.me`) con el texto del email ya escrito.
- **Teléfonos:** se pasan a formato internacional; sin prefijo se toma el del país del alojamiento.

**Webhook:** `POST /directory/webhooks/whatsapp`, suscrito al campo `messages` en la app de Meta. Se verifica con `WHATSAPP_VERIFY_TOKEN` y cada aviso con la firma `X-Hub-Signature-256` (`WHATSAPP_APP_SECRET`). Se enruta al cliente por el id del número, con la tabla `whatsapp_numbers` del directorio.

## Catálogo de productos y extras

En **Configuración → Productos**, por alojamiento: desayuno, parking, cuna, salida tardía… (tabla `products`, `app/Modules/Products`).

- **Cada producto** tiene nombre, descripción, categoría de cargo (marca el IVA), precio con IVA y forma de cobro: por unidad, por noche o por persona y noche. Se puede desactivar o reordenar. Como mucho 60 por alojamiento.
- **En la ficha** de la reserva, cada producto activo es un botón de cargo rápido con la cantidad que toca a la estancia (desayuno para 2 adultos y 3 noches = × 6). Sustituye a los atajos fijos de antes; «Otro cargo…» sigue para lo que no está en el catálogo.
- **En el motor de reservas**, los marcados «Ofrecer al reservar en la web» aparecen como «Añade a tu estancia». Se cargan en la ficha al crear la reserva, el % de pago al reservar se aplica a estancia + extras y salen en el email de confirmación. El servidor ignora cualquier extra que no sea de ese alojamiento, activo y de la web.
- **Lo cargado copia nombre y precio** (`charges.product_id` guarda el origen): cambiar o borrar un producto no toca cargos ni facturas.
- **Demo:** las cuentas de demostración traen un catálogo de ejemplo.

### Venta cruzada en el motor de reservas

Cada producto que se ofrece en la web puede marcarse como **destacado**: al elegir habitación y tarifa en el motor de reservas sale la ventana **«Completa tu estancia»** con los destacados (cuna, botella de cava, parking, mascota…), cada uno con su **foto**, descripción y precio, para añadirlos de un clic. Los que se cobran por unidad admiten elegir **cuántas** (hasta el máximo que ponga el alojamiento; el servidor lo recorta); los de por noche o por persona se calculan solos. Lo añadido pasa al resumen, donde se puede cambiar, y se suma al pago y a la ficha como cargos.

- Foto del producto: Configuración → Productos → Editar → «Subir foto». Se guarda como WebP (lado mayor 900 px) en el almacén del cliente y se sirve en público en `/product-photo/{producto}/{fichero}` (el nombre cambia con cada foto: caché larga). Al cambiarla o borrar el producto, la anterior se borra.
- Columnas `products.upsell`, `products.image` y `products.max_quantity`; el motor recibe `quantities[producto] = unidades`.

## Correo del alojamiento

Configuración → **Correo** reúne todo lo del email, con cuatro subpestañas:

- **Cuenta de correo**: dirección, remitente y servidores de salida (SMTP) y entrada (IMAP) de cada alojamiento, con proveedores habituales precargados (Gmail, Outlook, IONOS, OVH, Zoho). Las contraseñas se guardan cifradas por cliente y nunca vuelven al navegador; dejar el campo vacío conserva la que había. «Guardar y enviar prueba» manda un email al usuario y deja el estado (comprobado / con error).
- Con cuenta, **todos los emails al huésped** (confirmación del motor, emails automáticos, enlace de check-in online, enlaces de pago, encuestas) y las alertas salen por el SMTP del alojamiento (`PropertyMailer`, un mailer dinámico `property-{id}`). Sin cuenta, por el correo de la plataforma con «responder a» del alojamiento.
- **Plantillas**: los emails automáticos al huésped de siempre.
- **Alertas**: avisos al equipo, cada uno con sus destinatarios: reserva nueva, cancelación, email de un huésped, check-in online completado y encuesta con nota media < 3. Llevan los datos de la reserva y un enlace que la abre (`/planning?reserva=…`). No salen al regenerar la demo y un fallo nunca impide la operación.
- **Recibidos**: con la lectura del buzón activa, `mail:fetch` (cada 5 minutos) descarga lo nuevo por IMAP sin marcarlo como leído, lo guarda cifrado, lo enlaza a la reserva del remitente (en curso, próxima o última) y avisa si toca. Aparece también en la ficha de la reserva («Recibidos del huésped»).

## Mensajes

Bandeja única con las conversaciones con los huéspedes (menú **Mensajes**, con el número de mensajes sin leer). Una conversación por reserva, con todo lo que ha pasado por:

- **WhatsApp** (si el alojamiento lo tiene conectado): texto libre dentro de las 24 horas desde el último mensaje del huésped; fuera de ellas, solo las plantillas aprobadas en Meta.
- **La OTA** (Airbnb, Booking.com…) a través de Channex, en las reservas que llegan por el channel manager: `GET/POST bookings/{id}/messages`. El webhook de Channex con `event: message` trae la conversación al momento; al abrirla también se refresca (como mucho una vez por minuto). En modo simulado los mensajes se guardan en caché.
- **Email**: lo que el huésped escribe al buzón del alojamiento (Configuración → Correo) y lo que se le contesta, que sale por la cuenta de correo del alojamiento.

Se contesta por el canal por el que escribió el huésped la última vez, si se puede. Los mensajes de la OTA se guardan cifrados (`channel_messages`), y un mensaje nuevo de la OTA dispara la alerta «Email de un huésped». Abrir una conversación la marca como leída. La demo trae conversaciones de ejemplo.

## Encuesta de satisfacción

Pestaña **Configuración → Encuestas** (tablas `survey_questions`, `surveys` y `survey_answers`, `app/Modules/Surveys`).

- **Preguntas** por alojamiento, en español y (opcional) en inglés, que se puntúan de 0 a 5. Se pueden añadir, editar, ordenar, desactivar y borrar. Cada alojamiento empieza con seis: limpieza, atención del personal, comodidad, ubicación, relación calidad-precio y si nos recomendaría. Al final, el huésped puede dejar un comentario.
- **Envío:** es un email automático más (Emails → Encuesta de satisfacción, desactivado por defecto), N días después de la salida, o a mano desde la ficha de la reserva. El marcador `{enlace_encuesta}` genera el enlace. Por WhatsApp no se ofrece.
- **Enlace** `/survey/{token}` en el subdominio del alojamiento: token aleatorio de 48 caracteres, solo se guarda su SHA-256, un envío nuevo anula el anterior y caduca a los 60 días. Se contesta una sola vez y la página solo muestra el nombre de pila, el alojamiento y las fechas.
- **Respuestas:** cada puntuación guarda el texto de la pregunta tal cual se hizo, así que editar o borrar preguntas no cambia las respuestas ya recibidas. Con una nota media de 4 o más, la página de agradecimiento invita a dejar también una reseña (si el alojamiento tiene enlace de reseñas).
- **Resultados** de los últimos 30, 90 o 365 días: nota media, respuestas, tasa de respuesta, media de cada pregunta y las últimas respuestas con su comentario y la reserva.

## Fichas de cliente

Pantalla **Clientes** (`/customers`, permiso `frontdesk.view`). Una ficha por persona para toda la cuenta, con su historial en todos los alojamientos (tabla `customers`, `app/Modules/Customers`).

- **Enlace automático:** cada reserva nueva (recepción, web o canal) se enlaza a su cliente al crearse (`CreateReservation` → `Customers::link`).
  - Busca la ficha con el mismo email y, si no lo hay, la del mismo teléfono (por sus últimos 9 dígitos). Si no encuentra ninguna, crea una.
  - Por nombre no se reconoce: dos «María García» no son la misma persona.
  - La ficha completa los datos que le falten con los de cada reserva.
- **Reservas anteriores:** `php artisan customers:link` crea las fichas de las reservas que aún no tienen. Se puede repetir.
- **Documento:** al registrar los huéspedes (recepción o check-in online), el documento del titular (DNI, NIE o pasaporte) queda en su ficha, cifrado como el de los huéspedes (`customers.document_number`). Se ve junto al cliente en la lista, la ficha, el buscador del alta de reservas y la ficha de la reserva. Al unir fichas se conserva si la que se queda no tiene.
- **Cifras:** estancias, noches, gasto (estancia + extras), última y próxima estancia. Las canceladas y los no presentados no cuentan.
- **Ficha:** datos de contacto, idioma, país, **preferencias** y **notas internas** (el huésped nunca las ve), **VIP** y **lista negra** con motivo y fecha.
  - Editarla pide `reservations.manage`.
  - **Unir fichas duplicadas** pasa las reservas de una a otra, completa los datos que falten y borra la sobrante.
- **Al reservar en recepción**, el campo Titular busca clientes por nombre, email o teléfono. Al elegir uno se rellenan sus datos y se ven sus preferencias, o el aviso si está en la lista negra.
- **Al abrir una reserva** aparecen la lista negra, las preferencias, las notas, si es cliente habitual y el enlace a su ficha. El nombre lleva la marca VIP.
- **Lista negra en la web:** el motor de reservas no acepta reservas de un email o teléfono que esté en la lista negra. Al huésped no se le da el motivo: se le pide que contacte con el alojamiento. Las reservas de los canales sí entran, con el aviso en la ficha.
- **Alojamientos asignados:** quien solo ve algunos alojamientos solo ve los clientes con reservas en ellos, y solo esas estancias.
- **Demo:** los huéspedes de demo tienen un email de example.com, así que repiten y tienen historial. Hay un ejemplo de VIP con preferencias, uno con notas y uno en la lista negra.

## Club de fidelización

En **Configuración → Club de clientes** el propietario monta el club a su gusto (uno por cuenta, para todos sus alojamientos; `app/Modules/Loyalty`):

- **El club** (`loyalty_clubs`): activo o no, nombre, qué estancias cuentan (desde siempre o las de los últimos 1, 2 o 3 años: quien deja de venir baja) y si se anuncia en el motor de reservas.
- **Los niveles** (`loyalty_levels`), tantos como quiera y ordenados de menor a mayor: nombre y color, **reglas para entrar** —estancias, noches y gasto; las que estén a 0 no cuentan; con varias, basta una o hacen falta todas— y **ventajas**: un % de descuento en el motor de reservas y un texto libre (salida tardía, botella de bienvenida…). Sin reglas, entra cualquiera desde su primera estancia.
- **Quién está en cada nivel**: cuentan las estancias terminadas (salida hecha) de la ficha de cliente en todos los alojamientos (un grupo, una estancia; gasto con extras). Cada cliente queda en el nivel más alto cuyas reglas cumple. Se recalcula al hacer la salida, al cambiar el club o un nivel, con el botón «Recalcular niveles» y cada noche (`loyalty:recalc`, 04:20).
- **A mano**, desde la ficha del cliente: fijarlo en un nivel o sacarlo del club (el recálculo ya no lo toca) o volver al automático. La ficha muestra su nivel, sus cifras en el periodo, sus ventajas y lo que le falta para el siguiente.
- **Clientes**: etiqueta ★ con el nivel en la lista, la ficha y la reserva; filtro por nivel (`/customers?nivel=…`), enlazado desde cada nivel con su número de socios.
- **Motor de reservas**: si el email (o teléfono) de quien reserva es de un socio con descuento, se aplica el % de su nivel (o el del código promocional si es mejor) y la reserva guarda el nivel (`reservations.loyalty_level`); la página de pago lo dice. Si el club se anuncia, el formulario avisa a los socios de que reserven con su email.

## Reservas de grupo

Pantalla **Grupos** (`/groups`). Varias habitaciones con las mismas fechas y un contacto que paga (tablas `reservation_groups` y `reservations.group_id`, `app/Modules/Groups`).

- **Alta todo o nada:** al menos dos habitaciones, hasta 60. Si una no está libre (o choca con una restricción), no se crea ninguna.
  - Cada habitación es una reserva normal: sale en el planning, en llegadas y en los canales.
  - Sin nombre de huésped, la habitación se llama «Grupo · 2/5» hasta que se rellena la rooming list.
  - Todas se enlazan a la ficha de cliente de quien paga. En su ficha, el grupo cuenta como **una** estancia.
- **Rooming list:** se editan los nombres en la ficha del grupo, se descarga en CSV (para Excel) o se imprime.
- **Cobro al grupo:** el importe se reparte entre las habitaciones con saldo pendiente, por orden. Lo que sobre va a la primera. En la caja queda un cobro por habitación.
- **Factura única** (permiso `invoices.issue`): una factura con las líneas de todas las habitaciones y sus extras, a nombre de quien paga (`Invoicing::issueForGroup`). Cada habitación queda facturada; una rectificativa las libera todas.
- **Añadir habitación** con las mismas fechas, y **cancelar el grupo**: se cancelan las confirmadas; las que ya están en casa siguen.

## Informes

En **Informes** (permiso `reports.view`: propietario y gerente) aparecen, para el alojamiento elegido en la barra lateral o para todos, y para cualquier rango de fechas (con atajos de mes, trimestre y año):

| Informe | Qué muestra |
|---|---|
| Ocupación, ADR y RevPAR | Noches disponibles y vendidas, ocupación, ingresos de alojamiento, ADR y RevPAR. Va por días hasta 62 días y por meses a partir de ahí |
| Producción por canal | Reservas, noches, ingresos, ADR, % de ingresos y cancelaciones de cada canal |
| Caja | Lo cobrado por forma de pago y por día, con cada movimiento: hora, reserva, importe y quién lo cobró. Las devoluciones restan |
| Facturación para la gestoría | Las facturas emitidas con cliente, NIF, base e IVA por tipo y total. Las anuladas aparecen, pero no suman |

- **Cálculo de ingresos:** salen de los precios por noche de cada reserva. Si la reserva no los tiene, se reparte su total entre sus noches.
  - Cada noche cuenta en el periodo en que cae.
  - Las cancelaciones no cuentan.
  - Los importes van con IVA y sin extras. En las OTAs son los que manda el canal, antes de su comisión.
- **Exportación:** cada informe se descarga en CSV para Excel (`/reports/{informe}.csv`), con `;` y coma decimal.
- **Registro de cobros:** cada cobro o devolución queda en la tabla `payments` con su forma de pago, el usuario y la hora. Formas de pago: efectivo, datáfono, transferencia, online, cobrado por el canal y otro.
  - Al cobrar en recepción se elige la forma de pago.
  - Los pagos con enlace de Stripe entran como «online».
  - Lo pagado antes de este registro se pasó como «Saldo anterior».

## Tasa turística

En **Configuración → Tasa turística** cada alojamiento elige su comunidad y pone el importe por persona y noche de su categoría (`App\Modules\TouristTax\TouristTax`).

- **Reglas de cada comunidad** (se cargan al elegirla y se pueden ajustar):

| Comunidad | Tope de noches | Exentos | Reducciones |
|---|---|---|---|
| Cataluña (IEET) | 7 | menores de 17 | — |
| Illes Balears (ITS) | — | menores de 16 | 50 % desde la 9.ª noche; 75 % en temporada baja (nov–abr) |
| Galicia (municipal) | 5 | menores de 18 | — |
| Otra | a mano | a mano | a mano |

  El importe cambia con la categoría, el municipio y los años: lo pone el dueño (confirmado con su gestoría). No viene precargado.
- **Cálculo:** personas que pagan × noches gravadas × importe, noche a noche (las reducciones se aplican a cada noche).
  - Con los huéspedes registrados, la edad de cada uno el día de llegada decide quién está exento.
  - Antes del check-in se estima con los adultos de la reserva (los niños, exentos).
- **En la ficha:** va como un cargo propio (`tasa_turistica`) con el detalle del cálculo (`charges.tax_detail`).
  - Se calcula sola en el check-in, al facturar todo lo pendiente y en la salida (que exige cobrarla). También a mano: «Añadir a la ficha» / «Actualizar en la ficha».
  - Mientras no esté facturada se ajusta sola si cambian fechas o huéspedes; al cancelar la reserva se quita. Facturada, queda fija.
- **En la factura:** línea **no sujeta a IVA** (`invoice_lines.not_subject`). No entra en la base imponible y sale aparte en los totales.
  - Verifactu: un `DetalleDesglose` con `CalificacionOperacion` N1 y el importe en `BaseImponibleOimporteNoSujeto`.
  - TicketBAI: `NoSujeta` con causa `OT`.
  - El informe de facturación para la gestoría lleva una columna «No sujeto a IVA».
- **Liquidación:** Informes → Tasa turística (por defecto, el trimestre pasado). Las estancias con llegada en el periodo (el impuesto se devenga al empezar la estancia), con personas, exentas, noches gravadas, estancias (persona × noche), importe y si está facturada. Totales por alojamiento y descarga en CSV.

## Informe de régimen

Informes → **Régimen (comidas)**: cuántos desayunos, comidas y cenas hay que servir cada día, con adultos y niños, y los huéspedes que duermen cada noche. Por defecto, las dos próximas semanas (atajos: hoy, mañana, 7 días, 2 semanas, este mes y el que viene). Pulsando un día se ve qué reservas comen y qué (hasta dos meses de periodo). Se descarga para Excel como el resto.

- **De dónde sale**: el régimen del plan de tarifa (con desayuno, media pensión, pensión completa) para todos los huéspedes de la reserva, y los extras del catálogo marcados como comida (Configuración → Productos → «Es una comida»), si el plan no la incluía ya. Un extra por persona y noche cuenta tantas personas como cubre la cantidad; por noche, todos los huéspedes tantos días como noches pagadas; por unidad, esas raciones el día del cargo. Los cargos anulados y las reservas canceladas o no presentadas no cuentan; las pendientes de pago sí.
- **Qué día cuenta cada comida**: desayuno y comida, el día siguiente a cada noche (de la llegada + 1 a la salida); cena, la noche de cada noche de estancia.
- Al actualizar, los productos de restauración que se llaman «desayuno», «comida» o «cena» se marcan solos.

## Encuesta de ocupación del INE

Informes → Encuesta del INE prepara la Encuesta de Ocupación Hotelera de un alojamiento y un mes, y genera el XML que se sube en IRIA (iria.ine.es) antes del día 5 del mes siguiente. El fichero se valida contra el esquema oficial (`resources/xsd/ine/SchemaHoteles.xsd`) antes de dejar descargarlo.

- **Viajeros, salidas y pernoctaciones** por día y residencia: país (ISO alfa-3) o, si residen en España, provincia o isla en NUTS III (`IneSurvey\Nuts`; la isla sale del código postal). Salen de los huéspedes del check-in. Si faltan hasta completar adultos + niños, toman la residencia del titular, y si no hay ninguno, la provincia del establecimiento (la pantalla avisa de cuántos).
- **Habitaciones** por día: dobles de uso doble o individual (unidades para dos personas) y otras. Las plazas supletorias son lo que pase de las plazas del establecimiento.
- **Precios**: ADR sin IVA (solo alojamiento) y % de habitaciones por tipo de cliente, según el canal. Directa → particulares, web propia → contratación en la web, Booking/Expedia/Airbnb → agencia on-line, reservas de grupo → grupos. Las noches a 0 € no cuentan.
- **Cabecera y personal**: tipo y categoría (los de `Tipo_Categoria.xml` del INE), n.º de registro, dirección, código postal, municipio, teléfono, web, plazas y personal ocupado. Se guardan por alojamiento (`properties.ine_survey`) desde la misma pantalla.
- Cuenta las reservas confirmadas, en casa o terminadas. Avisa de las confirmadas que no hicieron el check-in, por si fueron no shows.
- El envío por el servicio web de IRIA (número de orden y código de control de cada mes) no está hecho: el fichero se sube a mano.

## Cierre de caja (por turno y usuario)

En **Caja** (permiso `folio.manage`) cada usuario lleva su turno de caja en cada alojamiento (`App\Modules\Cash\CashDrawer`):

- **Apertura:** con el fondo inicial del cajón. Se propone lo que se contó al cerrar el último turno del alojamiento. Un usuario solo tiene un turno abierto por alojamiento.
- **Durante el turno:**
  - Cada cobro manual que hace el usuario en ese alojamiento (efectivo, datáfono, transferencia u otro) queda en su turno (`payments.cash_shift_id`), también los de las ventas del TPV. Los cobros online y los del canal no van a ninguna caja.
  - Las **entradas y salidas** de efectivo que no son cobros (a la caja fuerte, pago a un proveedor, cambio) se apuntan con su concepto (`cash_movements`).
- **Cierre:** se cuenta el efectivo por billetes y monedas (o se pone el importe total) y, si se quiere, el total del datáfono para cotejarlo con los cobros con tarjeta.
  - Efectivo esperado = fondo + cobros en efectivo + entradas − salidas.
  - Descuadre = contado − esperado. Se ve en vivo, en verde si cuadra y en rojo si falta, y se puede dejar una nota.
  - Lo cerrado queda fijo: esperado, contado, descuadre, totales por forma de pago y el recuento.
- **Informe Z:** cada turno tiene su informe imprimible, con el resumen, el recuento, los cobros y las entradas y salidas.
- **Quién ve qué:**
  - Cada usuario ve y cierra su propia caja.
  - Con `reports.view` (propietario y gerente) se ven todos los turnos y se puede cerrar el de otro.
- **Ajuste por alojamiento** (permiso `settings`): «Para cobrar en efectivo hay que tener la caja abierta». Por defecto no se exige.

## Roles y permisos

Cada usuario tiene dos ejes independientes: **qué alojamientos ve** (todos o los asignados) y **qué puede hacer** (su rol). Los permisos están en `app/Modules/Access/Roles.php`. Cada uno es un Gate (`can:reservations.manage`) y se aplica en las rutas web y en la API. La interfaz solo oculta lo que el rol no puede hacer: el servidor vuelve a comprobarlo siempre.

| Rol | Puede |
|---|---|
| Propietario | Todo, incluida la configuración. Ve siempre todos los alojamientos |
| Gerente | Recepción, tarifas y facturación completas, también rectificar y anular, e informes. Sin configuración |
| Recepción | Reservas, check-in/out, cargos, cobros y emitir facturas |
| Limpieza | Solo el tablero de limpieza, sin nombres ni datos de huéspedes |
| Contabilidad | Solo facturas: consultar, rectificar y anular |

Usuarios de demo en `olivar`, todos con contraseña `password`:

| Usuario | Rol | Alojamientos |
|---|---|---|
| `recepcion@olivar.test` | Recepción | Todos |
| `propietario@olivar.test` | Propietario | Todos |
| `apartamentos@olivar.test` | Recepción | Solo los apartamentos |
| `limpieza@olivar.test` | Limpieza | Solo la casa rural |
| `contabilidad@olivar.test` | Contabilidad | Todos |

## Doble factor y registro de actividad

**Doble factor (TOTP).** Cada usuario lo activa en «Mi perfil» con cualquier app de autenticación (Google Authenticator, Microsoft Authenticator, 1Password…).
- **Activarlo:** pide la contraseña, muestra un QR y la clave, y se confirma con un código de la app. Entonces se enseñan 8 códigos de recuperación, una sola vez.
- **Al entrar:** tras la contraseña se pide el código de 6 cifras o uno de recuperación. Cada código vale una vez. Con cinco fallos o pasados 10 minutos hay que volver a escribir la contraseña.
- **Equipo de confianza:** la casilla «No volver a pedirlo» guarda una cookie de 30 días. Deja de valer si se desactiva o se vuelve a activar el doble factor.
- **Obligatorio:** en «Configuración → Equipo» el administrador puede exigirlo a cada persona. Hasta activarlo, solo puede entrar a su perfil. Si pierde el móvil y los códigos, el administrador se lo quita desde la misma ficha.
- **API:** `POST /api/auth/token` pide además `code` cuando el usuario lo tiene activado.

El secreto y los códigos de recuperación se guardan cifrados con `APP_KEY`; los códigos, además, como hash.

**Registro de actividad** (`/settings/activity`, solo administradores). Apunta quién hizo qué y cuándo, con la IP y el navegador:
- entradas, salidas, intentos fallidos y cambios del doble factor;
- altas, cambios (antes → después) y borrados de reservas, cobros, cargos, facturas, turnos de caja, clientes, unidades, alojamientos, sociedades y usuarios.

Las contraseñas y los datos cifrados constan como cambiados, sin el valor. Se filtra por usuario, tipo, fechas y texto. El comando `activity:prune` (cada noche a las 3:40) borra lo de más de un año. La regeneración de la demo no deja rastro.

## Aislamiento entre clientes dentro de una celda

Hay cinco barreras independientes, de modo que un solo error no basta para cruzar datos:

| # | Barrera | Dónde |
|---|---|---|
| 1 | Toda consulta Eloquent se filtra por el cliente activo, y sin cliente activo lanza una excepción. Crear, modificar o borrar filas de otro cliente también lanza una excepción. | `app/Tenancy/Concerns/BelongsToTenant.php` |
| 2 | Claves foráneas compuestas `(tenant_id, id)`: la base de datos rechaza que una reserva apunte a una unidad de otro cliente, aunque sea con SQL directo. | migración `create_pms_core_tables` |
| 3 | RLS de PostgreSQL con `FORCE`: sin la variable `app.tenant_id` no se ve ni se escribe ninguna fila. | `app/Tenancy/Database/Rls.php` |
| 4 | Cifrado por cliente: los datos sensibles se cifran con una clave propia de cada cliente, envuelta por una clave maestra (AWS KMS o Vault en producción). Destruir la clave equivale a un borrado criptográfico. | `app/Tenancy/Encryption/` |
| 5 | Caché, ficheros, colas y logs llevan siempre el cliente. | `TenantCache`, `TenantStorage`, `TenancyServiceProvider` |

Las pruebas de `tests/Feature/Tenancy/` comprueban cada barrera con dos clientes reales.

### Reglas para escribir código

- Todo modelo con datos de cliente usa `BelongsToTenant` y su tabla lleva `Rls::column($table)` y `Rls::enable('tabla')`.
- En comandos y procesos sin petición HTTP, ejecuta el código como un cliente concreto con `app(TenantContext::class)->run($tenant, function () { ... })`.
- Dentro de `run()`, llama a `Job::dispatch()` en un bloque `{ }`. No lo devuelvas con `fn () =>`: el trabajo se encolaría ya fuera del cliente. `run()` lo bloquea con una excepción.
- Para caché de datos de cliente, usa `TenantCache`. Para ficheros, `TenantStorage`. Nunca `Cache::` ni `Storage::` directamente.
- `Model::withoutTenancy()` solo para procesos de plataforma auditados.
- Los datos sensibles van con el cast `TenantEncrypted` y en `$hidden`.

## Puesta en marcha (local)

Necesitas PHP 8.2+ con `pdo_pgsql` (en XAMPP, quitar `;` a `extension=pdo_pgsql` en `php.ini`) y PostgreSQL 15+. En este equipo hay PostgreSQL 18 como servicio `postgresql-x64-18`, en el **puerto 5433**. El PostgreSQL 12 antiguo sigue en el 5432 y no se usa.

```powershell
cd C:\Codex\PMS\pms
composer install
copy .env.example .env
php artisan key:generate
# Añade PG_SUPERUSER_PASSWORD=... al .env (contraseña del usuario postgres) y después:
powershell -ExecutionPolicy Bypass -File scripts\pg-setup.ps1
php artisan directory:migrate
php artisan migrate --seed
php artisan serve
```

`scripts/pg-setup.ps1` crea el rol `pms` sin superusuario ni `BYPASSRLS`, para que RLS se aplique de verdad. También crea las bases `pms` (celda), `pms_directory` (directorio), y `pms_test` y `pms_directory_test` (pruebas), y escribe la conexión en `.env`.

Solo se usa PostgreSQL, también en las pruebas: RLS y la restricción de solapes viven en la base de datos.

### Interfaz de recepción

Es Inertia + React + TypeScript, en `resources/js`. Las pantallas parten del prototipo de `../prototipo`.

```powershell
npm install
npm run build          # o "npm run dev" mientras se desarrolla
php artisan serve --port=8000
```

1. Abre `http://localhost:8000/entrar` (el dominio central; en `/` está la portada de ventas). Escribe `olivar` o `hostal-mar`.
2. Te lleva a `http://olivar.localhost:8000/login`. Cada cliente tiene su subdominio, y las cookies de sesión no se comparten entre subdominios.
3. Pantallas:
   - **Hoy**: llegadas, salidas, huéspedes en casa y limpieza.
   - **Planning**: arrastrar para mover reservas, con validación en el servidor y opción de deshacer.
   - **Ficha de reserva**: cargos extra (atajos frecuentes, IVA por categoría y anulación con motivo y autor, nunca borrado), cobro, check-out (exige saldo cero, extras incluidos) y cancelación.
   - **Limpieza**: tablero por unidad (por limpiar → por revisar → limpia).
     - Cada cambio queda en un registro: quién, día y hora. Las salidas que dejan la unidad por limpiar también se apuntan.
     - Cada unidad muestra su último cambio, y abajo está el registro del día, con selector de fecha.
     - El nombre se guarda en el registro, así que se conserva aunque se borre el usuario.
     - **Revisión nocturna** (opcional, por alojamiento, en Configuración → editar alojamiento): cada día a las 4:00 de su zona horaria, las unidades limpias con huésped alojado que no sale ese día pasan a «Por revisar». Las que están por limpiar no se tocan. Lo hace `housekeeping:stayovers`, que el planificador lanza cada hora (necesita `* * * * * php artisan schedule:run` en producción); queda en el registro como «Revisión nocturna (4:00)».
     - **Parte de gobernanta** (`/housekeeping/report`, botón «Parte del día» del tablero): una fila por unidad con:
       - situación (ocupada, reservada, bloqueada por mantenimiento o libre) y su limpieza;
       - personas, entrada (con la franja de llegada del huésped) y salida;
       - hora prevista y observaciones;
       - tareas: toallas, sábanas, limpieza extra, set de baño, grifos y cristales. Al marcar una queda apuntado quién y a qué hora; las tareas no se pueden marcar en días futuros.
       - Se elige el día (se puede preparar el de mañana) y se imprime en A4 apaisado.
       - **Grifos**: si la unidad lleva más días sin alquilarse (desde su última salida o desde que se abrieron los grifos) de los configurados en el alojamiento (7 por defecto; 0 para no avisar), la tarea sale pendiente en rojo.
   - **Check-in**: lectura del documento por OCR, firma y pago. Guarda los documentos cifrados y envía el parte a SES.
   - **OCR de documentos** (check-in en recepción y check-in online): se hace una foto de la parte de atrás del DNI o NIE, o de la página de la foto del pasaporte, y se rellenan nombre, apellidos, tipo y número de documento, soporte, nacionalidad, sexo y fecha de nacimiento.
     - Lee la MRZ (las líneas con «<<<», estándar ICAO 9303) y comprueba sus dígitos de control. Si alguno no cuadra, avisa de que hay que revisar el número y las fechas.
     - En el DNI español la fecha de expedición se calcula a partir de la caducidad y la edad (10, 5 o 2 años de validez): hay que revisarla.
     - El OCR es Tesseract en WebAssembly (tesseract.js) y funciona en el propio navegador: la foto no sale del dispositivo ni se guarda. El motor y el modelo (unos 15 MB, se descargan unos 3 MB la primera vez y quedan en caché) se sirven desde `/ocr`: los copia `scripts/ocr-assets.cjs` al compilar (`npm run build` y `npm run dev`), sin depender de un CDN.
     - El lector de la MRZ está en `resources/js/mrz.ts` y tiene tests (`npm run test:js`).
     - En las cuentas de demostración queda además el botón «Usar un documento de ejemplo».
   - **Check-in online del huésped**: desde la ficha de una reserva confirmada se envía por email (o se copia) un enlace `/checkin/{token}` en el subdominio del alojamiento. El huésped registra documentos, firma y hora de llegada desde el móvil, y recepción recibe los datos ya cargados en el check-in.
     - **Todo antes de llegar:** después de la firma, si el alojamiento tiene extras «en la web» que la reserva aún no lleva, el huésped puede añadirlos (con su importe para esa estancia); se cargan en la ficha al enviar. Al terminar ve lo pendiente (estancia, tasa turística y extras) y, si la sociedad tiene cuenta de cobro activa, lo paga con tarjeta (`POST /checkin/{token}/pay` crea un enlace de pago por el saldo y lleva a él). Si no, se le indica que pagará en recepción.

Seguridad del enlace de check-in online:
- Token aleatorio de 48 caracteres; en la base de datos solo se guarda su SHA-256.
- Solo funciona en el subdominio de su alojamiento.
- Caduca con la salida o la cancelación, y generar uno nuevo anula el anterior.
- Se puede enviar una sola vez, con límite de 30 peticiones por minuto.
- La página nunca muestra datos personales guardados: solo el nombre de pila, las fechas y la unidad.

En local, `CENTRAL_DOMAIN=localhost`: los navegadores resuelven `*.localhost` sin tocar el fichero hosts. Además, `QUEUE_CONNECTION=sync` hace que el parte a SES se envíe al momento. En producción se usa `database` o `redis` con un worker (`php artisan queue:work`).

El seeder crea la celda `cell-local-1` y tres clientes (los espacios demo de `DemoSpaces`):

| Cliente | Cabecera | Usuarios (contraseña `password`) |
|---|---|---|
| Grupo El Olivar: 2 sociedades, casa rural y apartamentos | `X-Tenant: olivar` | `recepcion@olivar.test` (recepción, ve todo) · `propietario@olivar.test` · `apartamentos@olivar.test` (solo Apartamentos El Pajar) |
| Hotel Mirador: 6 plantas × 12 habitaciones (101…612) | `X-Tenant: hotel` | `recepcion@hotel.test` · `gerente@hotel.test` · `pisos@hotel.test` (limpieza) · `contabilidad@hotel.test` · `propietario@hotel.test` |
| Hostal Brisa del Mar | `X-Tenant: hostal-mar` | `recepcion@hostal-mar.test` · `propietario@hostal-mar.test` |

Ejemplo de uso de la API:

```powershell
$t = (Invoke-RestMethod -Method Post http://127.0.0.1:8000/api/auth/token -Headers @{ 'X-Tenant'='olivar' } -Body @{ email='recepcion@olivar.test'; password='password' }).token
Invoke-RestMethod http://127.0.0.1:8000/api/planning -Headers @{ 'X-Tenant'='olivar'; Authorization="Bearer $t" }
```

En producción el cliente se identifica por subdominio: `olivar.{CENTRAL_DOMAIN}`.

## API

| Método | Ruta | Descripción |
|---|---|---|
| POST | `/api/auth/token` | Token de acceso (Sanctum); con doble factor, también `code` |
| GET | `/api/me` | Usuario actual |
| GET | `/api/planning?from=YYYY-MM-DD&days=21` | Unidades y reservas del rango |
| POST | `/api/reservations` | Alta, con comprobación de solapes y capacidad |
| GET | `/api/reservations/{id}` | Detalle |
| PATCH | `/api/reservations/{id}/move` | Mover fechas o unidad (planning) |
| GET | `/directory/resolve/{slug}` | En qué celda vive un cliente |
| POST | `/internal/tenants` | Alta de cliente en la celda (solo directorio) |
| GET | `/internal/tenants/{id}` | Si el cliente está en la celda y en qué estado (solo directorio) |
| PUT | `/internal/tenants/{id}/status` | Activar, suspender o bloquear para traslado (solo directorio) |

## Comandos

```powershell
php artisan cell:register cell-eu-2 https://cell-eu-2.pms.example --region=eu-west --capacity=200
php artisan cell:register cell-cadena-x https://cadena-x.pms.example --dedicated
php artisan tenant:create "Hotel Ejemplo" --slug=hotel-ejemplo
php artisan tenant:create "Cadena X" --cell=cell-cadena-x
php artisan tenancy:rewrap-keys     # vuelve a envolver las claves de cliente (rotación, paso a KMS)
php artisan tenant:export hotel-ejemplo   # traslado entre celdas: export, import, move, purge
php artisan demo:reset              # regenera las cuentas demo con las fechas de hoy
php artisan demo:reset olivar
php artisan housekeeping:stayovers --now  # revisión nocturna ya, sin esperar a las 4:00
php artisan channex:sync            # envía a Channex lo cambiado y recoge reservas (--all: todo el horizonte)
php artisan guest-emails:send       # emails y WhatsApp automáticos al huésped que tocan ahora
php artisan booking:expire          # cancela las reservas web no pagadas a tiempo
php artisan customers:link          # crea las fichas de cliente de las reservas que aún no tienen
php artisan activity:prune          # borra del registro de actividad lo de más de un año
```

### Cuentas de demostración

Las cuentas de `DEMO_TENANTS` (por defecto `olivar`, `hotel` y `hostal-mar`) se pueden regenerar con las fechas de hoy. En ellas, el propietario tiene en Configuración el apartado **Demo** con dos botones: **Demo apartamentos** (`olivar`, casa rural y apartamentos) y **Demo hotel** (`hotel`, el Hotel Mirador: 6 plantas con 12 habitaciones cada una, numeradas planta + habitación, de la 101 a la 612). Cada botón regenera ese espacio; si no es la cuenta en la que se está, la crea si aún no existe y abre su pantalla de acceso (`recepcion@hotel.test` / `password`). Los espacios de cada botón se cambian con `DEMO_APARTMENTS` y `DEMO_HOTEL`. También existe el comando `demo:reset`.

- **Qué borra:** la operativa de esa cuenta: reservas, grupos, huéspedes, cargos, cobros, facturas, caja, parte de limpieza, encuestas, mensajes y emails enviados.
- **Qué crea:** el escenario de nuevo, para que cada pantalla tenga contenido (`DemoScenario` y `DemoExtras`):
  - Reservas en todos los estados: en curso, llegadas de hoy (una con el check-in online hecho), salidas de hoy (una ya hecha), terminadas, una web pendiente de pago, una cancelada y un no presentado, y las de las próximas tres semanas.
  - Huéspedes registrados con documento en las estancias en curso y terminadas, y consumos (desayuno, minibar, parking) en las fichas.
  - Facturas de las estancias terminadas con su fecha de salida (simplificadas, alguna completa a empresa) y una rectificativa, con la cadena Verifactu íntegra.
  - Dos grupos (una boda y un viaje de empresa) con la mitad pagada por transferencia.
  - Una fianza retenida y un enlace de pago de señal pendiente.
  - El turno de caja de ayer cerrado con un pequeño descuadre y uno abierto hoy.
  - Parte de limpieza: unidades por limpiar y por revisar, tareas y notas.
  - Encuestas contestadas (alguna con nota baja), registro de emails a huéspedes (con un fallo), club de fidelización, tasa turística e INE.
  - Fotos de ejemplo en las unidades sin fotos y en los productos destacados.
  - Temporadas y tarifas de ejemplo en los alojamientos que no tienen (`DemoPricing`), copiadas de las de «Apartamentos El Pajar»: alta (Navidad, Semana Santa y verano), media y baja (otoño) para los próximos 13 meses, precio por tipología y temporada, recargo y comisión por canal, limpieza de 10 € por estancia y mínimo de 4 noches en agosto.
  - Un usuario de cada perfil que falte en el equipo (gerente, recepción, limpieza, contabilidad), con contraseña `password`.
- **Qué conserva:** sociedades, alojamientos, tipologías, unidades, equipo, cuentas de cobro y las temporadas y tarifas ya configuradas.
- **Cambiar de usuario:** en una cuenta demo, la caja «Cuenta de demostración» de la barra lateral lleva el enlace al apartado Demo de Configuración (solo el propietario) y el desplegable «Ver la aplicación como». Sirve para entrar como cualquiera del equipo sin cerrar sesión y ver qué hace cada perfil. Lo ve todo el equipo (para poder volver), lleva a la pantalla de inicio de ese perfil y queda en el registro de actividad como «Cambió de usuario en la demo». Fuera de las cuentas demo, la ruta (`POST /demo/user`) da 404.
- **Dónde funciona:** solo con `DEMO_RESET` activo, que por defecto lo está únicamente en `APP_ENV=local`. Nunca toca una cuenta que no esté en la lista.

## Idiomas (español e inglés)

Los textos se escriben en español en el código, y esa frase es la clave de traducción. `lang/en.json` da el inglés y lo comparten el servidor (`__()`) y React:
- En PHP: `__('Reserva :code cancelada.', ['code' => $r->code])`.
- En React: `t('Reserva :code cancelada.', { code })` y `tn(n, ':n noche', ':n noches')`.
- Los mapas de etiquetas que se definen al cargar un módulo (estados, canales, menú) van envueltos en `lazy({...})`, que traduce cada etiqueta al leerla.

Qué idioma se usa:
- Con sesión iniciada, el que el usuario elige en «Mi perfil» (`/profile`, enlace con su nombre al pie de la barra lateral). Se guarda en su cuenta (`users.locale`) y se aplica al entrar, en cualquier dispositivo. El administrador también puede fijarlo al dar de alta o editar a alguien en «Equipo»; si lo deja en «El de su navegador», se usa el del navegador. En el perfil cada uno cambia además su nombre y su contraseña (pidiendo la actual).
- En las páginas públicas (acceso, check-in online, pago), el del navegador. El huésped puede cambiarlo con el selector, que añade `?lang=` a la URL y lo recuerda en la sesión.
- Si no hay nada de lo anterior, español.

Otros detalles:
- Los emails al huésped salen en el idioma de quien los envía. La página del enlace se abre en el idioma del navegador del huésped.
- Fechas e importes se formatean según el idioma (`1.234,50 €` / `€1,234.50`); en PHP se usa `App\Support\Money::format`.
- La validación tiene mensajes en español en `lang/es/validation.php`. En inglés se usan los del framework, con los nombres de los campos de `lang/en/validation.php`.
- No se traducen los datos que introduce el cliente (nombres de tipologías, alojamientos…). La factura imprimible sale en el idioma de quien la abre; los datos fiscales y la numeración son los mismos.

Para comprobar que no falta ninguna traducción (sale con error si falta alguna):

```bash
npm run i18n:check
```

## Pruebas

```powershell
php artisan test   # PostgreSQL: bases pms_test (celda) y pms_directory_test (directorio)
```

Cada prueba corre dentro de una transacción en las dos bases, que se deshace al terminar. Las pruebas de RLS (`PostgresRlsTest`) necesitan un rol que no sea superusuario; si no, se marcan como omitidas.

Un apunte para pruebas con PostgreSQL: un error SQL esperado deja abortada la transacción de la prueba. Envuelve la operación en `DB::transaction(...)` (punto de guardado). Y como RLS filtra también el SQL directo, las consultas con `DB::table()` van dentro de `TenantContext::run()`.

## Requisitos de producción

- PostgreSQL 15+ con la extensión `btree_gist`, que impide reservas solapadas en la propia base de datos.
- La app conecta con un rol sin `SUPERUSER` ni `BYPASSRLS`. Las migraciones usan otro rol.
- PgBouncer en modo `session`. En modo `transaction` la variable `app.tenant_id` se mezclaría entre peticiones.
- Claves de cliente envueltas por un KMS (`TENANT_KEY_WRAPPER=aws` o `vault`) o, como mínimo, una `TENANT_MASTER_KEY` propia. Ver «Claves de cliente y KMS».
- Cada celda tiene su propio Redis, su cola y su almacenamiento de ficheros.

### Claves de cliente y KMS

Cada cliente tiene su clave de datos (AES-256-GCM), guardada envuelta en `tenants.wrapped_key`. Quién la envuelve lo decide `TENANT_KEY_WRAPPER`:

| Valor | Clave maestra | Configuración |
|---|---|---|
| `local` | En el entorno: `TENANT_MASTER_KEY` (en desarrollo, `APP_KEY`) | `TENANT_MASTER_KEY_PREVIOUS` para rotarla |
| `aws` | AWS KMS: no sale de AWS y cada uso queda en CloudTrail | `TENANT_KMS_AWS_REGION`, `TENANT_KMS_AWS_KEY_ID` (ARN o alias de una clave simétrica), `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` y, si hay, `AWS_SESSION_TOKEN`. `TENANT_KMS_AWS_ENDPOINT` para FIPS, VPC o LocalStack |
| `vault` | HashiCorp Vault u OpenBao, motor Transit: en cualquier nube o en servidores propios | `TENANT_KMS_VAULT_ADDR`, `TENANT_KMS_VAULT_TOKEN`, `TENANT_KMS_VAULT_KEY` (por defecto `kaku-tenants`), `TENANT_KMS_VAULT_MOUNT` y `TENANT_KMS_VAULT_NAMESPACE` |

- **AWS KMS** se llama por su API JSON con firma Signature Version 4, sin el SDK. La firma está comprobada con el ejemplo de la documentación de AWS. Cada clave va con el contexto de cifrado `{"kaku_tenant": id}`, así que solo se abre pidiéndola para ese cliente. Al rol le bastan `kms:Encrypt` y `kms:Decrypt` sobre esa clave. Las credenciales por metadatos de instancia (roles de EC2 o ECS) aún no se leen: hay que pasarlas por el entorno.
- **Vault:** el token necesita `update` en `transit/encrypt/<clave>` y `transit/decrypt/<clave>`.
- La clave envuelta lleva delante el servicio (`kms:aws:…`, `kms:vault:…`). Las que siguen envueltas con la clave local se abren con ella mientras exista `TENANT_MASTER_KEY` (o `APP_KEY` fuera de producción), así que el cambio no corta el servicio.
- Las claves desenvueltas solo viven en memoria, una llamada al KMS por cliente y proceso.
- **`php artisan tenancy:rewrap-keys`** vuelve a envolver todas las claves con lo configurado ahora. Los datos no se tocan porque la clave de datos es la misma. Sirve para pasar de `local` a un KMS, rotar `TENANT_MASTER_KEY` (la vieja va a `TENANT_MASTER_KEY_PREVIOUS`) o pasar a la versión nueva de la clave en Vault. `--check` solo comprueba que todas se abren, y `--tenant=slug` actúa sobre un cliente.

### Trasladar un cliente a otra celda

Para vaciar una celda, pasar un cliente que crece a una dedicada o cambiarlo de región. Las dos celdas tienen que estar en la misma versión (se comprueba la última migración).

```powershell
# 1. Celda de origen: bloquea al cliente (página «Estamos trasladando tu cuenta», 503) y lo exporta cifrado
php artisan tenant:export hotel-ejemplo            # da el fichero y una clave de traslado de un solo uso
# 2. Celda de destino: importa (el cliente queda bloqueado allí también)
php artisan tenant:import hotel-ejemplo-20270122-101500.kaku --key=...
# 3. Directorio: comprueba que el destino lo tiene, lo activa allí y cambia la ruta
php artisan tenant:move hotel-ejemplo cell-eu-2
# 4. Celda de origen, tras comprobar que funciona: borra la copia vieja y destruye su clave
php artisan tenant:purge hotel-ejemplo
```

- **El fichero** lleva todas las filas del cliente (las tablas con `tenant_id`), los tokens de API de sus usuarios y sus ficheros (`tenants/{id}/`). Va cifrado con AES-256-GCM, línea a línea, con la clave de traslado, que no va en el fichero: pásala por otro canal. Cada registro lleva su número y el último los cuenta, así que un fichero truncado, desordenado o manipulado no se importa.
- **Cifrado:** viaja también la clave de datos del cliente, así que lo cifrado con ella (documentos, contraseñas de correo, certificados) se copia tal cual. En destino se envuelve con su clave maestra o su KMS. Lo cifrado con `APP_KEY` (el doble factor) viaja descifrado dentro del fichero y se cifra con la `APP_KEY` de destino.
- **Importación:** se hace en una sola transacción. Si algo falla, no queda nada. El orden de las tablas sale de las claves foráneas obligatorias. Las opcionales (reserva y factura, rectificativas) se rellenan al final. Los usuarios reciben ids nuevos y se traducen todas sus referencias (`TenantSchema::USER_COLUMNS`). Si una migración añade otra columna con ids de usuario, el traslado se niega hasta declararla, y un test lo vigila. Al final se comparan las filas importadas con las del fichero.
- **Lo que no viaja:** las sesiones (hay que volver a entrar) y la caché. El directorio no cambia: facturación, cuentas de Stripe Connect y Channex siguen con el cliente y los webhooks van a la celda nueva en cuanto cambia la ruta.
- **`tenant:export --cancel`** anula un traslado empezado y desbloquea al cliente en origen. `tenant:purge` se niega si el directorio aún dirige el cliente a esa celda.
- **API interna:** `GET /internal/tenants/{id}` (si está en la celda y en qué estado) y `PUT /internal/tenants/{id}/status`, que ahora también admite `moving`.

## Integración continua y pre-producción

GitHub Actions (`.github/workflows/ci.yml`) pasa en cada push y pull request la suite en PostgreSQL (con RLS), los tipos de TypeScript, el build y las traducciones. Los push a la rama `pre` además despliegan en el entorno de demostración, si todo pasa y existe el secreto `DEPLOY_HOOK_URL`.

**Con Docker:** `docker-compose.pre.yml` levanta PostgreSQL, la web (FrankenPHP con HTTPS automático por subdominio), la cola y el planificador. Guía en [deploy/docker/README.md](deploy/docker/README.md). En cada push, GitHub Actions construye la imagen y comprueba que arranca, migra y crea las cuentas demo.

Montaje del servidor, `.env` (plantilla en `.env.pre.example`), cola, cron y dominio comodín: [deploy/README.md](deploy/README.md). El script de despliegue es `deploy/deploy.sh` (`--primera-vez` crea además los datos base y las cuentas demo).

## Portada de ventas (dominio central)

En `/` del dominio central está la portada que explica Kaku a quien todavía no es cliente. La entrada de los clientes («Entra en tu recepción») pasa a `/sign-in`, y ahí se redirige quien abre un subdominio sin cliente.

- **Contenido:** solo funciones que existen en el producto, sin cifras de clientes inventadas. El planning de ejemplo es HTML (no capturas que caduquen). Español e inglés, modo claro y oscuro, adaptada al móvil.
- **Secciones:** portada, garantías, para quién, qué es, funciones (pestañas), cómo funciona, calculadora de comisiones de las OTAs, normativa (Verifactu, TicketBAI, SES.Hospedajes), precios, preguntas frecuentes y petición de demo.
- **Precios y calculadora:** salen de la tarifa vigente (`PriceList::current()`), la misma con la que se cobra.
- **Petición de demo:** `POST /demo` (5 por minuto) envía un email a `SALES_EMAIL` (si está vacío, a `MAIL_FROM_ADDRESS`), con «responder» al interesado. Pide permiso explícito para contestar y lleva un campo trampa contra robots. Bajo el formulario va la información básica de protección de datos (responsable, finalidad, derechos y enlace a la política).

### Aviso legal y privacidad

`/legal-notice` (LSSI-CE, art. 10) y `/privacy` (RGPD, art. 13, con la tabla de cookies técnicas) se enlazan desde el pie de la web pública.

- **Datos del titular:** `LEGAL_NAME`, `LEGAL_TAX_ID`, `LEGAL_ADDRESS`, `LEGAL_EMAIL` y, opcional, `LEGAL_REGISTRY` (`config/legal.php`). Lo que quede vacío se toma de la sociedad emisora de la cuenta de la plataforma. Los valores de relleno de la demo («PENDIENTE…», `B00000000`) cuentan como vacíos.
- **Si falta algún dato** obligatorio, las dos páginas lo avisan arriba en amarillo. Hay que completarlo antes de publicar la web.
- **Al cambiar los textos**, actualiza `legal.updated_at`. El plazo de conservación de las peticiones de demo es `legal.lead_retention_months` (12 meses).
- **Los textos son una plantilla razonable, no asesoría jurídica:** que los revise un abogado antes de publicar.

## Suscripción (lo que paga cada cliente por el PMS)

Se factura **por alojamiento**: cada alojamiento de un cliente tiene su tarifa, su foto de uso mensual, su cobro y su factura. La cuota de cada uno es un fijo más un precio por unidad (habitación, apartamento, cama o parcela) en **tramos graduados**. Las tarifas se gestionan en **Plataforma → Tarifas** (ver más abajo) y se guardan en el directorio (tabla `price_lists`); `config/billing.php` solo es la carga inicial. La lógica está en `app/Modules/Billing/PriceList.php`.

**Tarifa vigente: `2026-12-v2`.** Todos los precios son sin IVA.

| Concepto | Precio |
|---|---|
| Fijo por alojamiento | 99 €/mes |
| 1.ª habitación | 7,50 € |
| De la 2.ª a la 59.ª | ~0,06 € menos cada una (3,50 € en 59 pasos: 7,44 · 7,38 · … · 4,12) |
| Desde la 60.ª | 4,00 € (suelo) |

- El escalado es lineal y va habitación a habitación. Se define con `linear` (`first`, `last`, `until_unit`), y `PriceList::linearTiers()` genera un precio por habitación.
- Crecer nunca abarata la factura total, pero sí baja el precio medio por habitación.

| Habitaciones | Al mes | Por habitación |
|---|---|---|
| 10 | 171,32 € | 17,13 € |
| 30 | 298,19 € | 9,94 € |
| 60 | 444,00 € | 7,40 € |
| 100 | 604,00 € | 6,04 € |
| 200 | 1.004,00 € | 5,02 € |

- La tarifa anterior (`2026-12`: 19 € fijos y tramos de 6 € a 4 €) se conserva como histórico.

### Sección Plataforma (la cuenta de Kaku)

Los administradores de la cuenta `plataforma` tienen en la barra lateral **Plataforma** (gate `platform`; nadie más la ve, y solo en la celda que sirve el directorio):

- **Resumen:** ingreso mensual recurrente (lo que pagan al mes los clientes activos según su última foto de uso, sin IVA), clientes activos y suspendidos, unidades facturadas y cobros fallidos o pendientes.
- **Clientes:** lista con tarifa, unidades, cuota, estado de pago y último cobro, con filtros «Requieren atención» y «Suspendidos».
- **Ficha de cliente:**
  - Datos de facturación, uso actual y cobros con enlace a su factura.
  - Cambiar su **tarifa por defecto** o ciclo de pago: la de sus alojamientos sin tarifa propia (se aplica desde la próxima foto mensual).
  - **Alojamientos:** la lista de los del cliente, con sus unidades, su tarifa y su cuota mensual.
    - Desde aquí se **dan de alta**: nombre, tipo, localidad, la sociedad que factura (una suya o una nueva con nombre y NIF) y la tarifa. Después, el cliente añade sus habitaciones o apartamentos en Configuración.
    - A cada uno se le **asigna su tarifa** y su forma de pago. Si se deja vacía, usa la por defecto del cliente.
    - Solo para clientes de esta celda; los de otras se gestionan desde la suya.
    - El cliente puede seguir creando alojamientos en Configuración, y estos usan su tarifa por defecto hasta que se les asigne otra.
  - Reintentar un cobro pendiente o fallido.
  - Suspender o reactivar la cuenta. Suspendida, nadie entra (página «Cuenta suspendida») y no se factura; sus datos se conservan. La celda se entera en proceso o por `PUT /internal/tenants/{id}/status`.
- **Alta de clientes:** nombre, subdominio y propietario. Se crea su cuenta con la tarifa vigente y se enseña una vez la contraseña inicial.
- **Tarifas:**
  - Se crean con escalado lineal o por tramos y se validan (tramos crecientes, precio que no sube, nunca bajo el suelo).
  - Se hace vigente una; los clientes actuales conservan la suya.
  - Solo se puede borrar una tarifa que no sea la vigente y que ningún cliente tenga ni haya tenido.
  - Una tarifa no se edita: para cambiar precios se crea otra.
- Los tramos clásicos (`tiers`) siguen siendo válidos en otras tarifas.
- **Suelo garantizado:** la tarifa no carga si un tramo baja del suelo, si un precio sube con el volumen o si el último tramo tiene límite. Una prueba recorre de 1 a 1.000 unidades.
- **Tarifas versionadas:** cada cliente guarda en el directorio la versión con la que contrató, y se le respeta. Para cambiar precios se añade una versión nueva y se marca como `current`.
- **Pago anual:** 15 % de descuento.
- **Medición:** `php artisan billing:snapshot [--period=AAAA-MM]` guarda en el directorio (`usage_snapshots`) una foto del mes por cada alojamiento de cada cliente de la celda: sus unidades, su tarifa y su cuota.
  - Es idempotente.
  - Si un alojamiento se borra antes de cobrarse, su foto desaparece.
  - Un cliente con problemas no bloquea a los demás.
- **Una factura por alojamiento:** `billing:charge` emite una factura legal por alojamiento y mes, con su nombre en el concepto, y la cobra con Stripe aparte.
  - Clave de idempotencia por alojamiento; el índice único es `tenant_id + period + property_id`.
  - Las fotos y cobros de antes de este cambio (de todo el cliente) se quedan sin alojamiento y aparecen como «Todos».
- **Pantallas:** el propietario ve en Configuración → Suscripción la cuota de cada alojamiento con su desglose, el total y un simulador. La web pública de precios es la sección «Precios» de la portada del dominio central (`/#precios`, con calculadora, tabla y ejemplos); la antigua `/prices` redirige allí.
- **Cobro y factura:** con Stripe (más abajo) y factura legal con Verifactu.

### Cobro con Stripe

La tarifa la calcula el PMS y Stripe solo cobra. Cada mes se crea en Stripe una factura con las líneas del cliente de la factura legal (cuota fija, escalado de habitaciones y la cuota de IVA como línea) y se cobra automáticamente a su tarjeta o domiciliación SEPA.

- **Método de pago:** el propietario lo añade en Configuración → Suscripción. Se usa Stripe Checkout en modo `setup`, con tarjeta o SEPA. «Recibos y datos de pago» abre el portal de cliente de Stripe.
- **Cobro mensual:** `php artisan billing:charge [--period=AAAA-MM]` cobra a partir de la foto de uso (`billing:snapshot`). El planificador lo lanza el día 1 de cada mes y reintenta el día 8 (`routes/console.php`).
- **Garantías:**
  - Un único cobro por cliente y mes: índice único, más claves de idempotencia en cada llamada a Stripe.
  - Un cobro fallido se reintenta sobre la **misma** factura de Stripe, también al cambiar de tarjeta.
  - Un evento atrasado no deshace un pago.
- **Webhook:** `POST /directory/webhooks/stripe`.
  - Solo acepta eventos firmados con `STRIPE_WEBHOOK_SECRET` y procesa cada evento una sola vez (tabla `stripe_events`).
  - Eventos que hay que activar en Stripe: `checkout.session.completed`, `invoice.paid`, `invoice.payment_failed`, `invoice.voided`.
- **Impagos** (`App\Modules\Billing\BillingStanding`):
  - Al fallar un cobro, el cliente pasa a `past_due` y se guarda desde cuándo (`past_due_since`, el primer fallo aunque fallen más cuotas).
  - **Mes de gracia:** todo funciona, con un aviso en todas las pantallas y para todo el equipo con la fecha límite. El propietario tiene el enlace para cambiar el método de pago; el resto, el aviso de que se lo digan.
  - **Pasado el mes:** no se pueden crear reservas nuevas ni moverlas (fechas o unidad), ni desde recepción, ni el planning, ni la API (402, `code: subscription_blocked`), ni grupos, ni la web propia. Tampoco tecleando a mano una reserva «de Booking». Llegadas, salidas, cobros y facturas siguen funcionando.
  - **Canales:** también pasado el mes, la venta se cierra en las OTA: a Channex se le manda disponibilidad 0 en todo el horizonte (`channel_connections.closed_for_billing`, lo revisa `channex:sync` cada minuto). Al pagar se reabre y se reenvía la disponibilidad real. Las reservas que aun así lleguen del canal (hechas justo antes del cierre) sí entran: el huésped ya las tiene confirmadas.
  - Se levanta solo en cuanto se paga lo pendiente. En Plataforma, la ficha del cliente muestra desde cuándo no paga y si está bloqueado.
- **Sin `STRIPE_SECRET`:** modo simulado. El método de pago se guarda como «Visa ···4242 (simulada)» y los cobros se dan por pagados. Si el email de facturación contiene «fallo», el cobro falla, para probar los impagos.

**Para usar Stripe de verdad, en modo pruebas:**
1. Pon `STRIPE_SECRET=sk_test_…` en `.env`.
2. Escucha los webhooks con `stripe listen --forward-to localhost:8000/directory/webhooks/stripe`.
3. Copia el `whsec_…` que te da en `STRIPE_WEBHOOK_SECRET`.
4. Activa el portal de cliente en el panel de Stripe.

### Factura legal de la suscripción (Verifactu)

La empresa del PMS factura a sus clientes con el mismo módulo Verifactu: numeración, huella encadenada, QR, inmutabilidad y rectificativas.

- **La empresa emisora** se da de alta como un cliente más, `plataforma` (configurable con `PLATFORM_TENANT`), con su sociedad fiscal: `php artisan platform:setup "Razón social SL" B12345678 --address=… --city=…`. Su personal entra en `plataforma.dominio` y gestiona esas facturas en «Facturas». La plataforma no se cobra a sí misma.
- **Orden:** primero se emite la factura legal (también sin método de pago, porque el servicio ya se prestó) y después Stripe cobra **exactamente** sus importes. El IVA va como línea propia con la cuota de la factura, sin `TaxRate` de Stripe, para que no haya ni un céntimo de diferencia. La factura de Stripe es solo el recibo de cobro.
- **Datos del cliente:**
  - Los rellena el propietario en Suscripción. Si no, se toman de su primera sociedad.
  - Con NIF se emite factura completa (F1).
  - Sin NIF solo se emite simplificada (F2) hasta 400 €, el límite para servicios. Por encima no se factura ni se cobra hasta tener los datos.
- **El cliente** ve e imprime sus facturas desde Suscripción, en solo lectura y sin los registros internos. Nadie más puede verlas.
- **Rectificativas:** niegan la base y la cuota exactas de la original, sin recalcular. Esto aplica a cualquier factura.
- **Demo:** el emisor tiene datos provisionales («PENDIENTE - Kaku SL», B00000000). Usuario: `admin@plataforma.test` / `password`.

**Pendiente:**
- El pago anual.

## Cobros a huéspedes (tarjeta)

Cada sociedad fiscal cobra en **su propia cuenta**. El dinero de los huéspedes va directo al banco del hotel y el PMS no se queda ninguna comisión. El propietario lo configura en *Configuración → Cobros a huéspedes*, eligiendo una pasarela por sociedad:

- **Stripe Connect (Standard):** el hotel conecta su cuenta de Stripe, o la crea, con el alta guiada de Stripe. Los cobros son *direct charges* en su cuenta, sin `application_fee`, y Stripe le cobra a él sus comisiones.
- **Redsys:** el TPV virtual que da el banco. El hotel introduce su FUC, su terminal y su clave SHA-256. La clave se guarda cifrada con la clave de su cuenta en el PMS.
- **Cuenta propia por alojamiento:** cualquier alojamiento puede tener su propia cuenta (Stripe o Redsys), por ejemplo un TPV distinto para cada establecimiento de la misma sociedad.
  - Si la tiene, se cobra en ella; si no, en la cuenta general de su sociedad.
  - «Usar la de la sociedad» la desactiva y vuelve a la general.
  - Base de datos: hay una cuenta general por sociedad (`property_id` nulo) y como mucho una propia por alojamiento, con índices únicos parciales.

Desde la ficha de la reserva, recepción genera un **enlace de pago**, lo envía por email o lo abre en el mismo mostrador («Cobrar aquí»):

- **Cobro:** como mucho, lo que queda pendiente de la ficha. Al confirmarse, sube lo pagado de la reserva.
- **Fianza (preautorización):** retiene el importe sin cobrarlo. Después se cobra (total o parcial) o se libera.
- **Devolución:** total o parcial. Requiere el permiso `payments.refund` (propietario y gerente).

**Seguridad.** El enlace caduca a los 7 días y solo se guarda su hash. El huésped paga en la página de la pasarela, con 3D Secure, y el PMS nunca ve la tarjeta. Un pago solo se da por bueno así:

- En Redsys, por la notificación firmada (HMAC-SHA256) o por la vuelta firmada, comprobando pedido e importe.
- En Stripe, consultando la sesión a Stripe o por su webhook firmado.

La confirmación es idempotente: un pago nunca suma dos veces a la ficha.

**Tarjeta guardada** (cargos de la estancia sin el huésped delante: minibar, daños, cargos tras la salida):

- Al crear el enlace, recepción marca «Guardar la tarjeta para cargos posteriores». La página de pago se lo dice al huésped antes de pagar, y él paga con 3D Secure como siempre.
- La tarjeta la guarda la pasarela, en la cuenta del hotel. En Stripe, Checkout con `customer_creation` y `setup_future_usage=off_session` (cliente y método de pago). En Redsys, token COF: `DS_MERCHANT_IDENTIFIER=REQUIRED`, `COF_INI=S`, `COF_TYPE=C`. El PMS solo guarda esa referencia, cifrada con la clave del cliente (`saved_cards.secret`), y la marca, los cuatro últimos dígitos y la caducidad.
- **Cobrar con esta tarjeta**, desde la ficha (permiso `folio.manage`). En Stripe, `PaymentIntent` con `off_session`. En Redsys, REST con el token, `COF_TXNID` de la operación inicial, `EXCEP_SCA=MIT` y `DIRECTPAYMENT=true`.
  - Como mucho, lo pendiente de la ficha, y hasta 60 días después de la salida.
  - Se suma a lo pagado y el huésped recibe un email con el cargo.
  - Si el banco lo rechaza o pide autenticación, queda como cobro rechazado con su motivo. Entonces hay que enviarle un enlace de pago.
  - Se devuelve como cualquier otro cobro.
- **Borrar** la tarjeta elimina su referencia: ya no se puede cobrar con ella.

**Configuración:**

- `STRIPE_SECRET`: la misma clave de plataforma que usa la suscripción. Sin ella, Stripe Connect funciona en modo simulado: el alta es inmediata y hay una página de pago de prueba.
- `STRIPE_CONNECT_WEBHOOK_SECRET`: el secreto del endpoint **Connect** en Stripe, que debe apuntar a `https://<directorio>/directory/webhooks/stripe-connect` con los eventos `checkout.session.completed`, `checkout.session.async_payment_succeeded` y `account.updated`. El directorio enruta cada evento a la celda del cliente por la cuenta conectada (`connected_accounts`).
- **Redsys en pruebas:** el botón «Usar datos de prueba de Redsys» rellena las credenciales públicas del entorno `sis-t` (FUC 999008881, terminal 1). La tarjeta de prueba es 4548 8100 0000 0003, con caducidad 12/49 y CVV 123. En local, la notificación servidor a servidor no llega a `localhost`, pero la vuelta del navegador (URLOK) trae los parámetros firmados y confirma el pago igualmente.
- **Redsys en producción:** las URL de notificación deben ser públicas y con HTTPS. Pon el entorno de la cuenta en «Real».

## Facturación con Verifactu

Se factura desde la ficha de la reserva: una factura simplificada (F2, hasta 3.000 € en hostelería) o completa (F1, con nombre y NIF del cliente). Entran el alojamiento al 10 % y los extras con su tipo de IVA.

- **Numeración:** por sociedad, serie y año (`S2026-000001`, `F2026-…`, `R2026-…`), correlativa y sin huecos. Se asigna con la serie bloqueada.
- **Serie por alojamiento:** con un prefijo de facturas en la ficha del alojamiento (`OLI`), sus facturas llevan su propia serie (`OLI-S2026-000001`, `OLI-R2026-…`). La **cadena Verifactu sigue siendo una por sociedad (NIF)**, como exige la AEAT: las series son de cada alojamiento, pero las huellas se encadenan por NIF.
- **Registros Verifactu:** cada factura genera un registro de alta (o de anulación). Cada registro lleva la huella SHA-256 encadenada con el anterior **de la misma sociedad**. La huella está verificada con los ejemplos oficiales de la AEAT (`tests/Unit/VerifactuHasherTest.php`). Se guardan la cadena exacta de entrada y el XML del registro.
- **Inmutabilidad:** facturas, líneas y registros no se modifican ni se borran. Para devolver o corregir importes se emite una rectificativa por diferencias (R4/R5), y una factura emitida por error se anula con un registro de anulación. Una vez facturada la reserva, la ficha queda cerrada.
- **Rectificativas totales y parciales:** «Rectificar» en la factura. *Total*: abona todo lo que queda, la original pasa a «rectificada» y lo que cubría vuelve a estar pendiente de facturar. *Parcial*: se indica el importe a devolver en cada línea (un descuento posterior, un consumo mal cobrado); la original sigue vigente por el resto y la reserva sigue facturada. Cada línea de la rectificativa apunta a la línea que corrige (`invoice_lines.rectifies_line_id`), así se sabe cuánto queda de cada una; no se puede devolver más de lo que queda, y cuando se abona el resto de una línea la base y la cuota son exactamente las que quedaban. Si una parcial deja la factura a cero, la original pasa a «rectificada». En la factura se ven sus rectificativas («Rectificada por»).
- **Venta sin reserva (TPV):** en «Facturas → Nueva factura», para el bar, la tienda o un servicio a quien no se aloja. Líneas libres o del catálogo de productos del alojamiento (los de precio por unidad); la categoría marca el IVA. Simplificada hasta 3.000 € o completa con el NIF del cliente. Lleva su registro Verifactu (o su fichero TicketBAI) como cualquier otra.
  - **Cobro:** se elige cómo se cobró: efectivo, tarjeta (datáfono), transferencia u otro, o «Sin apuntar». El cobro queda en `payments` con la factura (`invoice_id`, sin reserva) y sale en el informe de caja con el número de factura.
  - **Turno:** si quien la emite tiene la caja abierta en el alojamiento, el cobro va a su turno. Lo cobrado con tarjeta se suma al total esperado del datáfono para cotejarlo al cerrar, y el efectivo, al efectivo esperado. En efectivo la caja abierta es obligatoria. Con tarjeta, transferencia u otro, sin caja abierta el cobro se apunta igual, sin turno.
  - **Anular** una venta cobrada la devuelve automáticamente con la misma forma de cobro, en negativo y en la caja de quien anula. Para devolver efectivo hay que tener la caja abierta.
- **Dividir la cuenta:** una reserva puede llevar varias facturas, cada una con una parte de la ficha. El caso típico: la empresa paga el alojamiento (factura completa con su NIF) y el huésped, los extras.
  - En la ficha: «Dividir la cuenta» → se marcan el alojamiento y/o los cargos que van en esta factura (atajos «Solo el alojamiento» y «Solo los extras»). El resto queda pendiente; «Facturar lo pendiente» lo factura después, a nombre de quien sea.
  - Cada línea guarda su factura (`reservations.stay_invoice_id`, `charges.invoice_id`) y en la ficha se ve «en factura S2026-…». Mientras quede algo sin facturar, la ficha sigue abierta y se pueden cargar extras. Cuando no queda nada, se cierra (`reservations.invoice_id`).
  - Un cargo facturado no se anula: hay que rectificar su factura. Al rectificar o anular una factura, solo su parte vuelve a estar pendiente y la ficha se reabre.
  - Sin dividir, «Facturar» sigue haciendo una sola factura con todo lo pendiente.
- **Cadena verificable:** en «Facturas» se recalculan todas las huellas de cada sociedad. Cualquier manipulación directa en la base de datos se detecta.
- **Factura imprimible:** incluye el QR tributario (cotejo en la sede de la AEAT) y la leyenda VERI*FACTU.

### Envío a la AEAT (VERI*FACTU)

- **Modos** (`VERIFACTU_MODE`): `simulated` (no se conecta; acepta con un CSV ficticio), `aeat_test` (entorno de pruebas de la AEAT, sin efectos fiscales) y `aeat` (producción). El QR apunta al cotejo de pruebas o al de producción según el modo.
- **Certificado de cada sociedad:** en *Configuración → Sociedades fiscales → Sistema fiscal* se sube el .p12/.pfx (de representante o de sello). Se guarda cifrado con la clave del cliente y se usa en la conexión (TLS mutuo). Con certificado de sello se usa la dirección `www10` de la AEAT; con el resto, `www1`. En los modos reales, la tabla de sociedades avisa de «Falta el certificado».
- **Petición:** SOAP 1.1 `RegFactuSistemaFacturacion` con la cabecera (razón social y NIF de la sociedad) y hasta 1000 registros, en orden de cadena, tal como se guardaron. Antes de enviarse se valida contra los XSD oficiales (`resources/xsd/verifactu`); si no cumple, no sale.
- **Control de flujo:** tras cada envío se espera el `TiempoEsperaEnvio` que devuelve la AEAT (normalmente 60 s) salvo que ya haya 1000 registros esperando. El trabajo de cola vuelve a la cola para ese momento, y `verifactu:send` (programado cada minuto) repasa lo pendiente de todos los clientes.
- **Respuesta por registro:** `Correcto` → aceptado con el CSV; `AceptadoConErrores` → aceptado con el aviso; `Incorrecto` → rechazado con el código y la descripción de la AEAT (salvo duplicado de uno ya aceptado, que cuenta como aceptado). Se ve en la factura, en «Registros Verifactu».
- **Errores de todo el envío:** un SOAP Fault (por ejemplo, NIF no identificado), la falta de certificado o de datos del fabricante dejan los registros pendientes con el motivo y se reintenta a los 15 minutos; sin conexión, al minuto.
- **Corregir un rechazado:** un registro rechazado no se modifica ni se reenvía tal cual. En la factura, «Corregir y reenviar» genera un registro nuevo, encadenado al último de la sociedad, con los datos actuales (por ejemplo, tras corregir la razón social) y el indicador que pide la AEAT: alta que no existe en la AEAT → `Subsanacion=S` + `RechazoPrevio=X`; alta de una factura que la AEAT ya tiene → `Subsanacion=S` + `RechazoPrevio=S`; anulación con el alta en la AEAT → `RechazoPrevio=S`; anulación cuyo alta no llegó → `SinRegistroPrevio=S`. El nuevo guarda a cuál corrige (`corrects_record_id`) y sus indicadores (`flags`); solo se corrige el último registro de la factura, y una sola vez.
- Tests: `tests/Feature/VerifactuSendTest.php` (esquema oficial, respuestas, control de flujo, duplicados, Fault y correcciones, con `Http::fake`).

**Antes de producción:**
- Probar en `aeat_test` con el certificado real de una sociedad.
- Rellenar los datos del fabricante (`VERIFACTU_PRODUCER_NAME`, `VERIFACTU_PRODUCER_NIF`) y presentar la declaración responsable del sistema.
- Revisar con un asesor fiscal: casos de reservas cobradas por OTAs, tasa turística y exenciones.

## Facturación con TicketBAI (País Vasco)

Una sociedad con domicilio fiscal en Araba, Bizkaia o Gipuzkoa factura con **TicketBAI** en lugar de Verifactu. Se elige por sociedad en *Configuración → Sociedades fiscales → Sistema fiscal*, junto con el territorio y el certificado de firma. Si la provincia de la sociedad es vasca, la pantalla lo avisa. Con facturas emitidas ya no se puede cambiar de sistema ni de territorio. La numeración y las series por alojamiento son las mismas que con Verifactu.

- **Fichero TicketBAI 1.2:** cada factura genera un `T:TicketBai` con emisor, destinatario (en la completa), cabecera, líneas, desglose de IVA y huella. Las rectificativas van como R4/R5 por diferencias. Con cliente extranjero, el desglose es por tipo de operación (prestación de servicios). Una anulación genera un `T:AnulaTicketBai`.
- **Firma XAdES-EPES** envuelta (RSA-SHA256, C14N), con la política de firma del territorio (`app/Modules/Invoicing/TicketBai/Territory.php`). La firma se ha verificado también con una implementación independiente (xmlseclibs).
- **Encadenamiento:** cada alta lleva la serie, el número, la fecha y los 100 primeros caracteres de la firma de la anterior **de la misma sociedad**. En «Facturas» se comprueban todas las firmas y enlaces de cada sociedad.
- **Identificador y QR:** `TBAI-NIF-ddmmaa-13 caracteres de la firma-CRC8`. El QR enlaza con el servicio de cotejo de la hacienda foral y se imprime con el identificador debajo y la marca TicketBAI.
- **Envío:** en cola y en orden por sociedad, con el certificado en la conexión. Araba y Gipuzkoa reciben el fichero tal cual. Bizkaia lo recibe en el LROE (capítulo 1, subcapítulo 1.1), comprimido con gzip y con las cabeceras `eus-bizkaia-n3-*`. Un rechazo queda anotado con el motivo en la factura. Un fallo de red se reintenta.
- **Bizkaia, modelo 140 o 240:** lo decide el NIF de la sociedad. Las personas físicas (DNI o NIE) y las entidades en atribución de rentas (NIF que empieza por E, H o J) van por el modelo 140 (`Ingresos/Ingreso`), con el epígrafe del IAE en cada alta (`Renta/DetalleRenta/Epigrafe`). El resto va por el 240 (`FacturasEmitidas`). El epígrafe se pide en *Sistema fiscal* solo cuando hace falta. Sin él, el fichero queda rechazado con el motivo y no se envía.
- **Ficheros rechazados:** en la factura, quien puede corregir facturas ve dos acciones:
  - **Reenviar:** envía otra vez el mismo fichero, para cuando el fallo era el certificado, el servicio o un dato de la sociedad ya corregido en Configuración. En Bizkaia es la única vía, porque no tiene servicio de subsanación.
  - **Subsanar** (Araba y Gipuzkoa): genera un `SubsanacionModificacionTicketBAI` con la acción `SUBSANAR` para el servicio Zuzendu. Sujetos y Factura se generan de nuevo con el programa actual y la misma hora de expedición. La huella es la del original y `SignatureValueFirmaFactura` son los 100 primeros caracteres de su firma. No se firma, no entra en la cadena de altas y apunta al alta que corrige.
  - Si lo erróneo son los datos de la factura (cliente, importes), se emite una rectificativa, como pide la hacienda foral.
- **Validado contra los XSD oficiales** (TicketBAI 1.2.2 y Zuzendu 1.2.2 de Araba): alta simplificada y subsanación.
- **Certificado:** el .p12/.pfx de representante de la sociedad se guarda cifrado con la clave del cliente y nunca se envía al navegador. En modo simulado se puede generar un certificado de pruebas autofirmado.

**Modos** (`TICKETBAI_MODE`):
- `simulated` (por defecto): firma y encadena de verdad, pero no envía.
- `pruebas`: entornos de pruebas de las diputaciones.
- `produccion`: envío real.

**Antes de producción:**
- Dar de alta Kaku como software garante en cada diputación y poner las licencias en `TICKETBAI_LICENSE_ARABA`, `_BIZKAIA` y `_GIPUZKOA`, el NIF del desarrollador en `TICKETBAI_DEVELOPER_NIF` y la versión en `TICKETBAI_SOFTWARE_VERSION`.
- Probar en `pruebas` con un certificado real de cada territorio y validar los ficheros contra los XSD oficiales.
- Bizkaia: probar en `pruebas` el modelo 140 (nombres de elementos y versiones de los XSD de Batuz, formato del epígrafe y datos del interesado en `eus-bizkaia-n3-data`), que no se han podido contrastar con los esquemas oficiales.
- Zuzendu: falta la acción `MODIFICAR` (facturas recibidas con avisos) y la subsanación de anulaciones (`SubsanacionAnulacionTicketBAI`). Una anulación rechazada se reenvía.
- Subsanación de facturas rechazadas: hoy se muestra el motivo, pero no hay reenvío corregido.

## Parte de viajeros (SES.Hospedajes)

Al hacer el check-in se envía el parte de viajeros (PV), y al reservar, la comunicación de la reserva (RH) y sus anulaciones, al servicio web de SES.Hospedajes del Ministerio del Interior (especificación v3.1.2).

- **Credenciales por sociedad:** en *Configuración → Sociedades fiscales → SES.Hospedajes* se ponen el código de arrendador (10 dígitos) y el usuario y la contraseña del servicio web (no los del portal). La contraseña se guarda cifrada con la clave del cliente. El código de establecimiento va en cada alojamiento.
- **Datos del huésped:** nombre y dos apellidos (el segundo obligatorio con DNI/NIE), documento y número de soporte (DNI/NIE), fecha de nacimiento, nacionalidad, sexo, domicilio completo (con código INE del municipio si es España), teléfono o email y, para menores, parentesco con un adulto. El check-in y el registro online no se completan sin ellos.
- **Envío:** XML → ZIP → Base64 en un sobre SOAP con autenticación básica. SES responde con un lote; un segundo trabajo consulta el lote con reintentos (`config/ses.php`) y guarda el código de comunicación. Un rechazo queda anotado en la reserva con el motivo y, desde la ficha, se pueden corregir los datos y reenviar. Los partes que siguen sin respuesta del Ministerio pasada una hora se vuelven a consultar cada hora (`ses:check`, en el planificador).
- **Municipios del INE:** el domicilio en España se elige con un buscador (nombre o código), con la relación de municipios del INE a 1 de enero de 2025 en `public/data/ine-municipios.json` (8.132 municipios, ~70 KB comprimido): el navegador la descarga una vez y busca sin ir al servidor; si hay código postal, primero los de su provincia. El servidor valida que el código exista (`AppModulesSesMunicipalities`). Para actualizarla, se descarga el diccionario del INE del año y se regenera el JSON con el mismo formato.
- **Reservas (RH) y anulaciones:** cada reserva se comunica al crearla (titular con rol TI y los viajeros que ya se conozcan con rol VI; fechas con hora `T00:00:00`). Si cambian las fechas, las personas o el titular, se anula la comunicación anterior (operación B, con su código de comunicación) y se envía otra; si se cancela, se anula. Cada alta y cada anulación es una fila de `ses_communications` con su lote, código y estado; la ficha de la reserva las muestra y deja reintentar las que fallaron, y `ses:check` vuelve a consultar las que siguen sin respuesta. Cada sociedad elige qué reservas comunica (*SES.Hospedajes* en la sociedad): solo las directas (por defecto, porque las de Booking.com, Airbnb… las comunica la plataforma), todas o ninguna. Las reservas ya pasadas no se comunican.
- **Tipo de pago:** plataforma si la OTA cobra la reserva (lo dice Channex en `payment_collect` y se guarda en `reservations.ota_collects`; si no se sabe, Airbnb y Expedia cobran ellos y Booking.com no). Si no, la forma de cobro que más suma en la caja (tarjeta, efectivo, transferencia…), tarjeta si solo hubo pago online y, sin cobros, en destino.

**Modos** (`SES_MODE`):
- `simulated` (por defecto): valida los datos y genera el XML, pero no envía.
- `pruebas`: entorno de pruebas del Ministerio.
- `produccion`: envío real.

**Antes de producción:**
- Comprobar los códigos de `app/Modules/Ses/Codes.php` (tipo de documento, sexo, tipo de pago, parentesco) contra las tablas del Ministerio: `php artisan ses:catalogo {cliente} {NIF} TIPO_DOCUMENTO`.
- Probar en `pruebas` con credenciales reales de una sociedad.
- Confirmar en `pruebas` el espacio de nombres del alta de reservas (`altaReservaHospedaje`, en `BookingReport::NAMESPACE`): la especificación solo lo da en la figura del XSD.

## Pendiente

- KMS: leer credenciales de AWS por metadatos de instancia (roles de EC2 o ECS) y probar con una clave real de AWS KMS y un Vault real.
- Traslado entre celdas: hacerlo sin bloquear al cliente (copia en caliente y sincronización final) para clientes grandes, y orquestarlo desde Plataforma.
- Channex: probar con una cuenta real de staging (también los avisos de Booking.com: no presentado y tarjeta no válida).
- Verifactu: probar con certificado real en el entorno de pruebas de la AEAT, declaración responsable. TPV: devolver la parte cobrada al emitir una rectificativa parcial de una venta (hoy solo al anularla entera) y conectar con un datáfono integrado.
- TicketBAI: alta como software garante, pruebas con certificados reales en cada diputación (incluido el modelo 140 de Bizkaia y Zuzendu), y la acción `MODIFICAR` de Zuzendu.
- Cobros a huéspedes: probar Stripe Connect con claves reales, también los cargos con tarjeta guardada (off-session) y el token COF de Redsys en su entorno de pruebas.
