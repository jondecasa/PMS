import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { eur } from '../lib'
import { lazy, t, tn } from '../i18n'
import Req from './Req'

export interface RatePlanRow {
  id: string; name: string; board: string; refundable: boolean; percent: string; per_guest: string
  is_default: boolean; active: boolean; reservations: number
  online: boolean; description: string | null; cancel_days: number | null
}
export interface PropertyRates { id: string; name: string; weekend_percent: string; plans: RatePlanRow[] }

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
      <div className="card">
        <header>
          <div><h3>{t('Restricciones por fechas')}</h3><small className="muted">{t('Estancia mínima y cierres a llegadas o salidas por periodos, en un calendario.')}</small></div>
          <Link className="btn ghost sm" href={`/configuracion/precios/restricciones?property=${p.id}`}>{t('Abrir restricciones')}</Link>
        </header>
      </div>
    </section>
  )
}

function Weekend({ p }: { p: PropertyRates }) {
  const f = useForm({ weekend_percent: String(+p.weekend_percent) })
  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/tarifas/alojamiento/${p.id}`, opts) }}>
      <header><h3>{t('Fin de semana')}</h3></header>
      <div className="row gap wrap">
        <label><Req>{t('Viernes y sábado (%)')}</Req><input inputMode="decimal" value={f.data.weekend_percent} onChange={e => f.setData('weekend_percent', num(e.target.value))} style={{ maxWidth: 120 }} /></label>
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
        <label><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('No reembolsable')} autoFocus /><Err m={f.errors.name} /></label>
        <label><Req>{t('Régimen')}</Req>
          <select value={f.data.board} onChange={e => f.setData('board', e.target.value)}>
            {Object.entries(BOARDS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
          </select>
        </label>
        <label><Req>{t('Ajuste sobre el precio de la noche (%)')}</Req><input inputMode="decimal" value={f.data.percent} onChange={e => f.setData('percent', num(e.target.value))} placeholder="-10" /><Err m={f.errors.percent} /></label>
        <label><Req>{t('Suplemento por persona y noche (€)')}</Req><input inputMode="decimal" value={f.data.per_guest} onChange={e => f.setData('per_guest', num(e.target.value))} placeholder="12" /><Err m={f.errors.per_guest} /></label>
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
