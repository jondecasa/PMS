import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../../components/Layout'
import PricesNav, { DeleteButton, Err, formOpts, type PricesCommon } from '../../components/PricesNav'
import YearCalendar from '../../components/YearCalendar'
import { fmtDay, fromIso } from '../../lib'
import { t, tn } from '../../i18n'
import Req from '../../components/Req'

interface Period {
  id: string; name: string; unit_type_id: string | null; starts_on: string; ends_on: string
  min_stay: number | null; closed_to_arrival: boolean; closed_to_departure: boolean
}
interface DayRule { min: number; cta: boolean; ctd: boolean }

interface Props extends PricesCommon {
  year: number
  today: string
  /** Tipología elegida para ver el calendario (null: las restricciones de todas). */
  type: string | null
  days: Record<string, DayRule>
  periods: Period[]
}

const fmtIso = (iso: string) => fmtDay(fromIso(iso))
const period = (from: string, to: string) => (from === to ? fmtIso(from) : `${fmtIso(from)} – ${fmtIso(to)}`)

/**
 * Restricciones por periodos: se elige un periodo en el calendario del año
 * arrastrando sobre los días y se le pone la estancia mínima (y, si hace
 * falta, cerrado a llegadas o a salidas). Van a la web y a los canales.
 */
export default function Restrictions(props: Props) {
  const { properties, property, unit_types: types, year, type, days, periods } = props
  const [editing, setEditing] = useState<Period | { from: string; to: string } | null>(null)
  const typeName = (id: string | null) => (id ? types.find(ty => ty.id === id)?.name ?? '—' : t('Todas'))
  const go = (params: { year?: number; type?: string | null }) =>
    router.get('/configuracion/precios/restricciones', { property: property.id, year: params.year ?? year, ...(('type' in params ? params.type : type) ? { type: 'type' in params ? params.type : type } : {}) }, { preserveScroll: true, preserveState: true })
  const selected = editing ? ('id' in editing ? { from: editing.starts_on, to: editing.ends_on } : editing) : null
  const upcoming = periods.filter(p => p.ends_on >= props.today)

  return (
    <Layout title={t('Restricciones')}>
      <PricesNav current="restricciones" properties={properties} propertyId={property.id} />

      <section className="card">
        <header>
          <div><h3>{t('Restricciones por periodos')}</h3><small className="muted">{t('Arrastra sobre el calendario para elegir un periodo y ponerle una estancia mínima o cerrarlo a llegadas o salidas. Se envían a la web y a los canales.')}</small></div>
        </header>
        {editing
          ? <RestrictionForm key={'id' in editing ? editing.id : `${editing.from}-${editing.to}`} propertyId={property.id} types={types} defaultType={type} value={editing} onDone={() => setEditing(null)} />
          : <p className="muted small">{t('Elige los días en el calendario de abajo.')}</p>}
      </section>

      <section className="card">
        <header>
          <div className="row gap">
            <button className="btn ghost icon" aria-label={t('Año anterior')} onClick={() => go({ year: year - 1 })}>‹</button>
            <h3>{year}</h3>
            <button className="btn ghost icon" aria-label={t('Año siguiente')} onClick={() => go({ year: year + 1 })}>›</button>
          </div>
          <label className="row gap">{t('Ver')}
            <select value={type ?? ''} onChange={e => go({ type: e.target.value || null })} style={{ width: 'auto' }}>
              <option value="">{t('Todas las tipologías')}</option>
              {types.map(ty => <option key={ty.id} value={ty.id}>{ty.name}</option>)}
            </select>
          </label>
        </header>
        <div className="legend">
          <span><i className="min-key" />{t('Estancia mínima (el número, en noches)')}</span>
          <span><i className="cta-key" />{t('Cerrado a llegadas')}</span>
          <span><i className="ctd-key" />{t('Cerrado a salidas')}</span>
        </div>
        <YearCalendar year={year} today={props.today} selected={selected} onRange={(from, to) => setEditing({ from, to })}
          look={iso => {
            const r = days[iso]
            if (!r) return {}
            return {
              className: `restr ${r.cta ? 'cta' : ''} ${r.ctd ? 'ctd' : ''}`,
              style: r.min > 1 ? { background: `color-mix(in srgb, #e0a400 ${Math.min(90, 20 + r.min * 10)}%, var(--bg))` } : undefined,
              label: [r.min > 1 ? tn(r.min, 'mínimo :n noche', 'mínimo :n noches') : null, r.cta ? t('sin llegadas') : null, r.ctd ? t('sin salidas') : null].filter(Boolean).join(' · '),
              content: r.min > 1 ? <small className="min-n">{r.min}</small> : null,
            }
          }} />
      </section>

      <section className="card">
        <header><div><h3>{t('Periodos')}</h3><small className="muted">{t('Si se solapan, cada día manda la estancia mínima más alta.')}</small></div></header>
        {upcoming.length === 0 ? <p className="muted small">{t('Sin restricciones: se puede reservar cualquier noche.')}</p> : (
          <table className="data">
            <thead><tr><th>{t('Periodo')}</th><th>{t('Nombre')}</th><th>{t('Tipología')}</th><th>{t('Restricciones')}</th><th /></tr></thead>
            <tbody>
              {upcoming.map(p => (
                <tr key={p.id}>
                  <td className="nowrap">{period(p.starts_on, p.ends_on)}</td>
                  <td>{p.name}</td>
                  <td>{typeName(p.unit_type_id)}</td>
                  <td>{[
                    p.min_stay ? tn(p.min_stay, 'Mínimo :n noche', 'Mínimo :n noches') : null,
                    p.closed_to_arrival ? t('Sin llegadas') : null,
                    p.closed_to_departure ? t('Sin salidas') : null,
                  ].filter(Boolean).join(' · ')}</td>
                  <td className="num">
                    <button className="btn ghost sm" onClick={() => { setEditing(p); window.scrollTo({ top: 0, behavior: 'smooth' }) }}>{t('Editar')}</button>
                    <DeleteButton url={`/configuracion/precios/restricciones/${p.id}`} label={t('Borrar :name', { name: p.name })} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </Layout>
  )
}

function RestrictionForm({ propertyId, types, defaultType, value, onDone }: {
  propertyId: string; types: PricesCommon['unit_types']; defaultType: string | null
  value: Period | { from: string; to: string }; onDone: () => void
}) {
  const p = 'id' in value ? value : null
  const f = useForm({
    property_id: propertyId,
    unit_type_id: p ? p.unit_type_id ?? '' : defaultType ?? '',
    name: p?.name ?? '',
    starts_on: p ? p.starts_on : (value as { from: string }).from,
    ends_on: p ? p.ends_on : (value as { to: string }).to,
    min_stay: p?.min_stay ? String(p.min_stay) : '2',
    closed_to_arrival: p?.closed_to_arrival ?? false,
    closed_to_departure: p?.closed_to_departure ?? false,
  })
  const save = (e: React.FormEvent) => {
    e.preventDefault()
    const o = { ...formOpts, onSuccess: onDone }
    f.transform(({ property_id, ...d }) => ({ ...d, ...(p ? {} : { property_id }), unit_type_id: d.unit_type_id || null, min_stay: d.min_stay ? +d.min_stay : null }))
    if (p) {
      f.put(`/configuracion/precios/restricciones/${p.id}`, o)
    } else {
      f.post('/configuracion/precios/restricciones', o)
    }
  }
  const clear = () => router.post('/configuracion/precios/restricciones/quitar',
    { property_id: propertyId, unit_type_id: f.data.unit_type_id || null, from: f.data.starts_on, to: f.data.ends_on }, { ...formOpts, onSuccess: onDone })

  return (
    <form className="panel-form inline" onSubmit={save}>
      <b>{p ? t('Editar :name', { name: p.name }) : period(f.data.starts_on, f.data.ends_on)}</b>
      <div className="grid2">
        <label><Req>{t('Desde')}</Req><input type="date" value={f.data.starts_on} onChange={e => e.target.value && f.setData('starts_on', e.target.value)} /></label>
        <label><Req>{t('Hasta (incluida)')}</Req><input type="date" value={f.data.ends_on} min={f.data.starts_on} onChange={e => e.target.value && f.setData('ends_on', e.target.value)} /><Err m={f.errors.ends_on} /></label>
        <label>{t('Estancia mínima (noches)')}<input type="number" min={1} max={60} value={f.data.min_stay} onChange={e => f.setData('min_stay', e.target.value)} autoFocus /><Err m={f.errors.min_stay} /></label>
        <label>{t('Tipología')}
          <select value={f.data.unit_type_id} onChange={e => f.setData('unit_type_id', e.target.value)}>
            <option value="">{t('Todas')}</option>
            {types.map(ty => <option key={ty.id} value={ty.id}>{ty.name}</option>)}
          </select>
        </label>
        <label className="check"><input type="checkbox" checked={f.data.closed_to_arrival} onChange={e => f.setData('closed_to_arrival', e.target.checked)} /><span>{t('Cerrado a llegadas')}</span></label>
        <label className="check"><input type="checkbox" checked={f.data.closed_to_departure} onChange={e => f.setData('closed_to_departure', e.target.checked)} /><span>{t('Cerrado a salidas')}</span></label>
        <label>{t('Nombre (opcional)')}<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('Puente de mayo, Feria…')} /></label>
      </div>
      <small className="muted">{t('La estancia mínima y el cierre a llegadas cuentan según el día de llegada; el cierre a salidas, según el de salida. Recepción puede saltárselas al reservar.')}</small>
      <div className="row gap wrap">
        <button className="btn primary sm" disabled={f.processing}>{t('Guardar restricción')}</button>
        {!p && <button type="button" className="btn ghost sm" onClick={clear}>{t('Quitar restricciones de estos días')}</button>}
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}
