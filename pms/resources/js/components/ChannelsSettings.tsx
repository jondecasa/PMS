import { Link, router, useForm, usePage } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { intlLocale, lazy, t, tn } from '../i18n'
import { CHANNELS, eur, type Shared } from '../lib'
import { useUi } from './Layout'
import Req from './Req'
import { settingsHref } from './SettingsTabs'

export interface ChannelRow {
  kind: 'room' | 'rate'; unit_type_id: string; unit_type: string; units: number
  rate_plan_id: string | null; rate_plan: string | null; active: boolean; channex_id: string | null
  /** Tarifa que lleva el rate plan: la base o la de una OTA (Booking.com…). */
  tariff: string; tariff_label: string | null
}
export interface ChannelEventRow {
  id: string; at: string; direction: 'in' | 'out'; kind: string; status: 'ok' | 'error'
  message: string; attempts: number; reservation_id: string | null
}
/** Canal de venta (OTA) en un alojamiento. */
export interface SalesChannelRow {
  code: 'booking' | 'expedia' | 'airbnb' | 'agoda' | 'vrbo' | 'google'; label: string; id_label: string
  status: 'none' | 'active' | 'inactive'; title: string | null; external_id: string | null; connected_at: string | null
  tariff: { percent: string; own_prices: boolean; commission: string } | null
  stats: { reservations: number; revenue: string; upcoming: number } | null
  /** Solo Google: lo que pide antes de publicar y el enlace de reserva al motor propio. */
  google: { checklist: { key: string; label: string; ok: boolean; where: 'alojamientos' | 'web' }[]; booking_link: string | null } | null
}
export interface ChannelProperty {
  id: string; name: string
  sales: SalesChannelRow[]
  connection: null | {
    channex_property_id: string; active: boolean; last_push_at: string | null; last_pull_at: string | null
    last_error: string | null; pending: number
  }
  rows: ChannelRow[]
  events: ChannelEventRow[]
  /** Reservas de OTA con cambios hechos aquí que hay que repetir en el canal. */
  to_fix: { id: string; code: string; holder: string; channel: string; channel_ref: string | null; unit: string | null; lines: string[]; at: string | null; by: string | null }[]
}
export interface ChannelsData { simulated: boolean; webhook_url: string; properties: ChannelProperty[] }

const KIND = lazy<Record<string, string>>({
  booking_new: 'Reserva nueva',
  booking_modified: 'Reserva modificada',
  booking_cancelled: 'Cancelación',
  availability: 'Disponibilidad',
  rates: 'Precios',
  setup: 'Conexión',
  feed: 'Descarga de reservas',
  report_no_show: 'No presentado',
  report_invalid_card: 'Tarjeta no válida',
  report_cancel_card: 'Cancelación por tarjeta',
})

const opts = { preserveScroll: true, preserveState: true }
const when = (iso: string | null) => iso
  ? new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
  : t('nunca')

/** Pestaña «Canales» de Configuración: Booking, Airbnb, Expedia… a través de Channex. */
export default function ChannelsSettings({ data }: { data: ChannelsData }) {
  const [propId, setPropId] = useState(data.properties[0]?.id ?? '')
  const p = data.properties.find(x => x.id === propId) ?? data.properties[0]
  if (!p) return <section className="settings"><p className="muted">{t('Primero da de alta un alojamiento.')}</p></section>

  return (
    <section className="settings">
      <p className="muted">{t('Con Channex, las reservas de Booking.com, Airbnb, Expedia y demás canales entran solas en el planning, y la disponibilidad, los precios y las restricciones de cada noche se envían solos a todos los canales cada vez que algo cambia.')}</p>
      {data.simulated
        ? <p className="channel-notice">{t('Modo simulado: no se conecta con Channex de verdad. Sirve para probar con reservas de ejemplo. Para conectar de verdad hace falta la clave de API de Channex (CHANNEX_API_KEY).')}</p>
        : <p className="muted">{t('Webhook para Channex (eventos de reservas, con la cabecera X-Channex-Secret):')} <code className="secret">{data.webhook_url}</code></p>}
      {data.properties.length > 1 && (
        <div className="seg tabs" role="tablist">
          {data.properties.map(x => (
            <button key={x.id} role="tab" aria-selected={x.id === p.id} className={`btn ghost ${x.id === p.id ? 'on' : ''}`} onClick={() => setPropId(x.id)}>
              {x.name}{x.connection ? ' ●' : ''}
            </button>
          ))}
        </div>
      )}
      <SalesChannels key={`v-${p.id}`} p={p} simulated={data.simulated} />
      {p.connection
        ? <>
            <Status key={`s-${p.id}`} p={p} simulated={data.simulated} />
            {data.simulated && <Simulate p={p} />}
            <Mappings key={`m-${p.id}`} p={p} />
            <ToFix p={p} />
            <Log p={p} />
          </>
        : <Connect key={`c-${p.id}`} p={p} />}
    </section>
  )
}

const BRAND: Record<SalesChannelRow['code'], { bg: string; fg: string; mark: string }> = {
  booking: { bg: '#003580', fg: '#fff', mark: 'B.' },
  expedia: { bg: '#fddb32', fg: '#1a2b49', mark: 'E' },
  airbnb: { bg: '#ff385c', fg: '#fff', mark: 'A' },
  agoda: { bg: '#5a2d82', fg: '#fff', mark: 'a' },
  vrbo: { bg: '#245abc', fg: '#fff', mark: 'V' },
  google: { bg: '#fff', fg: '#4285f4', mark: 'G' },
}

/**
 * Canales de venta: cada OTA se conecta desde aquí. Con Channex de verdad se
 * abre su página de conexión dentro del PMS; en modo simulado basta el id.
 */
function SalesChannels({ p, simulated }: { p: ChannelProperty; simulated: boolean }) {
  const flash = usePage<Shared>().props.flash
  const [iframe, setIframe] = useState<{ label: string; url: string } | null>(null)
  useEffect(() => { if (flash.channel_iframe) setIframe(flash.channel_iframe) }, [flash.channel_iframe])
  const closeIframe = () => { setIframe(null); router.post(`/settings/channels/${p.id}/sales/update`, {}, opts) }
  const connected = p.sales.filter(s => s.status === 'active').length

  return (
    <div className="card">
      <header>
        <div>
          <h3>{t('Canales de venta')} {connected > 0 && <span className="tag good">{tn(connected, ':n conectado', ':n conectados')}</span>}</h3>
          <small className="muted">{t('Conecta tu cuenta de cada canal. Sus reservas entran solas en el planning y el canal recibe tus precios, disponibilidad y restricciones.')}</small>
        </div>
        {!simulated && p.connection && <button className="btn ghost sm" onClick={() => router.post(`/settings/channels/${p.id}/sales/update`, {}, opts)}>{t('Actualizar estado')}</button>}
      </header>
      <div className="sales-grid">
        {p.sales.map(s => <SalesTile key={s.code} p={p} s={s} simulated={simulated} />)}
      </div>
      {!p.connection && <small className="muted">{t('Al conectar el primer canal, el alojamiento se da de alta en Channex con sus tipologías y tarifas.')}</small>}
      {iframe && (
        <div className="overlay center" onPointerDown={e => e.target === e.currentTarget && closeIframe()}>
          <div className="modal channex-modal" role="dialog" aria-modal="true" aria-label={t('Conectar :ota', { ota: iframe.label })}>
            <header className="dr-head">
              <div><h2>{t('Conectar :ota', { ota: iframe.label })}</h2><p className="muted small">{t('Introduce los datos de tu cuenta en :ota y asocia tus habitaciones y tarifas. Al terminar, cierra esta ventana.', { ota: iframe.label })}</p></div>
              <button className="btn ghost icon" aria-label={t('Cerrar')} onClick={closeIframe}>✕</button>
            </header>
            <iframe src={iframe.url} title={t('Conectar :ota', { ota: iframe.label })} />
          </div>
        </div>
      )}
    </div>
  )
}

function SalesTile({ p, s, simulated }: { p: ChannelProperty; s: SalesChannelRow; simulated: boolean }) {
  const [asking, setAsking] = useState(false)
  const [sure, setSure] = useState(false)
  const f = useForm({ external_id: '' })
  const b = BRAND[s.code]
  const url = `/settings/channels/${p.id}/sales/${s.code}`
  // Google va con la cuenta de Channex: no hay id que pedir.
  const google = s.google
  const missing = google?.checklist.filter(c => !c.ok) ?? []
  const connect = () => (simulated && !google ? setAsking(true) : f.post(url, opts))
  const [copied, setCopied] = useState(false)
  const copy = (text: string) => navigator.clipboard?.writeText(text).then(() => { setCopied(true); setTimeout(() => setCopied(false), 1500) })

  return (
    <div className={`sales-tile ${s.status}`}>
      <div className="row gap">
        <span className="sales-logo" style={{ background: b.bg, color: b.fg }} aria-hidden>{b.mark}</span>
        <div className="grow">
          <b>{s.label}</b>
          <div>{s.status === 'active' ? <span className="tag good">{t('Conectado')}</span> : s.status === 'inactive' ? <span className="tag warn">{t('Desactivado')}</span> : <span className="tag">{t('Sin conectar')}</span>}</div>
        </div>
      </div>
      {s.status !== 'none' && <small className="muted">{s.external_id ? `${s.id_label}: ${s.external_id}` : s.title}</small>}
      {google && s.status !== 'active' && (
        <>
          <small className="muted">{t('Aparece gratis en la búsqueda de hoteles de Google y en Maps, y las reservas llegan a tu motor de reservas, sin comisión.')}</small>
          <ul className="g-check">
            {google.checklist.map(c => (
              <li key={c.key} className={c.ok ? 'ok' : 'no'}>
                <span aria-hidden>{c.ok ? '✓' : '✗'}</span> {c.label}
                {!c.ok && <> · <Link href={settingsHref(c.where)}>{t('Completar')}</Link></>}
              </li>
            ))}
          </ul>
        </>
      )}
      {google && s.status === 'active' && <small className="muted">{t('Google tarda al menos una semana en publicar un alojamiento nuevo. Las reservas llegan al motor de reservas y se marcan con origen «Google».')}</small>}
      {google?.booking_link && (
        <details className="g-link">
          <summary>{t('Enlace de reserva para Google')}</summary>
          <small className="muted">{t('Con la cuenta de Channex no hace falta. Si tienes tu propio Hotel Center, ponlo como enlace de reserva:')}</small>
          <code>{google.booking_link}</code>
          <button type="button" className="btn ghost sm" onClick={() => copy(google.booking_link!)}>{copied ? t('Copiado') : t('Copiar')}</button>
        </details>
      )}
      {s.status !== 'none' && !google && (
        <small>
          {s.tariff
            ? <>{s.tariff.own_prices ? t('Precios propios') : Number(s.tariff.percent) ? t('Tarifa base :p %', { p: (Number(s.tariff.percent) > 0 ? '+' : '') + Number(s.tariff.percent) }) : t('Tarifa base')}{Number(s.tariff.commission) ? ` · ${t('comisión :p %', { p: Number(s.tariff.commission) })}` : ''}</>
            : t('Tarifa base')}
          {' · '}<Link href={`/settings/prices/rates?property=${p.id}`}>{t('Cambiar')}</Link>
        </small>
      )}
      {s.stats && s.stats.reservations > 0 && (
        <small className="muted">{tn(s.stats.reservations, ':n reserva en el último año', ':n reservas en el último año')} · {eur(Number(s.stats.revenue))}{s.stats.upcoming ? ` · ${tn(s.stats.upcoming, ':n próxima', ':n próximas')}` : ''}</small>
      )}
      {asking && s.status !== 'active' ? (
        <form className="sales-ask" onSubmit={e => { e.preventDefault(); f.post(url, { ...opts, onSuccess: () => setAsking(false) }) }}>
          <label><Req>{t(':label en :ota', { label: s.id_label, ota: s.label })}</Req>
            <input autoFocus value={f.data.external_id} onChange={e => f.setData('external_id', e.target.value.trim())} placeholder="1234567" />
          </label>
          {f.errors.external_id && <span className="err">{f.errors.external_id}</span>}
          <div className="row gap"><button className="btn primary sm" disabled={f.processing || !f.data.external_id}>{t('Conectar')}</button><button type="button" className="btn ghost sm" onClick={() => setAsking(false)}>{t('Cancelar')}</button></div>
        </form>
      ) : (
        <div className="row gap wrap">
          {s.status !== 'active'
            ? <button className="btn primary sm" disabled={f.processing || missing.length > 0} title={missing.length ? t('Completa antes lo que pide Google.') : undefined} onClick={connect}>{f.processing ? t('Abriendo…') : t('Conectar')}</button>
            : !simulated && <button className="btn ghost sm" disabled={f.processing} onClick={connect}>{t('Gestionar')}</button>}
          {s.status === 'active' && (sure
            ? <><button className="btn danger sm" onClick={() => router.delete(url, { ...opts, onFinish: () => setSure(false) })}>{t('Sí, desconectar')}</button><button className="btn ghost sm" onClick={() => setSure(false)}>{t('No')}</button></>
            : <button className="btn ghost sm" onClick={() => setSure(true)}>{t('Desconectar')}</button>)}
        </div>
      )}
    </div>
  )
}

function Connect({ p }: { p: ChannelProperty }) {
  const [existing, setExisting] = useState(false)
  const f = useForm({ channex_property_id: '' })
  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.post(`/settings/channels/${p.id}`, opts) }}>
      <header><div><h3>{t('Conectar :name', { name: p.name })}</h3><small className="muted">{t('Avanzado: también se hace solo al conectar el primer canal de venta.')}</small></div></header>
      <p className="muted">{t('Se crea el alojamiento en Channex con un tipo de habitación por tipología y una tarifa por cada plan de tarifa. Después, en Channex, se conecta cada canal (Booking.com, Airbnb…) y se asocian sus habitaciones.')}</p>
      <label className="check"><input type="checkbox" checked={existing} onChange={e => setExisting(e.target.checked)} />{t('Ya lo tengo dado de alta en Channex')}</label>
      {existing && (
        <label>{t('Id de la propiedad en Channex')}
          <input value={f.data.channex_property_id} onChange={e => f.setData('channex_property_id', e.target.value.trim())} placeholder="716305c4-561a-4561-a187-7f5b8aeb5920" />
          {f.errors.channex_property_id && <span className="err">{f.errors.channex_property_id}</span>}
          <small className="muted">{t('Solo se enlaza: luego indicas a qué tipo de habitación y tarifa de Channex corresponde cada tipología.')}</small>
        </label>
      )}
      <div><button className="btn primary" disabled={f.processing || (existing && !f.data.channex_property_id)}>{t('Conectar con Channex')}</button></div>
    </form>
  )
}

function Status({ p, simulated }: { p: ChannelProperty; simulated: boolean }) {
  const c = p.connection!
  const [busy, setBusy] = useState(false)
  const [sure, setSure] = useState(false)
  const post = (url: string, method: 'post' | 'put' | 'delete' = 'post', data: Record<string, unknown> = {}) =>
    router[method](`/settings/channels/${p.id}${url}`, data as never, { ...opts, onStart: () => setBusy(true), onFinish: () => { setBusy(false); setSure(false) } })

  return (
    <div className="card">
      <header>
        <div>
          <h3>{t('Channex')} {c.active ? <span className="tag good">{t('Sincronizando')}</span> : <span className="tag warn">{t('En pausa')}</span>}</h3>
          <small className="muted">{t('Propiedad')} <code>{c.channex_property_id}</code>{simulated ? ` · ${t('simulado')}` : ''}</small>
        </div>
        <button className="btn ghost sm" disabled={busy} onClick={() => post('/active', 'put', { active: !c.active })}>{c.active ? t('Pausar') : t('Reanudar')}</button>
      </header>
      <dl className="facts">
        <dt>{t('Último envío')}</dt><dd>{when(c.last_push_at)}{c.pending ? ` · ${tn(c.pending, ':n cambio pendiente', ':n cambios pendientes')}` : ''}</dd>
        <dt>{t('Última recogida de reservas')}</dt><dd>{when(c.last_pull_at)}</dd>
      </dl>
      {c.last_error && <p className="err">{c.last_error}</p>}
      <div className="row gap wrap">
        <button className="btn primary sm" disabled={busy || !c.active} onClick={() => post('/send')}>{t('Enviar disponibilidad y precios')}</button>
        <button className="btn ghost sm" disabled={busy || !c.active} onClick={() => post('/receive')}>{t('Recoger reservas')}</button>
        <button className="btn ghost sm" disabled={busy} onClick={() => post('/structure')}>{t('Crear en Channex lo que falte')}</button>
        {sure
          ? <><button className="btn danger sm" disabled={busy} onClick={() => post('', 'delete')}>{t('Sí, desconectar')}</button><button className="btn ghost sm" onClick={() => setSure(false)}>{t('No')}</button></>
          : <button className="btn ghost sm" onClick={() => setSure(true)}>{t('Desconectar')}</button>}
      </div>
      <small className="muted">{t('Los cambios se envían solos cada minuto. Las reservas entran al momento por el webhook y, si alguno se pierde, en la siguiente pasada.')}</small>
    </div>
  )
}

function Simulate({ p }: { p: ChannelProperty }) {
  const [busy, setBusy] = useState(false)
  const send = (action: 'new' | 'cancel', ota?: string) =>
    router.post(`/settings/channels/${p.id}/simulate`, { action, ...(ota ? { ota } : {}) }, { ...opts, onStart: () => setBusy(true), onFinish: () => setBusy(false) })
  return (
    <div className="card">
      <header><div><h3>{t('Probar')}</h3><small className="muted">{t('Reservas de ejemplo, como si llegasen de cada canal.')}</small></div></header>
      <div className="row gap wrap">
        {['Booking.com', 'Airbnb', 'Expedia'].map(o => (
          <button key={o} className="btn ghost sm" disabled={busy} onClick={() => send('new', o)}>{t('Reserva de :ota', { ota: o })}</button>
        ))}
        <button className="btn ghost sm" disabled={busy} onClick={() => send('cancel')}>{t('Cancelar la última')}</button>
      </div>
    </div>
  )
}

function Mappings({ p }: { p: ChannelProperty }) {
  return (
    <div className="card">
      <header><div><h3>{t('Correspondencias')}</h3><small className="muted">{t('Qué tipo de habitación y qué tarifa de Channex es cada tipología y cada plan. Se rellenan solas al crear el alojamiento en Channex.')}</small></div></header>
      <table className="data">
        <thead><tr><th>{t('Tipología')}</th><th>{t('En Channex')}</th><th>{t('Id')}</th></tr></thead>
        <tbody>
          {p.rows.map(r => <MappingRow key={`${r.kind}-${r.unit_type_id}-${r.rate_plan_id}-${r.tariff}`} p={p} r={r} />)}
        </tbody>
      </table>
    </div>
  )
}

function MappingRow({ p, r }: { p: ChannelProperty; r: ChannelRow }) {
  const f = useForm({ kind: r.kind, unit_type_id: r.unit_type_id, rate_plan_id: r.rate_plan_id, tariff: r.tariff, channex_id: r.channex_id ?? '' })
  return (
    <tr className={r.kind === 'rate' ? 'sub' : ''}>
      <td>
        {r.kind === 'room'
          ? <><b>{r.unit_type}</b> <small className="muted">{tn(r.units, ':n unidad', ':n unidades')}</small></>
          : <span style={{ paddingLeft: 16 }}>{r.rate_plan ?? t('Precio de la noche (sin planes)')}{r.tariff_label && <span className="tag"> {r.tariff_label}</span>}{!r.active && <small className="muted"> · {t('desactivado: venta cerrada')}</small>}</span>}
      </td>
      <td>{r.kind === 'room' ? t('Tipo de habitación') : t('Tarifa')}</td>
      <td>
        <form className="row gap" onSubmit={e => { e.preventDefault(); f.put(`/settings/channels/${p.id}/mappings`, opts) }}>
          <input value={f.data.channex_id} onChange={e => f.setData('channex_id', e.target.value.trim())} placeholder={t('sin asociar')} aria-label={t('Id en Channex')} style={{ minWidth: 220, fontFamily: 'ui-monospace, monospace', fontSize: 12 }} />
          {f.isDirty && <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>}
        </form>
        {f.errors.channex_id && <span className="err">{f.errors.channex_id}</span>}
      </td>
    </tr>
  )
}

/** Cambios hechos en el PMS sobre reservas de OTA que el canal no ha recibido. */
function ToFix({ p }: { p: ChannelProperty }) {
  const ui = useUi()
  if (!p.to_fix.length) return null
  return (
    <div className="card">
      <header><div><h3>{t('Cambios por hacer en los canales')}</h3><small className="muted">{t('Reservas de OTA cambiadas aquí. Channex no deja comunicar estos cambios: hazlos en la extranet o app de cada canal y márcalos como hechos en la reserva.')}</small></div></header>
      <table className="data">
        <tbody>
          {p.to_fix.map(x => (
            <tr key={x.id}>
              <td className="nowrap"><button className="link-btn" onClick={() => ui.openReservation(x.id)}>{x.code}</button><br /><small className="muted">{CHANNELS[x.channel as keyof typeof CHANNELS]?.label ?? x.channel}{x.channel_ref ? ` · ${x.channel_ref}` : ''}</small></td>
              <td>{x.holder}{x.unit ? <small className="muted"> · {x.unit}</small> : null}<ul className="plain">{x.lines.map(l => <li key={l}><small>{l}</small></li>)}</ul></td>
              <td className="nowrap"><small className="muted">{x.at ? when(x.at) : ''}{x.by ? <><br />{x.by}</> : null}</small></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

function Log({ p }: { p: ChannelProperty }) {
  const ui = useUi()
  const errors = p.events.filter(e => e.status === 'error' && e.direction === 'in')
  return (
    <div className="card">
      <header><div><h3>{t('Actividad')}</h3><small className="muted">{t('Lo último que ha entrado y salido.')}</small></div></header>
      {errors.length > 0 && <p className="err">{tn(errors.length, ':n reserva de los canales no ha podido entrar. Se reintenta sola: revisa el motivo abajo.', ':n reservas de los canales no han podido entrar. Se reintentan solas: revisa el motivo abajo.')}</p>}
      {p.events.length === 0
        ? <p className="muted">{t('Todavía no hay actividad.')}</p>
        : <table className="data channel-log">
            <tbody>
              {p.events.map(e => (
                <tr key={e.id} className={e.status === 'error' ? 'bad' : ''}>
                  <td className="nowrap"><small className="muted">{when(e.at)}</small></td>
                  <td className="nowrap">{e.direction === 'in' ? '↓' : '↑'} {KIND[e.kind] ?? e.kind}</td>
                  <td>
                    {e.status === 'error' && <span className="tag bad">{t('Error')}</span>} {e.message}
                    {e.attempts > 1 && <small className="muted"> · {tn(e.attempts, ':n intento', ':n intentos')}</small>}
                    {e.reservation_id && e.status === 'ok' && <> <button className="link-btn" onClick={() => ui.openReservation(e.reservation_id!)}>{t('Ver reserva')}</button></>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>}
    </div>
  )
}
