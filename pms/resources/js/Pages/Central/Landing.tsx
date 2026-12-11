import { Head, Link, useForm, usePage } from '@inertiajs/react'
import { useMemo, useState } from 'react'
import { SiteFooter, SiteHeader } from '../../components/SiteChrome'
import { BRAND } from '../../brand'
import PricingCalculator, { quote, type PriceListData } from '../../components/PricingCalculator'
import { lazy, t, tn } from '../../i18n'
import { eur, type Shared } from '../../lib'
import Req from '../../components/Req'

interface Props {
  price_list: PriceListData
  examples: { units: number; monthly: string; per_unit: string }[]
  legal_name: string | null
}

/** Tipos del formulario de demo: las mismas claves que LandingController::TYPES. */
const TYPES = lazy({
  hotel: 'Hotel', hostal: 'Hostal o pensión', apartamentos: 'Apartamentos turísticos', rural: 'Casa rural', camping: 'Camping o albergue', grupo: 'Grupo con varios alojamientos',
})

/**
 * Portada de ventas del dominio central. Todo lo que cuenta existe en el
 * producto: nada de cifras de clientes inventadas. Los precios salen de la
 * misma tarifa con la que se cobra.
 */
export default function Landing({ price_list, examples, legal_name }: Props) {
  return (
    <div className="lp">
      <Head title={t('Software de gestión para hoteles, hostales y apartamentos')}>
        <meta name="description" content={t('Kaku une recepción, planning, channel manager, motor de reservas sin comisiones, cobros, facturación con Verifactu y TicketBAI y el parte de viajeros a SES.Hospedajes.')} />
      </Head>
      <SiteHeader home />
      <main>
        <Hero />
        <Guarantees />
        <ForWhom />
        <WhatIs />
        <Features />
        <HowItWorks />
        <Calculator pl={price_list} />
        <Compliance />
        <Pricing pl={price_list} examples={examples} />
        <Faq />
        <DemoForm legalName={legal_name} />
      </main>
      <SiteFooter home />
    </div>
  )
}

function Hero() {
  return (
    <section className="lp-hero">
      <div className="lp-wrap lp-hero-in">
        <div className="lp-hero-text">
          <p className="lp-eyebrow">{t('Software de gestión para alojamientos')}</p>
          <h1>{t('Todo tu alojamiento en una sola pantalla.')} <span>{t('Sin comisiones por reserva.')}</span></h1>
          <p className="lp-lead">{t('Kaku une recepción, planning, channel manager, motor de reservas, cobros, facturación con Verifactu y TicketBAI y el parte de viajeros. Para que vendas directo, cobres antes y dediques menos horas a papeles.')}</p>
          <div className="lp-ctas">
            <a href="#demo" className="btn primary lg">{t('Pide una demo')}</a>
            <a href="#precios" className="btn ghost lg">{t('Ver precios')}</a>
          </div>
          <ul className="lp-checks">
            <li>{t('0 % de comisión en tus reservas directas')}</li>
            <li>{t('Pagas por habitación, mes a mes o al año con descuento')}</li>
            <li>{t('En español y en inglés, también los emails al huésped')}</li>
          </ul>
        </div>
        <PlanningMock />
      </div>
    </section>
  )
}

/** Planning de ejemplo, dibujado con HTML: así se ve el producto sin capturas que caduquen. */
function PlanningMock() {
  const days = ['L', 'M', 'X', 'J', 'V', 'S', 'D', 'L', 'M', 'X']
  const rooms: { name: string; state: 'ok' | 'dirty' | 'check'; bars: { from: number; len: number; ch: string; who: string }[] }[] = [
    { name: '101', state: 'ok', bars: [{ from: 0, len: 3, ch: 'booking', who: 'L. Ortega' }, { from: 4, len: 4, ch: 'direct', who: 'M. Vidal' }] },
    { name: '102', state: 'dirty', bars: [{ from: 1, len: 2, ch: 'airbnb', who: 'J. Smith' }, { from: 5, len: 3, ch: 'web', who: 'A. Rossi' }] },
    { name: '103', state: 'check', bars: [{ from: 0, len: 5, ch: 'web', who: 'C. Navarro' }, { from: 6, len: 4, ch: 'expedia', who: 'E. Müller' }] },
    { name: '104', state: 'ok', bars: [{ from: 2, len: 3, ch: 'direct', who: 'P. Ruiz' }, { from: 7, len: 2, ch: 'booking', who: 'S. Dubois' }] },
    { name: '105', state: 'ok', bars: [{ from: 3, len: 4, ch: 'booking', who: 'K. Tanaka' }] },
  ]
  const stateLabel = { ok: t('Limpia'), dirty: t('Sucia'), check: t('Por revisar') }
  const channels: [string, string][] = [['direct', t('Directa')], ['web', t('Web propia')], ['booking', 'Booking.com'], ['airbnb', 'Airbnb'], ['expedia', 'Expedia']]
  return (
    <figure className="lp-mock" aria-label={t('Ejemplo del planning de Kaku')}>
      <div className="lp-mock-bar"><span /><span /><span /><b>{t('Planning')}</b></div>
      <div className="lp-plan" style={{ ['--days' as string]: days.length }}>
        <div className="lp-plan-corner">{t('Unidad')}</div>
        {days.map((d, i) => <div key={i} className={`lp-plan-day ${i === 5 || i === 6 ? 'we' : ''}`}>{d}<small>{i + 10}</small></div>)}
        {rooms.map(r => (
          <div key={r.name} className="lp-plan-row">
            <div className="lp-plan-room"><b>{r.name}</b><small className={`st-${r.state}`}>{stateLabel[r.state]}</small></div>
            <div className="lp-plan-track">
              {r.bars.map(b => (
                <span key={b.from} className={`lp-res ch-${b.ch}`} style={{ gridColumn: `${b.from + 1} / span ${b.len}` }}>{b.who}</span>
              ))}
            </div>
          </div>
        ))}
      </div>
      <figcaption className="lp-legend">
        {channels.map(([c, l]) => <span key={c}><i className={`ch-${c}`} />{l}</span>)}
      </figcaption>
    </figure>
  )
}

function Guarantees() {
  const items: [string, string, string][] = [
    ['id', t('Parte de viajeros'), t('A SES.Hospedajes al hacer el check-in, con los datos que pide el RD 933/2021')],
    ['receipt', t('Verifactu y TicketBAI'), t('Facturas encadenadas y con QR, también en Álava, Bizkaia y Gipuzkoa')],
    ['card', t('Cobros con 3D Secure'), t('Stripe o Redsys: enlace de pago, preautorización y devoluciones')],
    ['lock', t('Datos cifrados'), t('Documentos y datos de los huéspedes cifrados con la clave de cada cliente')],
    ['sync', t('Channel manager'), t('Booking.com, Airbnb y Expedia sincronizados a través de Channex')],
    ['building', t('Varios alojamientos'), t('Cada uno con su sociedad, su serie de facturas y su planning, en una sola cuenta')],
  ]
  return (
    <section className="lp-strip" aria-label={t('Garantías')}>
      <div className="lp-wrap lp-strip-in">
        {items.map(([icon, title, text]) => (
          <div key={title} className="lp-guarantee"><Icon name={icon} /><div><b>{title}</b><small>{text}</small></div></div>
        ))}
      </div>
    </section>
  )
}

function ForWhom() {
  const kinds: [string, string, string][] = [
    ['building', t('Hoteles'), t('Planning por habitación, recepción, cargos extra a la habitación y cierre de caja.')],
    ['bed', t('Hostales y pensiones'), t('Lo justo para el día a día, sin pantallas de más. Se aprende en una tarde.')],
    ['apartment', t('Apartamentos turísticos'), t('Check-in online desde el móvil, instrucciones de llegada automáticas y limpieza entre estancias.')],
    ['leaf', t('Casas rurales'), t('Alquila la casa entera o por habitaciones, con tus temporadas y tu web.')],
    ['tent', t('Campings y albergues'), t('Unidades por parcela, bungaló o cama, con precios por persona.')],
    ['layers', t('Grupos'), t('Varios alojamientos y sociedades, con permisos por alojamiento para cada persona del equipo.')],
  ]
  return (
    <section className="lp-section">
      <div className="lp-wrap">
        <SectionTitle kicker={t('Para quién')} title={t('Pensado para alojamientos de verdad, grandes y pequeños.')} />
        <div className="lp-cards three">
          {kinds.map(([icon, title, text]) => (
            <article key={title} className="lp-card"><span className="lp-card-icon"><Icon name={icon} /></span><h3>{title}</h3><p>{text}</p></article>
          ))}
        </div>
      </div>
    </section>
  )
}

function WhatIs() {
  return (
    <section className="lp-section lp-what">
      <div className="lp-wrap lp-what-in">
        <div>
          <SectionTitle kicker={t('Qué es Kaku')} title={t('Deja de saltar entre cinco programas.')} />
          <p className="lp-lead">{t('Un PMS por un lado, el channel manager por otro, la pasarela de pago, el programa de facturas y la web de la policía. Kaku lo reúne en un solo sitio que comparte los mismos datos: la reserva que entra por Booking.com aparece en el planning, se cobra, se factura y se comunica al Ministerio sin volver a escribir nada.')}</p>
        </div>
        <ol className="lp-flow" aria-label={t('Recorrido de una reserva')}>
          {[t('Entra la reserva (web, OTA o teléfono)'), t('Se asigna una unidad libre'), t('El huésped hace el check-in online'), t('Se envía el parte de viajeros'), t('Se cobra y se emite la factura'), t('Limpieza la ve en su móvil')].map((s, i) => (
            <li key={i}><span>{i + 1}</span>{s}</li>
          ))}
        </ol>
      </div>
    </section>
  )
}

interface Feature { id: string; tab: string; title: string; text: string; points: string[]; mock: { title: string; rows: [string, string, string?][] } }

function Features() {
  const features: Feature[] = [
    {
      id: 'planning', tab: t('Planning y recepción'), title: t('Toda la ocupación de un vistazo.'),
      text: t('El planning muestra cada unidad y cada día, con las reservas en colores por canal. Mueve una reserva arrastrándola y Kaku comprueba que la unidad esté libre.'),
      points: [t('Pantalla «Hoy» con llegadas, salidas y lo pendiente de cobro'), t('Check-in con firma del titular y cobro en el momento'), t('Ficha de la reserva con cargos extra, que se anulan con motivo y nunca se borran'), t('Unidades en mantenimiento que no admiten reservas')],
      mock: { title: t('Hoy'), rows: [[t('Llegadas'), '6', 'ok'], [t('Salidas'), '4'], [t('Pendiente de cobro'), eur(312)], [t('Partes SES pendientes'), '0', 'ok']] },
    },
    {
      id: 'canales', tab: t('Channel manager'), title: t('Vende en las OTAs sin overbooking.'),
      text: t('Precios y disponibilidad se envían a Booking.com, Airbnb y Expedia a través de Channex. Las reservas entran solas en el planning, en una unidad libre de su tipología.'),
      points: [t('Cada cambio de precio o de ocupación se envía en un minuto'), t('Modificaciones y cancelaciones del canal, también automáticas'), t('Si no queda unidad libre, te avisa en lugar de duplicar'), t('Sabe si la reserva la cobra la OTA o el alojamiento')],
      mock: { title: t('Canales'), rows: [['Booking.com', t('Conectado'), 'ok'], ['Airbnb', t('Conectado'), 'ok'], ['Expedia', t('Conectado'), 'ok'], [t('Última sincronización'), t('hace 1 min')]] },
    },
    {
      id: 'motor', tab: t('Motor de reservas'), title: t('Reservas directas desde tu web, sin comisión.'),
      text: t('Un buscador para tu web con tus precios, fotos de cada habitación y pago con tarjeta al reservar. La unidad queda apartada mientras el huésped paga.'),
      points: [t('Depósito o pago completo, con el porcentaje que tú elijas'), t('Fotos de cada habitación con galería'), t('Condiciones propias y estilo adaptable a tu web'), t('Email de confirmación en el idioma del huésped')],
      mock: { title: t('Tu web'), rows: [[t('Doble con terraza'), eur(190), 'ok'], [t('Suite'), eur(260)], [t('Depósito al reservar'), '30 %'], [t('Comisión'), '0 %', 'ok']] },
    },
    {
      id: 'precios', tab: t('Precios'), title: t('Tus precios, noche a noche.'),
      text: t('Un calendario de precios por tipología y día, con temporadas, recargo de fin de semana y planes como «con desayuno» o «no reembolsable». Lo que cambias aquí llega a la web y a los canales.'),
      points: [t('Cambia un rango de fechas y días de la semana de una vez'), t('Suplementos por adulto y niño por encima de lo incluido'), t('Estancia mínima y otras restricciones por fecha'), t('Planes de tarifa con su porcentaje sobre el precio base')],
      mock: { title: t('Calendario de precios'), rows: [[t('Vie 12'), eur(114)], [t('Sáb 13'), eur(114)], [t('Dom 14'), eur(95)], [t('Agosto (temporada)'), '+25 %', 'ok']] },
    },
    {
      id: 'cobros', tab: t('Cobros y facturas'), title: t('Cobra antes y factura sin errores.'),
      text: t('Envía un enlace de pago, preautoriza la tarjeta o cobra en recepción. La factura sale con los impuestos calculados, registrada en Verifactu o TicketBAI, y se rectifica cuando hace falta.'),
      points: [t('Stripe o Redsys, con 3D Secure'), t('Devoluciones desde la ficha de la reserva'), t('Rectificativas y anulaciones, sin borrar nunca una factura'), t('Una serie de facturas por alojamiento y sociedad')],
      mock: { title: t('Factura'), rows: [[t('Alojamiento (3 noches)'), eur(285)], [t('Cena'), eur(48)], [t('IVA incluido'), eur(30.27)], ['Verifactu', t('Registrada'), 'ok']] },
    },
    {
      id: 'huespedes', tab: t('Huéspedes'), title: t('Menos papeles en el mostrador.'),
      text: t('El huésped rellena sus datos desde el móvil antes de llegar y Kaku los usa para el parte de viajeros. Los emails de confirmación, recordatorio, llegada y reseña salen solos, en su idioma.'),
      points: [t('Check-in online con enlace personal que caduca'), t('Datos del documento cifrados'), t('Instrucciones de llegada a la hora que tú elijas'), t('Petición de reseña después de la salida')],
      mock: { title: t('Check-in online'), rows: [[t('Titular'), t('Completado'), 'ok'], [t('Acompañante'), t('Completado'), 'ok'], [t('Parte de viajeros'), t('Enviado'), 'ok'], [t('Hora de llegada'), '18:30']] },
    },
    {
      id: 'limpieza', tab: t('Limpieza'), title: t('El equipo de limpieza, al día desde su móvil.'),
      text: t('Cada unidad tiene su estado: limpia, sucia o por revisar. Las salidas del día se marcan solas y, si quieres, las ocupadas pasan a revisión cada noche.'),
      points: [t('Vista sencilla para el móvil del personal de limpieza'), t('Solo ve los alojamientos que le tocan'), t('Recepción ve en el planning qué está lista'), t('Revisión nocturna automática, una vez al día')],
      mock: { title: t('Limpieza'), rows: [['101', t('Limpia'), 'ok'], ['102', t('Sucia')], ['103', t('Por revisar')], ['104', t('Limpia'), 'ok']] },
    },
    {
      id: 'informes', tab: t('Informes y equipo'), title: t('Sabes cómo va el negocio.'),
      text: t('Ocupación, ingresos por canal y cierre de caja por día. Cada persona del equipo entra con su rol y solo ve lo que le toca.'),
      points: [t('Roles: propietario, recepción, limpieza y contabilidad'), t('Acceso por alojamiento para cada usuario'), t('Ingresos y reservas por canal'), t('Caja del día por forma de cobro')],
      mock: { title: t('Informes'), rows: [[t('Ocupación del mes'), '78 %', 'ok'], [t('Ingresos'), eur(18450)], [t('Reservas directas'), '41 %', 'ok'], [t('Precio medio'), eur(96)]] },
    },
  ]
  const [active, setActive] = useState(features[0].id)
  const f = features.find(x => x.id === active)!
  return (
    <section id="funciones" className="lp-section lp-features">
      <div className="lp-wrap">
        <SectionTitle kicker={t('Funciones')} title={t('Todo lo que necesitas para gestionar, vender y cobrar.')} text={t('Sin módulos de pago aparte: todo está incluido en el precio por habitación.')} />
        <div className="lp-tabs" role="tablist" aria-label={t('Funciones')}>
          {features.map(x => (
            <button key={x.id} type="button" role="tab" id={`tab-${x.id}`} aria-selected={x.id === active} aria-controls={`panel-${x.id}`} className={x.id === active ? 'on' : ''} onClick={() => setActive(x.id)}>{x.tab}</button>
          ))}
        </div>
        <div className="lp-feature" role="tabpanel" id={`panel-${f.id}`} aria-labelledby={`tab-${f.id}`}>
          <div>
            <h3>{f.title}</h3>
            <p>{f.text}</p>
            <ul className="lp-checks">{f.points.map(p => <li key={p}>{p}</li>)}</ul>
          </div>
          <div className="lp-mini" aria-hidden>
            <div className="lp-mock-bar"><span /><span /><span /><b>{f.mock.title}</b></div>
            <dl>{f.mock.rows.map(([k, v, tone]) => <div key={k}><dt>{k}</dt><dd className={tone ? `tone-${tone}` : ''}>{v}</dd></div>)}</dl>
          </div>
        </div>
      </div>
    </section>
  )
}

function HowItWorks() {
  const steps: [string, string][] = [
    [t('Controla tu ocupación'), t('Un planning claro con llegadas, salidas y el estado de cada habitación. Las reservas de todos los canales, en el mismo sitio.')],
    [t('Vende directo'), t('Tu web vende sin comisiones, con tus precios siempre al día, y las OTAs reciben precios y disponibilidad solas.')],
    [t('Cobra y factura'), t('Enlace de pago o tarjeta en recepción, factura con Verifactu o TicketBAI y parte de viajeros enviado. Sin volver a teclear nada.')],
  ]
  return (
    <section id="como-funciona" className="lp-section lp-soft">
      <div className="lp-wrap">
        <SectionTitle kicker={t('Así funciona')} title={t('De la reserva al cobro, en tres pasos.')} />
        <ol className="lp-steps">
          {steps.map(([title, text], i) => <li key={title}><span className="lp-step-n">{i + 1}</span><h3>{title}</h3><p>{text}</p></li>)}
        </ol>
        <div className="lp-ctas center"><a href="#demo" className="btn primary lg">{t('Pide una demo')}</a></div>
      </div>
    </section>
  )
}

/** Cuánto se lleva la OTA al año y cuánto se ahorra pasando una parte a la web propia, frente a lo que cuesta Kaku. */
function Calculator({ pl }: { pl: PriceListData }) {
  const [v, setV] = useState({ units: 12, bookings: 60, average: 180, commission: 15, direct: 30 })
  const set = (k: keyof typeof v) => (e: React.ChangeEvent<HTMLInputElement>) => setV({ ...v, [k]: Math.max(0, Number(e.target.value) || 0) })
  const r = useMemo(() => {
    const yearly = v.bookings * 12 * v.average * (v.commission / 100)
    const saved = yearly * (v.direct / 100)
    const kaku = v.units > 0 ? quote(pl, v.units).monthly * 12 : 0
    return { yearly, saved, kaku }
  }, [v, pl])
  const field = (k: keyof typeof v, label: string, suffix: string, max: number, step = 1) => (
    <label className="lp-range">
      <span>{label} <b>{k === 'average' ? eur(v[k]) : `${v[k]}${suffix}`}</b></span>
      <input type="range" min={k === 'units' ? 1 : 0} max={max} step={step} value={v[k]} onChange={set(k)} />
    </label>
  )
  return (
    <section id="calculadora" className="lp-section">
      <div className="lp-wrap lp-calc">
        <div>
          <SectionTitle kicker={t('Calculadora')} title={t('¿Cuánto te llevan las OTAs cada año?')} text={t('Mueve los valores con los de tu alojamiento y mira cuánto ahorras si una parte de esas reservas entra por tu web.')} />
          <div className="lp-calc-fields">
            {field('bookings', t('Reservas al mes por OTAs'), '', 400)}
            {field('average', t('Importe medio por reserva'), ' €', 1000, 10)}
            {field('commission', t('Comisión media de la OTA'), ' %', 30)}
            {field('direct', t('Parte que pasaría a tu web'), ' %', 100, 5)}
            {field('units', t('Habitaciones o unidades'), '', 150)}
          </div>
        </div>
        <div className="lp-calc-result" aria-live="polite">
          <div><small>{t('Pagas al año en comisiones')}</small><b className="hot">{eur(Math.round(r.yearly))}</b></div>
          <div><small>{t('Ahorro al año con tus reservas directas')}</small><b>{eur(Math.round(r.saved))}</b></div>
          <div><small>{tn(v.units, 'Kaku al año para :n unidad', 'Kaku al año para :n unidades')}</small><b className="muted-b">{eur(Math.round(r.kaku))}</b></div>
          <p className="small muted">{t('Estimación orientativa, sin IVA, con la tarifa vigente. El motor de reservas de Kaku no cobra comisión por reserva; la pasarela de pago cobra la suya.')}</p>
          <a href="#precios" className="btn ghost">{t('Ver la tarifa completa')}</a>
        </div>
      </div>
    </section>
  )
}

function Compliance() {
  const items: [string, string, string[]][] = [
    ['Verifactu', t('Facturación verificable de la Agencia Tributaria.'), [t('Cada factura queda encadenada con la anterior y lleva su código QR'), t('Rectificativas por diferencias y anulaciones con registro'), t('Nunca se modifica ni se borra una factura emitida')]],
    ['TicketBAI', t('Para alojamientos con domicilio fiscal en Álava, Bizkaia o Gipuzkoa.'), [t('Envío firmado a la hacienda foral que corresponda'), t('Certificado de la sociedad guardado cifrado'), t('El sistema se elige por sociedad: Verifactu o TicketBAI')]],
    ['SES.Hospedajes', t('Registro de viajeros del Ministerio del Interior (RD 933/2021).'), [t('El parte se genera con los datos del check-in, también el online'), t('Avisa de lo que falta antes de enviarlo'), t('Consulta la respuesta del Ministerio y guarda el acuse')]],
  ]
  return (
    <section id="normativa" className="lp-section lp-soft">
      <div className="lp-wrap">
        <SectionTitle kicker={t('Normativa')} title={t('Cumplir la ley, sin pensar en ello.')} text={t('Las obligaciones de un alojamiento en España ya vienen resueltas dentro del día a día.')} />
        <div className="lp-cards three">
          {items.map(([name, text, points]) => (
            <article key={name} className="lp-card"><h3>{name}</h3><p>{text}</p><ul className="lp-checks small">{points.map(p => <li key={p}>{p}</li>)}</ul></article>
          ))}
        </div>
      </div>
    </section>
  )
}

/**
 * Precios, en la propia portada (antes era una página aparte, /precios, que
 * ahora redirige aquí): cuota fija + precio por unidad, tabla, ejemplos y la
 * calculadora con la curva. Todo de la tarifa vigente, la misma que se cobra.
 */
function Pricing({ pl, examples }: { pl: PriceListData; examples: Props['examples'] }) {
  const discount = parseFloat(pl.annual_discount)
  const tierLabel = (i: number) => {
    const from = i === 0 ? 1 : (pl.tiers[i - 1].up_to ?? 0) + 1
    const to = pl.tiers[i].up_to
    return to === null ? t('Desde la :from.ª unidad', { from }) : from === to ? t('La :from.ª unidad', { from }) : t('De la :from.ª a la :to.ª unidad', { from, to })
  }
  // Escalado habitación a habitación: muchas filas. Se muestran algunas habitaciones de muestra.
  const ramp = pl.tiers.length > 8
  const lastFrom = (pl.tiers[pl.tiers.length - 2]?.up_to ?? 0) + 1
  const priceAt = (k: number) => pl.tiers.find(x => x.up_to === null || k <= x.up_to)!.price
  const rows = ramp
    ? [1, 2, 10, 20, 30, 40, 50].filter(k => k < lastFrom).map(k => ({ label: t('La :k.ª habitación', { k }), price: priceAt(k) }))
      .concat([{ label: t('Desde la :lastFrom.ª', { lastFrom }), price: pl.tiers[pl.tiers.length - 1].price }])
    : pl.tiers.map((_, i) => ({ label: tierLabel(i), price: pl.tiers[i].price }))

  return (
    <section id="precios" className="lp-section">
      <div className="lp-wrap lp-pricing">
        <div className="lp-price">
          <div>
            <SectionTitle kicker={t('Precios')} title={t('Pagas por habitación, no por reserva.')} text={t('Una cuota fija por alojamiento más un precio por unidad que baja cuantas más tienes. Todas las funciones incluidas.')} />
            <ul className="lp-checks">
              <li>{t('Sin comisión por reserva')}</li>
              <li>{t('Nunca menos de :floor por unidad', { floor: eur(pl.floor_per_unit) })}</li>
              {discount > 0 && <li>{t('Pago anual con un :d % de descuento', { d: Math.round(discount * 100) })}</li>}
              <li>{t('Precios sin IVA (:vat %)', { vat: parseFloat(pl.vat_rate) })}</li>
            </ul>
          </div>
          <div className="lp-price-cards">
            {examples.map(e => (
              <div key={e.units} className="lp-price-card">
                <small>{tn(e.units, ':n unidad', ':n unidades')}</small>
                <b>{eur(e.monthly)}</b>
                <small className="muted">{t('al mes')} · {t(':p por unidad', { p: eur(e.per_unit) })}</small>
              </div>
            ))}
          </div>
        </div>

        <div className="lp-price-detail">
          <article className="lp-card">
            <h3>{ramp ? t('Precio de cada habitación') : t('Tramos por unidad')}</h3>
            <table className="folio tiers-table">
              <tbody>
                <tr><td>{t('Cuota fija por cuenta')}</td><td className="num">{eur(pl.base_fee)}{t('/mes')}</td></tr>
                {rows.map(r => <tr key={r.label}><td>{r.label}</td><td className="num">{eur(r.price)}{t('/mes')}</td></tr>)}
              </tbody>
            </table>
            <p className="small">
              {ramp
                ? t('Cada habitación cuesta un poco menos que la anterior, de :p0 la primera a :p1 desde la :lastFrom.ª. ', { p0: eur(pl.tiers[0].price), p1: eur(pl.floor_per_unit), lastFrom })
                : t('Cada unidad paga el precio de su tramo. ')}
              {t('Crecer nunca te sube el precio de las que ya tienes.')}
            </p>
          </article>
          <article className="lp-card">
            <h3>{t('Calcula tu cuota')}</h3>
            <PricingCalculator pl={pl} initial={20} />
          </article>
        </div>
      </div>
    </section>
  )
}

function Faq() {
  const qs: [string, string][] = [
    [t('¿Para qué alojamientos sirve?'), t('Hoteles, hostales, pensiones, apartamentos turísticos, casas rurales, campings y albergues. Una unidad puede ser una habitación, un apartamento, una cama o una parcela.')],
    [t('¿Cobráis comisión por reserva?'), t('No. Pagas por las unidades que tienes dadas de alta, no por lo que vendes. La pasarela de pago (Stripe o Redsys) cobra su propia comisión por cada cobro con tarjeta.')],
    [t('¿Funciona con Booking.com, Airbnb y Expedia?'), t('Sí, a través de Channex: Kaku envía precios y disponibilidad y recibe las reservas, modificaciones y cancelaciones.')],
    [t('¿Cumple con Verifactu y TicketBAI?'), t('Sí. Cada sociedad factura con el sistema que le toca según su domicilio fiscal, con facturas encadenadas, código QR y rectificativas.')],
    [t('¿Envía el parte de viajeros?'), t('Sí, a SES.Hospedajes con las credenciales de cada sociedad. Kaku comprueba que estén todos los datos que pide el Ministerio antes de enviarlo.')],
    [t('¿Puedo tener varios alojamientos o sociedades?'), t('Sí. Cada alojamiento tiene su planning, su serie de facturas y su sociedad, y cada persona del equipo ve solo los alojamientos que le asignes.')],
    [t('¿Mis datos están seguros?'), t('Los datos de cada cliente están separados de los del resto, y los documentos de los huéspedes y las credenciales se guardan cifrados con una clave propia de cada cliente.')],
    [t('¿En qué idiomas está?'), t('En español y en inglés. Cada persona del equipo elige el suyo, y los emails al huésped salen en el idioma de su reserva.')],
  ]
  return (
    <section id="preguntas" className="lp-section">
      <div className="lp-wrap lp-faq">
        <SectionTitle kicker={t('Preguntas frecuentes')} title={t('¿Tienes dudas?')} />
        <div>
          {qs.map(([q, a]) => <details key={q}><summary>{q}</summary><p>{a}</p></details>)}
        </div>
      </div>
    </section>
  )
}

function DemoForm({ legalName }: { legalName: string | null }) {
  const sent = usePage<Shared>().props.flash.demo_sent
  const f = useForm({ name: '', email: '', phone: '', property: '', type: '', units: '', message: '', privacy: false, website: '' })
  return (
    <section id="demo" className="lp-section lp-demo">
      <div className="lp-wrap lp-demo-in">
        <div>
          <SectionTitle kicker={t('Pide una demo')} title={t('Te lo enseñamos con tu alojamiento.')} text={t('Cuéntanos cómo es tu alojamiento y te escribimos para enseñarte Kaku con tus habitaciones y tus precios.')} />
          <ul className="lp-checks">
            <li>{t('Sin compromiso')}</li>
            <li>{t('Te contesta una persona, no un robot')}</li>
            <li>{t('Te ayudamos a dar de alta tus alojamientos y tarifas')}</li>
          </ul>
        </div>
        {sent ? (
          <div className="lp-demo-card lp-sent" role="status">
            <h3>{t('¡Gracias! Hemos recibido tu petición.')}</h3>
            <p>{t('Te escribiremos en breve al email que nos has dejado.')}</p>
          </div>
        ) : (
          <form className="lp-demo-card" onSubmit={e => { e.preventDefault(); f.post('/demo', { preserveScroll: true }) }} noValidate>
            <div className="lp-form-grid">
              <Field required label={t('Nombre')} error={f.errors.name}><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoComplete="name" required /></Field>
              <Field required label={t('Email')} error={f.errors.email}><input type="email" value={f.data.email} onChange={e => f.setData('email', e.target.value)} autoComplete="email" required /></Field>
              <Field label={t('Teléfono (opcional)')} error={f.errors.phone}><input type="tel" value={f.data.phone} onChange={e => f.setData('phone', e.target.value)} autoComplete="tel" /></Field>
              <Field label={t('Nombre del alojamiento')} error={f.errors.property}><input value={f.data.property} onChange={e => f.setData('property', e.target.value)} autoComplete="organization" /></Field>
              <Field label={t('Tipo')} error={f.errors.type}>
                <select value={f.data.type} onChange={e => f.setData('type', e.target.value)}>
                  <option value="">{t('Elige…')}</option>
                  {Object.entries(TYPES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                </select>
              </Field>
              <Field label={t('Habitaciones o unidades')} error={f.errors.units}><input inputMode="numeric" value={f.data.units} onChange={e => f.setData('units', e.target.value.replace(/\D/g, ''))} /></Field>
              <Field label={t('¿Qué te gustaría ver? (opcional)')} error={f.errors.message} wide><textarea rows={3} value={f.data.message} onChange={e => f.setData('message', e.target.value)} maxLength={2000} /></Field>
            </div>
            {/* Campo trampa para robots: oculto a las personas y a los lectores de pantalla. */}
            <input className="lp-hp" tabIndex={-1} autoComplete="off" aria-hidden value={f.data.website} onChange={e => f.setData('website', e.target.value)} name="website" />
            <label className="check lp-privacy">
              <input type="checkbox" checked={f.data.privacy} onChange={e => f.setData('privacy', e.target.checked)} />
              <span>{t('Acepto que uséis estos datos solo para contestarme sobre Kaku.')}</span>
            </label>
            {f.errors.privacy && <p className="err small" role="alert">{f.errors.privacy}</p>}
            {/* Primera capa de información (RGPD, art. 13); el resto, en la política de privacidad. */}
            <p className="lp-gdpr small muted">
              {t('Responsable: :name. Finalidad: contestar a tu petición de demo. Derechos: acceso, rectificación, supresión y los demás que explica la', { name: legalName || BRAND })}{' '}
              <Link href="/privacidad">{t('política de privacidad')}</Link>.
            </p>
            <button className="btn primary lg block" disabled={f.processing}>{f.processing ? t('Enviando…') : t('Pedir la demo')}</button>
          </form>
        )}
      </div>
    </section>
  )
}

function Field({ label, error, wide, required, children }: { label: string; error?: string; wide?: boolean; required?: boolean; children: React.ReactNode }) {
  return (
    <label className={wide ? 'wide' : ''}>
      <Req when={!!required}>{label}</Req>
      {children}
      {error && <span className="err small" role="alert">{error}</span>}
    </label>
  )
}

function SectionTitle({ kicker, title, text }: { kicker: string; title: string; text?: string }) {
  return (
    <div className="lp-title">
      <p className="lp-eyebrow">{kicker}</p>
      <h2>{title}</h2>
      {text && <p className="lp-lead">{text}</p>}
    </div>
  )
}

/** Iconos de línea, del mismo trazo que la interfaz. */
const ICONS: Record<string, string> = {
  id: 'M4 6h16v12H4z M8 10.5a1.5 1.5 0 1 0 0 .01 M6.5 15c.5-1.5 2.5-1.5 3 0 M13 10h4 M13 13h4',
  receipt: 'M6 3h12v18l-3-2-3 2-3-2-3 2z M9 8h6 M9 12h6 M9 16h3',
  card: 'M3 6h18v12H3z M3 10h18 M7 15h4',
  lock: 'M6 11h12v9H6z M8 11V8a4 4 0 0 1 8 0v3 M12 15v2',
  sync: 'M4 12a8 8 0 0 1 14-5.3 M18 3v4h-4 M20 12a8 8 0 0 1-14 5.3 M6 21v-4h4',
  building: 'M5 21V4h10v17 M15 9h4v12 M3 21h18 M8 8h1 M11 8h1 M8 12h1 M11 12h1 M8 16h1 M11 16h1',
  bed: 'M3 18V7 M3 14h18v4 M21 14v-2a3 3 0 0 0-3-3h-7v5 M6.5 11.5a1.5 1.5 0 1 0 0 .01',
  apartment: 'M4 21V3h16v18 M8 7h2 M14 7h2 M8 11h2 M14 11h2 M8 15h2 M14 15h2 M11 21v-3h2v3',
  leaf: 'M5 19c0-9 6-14 15-14 0 9-5 15-14 15 M5 19l7-7',
  tent: 'M12 4 3 20h18z M12 4v16 M9 20l3-6 3 6',
  layers: 'M12 3 3 8l9 5 9-5z M3 13l9 5 9-5 M3 17.5 12 22l9-4.5',
}

function Icon({ name }: { name: string }) {
  return (
    <svg className="lp-icon" viewBox="0 0 24 24" aria-hidden fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">
      <path d={ICONS[name]} />
    </svg>
  )
}
