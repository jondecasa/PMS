import { Head, router, usePage } from '@inertiajs/react'
import { useEffect, useRef, useState } from 'react'
import { eur, fromIso, toIso } from '../lib'
import { getLocale, lazy, t, tn } from '../i18n'
import LangSwitch from '../components/LangSwitch'
import { PhotoCover, type Photo } from '../components/UnitPhotos'
import type { BookingDesignData } from '../components/BookingSettings'
import Req from '../components/Req'

type CancelType = 'non_refundable' | 'free' | 'free_until' | 'late'
interface Rate {
  plan_id: string | null; name: string; description: string | null; board: string
  cancellation: { type: CancelType; until: string | null }
  total: string; before: string | null; nightly: string; deposit: string
}
interface Offer {
  unit_type_id: string; name: string; description: string | null; capacity: number; size_m2: number | null; amenities: string[]
  available: number; from_nightly: string; total: string; rates: Rate[]; violations: string[]; photos: Photo[]
}
interface Extra { id: string; name: string; description: string | null; price: string; pricing: 'unit' | 'night' | 'person_night'; upsell: boolean; image: string | null; max_quantity: number }
interface Search { arrival: string | null; departure: string | null; adults: number; children: number; promo: string | null }
interface Property { name: string; city: string | null; address: string | null; province: string | null; country: string | null; path: string; terms: string | null; deposit_percent: number }
interface Props {
  property?: Property
  design?: BookingDesignData
  search?: Search
  offers?: Offer[] | null
  search_error?: string | null
  promo?: { code: string; percent: string } | null
  promo_error?: string | null
  has_promos?: boolean
  /** Club de fidelización anunciado: los socios tienen descuento al reservar con su email. */
  club?: { name: string; description: string | null; best: string } | null
  amenities?: Record<string, string>
  boards?: Record<string, string>
  payable?: boolean
  today?: string
  hold_minutes?: number
  extras?: Extra[]
  list?: { name: string; city: string | null; path: string }[]
  css: string | null
}

const addDays = (iso: string, n: number) => toIso(fromIso(iso) + n)
const nightsBetween = (a: string, b: string) => fromIso(b) - fromIso(a)
const round2 = (n: number) => Math.round(n * 100) / 100
/** «mar 11 may 2027» en el idioma de la página. */
const longDay = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString(getLocale() === 'en' ? 'en-GB' : 'es-ES', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
const fullDay = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString(getLocale() === 'en' ? 'en-GB' : 'es-ES', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })

/** Cantidad de un extra en la estancia (igual que Product::quantityFor en el servidor). */
const extraQty = (x: Extra, nights: number, guests: number, units = 1) => x.pricing === 'night' ? nights : x.pricing === 'person_night' ? nights * guests : Math.max(1, Math.min(x.max_quantity || 1, units))
const PRICING_SUFFIX: Record<Extra['pricing'], string> = lazy({ unit: '', night: ' / noche', person_night: ' / persona y noche' })

/** Iconos de línea (24×24), del color del texto. */
const ICONS: Record<string, string> = {
  person: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9a7 7 0 0 1 14 0',
  area: 'M4 4h16v16H4zM4 9h5V4M15 20v-5h5',
  moon: 'M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5Z',
  coffee: 'M4 8h13v5a5 5 0 0 1-5 5H9a5 5 0 0 1-5-5V8Zm13 1h1.5a2.5 2.5 0 0 1 0 5H17M7 3v2M11 3v2',
  info: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Zm0-11v6m0-9.5v.5',
  phone: 'M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2Z',
  mail: 'M3 5h18v14H3zM3 6l9 7 9-7',
  globe: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20ZM2 12h20M12 2c3 3.5 3 16.5 0 20M12 2c-3 3.5-3 16.5 0 20',
  pin: 'M12 22s7-6.5 7-12a7 7 0 1 0-14 0c0 5.5 7 12 7 12Zm0-9a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z',
  lock: 'M6 11h12v10H6zM8 11V7a4 4 0 1 1 8 0v4',
  calendar: 'M4 5h16v16H4zM4 10h16M9 3v4M15 3v4',
  tag: 'M3 12V3h9l9 9-9 9-9-9Zm5-4.5v.5',
  chevron: 'm6 9 6 6 6-6',
  check: 'm5 12 5 5 9-10',
  back: 'M15 18l-6-6 6-6',
  bed: 'M3 18V6m0 7h18v5m0-5v-2a3 3 0 0 0-3-3h-7v5M7 11.5a1.5 1.5 0 1 0 0-.01',
}
function Icon({ name, size = 16 }: { name: keyof typeof ICONS; size?: number }) {
  return <svg className="bk-ico" width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round" aria-hidden><path d={ICONS[name]} /></svg>
}

/**
 * Motor de reservas público del alojamiento: buscar fechas, elegir habitación
 * y tarifa, dejar los datos y pagar en la página segura de la pasarela. Sin
 * login. El aspecto (colores, letra, logo, portada) lo configura el alojamiento.
 */
export default function Booking(props: Props) {
  if (props.list) {
    return (
      <div className="guest-page booking-page">
        {props.css && <style dangerouslySetInnerHTML={{ __html: props.css }} />}
        <div className="booking-shell"><LangSwitch className="lang-corner" /><PropertyList list={props.list} /></div>
      </div>
    )
  }
  const d = props.design!
  const vars = { '--bk-primary': d.primary, '--bk-accent': d.accent, '--bk-bg': d.background, '--brand': d.accent } as React.CSSProperties
  return (
    <div className={`guest-page booking-page bk font-${d.font} layout-${d.layout}`} style={vars}>
      {props.css && <style dangerouslySetInnerHTML={{ __html: props.css }} />}
      <Engine {...(props as Required<Props>)} />
    </div>
  )
}

function PropertyList({ list }: { list: NonNullable<Props['list']> }) {
  return (
    <>
      <Head title={t('Reservar')} />
      <header className="flow-hero"><b>{t('Reservar')}</b><span>{t('Elige el alojamiento')}</span></header>
      <main className="pad">
        {list.map(p => (
          <a key={p.path} className="booking-offer as-link" href={p.path}>
            <div><h2>{p.name}</h2>{p.city && <small className="muted">{p.city}</small>}</div>
            <span className="btn primary">{t('Ver disponibilidad')}</span>
          </a>
        ))}
      </main>
    </>
  )
}

interface Query { arrival: string; departure: string; adults: string; children: string; promo: string }

function Engine(props: Required<Props>) {
  const { property: p, design: d, search, offers, search_error, promo, promo_error, has_promos, payable, today } = props
  const { errors } = usePage<{ errors: Record<string, string> }>().props
  const searched = !!(search.arrival && search.departure)
  const [q, setQ] = useState<Query>({
    arrival: search.arrival ?? today,
    departure: search.departure ?? addDays(search.arrival ?? today, 2),
    adults: String(search.adults), children: String(search.children), promo: search.promo ?? '',
  })
  const [chosen, setChosen] = useState<{ offer: Offer; rate: Rate } | null>(null)
  const [editing, setEditing] = useState(false)
  const find = (e: React.FormEvent) => {
    e.preventDefault()
    setChosen(null)
    setEditing(false)
    const params: Record<string, string> = { arrival: q.arrival, departure: q.departure, adults: q.adults, children: q.children }
    if (q.promo.trim()) params.promo = q.promo.trim()
    router.get(p.path, params, { preserveState: true, preserveScroll: searched })
  }
  const place = [p.address, p.city, p.province].filter(Boolean).join(', ')

  return (
    <>
      <Head title={t('Reservar · :property', { property: p.name })} />
      <header className="bk-top">
        <a className="bk-brand" href={p.path}>{d.logo ? <img src={d.logo} alt={p.name} /> : <b>{p.name}</b>}</a>
        <nav className="bk-contact">
          {d.phone && <a href={`tel:${d.phone.replace(/\s/g, '')}`}><Icon name="phone" />{d.phone}</a>}
          {d.email && <a href={`mailto:${d.email}`}><Icon name="mail" />{d.email}</a>}
          {d.website && <a href={d.website} rel="noopener">{t('Web del alojamiento')}</a>}
          <LangSwitch className="bk-lang" />
        </nav>
      </header>

      {!searched ? (
        <section className="bk-hero" style={d.hero ? { backgroundImage: `linear-gradient(rgb(0 0 0 / .25), rgb(0 0 0 / .45)), url(${d.hero})` } : undefined}>
          <div className="bk-hero-text">
            <small>{t('Reserva directa al mejor precio')}</small>
            <h1>{d.title || p.name}</h1>
            {d.subtitle && <p>{d.subtitle}</p>}
          </div>
          <SearchBar q={q} setQ={setQ} today={today} hasPromos={has_promos} onSubmit={find} variant="hero" />
          {search_error && <p className="banner warn-banner bk-hero-msg">{search_error}</p>}
          {!payable && <p className="banner warn-banner bk-hero-msg">{t('Este alojamiento no acepta reservas online ahora mismo. Contacta directamente con él.')}</p>}
        </section>
      ) : (
        <div className="bk-wrap">
          <aside className="bk-side">
            <div className="bk-card bk-about">
              {d.logo ? <img src={d.logo} alt="" className="bk-side-logo" /> : <b className="bk-side-name">{p.name}</b>}
              <ul>
                {place && <li><Icon name="pin" />{place}</li>}
                {d.phone && <li><Icon name="phone" /><a href={`tel:${d.phone.replace(/\s/g, '')}`}>{d.phone}</a></li>}
                {d.email && <li><Icon name="mail" /><a href={`mailto:${d.email}`}>{d.email}</a></li>}
                {d.website && <li><Icon name="globe" /><a href={d.website} rel="noopener">{d.website.replace(/^https?:\/\//, '').replace(/\/$/, '')}</a></li>}
              </ul>
            </div>
            <div className="bk-card bk-summary">
              <h2><span>{t('Resumen')}</span></h2>
              {editing ? <SearchBar q={q} setQ={setQ} today={today} hasPromos={has_promos} onSubmit={find} variant="side" /> : (
                <>
                  <p><b>{t('Entrada')}</b> {longDay(search.arrival!)}</p>
                  <p><b>{t('Salida')}</b> {longDay(search.departure!)}</p>
                  <p className="bk-counts">
                    <span title={t('Noches')}>{nightsBetween(search.arrival!, search.departure!)} × <Icon name="moon" /></span>
                    <span title={t('Personas')}>{search.adults + search.children} × <Icon name="person" /></span>
                  </p>
                  {promo && <p className="bk-promo-ok"><Icon name="tag" /> {promo.code} · −{+promo.percent} %</p>}
                  <button type="button" className="btn bk-soft block" onClick={() => setEditing(true)}>{t('Modificar la búsqueda')}</button>
                </>
              )}
            </div>
            {d.show_badges && (
              <div className="bk-card bk-badges">
                <Icon name="lock" size={22} />
                <small>{t('Pago seguro con tarjeta en la página del banco o de la pasarela. El alojamiento nunca ve los datos de tu tarjeta.')}</small>
              </div>
            )}
          </aside>

          <main className="bk-main">
            {!payable && <p className="banner warn-banner">{t('Este alojamiento no acepta reservas online ahora mismo. Contacta directamente con él.')}</p>}
            {search_error && <p className="banner warn-banner">{search_error}</p>}
            {promo_error && <p className="banner warn-banner">{promo_error}</p>}
            {promo && <p className="banner bk-promo-banner"><Icon name="tag" /> {t('Código :code aplicado: −:percent % en la estancia.', { code: promo.code, percent: +promo.percent })}</p>}
            {errors.booking && <p className="banner danger-banner">{errors.booking}</p>}

            {chosen ? (
              <GuestStep {...props} chosen={chosen} onBack={() => setChosen(null)} />
            ) : offers && (
              <section className="bk-results" aria-live="polite">
                {offers.length === 0 && (
                  <div className="bk-card bk-empty">
                    <h2>{t('No queda disponibilidad')}</h2>
                    <p className="muted">{t('No hay habitaciones libres para esas fechas y personas. Prueba con otras fechas.')}</p>
                    <button type="button" className="btn primary" onClick={() => setEditing(true)}>{t('Cambiar fechas')}</button>
                  </div>
                )}
                {offers.map(o => <Room key={o.unit_type_id} o={o} {...props} onPick={rate => { setChosen({ offer: o, rate }); window.scrollTo({ top: 0, behavior: 'smooth' }) }} />)}
              </section>
            )}
          </main>
        </div>
      )}
      <footer className="bk-foot"><small>{p.name}{place ? ` · ${place}` : ''}</small></footer>
    </>
  )
}

/** Buscador: fechas, personas y, si el alojamiento tiene, código promocional. */
function SearchBar({ q, setQ, today, hasPromos, onSubmit, variant }: { q: Query; setQ: React.Dispatch<React.SetStateAction<Query>>; today: string; hasPromos: boolean; onSubmit: (e: React.FormEvent) => void; variant: 'hero' | 'side' }) {
  const [guestsOpen, setGuestsOpen] = useState(false)
  const box = useRef<HTMLDivElement>(null)
  useEffect(() => {
    if (!guestsOpen) return
    const close = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setGuestsOpen(false) }
    document.addEventListener('mousedown', close)
    return () => document.removeEventListener('mousedown', close)
  }, [guestsOpen])
  const setArrival = (v: string) => setQ(s => ({ ...s, arrival: v, departure: s.departure <= v ? addDays(v, 1) : s.departure }))
  const step = (k: 'adults' | 'children', d: number, min: number, max: number) => setQ(s => ({ ...s, [k]: String(Math.min(max, Math.max(min, +s[k] + d))) }))
  const guests = `${tn(+q.adults, ':n adulto', ':n adultos')}${+q.children ? ` · ${tn(+q.children, ':n niño', ':n niños')}` : ''}`

  return (
    <form className={`bk-search bk-search-${variant}`} onSubmit={onSubmit}>
      <label className="bk-field"><span><Icon name="calendar" /> <Req>{t('Llegada')}</Req></span><input type="date" required min={today} value={q.arrival} onChange={e => setArrival(e.target.value)} /></label>
      <label className="bk-field"><span><Icon name="calendar" /> {t('Salida')}</span><input type="date" required min={addDays(q.arrival || today, 1)} value={q.departure} onChange={e => setQ(s => ({ ...s, departure: e.target.value }))} /></label>
      <div className="bk-field bk-guests" ref={box}>
        <span><Icon name="person" /> {t('Personas')}</span>
        <button type="button" className="bk-guests-btn" aria-expanded={guestsOpen} onClick={() => setGuestsOpen(o => !o)}>{guests} <Icon name="chevron" size={14} /></button>
        {guestsOpen && (
          <div className="bk-guests-pop">
            {([['adults', t('Adultos'), 1, 10], ['children', t('Niños'), 0, 6]] as const).map(([k, label, min, max]) => (
              <div key={k} className="bk-stepper">
                <span>{label}</span>
                <button type="button" aria-label={t('Menos')} disabled={+q[k] <= min} onClick={() => step(k, -1, min, max)}>−</button>
                <b>{q[k]}</b>
                <button type="button" aria-label={t('Más')} disabled={+q[k] >= max} onClick={() => step(k, 1, min, max)}>+</button>
              </div>
            ))}
            <button type="button" className="btn primary sm block" onClick={() => setGuestsOpen(false)}>{t('Listo')}</button>
          </div>
        )}
      </div>
      {hasPromos && <label className="bk-field"><span><Icon name="tag" /> {t('Código promocional')}</span><input value={q.promo} maxLength={30} onChange={e => setQ(s => ({ ...s, promo: e.target.value.toUpperCase() }))} placeholder={t('Opcional')} /></label>}
      <button className="btn primary bk-go">{t('Buscar')}</button>
    </form>
  )
}

function CancelLine({ c }: { c: Rate['cancellation'] }) {
  if (c.type === 'non_refundable') return <span className="bk-cancel no">{t('No reembolsable')}</span>
  if (c.type === 'late') return <span className="bk-cancel no">{t('Sin cancelación gratuita (fuera de plazo)')}</span>
  if (c.type === 'free_until') return <span className="bk-cancel ok"><Icon name="check" size={14} /> {t('Cancelación gratuita hasta el :date inclusive', { date: fullDay(c.until!) })}</span>
  return <span className="bk-cancel ok"><Icon name="check" size={14} /> {t('Cancelación gratuita')}</span>
}

/** Una tipología: foto, datos, «desde X €/noche» y, al abrirla, sus tarifas. */
function Room({ o, amenities, boards, search, payable, onPick }: Required<Props> & { o: Offer; onPick: (r: Rate) => void }) {
  const [open, setOpen] = useState(false)
  const [info, setInfo] = useState(false)
  const blocked = o.violations.length > 0 || !payable
  const people = search.adults + search.children
  const nights = nightsBetween(search.arrival!, search.departure!)
  return (
    <article className={`bk-room ${blocked ? 'off' : ''} ${open ? 'open' : ''}`}>
      <div className="bk-room-head">
        <div className="bk-room-photo">{o.photos.length ? <PhotoCover photos={o.photos} name={o.name} /> : <div className="bk-nophoto"><Icon name="area" size={32} /></div>}</div>
        <div className="bk-room-info">
          <h3>{o.name} {(o.description || o.amenities.length > 0) && <button type="button" className="bk-i" aria-expanded={info} aria-label={t('Más información de :name', { name: o.name })} onClick={() => setInfo(i => !i)}><Icon name="info" size={15} /></button>}</h3>
          <p className="bk-facts">
            <span><Icon name="person" /> {t('Máx. :n', { n: o.capacity })}</span>
            {o.size_m2 ? <span><Icon name="area" /> {o.size_m2} m²</span> : null}
          </p>
          {o.amenities.length > 0 && <p className="bk-amenities">{o.amenities.slice(0, info ? undefined : 4).map(a => <span key={a}>{amenities[a]}</span>)}{!info && o.amenities.length > 4 && <button type="button" className="bk-more" onClick={() => setInfo(true)}>+{o.amenities.length - 4}</button>}</p>}
          {info && o.description && <p className="bk-desc">{o.description}</p>}
          {o.violations.map(v => <p key={v} className="small err">{v}</p>)}
        </div>
        <div className="bk-room-price">
          <span className="bk-from">{t('desde')} <b>{eur(o.from_nightly)}</b> <small>/ {t('noche')}</small></span>
          {!blocked && <span className={`bk-avail ${o.available <= 2 ? 'few' : ''}`}>{o.available === 1 ? t('¡Solo queda una!') : t(':n disponibles', { n: o.available })}</span>}
          {!blocked && <button type="button" className="btn bk-soft" aria-expanded={open} onClick={() => setOpen(x => !x)}>{t('Información y reserva')} <Icon name="chevron" size={14} /></button>}
        </div>
      </div>
      {open && !blocked && (
        <div className="bk-rates">
          {o.rates.map(r => (
            <div key={r.plan_id ?? 'base'} className="bk-rate">
              <div className="bk-rate-info">
                <b>{r.name}</b>
                <CancelLine c={r.cancellation} />
                <span className="bk-board"><Icon name={r.board === 'none' ? 'bed' : 'coffee'} /> {boards[r.board] ?? r.board}</span>
                {r.description && <small className="muted">{r.description}</small>}
              </div>
              <span className="bk-rate-people" title={tn(people, ':n persona', ':n personas')}>{people}× <Icon name="person" size={18} /></span>
              <div className="bk-rate-price">
                {r.before && <s>{eur(r.before)}</s>}
                <b>{eur(r.total)}</b>
                <small className="muted">{tn(nights, ':n noche', ':n noches')} · {eur(r.nightly)} / {t('noche')}</small>
              </div>
              <button type="button" className="btn primary" onClick={() => onPick(r)}>{t('Seleccionar')}</button>
            </div>
          ))}
        </div>
      )}
    </article>
  )
}

/** − n + para elegir unidades. */
function Stepper({ value, max, onChange, label }: { value: number; max: number; onChange: (n: number) => void; label: string }) {
  return (
    <span className="bk-stepper" onClick={e => e.preventDefault()}>
      <button type="button" disabled={value <= 1} aria-label={t('Menos :name', { name: label })} onClick={() => onChange(value - 1)}>−</button>
      <b aria-live="polite">{value}</b>
      <button type="button" disabled={value >= max} aria-label={t('Más :name', { name: label })} onClick={() => onChange(value + 1)}>+</button>
    </span>
  )
}

/**
 * Venta cruzada: al elegir habitación, una ventana con los productos
 * destacados (cuna, cava, parking, mascota…) para añadirlos de un clic.
 */
function UpsellDialog({ items, picked, units, nights, guests, onToggle, onUnits, onClose }: {
  items: Extra[]; picked: string[]; units: Record<string, number>; nights: number; guests: number
  onToggle: (id: string, on: boolean) => void; onUnits: (x: Extra, n: number) => void; onClose: () => void
}) {
  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose])
  const added = items.filter(x => picked.includes(x.id))
  const sum = round2(added.reduce((s, x) => s + extraQty(x, nights, guests, units[x.id]) * parseFloat(x.price), 0))
  return (
    <div className="bk-overlay" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <div className="bk-upsell" role="dialog" aria-modal="true" aria-labelledby="upsell-title">
        <header>
          <div>
            <h2 id="upsell-title">{t('Completa tu estancia')}</h2>
            <p className="muted">{t('Añade lo que quieras ahora y lo tendrás preparado a tu llegada.')}</p>
          </div>
          <button type="button" className="bk-x" aria-label={t('Cerrar')} onClick={onClose}>✕</button>
        </header>
        <div className="bk-upsell-grid">
          {items.map(x => {
            const on = picked.includes(x.id)
            const qty = extraQty(x, nights, guests, units[x.id])
            return (
              <article key={x.id} className={`bk-upsell-item ${on ? 'on' : ''}`}>
                {x.image ? <img src={x.image} alt="" loading="lazy" /> : <div className="bk-upsell-ph" aria-hidden><Icon name="tag" size={28} /></div>}
                <div className="bk-upsell-body">
                  <b>{x.name}</b>
                  {x.description && <small className="muted">{x.description}</small>}
                  <span className="bk-upsell-price">{eur(x.price)}<small className="muted">{PRICING_SUFFIX[x.pricing]}</small></span>
                  <div className="row gap">
                    {on && x.pricing === 'unit' && x.max_quantity > 1 && <Stepper value={units[x.id] ?? 1} max={x.max_quantity} onChange={n => onUnits(x, n)} label={x.name} />}
                    <button type="button" className={`btn sm ${on ? 'ghost' : 'primary'}`} aria-pressed={on} onClick={() => onToggle(x.id, !on)}>
                      {on ? t('Quitar') : x.pricing === 'unit' ? t('Añadir') : t('Añadir · :p', { p: eur(round2(qty * parseFloat(x.price))) })}
                    </button>
                  </div>
                </div>
              </article>
            )
          })}
        </div>
        <footer>
          <span className="muted">{added.length ? tn(added.length, ':n extra añadido · :p', ':n extras añadidos · :p', { p: eur(sum) }) : t('Puedes cambiarlo luego en el resumen.')}</span>
          <button type="button" className="btn primary" onClick={onClose}>{added.length ? t('Continuar con la reserva') : t('No, gracias')}</button>
        </footer>
      </div>
    </div>
  )
}

/** Paso 2: datos del huésped, extras, condiciones y lo que se paga ahora. */
function GuestStep({ property: p, search, extras, hold_minutes, promo, club, chosen, onBack }: Required<Props> & { chosen: { offer: Offer; rate: Rate }; onBack: () => void }) {
  const { errors } = usePage<{ errors: Record<string, string> }>().props
  const { offer, rate } = chosen
  const [guest, setGuest] = useState({ holder_name: '', holder_email: '', holder_phone: '', notes: '', accept: false })
  const [picked, setPicked] = useState<string[]>([])
  // Unidades elegidas de los extras por unidad (botella, cuna…).
  const [units, setUnits] = useState<Record<string, number>>({})
  // Venta cruzada: al llegar a este paso, ventana con los productos destacados.
  const featured = (extras ?? []).filter(x => x.upsell)
  const [upsell, setUpsell] = useState(featured.length > 0)
  const [busy, setBusy] = useState(false)
  const toggle = (id: string, on: boolean) => setPicked(on ? [...picked.filter(x => x !== id), id] : picked.filter(x => x !== id))
  const setUnit = (x: Extra, n: number) => setUnits({ ...units, [x.id]: Math.max(1, Math.min(x.max_quantity || 1, n)) })
  const nights = nightsBetween(search.arrival!, search.departure!)
  const guests = search.adults + search.children
  const extraLines = (extras ?? []).filter(x => picked.includes(x.id)).map(x => {
    const qty = extraQty(x, nights, guests, units[x.id])
    return { ...x, qty, amount: round2(qty * parseFloat(x.price)) }
  })
  const grand = round2(parseFloat(rate.total) + extraLines.reduce((s, x) => s + x.amount, 0))
  // Pago al reservar (como BookingEngine::deposit): el % del alojamiento, o todo si no es reembolsable.
  const percent = rate.cancellation.type === 'non_refundable' ? 100 : Math.max(1, Math.min(100, p.deposit_percent))
  const deposit = Math.min(grand, Math.max(0.5, round2(grand * percent / 100)))

  const book = (e: React.FormEvent) => {
    e.preventDefault()
    setBusy(true)
    router.post(p.path, {
      unit_type_id: offer.unit_type_id, rate_plan_id: rate.plan_id, promo_code: promo?.code ?? null,
      arrival: search.arrival!, departure: search.departure!, adults: search.adults, children: search.children, ...guest, extras: picked,
      quantities: Object.fromEntries(picked.filter(id => units[id] && (extras ?? []).find(x => x.id === id)?.pricing === 'unit').map(id => [id, units[id]])),
    }, { onFinish: () => setBusy(false), preserveScroll: true, preserveState: true })
  }

  return (
    <form id="booking-form" className="bk-card bk-guest" onSubmit={book}>
      {upsell && (
        <UpsellDialog items={featured} picked={picked} units={units} nights={nights} guests={guests}
          onToggle={toggle} onUnits={setUnit} onClose={() => setUpsell(false)} />
      )}
      <button type="button" className="bk-back" onClick={onBack}><Icon name="back" size={14} /> {t('Cambiar habitación o tarifa')}</button>
      <div className="bk-chosen">
        {offer.photos[0] && <img src={offer.photos[0].thumb} alt="" />}
        <div>
          <h2>{offer.name}</h2>
          <p><b>{rate.name}</b></p>
          <CancelLine c={rate.cancellation} />
          <small className="muted">{longDay(search.arrival!)} → {longDay(search.departure!)} · {tn(nights, ':n noche', ':n noches')} · {tn(guests, ':n persona', ':n personas')}</small>
        </div>
      </div>

      <h3>{t('Tus datos')}</h3>
      <label><Req>{t('Nombre y apellidos')}</Req><input required autoComplete="name" value={guest.holder_name} onChange={e => setGuest({ ...guest, holder_name: e.target.value })} />{errors.holder_name && <span className="err">{errors.holder_name}</span>}</label>
      <div className="row gap wrap">
        <label className="grow"><Req>{t('Email')}</Req><input required type="email" autoComplete="email" value={guest.holder_email} onChange={e => setGuest({ ...guest, holder_email: e.target.value })} />{errors.holder_email && <span className="err">{errors.holder_email}</span>}</label>
        <label className="grow">{t('Teléfono')}<input type="tel" autoComplete="tel" value={guest.holder_phone} onChange={e => setGuest({ ...guest, holder_phone: e.target.value })} /></label>
      </div>
      {club && <p className="small muted bk-club-note">★ {t('¿Eres socio del :club? Reserva con tu email de socio y al pagar se aplica el descuento de tu nivel (hasta un :p %).', { club: club.name, p: +club.best })}</p>}
      <label>{t('Comentarios (hora de llegada, peticiones…)')}<textarea rows={3} value={guest.notes} onChange={e => setGuest({ ...guest, notes: e.target.value })} /></label>

      {extras && extras.length > 0 && (
        <fieldset className="booking-extras">
          <legend>{t('Añade a tu estancia')}</legend>
          {extras.map(x => (
            <label key={x.id} className="check booking-extra">
              <input type="checkbox" checked={picked.includes(x.id)} onChange={e => setPicked(e.target.checked ? [...picked, x.id] : picked.filter(id => id !== x.id))} />
              <span className="grow">
                <b>{x.name}</b> <span className="muted">· {eur(x.price)}{PRICING_SUFFIX[x.pricing]}</span>
                {x.description && <small className="muted block">{x.description}</small>}
              </span>
              {x.pricing === 'unit' && x.max_quantity > 1 && picked.includes(x.id) && <Stepper value={units[x.id] ?? 1} max={x.max_quantity} onChange={n => setUnit(x, n)} label={x.name} />}
              <span className="num">{eur(round2(extraQty(x, nights, guests, units[x.id]) * parseFloat(x.price)))}</span>
            </label>
          ))}
        </fieldset>
      )}

      {p.terms && (
        <div className="booking-terms">
          <b>{t('Condiciones de la reserva')}</b>
          <p className="small">{p.terms}</p>
          <label className="check"><input type="checkbox" checked={guest.accept} onChange={e => setGuest({ ...guest, accept: e.target.checked })} /> {t('He leído y acepto las condiciones')}</label>
          {errors.accept && <span className="err">{errors.accept}</span>}
        </div>
      )}

      <table className="folio booking-summary">
        <tbody>
          <tr><td>{offer.name} · {rate.name} · {tn(nights, ':n noche', ':n noches')}{rate.before && <> <s className="muted">{eur(rate.before)}</s></>}</td><td className="num">{eur(rate.total)}</td></tr>
          {extraLines.map(x => <tr key={x.id}><td>{x.name}{x.qty !== 1 ? ` × ${x.qty}` : ''}</td><td className="num">{eur(x.amount)}</td></tr>)}
          {extraLines.length > 0 && <tr className="sub"><td>{t('Total')}</td><td className="num">{eur(grand)}</td></tr>}
          <tr className="tot"><td>{t('A pagar ahora')}</td><td className="num">{eur(deposit)}</td></tr>
          {deposit < grand && <tr><td className="muted">{t('En el alojamiento')}</td><td className="num muted">{eur(round2(grand - deposit))}</td></tr>}
        </tbody>
      </table>
      {Object.entries(errors).filter(([k]) => ['arrival', 'unit_type_id', 'restrictions', 'rate_plan_id', 'promo_code'].includes(k)).map(([k, v]) => <p key={k} className="err">{v}</p>)}
      <button className="btn primary block bk-pay" disabled={busy || (!!p.terms && !guest.accept)}>{busy ? t('Reservando…') : t('Continuar al pago')}</button>
      <p className="small muted">{t('Guardamos tu habitación :n minutos mientras pagas. El pago es seguro y se hace en la página de la pasarela: el alojamiento nunca ve los datos de tu tarjeta.', { n: hold_minutes })}</p>
    </form>
  )
}
