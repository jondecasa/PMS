import { router, useForm } from '@inertiajs/react'
import { useMemo, type FormEvent } from 'react'
import Layout from '../components/Layout'
import PricesNav from '../components/PricesNav'
import { PROPERTY_TYPES, dayOfMonth, eur, fmtRange, fromIso, isWeekend, monthShort, toIso, weekday, type PropertyRef } from '../lib'
import { t, tn } from '../i18n'
import Req from '../components/Req'
import { confirmDialog } from '../components/confirm'

interface RateType {
  id: string; name: string; capacity: number; base_rate: string
  property_id: string; guests: number; units: number; own_price_units: number
}

/** Una noche de una tipología: precio efectivo, de dónde sale y restricciones del día. */
interface Cell {
  price: string; source: 'calendar' | 'season' | 'base'; season: string | null
  min_stay: number; cta: boolean; ctd: boolean
}

interface Props {
  today: string
  from: string
  days: number
  properties: PropertyRef[]
  unit_types: RateType[]
  /** "alojamiento:tipología" => fecha => noche */
  cells: Record<string, Record<string, Cell>>
}

/** Lunes de referencia para pintar los días de la semana (ISO 1 = lunes … 7 = domingo). */
const MONDAY = fromIso('2024-01-01')
const ISO_DAYS = [1, 2, 3, 4, 5, 6, 7]

/**
 * Calendario de precios: precio efectivo de cada noche por tipología (base,
 * temporada, fin de semana o precio fijado en el calendario) y restricciones.
 */
export default function Rates({ today: todayIso, from: fromStr, days: span, properties, unit_types, cells }: Props) {
  const today = fromIso(todayIso)
  const from = fromIso(fromStr)
  const dayList = useMemo(() => Array.from({ length: span }, (_, i) => from + i), [from, span])
  const many = properties.length > 1

  const form = useForm({
    property_id: properties[0]?.id ?? '',
    unit_type_ids: unit_types.filter(ty => ty.property_id === properties[0]?.id).map(ty => ty.id),
    from: toIso(Math.max(from, today)),
    to: toIso(Math.max(from, today) + 6),
    weekdays: ISO_DAYS,
    price: '' as string,
  })
  const { data, setData, errors, processing } = form
  const typesOf = (pid: string) => unit_types.filter(ty => ty.property_id === pid)
  const formTypes = typesOf(data.property_id)

  const go = (params: { from?: number; days?: number }) =>
    router.get('/configuracion/precios/calendario', { from: toIso(params.from ?? from), days: params.days ?? span }, { preserveState: true, preserveScroll: true, replace: true })

  const cellOf = (ty: RateType, n: number): Cell | undefined => cells[`${ty.property_id}:${ty.id}`]?.[toIso(n)]

  // Clic en una celda: prepara el formulario para esa noche y esa tipología.
  const pick = (ty: RateType, n: number) => {
    setData({ ...data, property_id: ty.property_id, unit_type_ids: [ty.id], from: toIso(n), to: toIso(n), weekdays: ISO_DAYS, price: cellOf(ty, n)?.price ?? '' })
    document.getElementById('rate-price')?.focus()
  }

  const toggle = <T,>(list: T[], v: T) => (list.includes(v) ? list.filter(x => x !== v) : [...list, v])

  const submit = (clear: boolean) => async (e?: FormEvent) => {
    e?.preventDefault()
    if (clear && !(await confirmDialog(t('Las noches elegidas volverán al precio calculado con la base, las temporadas y el fin de semana. ¿Continuar?'), { title: t('Quitar los precios fijados'), confirm: t('Quitar precios') }))) return
    form.transform(d => ({ ...d, price: clear ? null : d.price }))
    form.post('/configuracion/precios', { preserveScroll: true, preserveState: true })
  }

  return (
    <Layout title={t('Calendario de precios')}>
      <PricesNav current="calendario" />
      <form className="panel-form rates-form" onSubmit={submit(false)} noValidate>
        <div className="rates-fields">
          {many && (
            <label><Req>{t('Alojamiento')}</Req>
              <select value={data.property_id} onChange={e => setData({ ...data, property_id: e.target.value, unit_type_ids: typesOf(e.target.value).map(ty => ty.id) })}>
                {properties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select>
            </label>
          )}
          <label><Req>{t('Desde')}</Req>
            <input type="date" value={data.from} onChange={e => e.target.value && setData(d => ({ ...d, from: e.target.value, to: d.to < e.target.value ? e.target.value : d.to }))} />
            {errors.from && <span className="err">{errors.from}</span>}
          </label>
          <label><Req>{t('Hasta (incluida)')}</Req>
            <input type="date" value={data.to} min={data.from} onChange={e => e.target.value && setData('to', e.target.value)} />
            {errors.to && <span className="err">{errors.to}</span>}
          </label>
          <label><Req>{t('Precio por noche')}</Req>
            <input id="rate-price" type="number" inputMode="decimal" min={0} step="0.01" value={data.price} onChange={e => setData('price', e.target.value)} placeholder="0,00 €" />
            {errors.price && <span className="err">{errors.price}</span>}
          </label>
        </div>

        <fieldset className="rates-pick">
          <legend>{t('Tipologías')}</legend>
          {formTypes.map(ty => (
            <label key={ty.id} className="check">
              <input type="checkbox" checked={data.unit_type_ids.includes(ty.id)} onChange={() => setData('unit_type_ids', toggle(data.unit_type_ids, ty.id))} />
              {ty.name}
            </label>
          ))}
          {formTypes.length === 0 && <span className="muted">{t('Este alojamiento no tiene unidades.')}</span>}
          {errors.unit_type_ids && <span className="err">{errors.unit_type_ids}</span>}
        </fieldset>

        <fieldset className="rates-pick">
          <legend>{t('Días de la semana')}</legend>
          <div className="seg" role="group">
            {ISO_DAYS.map(iso => (
              <button key={iso} type="button" className={`btn ghost sm ${data.weekdays.includes(iso) ? 'on' : ''}`} aria-pressed={data.weekdays.includes(iso)}
                onClick={() => setData('weekdays', toggle(data.weekdays, iso).sort())}>{weekday(MONDAY + iso - 1)}</button>
            ))}
          </div>
          <button type="button" className="btn ghost sm" onClick={() => setData('weekdays', [5, 6])}>{t('Solo vie y sáb')}</button>
          <button type="button" className="btn ghost sm" onClick={() => setData('weekdays', ISO_DAYS)}>{t('Todos')}</button>
          {errors.weekdays && <span className="err">{errors.weekdays}</span>}
        </fieldset>

        <div className="row gap wrap">
          <button className="btn primary" disabled={processing || data.price === '' || !data.unit_type_ids.length}>{t('Aplicar precio')}</button>
          <button type="button" className="btn ghost" disabled={processing || !data.unit_type_ids.length} onClick={submit(true)}>{t('Volver al precio calculado')}</button>
          <span className="muted small">{t('Pulsa una celda del calendario para editar esa noche.')}</span>
        </div>
      </form>

      <section className="rates">
        <div className="toolbar">
          <div className="row gap">
            <button className="btn ghost" onClick={() => go({ from: today })}>{t('Hoy')}</button>
            <div className="seg" role="group" aria-label={t('Mover rango')}>
              <button className="btn ghost icon" aria-label={t('Semana anterior')} onClick={() => go({ from: from - 7 })}>‹</button>
              <button className="btn ghost icon" aria-label={t('Semana siguiente')} onClick={() => go({ from: from + 7 })}>›</button>
            </div>
            <strong className="range">{fmtRange(from, from + span - 1)}</strong>
          </div>
          <div className="seg" role="group" aria-label={t('Días visibles')}>
            {[14, 28, 42].map(n => (
              <button key={n} className={`btn ghost ${span === n ? 'on' : ''}`} onClick={() => go({ days: n })}>{n} {t('días')}</button>
            ))}
          </div>
        </div>

        <div className="legend">
          <span><i className="rate-key custom" />{t('Precio fijado en el calendario')}</span>
          <span><i className="rate-key season" />{t('Temporada')}</span>
          <span><i className="rate-key" />{t('Base de la tipología')}</span>
          <span>{t('Tarifa base para las personas incluidas, antes del plan de tarifa. Las temporadas se pintan en Temporadas y sus precios se ponen en Tarifas.')}</span>
        </div>

        <div className="rates-scroll">
          <table className="rates-grid">
            <thead>
              <tr>
                <th className="corner">{t('Tipología')}</th>
                {dayList.map(n => (
                  <th key={n} className={isWeekend(n) ? 'is-we' : undefined}>
                    <div className={`dh ${isWeekend(n) ? 'we' : ''} ${n === today ? 'today' : ''}`}>
                      <small>{weekday(n)}</small>
                      <b>{dayOfMonth(n)}</b>
                      <small className="mo">{dayOfMonth(n) === 1 || n === from ? monthShort(n) : ' '}</small>
                    </div>
                  </th>
                ))}
              </tr>
            </thead>
            {properties.map(p => (
              <tbody key={p.id}>
                {many && (
                  <tr className="rates-prop"><th colSpan={span + 1}>{p.name} · {PROPERTY_TYPES[p.type] ?? p.type}</th></tr>
                )}
                {typesOf(p.id).map(ty => (
                  <tr key={ty.id}>
                    <th className="rates-type">
                      <b>{ty.name}</b>
                      <small>{tn(ty.units, ':n unidad', ':n unidades')} · {t('base :price', { price: eur(ty.base_rate) })} · {tn(ty.guests, ':n persona', ':n personas')}</small>
                      {ty.own_price_units > 0 && <small className="warn" title={t('El calendario manda sobre el precio propio de la unidad.')}>{tn(ty.own_price_units, ':n con precio propio', ':n con precio propio')}</small>}
                    </th>
                    {dayList.map(n => {
                      const c = cellOf(ty, n)
                      if (!c) return <td key={n} />
                      const past = n < today
                      const marks = [
                        c.min_stay > 1 ? t('mín. :n', { n: c.min_stay }) : null,
                        c.cta ? t('sin llegadas') : null,
                        c.ctd ? t('sin salidas') : null,
                      ].filter(Boolean) as string[]
                      const label = [eur(c.price), c.source === 'calendar' ? t('fijado en el calendario') : c.season, ...marks].filter(Boolean).join(' · ')
                      return (
                        <td key={n} className={`${c.source === 'calendar' ? 'custom' : c.source === 'season' ? 'season' : ''} ${isWeekend(n) ? 'we' : ''} ${past ? 'past' : ''}`}>
                          <button type="button" onClick={() => pick(ty, n)} title={label}
                            aria-label={t(':type, :day: :price', { type: ty.name, day: `${weekday(n)} ${dayOfMonth(n)} ${monthShort(n)}`, price: label })}>
                            {eur(c.price)}
                            {marks.length > 0 && <small className="rate-marks">{marks.join(' · ')}</small>}
                          </button>
                        </td>
                      )
                    })}
                  </tr>
                ))}
                {typesOf(p.id).length === 0 && (
                  <tr><td colSpan={span + 1} className="muted small">{t('Este alojamiento no tiene unidades.')}</td></tr>
                )}
              </tbody>
            ))}
          </table>
        </div>
      </section>
    </Layout>
  )
}
