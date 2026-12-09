import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { intlLocale, lazy, t, tn } from '../i18n'
import { useUi } from './Layout'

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
export interface ChannelProperty {
  id: string; name: string
  connection: null | {
    channex_property_id: string; active: boolean; last_push_at: string | null; last_pull_at: string | null
    last_error: string | null; pending: number
  }
  rows: ChannelRow[]
  events: ChannelEventRow[]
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
      {p.connection
        ? <>
            <Status key={`s-${p.id}`} p={p} simulated={data.simulated} />
            {data.simulated && <Simulate p={p} />}
            <Mappings key={`m-${p.id}`} p={p} />
            <Log p={p} />
          </>
        : <Connect key={`c-${p.id}`} p={p} />}
    </section>
  )
}

function Connect({ p }: { p: ChannelProperty }) {
  const [existing, setExisting] = useState(false)
  const f = useForm({ channex_property_id: '' })
  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.post(`/configuracion/canales/${p.id}`, opts) }}>
      <header><h3>{t('Conectar :name', { name: p.name })}</h3></header>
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
    router[method](`/configuracion/canales/${p.id}${url}`, data as never, { ...opts, onStart: () => setBusy(true), onFinish: () => { setBusy(false); setSure(false) } })

  return (
    <div className="card">
      <header>
        <div>
          <h3>{t('Channex')} {c.active ? <span className="tag good">{t('Sincronizando')}</span> : <span className="tag warn">{t('En pausa')}</span>}</h3>
          <small className="muted">{t('Propiedad')} <code>{c.channex_property_id}</code>{simulated ? ` · ${t('simulado')}` : ''}</small>
        </div>
        <button className="btn ghost sm" disabled={busy} onClick={() => post('/activa', 'put', { active: !c.active })}>{c.active ? t('Pausar') : t('Reanudar')}</button>
      </header>
      <dl className="facts">
        <dt>{t('Último envío')}</dt><dd>{when(c.last_push_at)}{c.pending ? ` · ${tn(c.pending, ':n cambio pendiente', ':n cambios pendientes')}` : ''}</dd>
        <dt>{t('Última recogida de reservas')}</dt><dd>{when(c.last_pull_at)}</dd>
      </dl>
      {c.last_error && <p className="err">{c.last_error}</p>}
      <div className="row gap wrap">
        <button className="btn primary sm" disabled={busy || !c.active} onClick={() => post('/enviar')}>{t('Enviar disponibilidad y precios')}</button>
        <button className="btn ghost sm" disabled={busy || !c.active} onClick={() => post('/recibir')}>{t('Recoger reservas')}</button>
        <button className="btn ghost sm" disabled={busy} onClick={() => post('/estructura')}>{t('Crear en Channex lo que falte')}</button>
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
    router.post(`/configuracion/canales/${p.id}/simular`, { action, ...(ota ? { ota } : {}) }, { ...opts, onStart: () => setBusy(true), onFinish: () => setBusy(false) })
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
        <form className="row gap" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/canales/${p.id}/correspondencias`, opts) }}>
          <input value={f.data.channex_id} onChange={e => f.setData('channex_id', e.target.value.trim())} placeholder={t('sin asociar')} aria-label={t('Id en Channex')} style={{ minWidth: 220, fontFamily: 'ui-monospace, monospace', fontSize: 12 }} />
          {f.isDirty && <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>}
        </form>
        {f.errors.channex_id && <span className="err">{f.errors.channex_id}</span>}
      </td>
    </tr>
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
