import { Head, router, usePage } from '@inertiajs/react'
import { useState } from 'react'
import { eur, fmtDay, fromIso, toIso } from '../lib'
import { lazy, t, tn } from '../i18n'
import LangSwitch from '../components/LangSwitch'
import { PhotoCover, type Photo } from '../components/UnitPhotos'

interface Offer { unit_type_id: string; name: string; capacity: number; available: number; total: string; nightly: string; deposit: string; violations: string[]; photos: Photo[] }
interface Extra { id: string; name: string; description: string | null; price: string; pricing: 'unit' | 'night' | 'person_night' }
interface Search { arrival: string | null; departure: string | null; adults: number; children: number }
interface Props {
  property?: { name: string; city: string | null; address: string | null; path: string; terms: string | null; deposit_percent: number }
  search?: Search
  offers?: Offer[] | null
  search_error?: string | null
  payable?: boolean
  today?: string
  hold_minutes?: number
  extras?: Extra[]
  list?: { name: string; city: string | null; path: string }[]
  css: string | null
}

const addDays = (iso: string, n: number) => toIso(fromIso(iso) + n)
const nightsBetween = (a: string, b: string) => fromIso(b) - fromIso(a)

/** Cantidad de un extra en la estancia (igual que Product::quantityFor en el servidor). */
const extraQty = (x: Extra, nights: number, guests: number) => x.pricing === 'night' ? nights : x.pricing === 'person_night' ? nights * guests : 1
const PRICING_SUFFIX: Record<Extra['pricing'], string> = lazy({ unit: '', night: ' / noche', person_night: ' / persona y noche' })

/**
 * Motor de reservas público del alojamiento: buscar fechas, elegir, dejar los
 * datos y pagar en la página segura de la pasarela. Sin login.
 */
export default function Booking(props: Props) {
  return (
    <div className="guest-page booking-page">
      {props.css && <style dangerouslySetInnerHTML={{ __html: props.css }} />}
      <div className="booking-shell">
        <LangSwitch className="lang-corner" />
        {props.list ? <PropertyList list={props.list} /> : <Engine {...(props as Required<Props>)} />}
      </div>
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

function Engine({ property: p, search, offers, search_error, payable, today, hold_minutes, extras }: Required<Props>) {
  const { errors } = usePage<{ errors: Record<string, string> }>().props
  const [q, setQ] = useState({
    arrival: search.arrival ?? today,
    departure: search.departure ?? addDays(search.arrival ?? today, 2),
    adults: String(search.adults),
    children: String(search.children),
  })
  const [chosen, setChosen] = useState<Offer | null>(null)
  const [guest, setGuest] = useState({ holder_name: '', holder_email: '', holder_phone: '', notes: '', accept: false })
  const [picked, setPicked] = useState<string[]>([])
  const [busy, setBusy] = useState(false)
  const searched = !!(search.arrival && search.departure)
  const nights = searched ? nightsBetween(search.arrival!, search.departure!) : 0
  const guests = search.adults + search.children
  const extraLines = (extras ?? []).filter(x => picked.includes(x.id)).map(x => {
    const qty = extraQty(x, nights, guests)
    return { ...x, qty, amount: Math.round(qty * parseFloat(x.price) * 100) / 100 }
  })
  const extrasTotal = extraLines.reduce((s, x) => s + x.amount, 0)
  const grand = chosen ? Math.round((parseFloat(chosen.total) + extrasTotal) * 100) / 100 : 0
  // Pago al reservar: el % del alojamiento sobre estancia y extras (como BookingEngine::deposit).
  const deposit = Math.min(grand, Math.max(0.5, Math.round(grand * Math.max(1, Math.min(100, p.deposit_percent)) / 100 * 100) / 100))

  const find = (e: React.FormEvent) => {
    e.preventDefault()
    setChosen(null)
    router.get(p.path, q, { preserveState: true, preserveScroll: true })
  }
  const setArrival = (v: string) => setQ(s => ({ ...s, arrival: v, departure: s.departure <= v ? addDays(v, 1) : s.departure }))

  const book = (e: React.FormEvent) => {
    e.preventDefault()
    if (!chosen) return
    setBusy(true)
    router.post(p.path, {
      unit_type_id: chosen.unit_type_id, arrival: search.arrival!, departure: search.departure!,
      adults: search.adults, children: search.children, ...guest, extras: picked,
    }, { onFinish: () => setBusy(false), preserveScroll: true })
  }

  return (
    <>
      <Head title={t('Reservar · :property', { property: p.name })} />
      <header className="flow-hero">
        <small>{t('Reserva directa al mejor precio')}</small>
        <b>{p.name}</b>
        {(p.address || p.city) && <span>{[p.address, p.city].filter(Boolean).join(', ')}</span>}
      </header>

      <main className="pad">
        {!payable && <p className="banner warn-banner">{t('Este alojamiento no acepta reservas online ahora mismo. Contacta directamente con él.')}</p>}

        <form className="booking-search" onSubmit={find}>
          <label>{t('Llegada')}<input type="date" required min={today} value={q.arrival} onChange={e => setArrival(e.target.value)} /></label>
          <label>{t('Salida')}<input type="date" required min={addDays(q.arrival || today, 1)} value={q.departure} onChange={e => setQ({ ...q, departure: e.target.value })} /></label>
          <label>{t('Adultos')}<select value={q.adults} onChange={e => setQ({ ...q, adults: e.target.value })}>{Array.from({ length: 10 }, (_, i) => <option key={i} value={i + 1}>{i + 1}</option>)}</select></label>
          <label>{t('Niños')}<select value={q.children} onChange={e => setQ({ ...q, children: e.target.value })}>{Array.from({ length: 7 }, (_, i) => <option key={i} value={i}>{i}</option>)}</select></label>
          <button className="btn primary">{t('Ver disponibilidad')}</button>
        </form>

        {search_error && <p className="banner warn-banner">{search_error}</p>}
        {errors.booking && <p className="banner danger-banner">{errors.booking}</p>}

        {searched && offers && (
          <section className="booking-results" aria-live="polite">
            <h2>{fmtDay(fromIso(search.arrival!))} → {fmtDay(fromIso(search.departure!))} · {tn(nights, ':n noche', ':n noches')}</h2>
            {offers.length === 0 && <p className="muted">{t('No queda disponibilidad para esas fechas y personas. Prueba con otras fechas.')}</p>}
            {offers.map(o => {
              const blocked = o.violations.length > 0 || !payable
              return (
                <article key={o.unit_type_id} className={`booking-offer ${chosen?.unit_type_id === o.unit_type_id ? 'on' : ''} ${blocked ? 'off' : ''}`}>
                  <PhotoCover photos={o.photos} name={o.name} />
                  <div className="offer-main">
                    <h3>{o.name}</h3>
                    <small className="muted">{t('Hasta :n personas', { n: o.capacity })}{o.available === 1 && !blocked ? ` · ${t('¡Solo queda una!')}` : ''}</small>
                    {o.violations.map(v => <p key={v} className="small err">{v}</p>)}
                  </div>
                  <div className="booking-price">
                    <b>{eur(o.total)}</b>
                    <small className="muted">{t(':price / noche', { price: eur(o.nightly) })}</small>
                    {!blocked && (
                      <button type="button" className="btn primary sm" onClick={() => { setChosen(o); setTimeout(() => document.getElementById('booking-form')?.scrollIntoView({ behavior: 'smooth' }), 50) }}>
                        {chosen?.unit_type_id === o.unit_type_id ? t('Elegida') : t('Reservar')}
                      </button>
                    )}
                  </div>
                </article>
              )
            })}
          </section>
        )}

        {chosen && (
          <form id="booking-form" className="booking-form" onSubmit={book}>
            <h2>{t('Tus datos')}</h2>
            <label>{t('Nombre y apellidos')}<input required autoComplete="name" value={guest.holder_name} onChange={e => setGuest({ ...guest, holder_name: e.target.value })} />{errors.holder_name && <span className="err">{errors.holder_name}</span>}</label>
            <div className="row gap wrap">
              <label className="grow">{t('Email')}<input required type="email" autoComplete="email" value={guest.holder_email} onChange={e => setGuest({ ...guest, holder_email: e.target.value })} />{errors.holder_email && <span className="err">{errors.holder_email}</span>}</label>
              <label className="grow">{t('Teléfono')}<input type="tel" autoComplete="tel" value={guest.holder_phone} onChange={e => setGuest({ ...guest, holder_phone: e.target.value })} /></label>
            </div>
            <label>{t('Comentarios (hora de llegada, peticiones…)')}<textarea rows={3} value={guest.notes} onChange={e => setGuest({ ...guest, notes: e.target.value })} /></label>

            {extras && extras.length > 0 && (
              <fieldset className="booking-extras">
                <legend>{t('Añade a tu estancia')}</legend>
                {extras.map(x => {
                  const qty = extraQty(x, nights, guests)
                  return (
                    <label key={x.id} className="check booking-extra">
                      <input type="checkbox" checked={picked.includes(x.id)} onChange={e => setPicked(e.target.checked ? [...picked, x.id] : picked.filter(id => id !== x.id))} />
                      <span className="grow">
                        <b>{x.name}</b> <span className="muted">· {eur(x.price)}{PRICING_SUFFIX[x.pricing]}</span>
                        {x.description && <small className="muted block">{x.description}</small>}
                      </span>
                      <span className="num">{eur(Math.round(qty * parseFloat(x.price) * 100) / 100)}</span>
                    </label>
                  )
                })}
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
                <tr><td>{chosen.name} · {tn(nights, ':n noche', ':n noches')}</td><td className="num">{eur(chosen.total)}</td></tr>
                {extraLines.map(x => <tr key={x.id}><td>{x.name}{x.qty !== 1 ? ` × ${x.qty}` : ''}</td><td className="num">{eur(x.amount)}</td></tr>)}
                {extraLines.length > 0 && <tr className="sub"><td>{t('Total')}</td><td className="num">{eur(grand)}</td></tr>}
                <tr className="tot"><td>{t('A pagar ahora')}</td><td className="num">{eur(deposit)}</td></tr>
                {deposit < grand && (
                  <tr><td className="muted">{t('En el alojamiento')}</td><td className="num muted">{eur(Math.round((grand - deposit) * 100) / 100)}</td></tr>
                )}
              </tbody>
            </table>
            {Object.entries(errors).filter(([k]) => ['arrival', 'unit_type_id', 'restrictions'].includes(k)).map(([k, v]) => <p key={k} className="err">{v}</p>)}
            <button className="btn primary block" disabled={busy || (!!p.terms && !guest.accept)}>{busy ? t('Reservando…') : t('Continuar al pago')}</button>
            <p className="small muted">{t('Guardamos tu habitación :n minutos mientras pagas. El pago es seguro y se hace en la página de la pasarela: el alojamiento nunca ve los datos de tu tarjeta.', { n: hold_minutes })}</p>
          </form>
        )}
      </main>
    </>
  )
}
