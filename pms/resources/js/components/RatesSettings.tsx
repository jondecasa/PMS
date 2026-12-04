import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { eur, fmtDay, fromIso } from '../lib'
import { lazy, t, tn } from '../i18n'

export interface RatePlanRow {
  id: string; name: string; board: string; refundable: boolean; percent: string; per_guest: string
  is_default: boolean; active: boolean; reservations: number
  online: boolean; description: string | null; cancel_days: number | null
}
export interface SeasonRow {
  id: string; name: string; unit_type_id: string | null; price: string | null; percent: string | null
  min_stay: number | null; closed_to_arrival: boolean; closed_to_departure: boolean; starts_on: string; ends_on: string
}
export interface PropertyRates { id: string; name: string; weekend_percent: string; plans: RatePlanRow[]; seasons: SeasonRow[] }

export const BOARDS: Record<string, string> = lazy({
  none: 'Solo alojamiento',
  breakfast: 'Con desayuno',
  half: 'Media pensión',
  full: 'Pensión completa',
})

const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)
const opts = { preserveScroll: true, preserveState: true }
const num = (v: string) => v.replace(',', '.')
const signed = (p: string | number) => { const n = +p; return `${n > 0 ? '+' : ''}${n % 1 ? n.toFixed(1) : n} %` }
const fmtDate = (iso: string) => fmtDay(fromIso(iso))

/** Borrar en dos pasos, sin diálogo del navegador. */
function DeleteButton({ url, label }: { url: string; label: string }) {
  const [sure, setSure] = useState(false)
  return sure
    ? <><button className="btn danger sm" onClick={() => router.delete(url, { ...opts, onFinish: () => setSure(false) })}>{t('Sí, borrar')}</button><button className="btn ghost sm" onClick={() => setSure(false)}>{t('No')}</button></>
    : <button className="btn ghost sm" onClick={() => setSure(true)} aria-label={label}>{t('Borrar')}</button>
}

/** Pestaña «Tarifas» de Configuración. */
export default function RatesSettings({ rates, types }: { rates: PropertyRates[]; types: { id: string; name: string }[] }) {
  const [propId, setPropId] = useState(rates[0]?.id ?? '')
  const p = rates.find(r => r.id === propId) ?? rates[0]
  if (!p) return <section className="settings"><p className="muted">{t('Primero da de alta un alojamiento.')}</p></section>

  return (
    <section className="settings">
      <p className="muted">{t('El precio de cada noche sale del precio base de la unidad (o de su tipología), cambia según la temporada y el fin de semana, suma las personas de más y, al final, aplica el plan de tarifa elegido. Las reservas ya hechas no cambian.')}</p>
      {rates.length > 1 && (
        <div className="seg tabs" role="tablist">
          {rates.map(r => <button key={r.id} role="tab" aria-selected={r.id === p.id} className={`btn ghost ${r.id === p.id ? 'on' : ''}`} onClick={() => setPropId(r.id)}>{r.name}</button>)}
        </div>
      )}
      <Weekend key={`w-${p.id}`} p={p} />
      <Plans key={`p-${p.id}`} p={p} />
      <Seasons key={`s-${p.id}`} p={p} types={types} />
    </section>
  )
}

function Weekend({ p }: { p: PropertyRates }) {
  const f = useForm({ weekend_percent: String(+p.weekend_percent) })
  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/tarifas/alojamiento/${p.id}`, opts) }}>
      <header><h3>{t('Fin de semana')}</h3></header>
      <div className="row gap wrap">
        <label>{t('Viernes y sábado (%)')}<input inputMode="decimal" value={f.data.weekend_percent} onChange={e => f.setData('weekend_percent', num(e.target.value))} style={{ maxWidth: 120 }} /></label>
        <button className="btn primary sm" disabled={f.processing || !f.isDirty}>{t('Guardar')}</button>
      </div>
      <Err m={f.errors.weekend_percent} />
      <small className="muted">{t('Se aplica a las noches de viernes y sábado, también en temporada. 0 = sin recargo.')}</small>
    </form>
  )
}

// ---------- planes ----------

function Plans({ p }: { p: PropertyRates }) {
  const [editing, setEditing] = useState<RatePlanRow | 'new' | null>(null)
  return (
    <div className="card">
      <header>
        <div><h3>{t('Planes de tarifa')}</h3><small className="muted">{t('Lo que elige el huésped: estándar, no reembolsable, con desayuno… Sin planes se cobra el precio de la noche tal cual.')}</small></div>
        <button className="btn ghost sm" onClick={() => setEditing('new')}>{t('Nuevo plan')}</button>
      </header>
      {editing && <PlanForm key={editing === 'new' ? 'new' : editing.id} propertyId={p.id} plan={editing === 'new' ? null : editing} onDone={() => setEditing(null)} />}
      {p.plans.length === 0 ? <p className="muted small">{t('Sin planes de tarifa.')}</p> : (
        <table className="data">
          <thead><tr><th>{t('Plan')}</th><th>{t('Régimen')}</th><th>{t('Ajuste')}</th><th>{t('Por persona y noche')}</th><th /></tr></thead>
          <tbody>
            {p.plans.map(pl => (
              <tr key={pl.id} className={pl.active ? '' : 'dim-row'}>
                <td>
                  <b>{pl.name}</b> {pl.is_default && <span className="tag good">{t('Por defecto')}</span>}{!pl.active && <span className="tag warn">{t('Desactivado')}</span>}
                  <br /><small className="muted">{!pl.refundable ? t('No reembolsable') : pl.cancel_days != null ? tn(pl.cancel_days, 'Cancelación gratis hasta :n día antes', 'Cancelación gratis hasta :n días antes') : t('Reembolsable')}{pl.online ? '' : ` · ${t('no se vende en la web')}`}{pl.reservations ? ` · ${tn(pl.reservations, ':n reserva', ':n reservas')}` : ''}</small>
                </td>
                <td>{BOARDS[pl.board] ?? pl.board}</td>
                <td>{+pl.percent ? signed(pl.percent) : '—'}</td>
                <td>{+pl.per_guest ? eur(pl.per_guest) : '—'}</td>
                <td className="num">
                  <button className="btn ghost sm" onClick={() => setEditing(pl)}>{t('Editar')}</button>
                  {pl.reservations === 0 && <DeleteButton url={`/configuracion/tarifas/planes/${pl.id}`} label={t('Borrar :name', { name: pl.name })} />}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

function PlanForm({ propertyId, plan, onDone }: { propertyId: string; plan: RatePlanRow | null; onDone: () => void }) {
  const f = useForm({
    property_id: propertyId, name: plan?.name ?? '', board: plan?.board ?? 'none', refundable: plan?.refundable ?? true,
    percent: plan ? String(+plan.percent) : '0', per_guest: plan ? String(+plan.per_guest) : '0',
    is_default: plan?.is_default ?? false, active: plan?.active ?? true,
    online: plan?.online ?? true, description: plan?.description ?? '', cancel_days: plan?.cancel_days != null ? String(plan.cancel_days) : '',
  })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const o = { ...opts, onSuccess: onDone }
    if (plan) {
      f.transform(({ property_id: _, ...d }) => d)
      f.put(`/configuracion/tarifas/planes/${plan.id}`, o)
    } else {
      f.post('/configuracion/tarifas/planes', o)
    }
  }
  return (
    <form className="panel-form inline" onSubmit={submit}>
      <h3>{plan ? t('Editar :name', { name: plan.name }) : t('Nuevo plan')}</h3>
      <div className="grid2">
        <label>{t('Nombre')}<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('No reembolsable')} autoFocus /><Err m={f.errors.name} /></label>
        <label>{t('Régimen')}
          <select value={f.data.board} onChange={e => f.setData('board', e.target.value)}>
            {Object.entries(BOARDS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
          </select>
        </label>
        <label>{t('Ajuste sobre el precio de la noche (%)')}<input inputMode="decimal" value={f.data.percent} onChange={e => f.setData('percent', num(e.target.value))} placeholder="-10" /><Err m={f.errors.percent} /></label>
        <label>{t('Suplemento por persona y noche (€)')}<input inputMode="decimal" value={f.data.per_guest} onChange={e => f.setData('per_guest', num(e.target.value))} placeholder="12" /><Err m={f.errors.per_guest} /></label>
        <label className="check"><input type="checkbox" checked={f.data.refundable} onChange={e => f.setData('refundable', e.target.checked)} /><span>{t('Reembolsable')}</span></label>
        <label className="check"><input type="checkbox" checked={f.data.is_default} onChange={e => f.setData('is_default', e.target.checked)} /><span>{t('Plan por defecto')}</span></label>
        {plan && !f.data.is_default && <label className="check"><input type="checkbox" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} /><span>{t('Activo (se puede elegir al reservar)')}</span></label>}
        {f.data.refundable && (
          <label>{t('Cancelación gratuita hasta (días antes de la llegada)')}
            <input type="number" min={0} max={365} value={f.data.cancel_days} onChange={e => f.setData('cancel_days', e.target.value)} placeholder={t('vacío = sin plazo')} /><Err m={f.errors.cancel_days} />
          </label>
        )}
        <label className="check"><input type="checkbox" checked={f.data.online} onChange={e => f.setData('online', e.target.checked)} /><span>{t('Se vende en el motor de reservas')}</span></label>
      </div>
      <label>{t('Texto para el huésped (opcional)')}<input value={f.data.description} maxLength={300} onChange={e => f.setData('description', e.target.value)} placeholder={t('Desayuno buffet de 8:00 a 11:00 incluido.')} /><Err m={f.errors.description} /></label>
      <small className="muted">{t('Ejemplos: «No reembolsable» con −10 %; «Con desayuno» con 12 € por persona y noche.')}</small>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}

// ---------- temporadas ----------

function Seasons({ p, types }: { p: PropertyRates; types: { id: string; name: string }[] }) {
  const [editing, setEditing] = useState<SeasonRow | 'new' | null>(null)
  const typeName = (id: string | null) => (id ? types.find(ty => ty.id === id)?.name ?? '—' : t('Todas'))
  return (
    <div className="card">
      <header>
        <div><h3>{t('Temporadas y fechas especiales')}</h3><small className="muted">{t('Precio propio y restricciones por fechas. Si se solapan, manda la de una tipología concreta y, si no, la más corta.')}</small></div>
        <button className="btn ghost sm" onClick={() => setEditing('new')}>{t('Nueva temporada')}</button>
      </header>
      {editing && <SeasonForm key={editing === 'new' ? 'new' : editing.id} propertyId={p.id} season={editing === 'new' ? null : editing} types={types} onDone={() => setEditing(null)} />}
      {p.seasons.length === 0 ? <p className="muted small">{t('Sin temporadas: se cobra el precio base todo el año.')}</p> : (
        <table className="data">
          <thead><tr><th>{t('Temporada')}</th><th>{t('Noches')}</th><th>{t('Tipología')}</th><th>{t('Precio')}</th><th>{t('Restricciones')}</th><th /></tr></thead>
          <tbody>
            {p.seasons.map(s => (
              <tr key={s.id}>
                <td><b>{s.name}</b></td>
                <td>{fmtDate(s.starts_on)} – {fmtDate(s.ends_on)}</td>
                <td>{typeName(s.unit_type_id)}</td>
                <td>{s.price != null ? t(':price / noche', { price: eur(s.price) }) : s.percent != null ? signed(s.percent) : <span className="muted">{t('El base')}</span>}</td>
                <td>{[
                  s.min_stay ? tn(s.min_stay, 'Mínimo :n noche', 'Mínimo :n noches') : null,
                  s.closed_to_arrival ? t('Sin llegadas') : null,
                  s.closed_to_departure ? t('Sin salidas') : null,
                ].filter(Boolean).join(' · ') || <span className="muted">—</span>}</td>
                <td className="num">
                  <button className="btn ghost sm" onClick={() => setEditing(s)}>{t('Editar')}</button>
                  <DeleteButton url={`/configuracion/tarifas/temporadas/${s.id}`} label={t('Borrar :name', { name: s.name })} />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

function SeasonForm({ propertyId, season, types, onDone }: { propertyId: string; season: SeasonRow | null; types: { id: string; name: string }[]; onDone: () => void }) {
  const f = useForm({
    property_id: propertyId, name: season?.name ?? '', unit_type_id: season?.unit_type_id ?? '',
    starts_on: season?.starts_on ?? '', ends_on: season?.ends_on ?? '',
    mode: season?.price != null ? 'price' : season?.percent != null ? 'percent' : 'none',
    price: season?.price != null ? String(+season.price) : '', percent: season?.percent != null ? String(+season.percent) : '',
    min_stay: season?.min_stay ? String(season.min_stay) : '',
    closed_to_arrival: season?.closed_to_arrival ?? false, closed_to_departure: season?.closed_to_departure ?? false,
  })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const o = { ...opts, onSuccess: onDone }
    if (season) {
      f.transform(({ property_id: _, ...d }) => d)
      f.put(`/configuracion/tarifas/temporadas/${season.id}`, o)
    } else {
      f.post('/configuracion/tarifas/temporadas', o)
    }
  }
  return (
    <form className="panel-form inline" onSubmit={submit}>
      <h3>{season ? t('Editar :name', { name: season.name }) : t('Nueva temporada')}</h3>
      <div className="grid2">
        <label>{t('Nombre')}<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('Verano, Semana Santa, Feria…')} autoFocus /><Err m={f.errors.name} /></label>
        <label>{t('Tipología')}
          <select value={f.data.unit_type_id} onChange={e => f.setData('unit_type_id', e.target.value)}>
            <option value="">{t('Todas')}</option>
            {types.map(ty => <option key={ty.id} value={ty.id}>{ty.name}</option>)}
          </select>
        </label>
        <label>{t('Primera noche')}<input type="date" value={f.data.starts_on} onChange={e => f.setData('starts_on', e.target.value)} /><Err m={f.errors.starts_on} /></label>
        <label>{t('Última noche')}<input type="date" value={f.data.ends_on} min={f.data.starts_on || undefined} onChange={e => f.setData('ends_on', e.target.value)} /><Err m={f.errors.ends_on} /></label>
        <label>{t('Precio')}
          <select value={f.data.mode} onChange={e => f.setData('mode', e.target.value)}>
            <option value="none">{t('El base (solo restricciones)')}</option>
            <option value="price">{t('Precio fijo por noche')}</option>
            <option value="percent">{t('% sobre el precio base')}</option>
          </select>
        </label>
        {f.data.mode === 'price' && <label>{t('Precio por noche (€)')}<input inputMode="decimal" value={f.data.price} onChange={e => f.setData('price', num(e.target.value))} /><Err m={f.errors.price} /></label>}
        {f.data.mode === 'percent' && <label>{t('Ajuste (%)')}<input inputMode="decimal" value={f.data.percent} onChange={e => f.setData('percent', num(e.target.value))} placeholder="25" /><Err m={f.errors.percent} /></label>}
        {f.data.mode === 'none' && <span />}
        <label>{t('Estancia mínima (noches)')}<input type="number" min={1} max={60} value={f.data.min_stay} onChange={e => f.setData('min_stay', e.target.value)} placeholder={t('Sin mínimo')} /><Err m={f.errors.min_stay} /></label>
        <span />
        <label className="check"><input type="checkbox" checked={f.data.closed_to_arrival} onChange={e => f.setData('closed_to_arrival', e.target.checked)} /><span>{t('Cerrado a llegadas')}</span></label>
        <label className="check"><input type="checkbox" checked={f.data.closed_to_departure} onChange={e => f.setData('closed_to_departure', e.target.checked)} /><span>{t('Cerrado a salidas')}</span></label>
      </div>
      <small className="muted">{t('La estancia mínima y el cierre a llegadas cuentan según el día de llegada; el cierre a salidas, según el de salida. Recepción puede saltárselas al reservar.')}</small>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}
