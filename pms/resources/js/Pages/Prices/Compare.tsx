import { router } from '@inertiajs/react'
import { Fragment, useState } from 'react'
import Layout from '../../components/Layout'
import PricesNav, { type PricesCommon } from '../../components/PricesNav'
import { eur } from '../../lib'
import { t, tn } from '../../i18n'

interface Channel { code: string; label: string; percent: string; own_prices: boolean; commission: string }
interface Plan { id: string; name: string; percent: string; per_guest: string; refundable: boolean; board: string }
interface Cell { total: string; net: string; per_night: string; violations: string[] }
interface Row { unit_type_id: string; plan_id: string | null; cells: Record<string, Cell>; parity: string[] }
interface Search { arrival: string; nights: number; adults: number; children: number; type: string | null; plan: string | null }

interface Props extends PricesCommon {
  search: Search
  channels: Channel[]
  plans: Plan[]
  rows: Row[]
  /** canal => fecha => precio de la noche */
  days: Record<string, Record<string, string>>
  today: string
}

const pct = (v: number) => `${v > 0 ? '+' : ''}${Math.round(v * 10) / 10} %`
const dayLabel = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric' })

/**
 * Comparador de precios: lo que paga el cliente por la misma estancia en cada
 * tipología, plan de tarifa y canal, y lo que queda tras la comisión. Marca la
 * opción más barata de cada fila y los canales que salen más baratos que la web.
 */
export default function Compare(props: Props) {
  const { properties, property, unit_types: types, search, channels, plans, rows, days } = props
  const [s, setS] = useState(search)
  const go = (next: Partial<Search>) => {
    const q = { ...s, ...next }
    setS(q)
    router.get('/configuracion/precios/comparador', { property: property.id, ...q }, { preserveScroll: true, preserveState: true, replace: true })
  }
  const typeName = (id: string) => types.find(ty => ty.id === id)?.name ?? '—'
  const planName = (id: string | null) => (id ? plans.find(p => p.id === id)?.name ?? '—' : t('Sin plan'))
  const label = (code: string) => channels.find(c => c.code === code)?.label ?? code
  const parityRows = rows.filter(r => r.parity.length > 0)
  const dates = Object.keys(days.direct ?? {})

  return (
    <Layout title={t('Comparador de precios')}>
      <PricesNav current="comparador" properties={properties} propertyId={property.id} />

      <section className="card">
        <header>
          <div>
            <h3>{t('Comparador de precios')}</h3>
            <small className="muted">{t('Lo que paga el cliente por la misma estancia en cada tarifa y canal, calculado igual que en el motor de reservas y en Channex. Debajo, lo que te queda tras la comisión.')}</small>
          </div>
        </header>
        <div className="row gap wrap cmp-search">
          <label>{t('Llegada')}<input type="date" value={s.arrival} onChange={e => e.target.value && go({ arrival: e.target.value })} /></label>
          <label>{t('Noches')}<input type="number" min={1} max={30} value={s.nights} onChange={e => go({ nights: Math.min(30, Math.max(1, +e.target.value || 1)) })} /></label>
          <label>{t('Adultos')}<input type="number" min={1} max={20} value={s.adults} onChange={e => go({ adults: Math.max(1, +e.target.value || 1) })} /></label>
          <label>{t('Niños')}<input type="number" min={0} max={10} value={s.children} onChange={e => go({ children: Math.max(0, +e.target.value || 0) })} /></label>
        </div>

        {parityRows.length > 0 && (
          <p className="cmp-warn">
            ⚠ {t('Paridad: en :n combinaciones algún canal sale más barato que tu motor de reservas, y el cliente reservará allí pagando tú la comisión. Sube su % en Tarifas o baja el de la web.', { n: parityRows.length })}
          </p>
        )}

        {rows.length === 0 ? <p className="muted">{t('Ninguna tipología admite :n personas.', { n: s.adults + s.children })}</p> : (
          <div className="cmp-wrap">
            <table className="data cmp">
              <thead>
                <tr>
                  <th>{t('Tipología')}</th>
                  <th>{t('Plan')}</th>
                  {channels.map(c => (
                    <th key={c.code} className="num">
                      {c.label}
                      <small className="muted">
                        {c.code === 'direct' ? t('Tarifa base') : c.own_prices ? t('Precios propios') : Number(c.percent) ? pct(Number(c.percent)) : t('Tarifa base')}
                        {Number(c.commission) ? ` · ${t('comisión :p %', { p: Number(c.commission) })}` : ''}
                      </small>
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => {
                  const totals = channels.map(c => Number(r.cells[c.code].total))
                  const min = Math.min(...totals)
                  const bestNet = Math.max(...channels.map(c => Number(r.cells[c.code].net)))
                  const first = i === 0 || rows[i - 1].unit_type_id !== r.unit_type_id
                  return (
                    <tr key={`${r.unit_type_id}-${r.plan_id}`} className={first ? 'cmp-first' : ''}>
                      <td>{first ? <b>{typeName(r.unit_type_id)}</b> : null}</td>
                      <td>{planName(r.plan_id)}</td>
                      {channels.map(c => {
                        const cell = r.cells[c.code]
                        const cheaper = r.parity.includes(c.code)
                        return (
                          <td key={c.code} className={`num ${Number(cell.total) === min ? 'cmp-min' : ''} ${cheaper ? 'cmp-bad' : ''}`} title={cheaper ? t('Más barato que tu motor de reservas') : undefined}>
                            <b>{eur(cell.total)}</b>
                            <small className="muted">{t(':p/noche', { p: eur(cell.per_night) })}</small>
                            {Number(c.commission) > 0 && <small className={Number(cell.net) === bestNet ? 'cmp-best' : 'muted'}>{t('Te quedan :n', { n: eur(cell.net) })}</small>}
                            {Number(c.commission) === 0 && Number(cell.net) === bestNet && <small className="cmp-best">{t('Te quedan :n', { n: eur(cell.net) })}</small>}
                            {cell.violations.length > 0 && <small className="cmp-viol" title={cell.violations.join(' · ')}>{t('No se puede reservar')}</small>}
                          </td>
                        )
                      })}
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
        <small className="muted">{t('Precio total de la estancia, con fin de semana, suplementos por persona y precios manuales del calendario. En verde, lo más barato para el cliente; «Te quedan» en verde, lo que más te deja a ti.')}</small>
      </section>

      {dates.length > 0 && (
        <section className="card">
          <header>
            <div>
              <h3>{t('Día a día')}</h3>
              <small className="muted">{tn(Math.min(s.adults, types.find(ty => ty.id === s.type)?.capacity ?? s.adults), 'Precio de una noche para :n persona, desde la llegada.', 'Precio de una noche para :n personas, desde la llegada.')}</small>
            </div>
            <div className="row gap">
              <select value={s.type ?? ''} onChange={e => go({ type: e.target.value })} aria-label={t('Tipología')} style={{ width: 'auto' }}>
                {types.filter(ty => ty.units > 0).map(ty => <option key={ty.id} value={ty.id}>{ty.name}</option>)}
              </select>
              {plans.length > 0 && (
                <select value={s.plan ?? ''} onChange={e => go({ plan: e.target.value })} aria-label={t('Plan')} style={{ width: 'auto' }}>
                  {plans.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
                </select>
              )}
            </div>
          </header>
          <div className="cmp-wrap">
            <table className="data cmp-days">
              <thead>
                <tr><th />{dates.map(d => <th key={d} className={`num ${new Date(`${d}T12:00:00`).getDay() % 6 === 0 || new Date(`${d}T12:00:00`).getDay() === 5 ? 'cmp-we' : ''}`}>{dayLabel(d)}</th>)}</tr>
              </thead>
              <tbody>
                {channels.map(c => (
                  <Fragment key={c.code}>
                    <tr>
                      <th>{label(c.code)}</th>
                      {dates.map(d => {
                        const v = Number(days[c.code]?.[d] ?? 0)
                        const web = Number(days.web?.[d] ?? 0)
                        const cheaper = !['direct', 'web'].includes(c.code) && web > 0 && v < web - 0.004
                        return <td key={d} className={`num ${cheaper ? 'cmp-bad' : ''}`}>{eur(v)}</td>
                      })}
                    </tr>
                  </Fragment>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </Layout>
  )
}
