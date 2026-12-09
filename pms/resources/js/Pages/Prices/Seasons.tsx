import { router, useForm } from '@inertiajs/react'
import { useEffect, useMemo, useState } from 'react'
import Layout from '../../components/Layout'
import PricesNav, { DeleteButton, Err, formOpts, num, type PriceSeasonRow, type PricesCommon } from '../../components/PricesNav'
import { dayOfMonth, fmtDay, fromIso, toIso, weekday } from '../../lib'
import { getLocale, t, tn } from '../../i18n'

interface Props extends PricesCommon {
  year: number
  today: string
  /** fecha => temporada */
  days: Record<string, string>
  /** fecha => tipologías con precio manual ese día */
  manual: Record<string, number>
  colors: string[]
}

/** Pincel: una temporada, borrar o precio manual. */
type Brush = { kind: 'season'; id: string } | { kind: 'erase' } | { kind: 'manual' }

const MONTHS = Array.from({ length: 12 }, (_, i) => i)
/** Lunes de referencia para las iniciales de los días. */
const MONDAY = fromIso('2024-01-01')
const monthName = (year: number, month: number) => {
  const name = new Date(Date.UTC(year, month, 1)).toLocaleDateString(getLocale(), { month: 'long', timeZone: 'UTC' })
  return name.charAt(0).toUpperCase() + name.slice(1)
}

/**
 * Temporadas: se crean con un color y se pintan en el calendario del año
 * arrastrando sobre los días (una temporada por día). Con el pincel «Precio
 * manual» se fija el precio de días sueltos, que manda sobre la temporada.
 */
export default function Seasons(props: Props) {
  const { properties, property, seasons, unit_types: types, year, days, manual, colors } = props
  const today = fromIso(props.today)
  const [chosen, setBrush] = useState<Brush | null>(null)
  // Sin elegir (o si se borró la elegida), la primera temporada.
  const brush: Brush | null = chosen && (chosen.kind !== 'season' || seasons.some(s => s.id === chosen.id))
    ? chosen
    : seasons[0] ? { kind: 'season', id: seasons[0].id } : null
  const [drag, setDrag] = useState<{ a: number; b: number } | null>(null)
  const [selection, setSelection] = useState<{ a: number; b: number } | null>(null) // para el precio manual
  const [editing, setEditing] = useState<PriceSeasonRow | 'new' | null>(seasons.length ? null : 'new')
  const byId = useMemo(() => Object.fromEntries(seasons.map(s => [s.id, s])), [seasons])

  const lo = drag ? Math.min(drag.a, drag.b) : 0
  const hi = drag ? Math.max(drag.a, drag.b) : -1
  const selLo = selection ? Math.min(selection.a, selection.b) : 0
  const selHi = selection ? Math.max(selection.a, selection.b) : -1

  // Aplica el pincel a los días de a a b (en cualquier orden).
  const apply = (range: { a: number; b: number }) => {
    setDrag(null)
    if (!brush) return
    if (brush.kind === 'manual') { setSelection(range); return }
    const from = toIso(Math.min(range.a, range.b))
    const to = toIso(Math.max(range.a, range.b))
    router.post('/configuracion/precios/pintar', { property_id: property.id, price_season_id: brush.kind === 'season' ? brush.id : null, from, to }, formOpts)
  }

  // Soltar en cualquier parte de la página termina el trazo.
  useEffect(() => {
    if (!drag) return
    const up = () => apply(drag)
    window.addEventListener('pointerup', up)
    return () => window.removeEventListener('pointerup', up)
  }, [drag, brush, property.id]) // eslint-disable-line react-hooks/exhaustive-deps

  const goYear = (y: number) => router.get('/configuracion/precios', { property: property.id, year: y }, { preserveScroll: true, preserveState: true })

  return (
    <Layout title={t('Temporadas')}>
      <PricesNav current="temporadas" properties={properties} propertyId={property.id} />

      <section className="card">
        <header>
          <div><h3>{t('Temporadas')}</h3><small className="muted">{t('Crea las temporadas y elige una para pintarla en el calendario. Sus precios se ponen en Tarifas.')}</small></div>
          <button className="btn ghost sm" onClick={() => setEditing('new')}>{t('Nueva temporada')}</button>
        </header>
        {editing && <SeasonForm key={editing === 'new' ? 'new' : editing.id} propertyId={property.id} season={editing === 'new' ? null : editing} colors={colors} used={seasons.map(s => s.color)} onDone={() => setEditing(null)} />}

        <div className="brushes" role="radiogroup" aria-label={t('Pincel')}>
          {seasons.map(s => (
            <span key={s.id} className="brush-wrap">
              <button type="button" role="radio" aria-checked={brush?.kind === 'season' && brush.id === s.id}
                className={`brush ${brush?.kind === 'season' && brush.id === s.id ? 'on' : ''}`} onClick={() => { setBrush({ kind: 'season', id: s.id }); setSelection(null) }}>
                <i style={{ background: s.color }} />{s.name}<small className="muted">{tn(s.days, ':n día', ':n días')}</small>
              </button>
              <button type="button" className="link-btn small" onClick={() => setEditing(s)} aria-label={t('Editar :name', { name: s.name })}>✎</button>
            </span>
          ))}
          <button type="button" role="radio" aria-checked={brush?.kind === 'manual'} className={`brush ${brush?.kind === 'manual' ? 'on' : ''}`} onClick={() => setBrush({ kind: 'manual' })}>
            <i className="manual-key" />{t('Precio manual')}
          </button>
          <button type="button" role="radio" aria-checked={brush?.kind === 'erase'} className={`brush ${brush?.kind === 'erase' ? 'on' : ''}`} onClick={() => { setBrush({ kind: 'erase' }); setSelection(null) }}>
            <i className="erase-key" />{t('Sin temporada')}
          </button>
        </div>
        {brush?.kind === 'manual' && !selection && <p className="muted small">{t('Arrastra sobre los días a los que quieras poner un precio a mano: manda sobre la temporada.')}</p>}
        {brush?.kind === 'manual' && selection && (
          <ManualPrice key={`${selLo}-${selHi}`} propertyId={property.id} from={selLo} to={selHi} types={types} onDone={() => setSelection(null)} />
        )}
      </section>

      <section className="card">
        <header>
          <div className="row gap">
            <button className="btn ghost icon" aria-label={t('Año anterior')} onClick={() => goYear(year - 1)}>‹</button>
            <h3>{year}</h3>
            <button className="btn ghost icon" aria-label={t('Año siguiente')} onClick={() => goYear(year + 1)}>›</button>
          </div>
          <div className="legend">
            {seasons.map(s => <span key={s.id}><i style={{ background: s.color }} />{s.name}</span>)}
            <span><i className="manual-key" />{t('Precio manual')}</span>
            <span><i className="erase-key" />{t('Sin temporada: precio base')}</span>
          </div>
        </header>
        <div className="year-cal">
          {MONTHS.map(mi => {
            const first = fromIso(`${year}-${String(mi + 1).padStart(2, '0')}-01`)
            const last = fromIso(mi === 11 ? `${year + 1}-01-01` : `${year}-${String(mi + 2).padStart(2, '0')}-01`) - 1
            const offset = (new Date(first * 86400000).getUTCDay() + 6) % 7
            const cells = Array.from({ length: last - first + 1 }, (_, i) => first + i)
            return (
              <div key={mi} className="month">
                <b>{monthName(year, mi)}</b>
                <div className="mgrid">
                  {[0, 1, 2, 3, 4, 5, 6].map(i => <small key={i} className="wd">{weekday(MONDAY + i).slice(0, 2)}</small>)}
                  {Array.from({ length: offset }, (_, i) => <span key={`e${i}`} />)}
                  {cells.map(n => {
                    const iso = toIso(n)
                    const s = days[iso] ? byId[days[iso]] : undefined
                    const sel = (drag && n >= lo && n <= hi) || (selection && n >= selLo && n <= selHi)
                    const label = [fmtDay(n), s?.name ?? t('Sin temporada'), manual[iso] ? t('precio manual') : null].filter(Boolean).join(' · ')
                    return (
                      <button key={n} type="button" title={label} aria-label={label}
                        className={`day ${manual[iso] ? 'manual' : ''} ${sel ? 'sel' : ''} ${n === today ? 'today' : ''} ${n < today ? 'past' : ''}`}
                        style={s ? { background: s.color, color: '#fff' } : undefined}
                        onPointerDown={e => { if (!brush) return; e.preventDefault(); (e.target as HTMLElement).releasePointerCapture?.(e.pointerId); setSelection(null); setDrag({ a: n, b: n }) }}
                        onPointerEnter={() => drag && setDrag({ ...drag, b: n })}
                        onKeyDown={e => { if ((e.key === 'Enter' || e.key === ' ') && brush) { e.preventDefault(); apply({ a: n, b: n }) } }}>
                        {dayOfMonth(n)}
                      </button>
                    )
                  })}
                </div>
              </div>
            )
          })}
        </div>
        {!brush && <p className="muted small">{t('Crea una temporada para empezar a pintar.')}</p>}
      </section>
    </Layout>
  )
}

function SeasonForm({ propertyId, season, colors, used, onDone }: { propertyId: string; season: PriceSeasonRow | null; colors: string[]; used: string[]; onDone: () => void }) {
  const f = useForm({ property_id: propertyId, name: season?.name ?? '', color: season?.color ?? colors.find(c => !used.includes(c)) ?? colors[0] })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const o = { ...formOpts, onSuccess: onDone }
    if (season) {
      f.transform(({ property_id: _, ...d }) => d)
      f.put(`/configuracion/precios/temporadas/${season.id}`, o)
    } else {
      f.post('/configuracion/precios/temporadas', o)
    }
  }
  return (
    <form className="panel-form inline" onSubmit={submit}>
      <div className="grid2">
        <label>{t('Nombre')}<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('Baja, Media, Alta, Semana Santa…')} autoFocus /><Err m={f.errors.name} /></label>
        <fieldset className="swatches">
          <legend>{t('Color')}</legend>
          {colors.map(c => (
            <button key={c} type="button" className={`swatch ${f.data.color === c ? 'on' : ''}`} style={{ background: c }} aria-label={c} aria-pressed={f.data.color === c} onClick={() => f.setData('color', c)} />
          ))}
          <input type="color" value={f.data.color} onChange={e => f.setData('color', e.target.value)} aria-label={t('Otro color')} />
        </fieldset>
      </div>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>{season ? t('Guardar') : t('Crear temporada')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
        {season && <DeleteButton url={`/configuracion/precios/temporadas/${season.id}`} label={t('Borrar :name', { name: season.name })} />}
      </div>
    </form>
  )
}

/** Precio fijado a mano para los días elegidos (el mismo que el del calendario día a día). */
function ManualPrice({ propertyId, from, to, types, onDone }: { propertyId: string; from: number; to: number; types: PricesCommon['unit_types']; onDone: () => void }) {
  const f = useForm({ property_id: propertyId, unit_type_ids: types.map(ty => ty.id), from: toIso(from), to: toIso(to), weekdays: [1, 2, 3, 4, 5, 6, 7], price: '' as string | null })
  const send = (clear: boolean) => {
    f.transform(d => ({ ...d, price: clear ? null : d.price }))
    f.post('/configuracion/precios', { ...formOpts, onSuccess: onDone })
  }
  const toggle = (id: string) => f.setData('unit_type_ids', f.data.unit_type_ids.includes(id) ? f.data.unit_type_ids.filter(x => x !== id) : [...f.data.unit_type_ids, id])
  return (
    <form className="panel-form inline" onSubmit={e => { e.preventDefault(); send(false) }}>
      <b>{from === to ? fmtDay(from) : `${fmtDay(from)} – ${fmtDay(to)}`}</b>
      <div className="row gap wrap">
        <label>{t('Precio por noche')}<input inputMode="decimal" value={f.data.price ?? ''} onChange={e => f.setData('price', num(e.target.value))} placeholder="0,00 €" autoFocus style={{ maxWidth: 140 }} /></label>
        <fieldset className="rates-pick">
          <legend>{t('Tipologías')}</legend>
          {types.map(ty => (
            <label key={ty.id} className="check"><input type="checkbox" checked={f.data.unit_type_ids.includes(ty.id)} onChange={() => toggle(ty.id)} />{ty.name}</label>
          ))}
        </fieldset>
      </div>
      <Err m={f.errors.price ?? f.errors.unit_type_ids ?? f.errors.to} />
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing || !f.data.price || !f.data.unit_type_ids.length}>{t('Fijar precio')}</button>
        <button type="button" className="btn ghost sm" disabled={f.processing || !f.data.unit_type_ids.length} onClick={() => send(true)}>{t('Quitar precio manual')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}
