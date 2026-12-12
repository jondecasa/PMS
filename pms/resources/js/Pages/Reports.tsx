import { router, useForm } from '@inertiajs/react'
import { Fragment, useState } from 'react'
import Layout from '../components/Layout'
import { useUi } from '../components/Layout'
import { CHANNELS, eur, fmtDay, fromIso, todayIso, type Channel } from '../lib'
import { intlLocale, lazy, t, tn } from '../i18n'
import Req from '../components/Req'

type Report = 'occupancy' | 'channels' | 'board' | 'cash' | 'invoicing' | 'tourist-tax' | 'ine'
type Meal = 'breakfast' | 'lunch' | 'dinner'
type AC = [number, number]
interface BoardRow { date: string; guests: AC; breakfast: AC; lunch: AC; dinner: AC }
interface BoardItem { reservation_id: string; code: string; holder: string; property: string; unit: string | null; board: string; plan: string | null; adults: number; children: number; meals: Partial<Record<Meal, AC>> }
interface Board { rows: BoardRow[]; totals: Omit<BoardRow, 'date'>; detail: Record<string, BoardItem[]> | null; boards: Record<string, string> }
interface Kpis { period: string | null; available: number; sold: number; occupancy: number; revenue: string; adr: string; revpar: string }
interface Occupancy { rows: Kpis[]; totals: Kpis; group: 'day' | 'month' }
interface ChannelRow { channel: Channel; reservations: number; nights: number; revenue: string; adr: string; share: number; cancelled: number }
interface Channels { rows: ChannelRow[]; totals: { reservations: number; nights: number; revenue: string; adr: string; cancelled: number } }
interface Movement { id: string; at: string; reservation_id: string | null; invoice_id: string | null; code: string; holder: string; property: string; method: string; amount: string; user: string | null; note: string | null }
interface Cash { movements: Movement[]; by_method: Record<string, string>; by_day: { date: string; total: string; methods: Record<string, string> }[]; total: string }
interface InvoiceRow {
  id: string; issue_date: string; number: string; type: string; entity: string; entity_tax_id: string; property: string
  customer: string | null; customer_tax_id: string | null; rectifies: string | null
  by_rate: Record<string, { base: string; vat: string }>; base: string; vat: string; total: string; status: 'issued' | 'rectified' | 'voided'
}
interface Invoicing { rows: InvoiceRow[]; rates: string[]; totals: { base: string; vat: string; not_subject?: string; total: string; by_rate: Record<string, { base: string; vat: string }> } }
interface TaxRow { id: string; reservation_id: string | null; code: string | null; holder: string | null; property: string | null; unit: string | null; arrival: string; departure: string; persons: number; exempt: number; taxable_nights: number; stays: number; rate: string | null; amount: string; invoiced: boolean }
interface TaxSum { stays: number; persons: number; exempt: number; amount: string; invoiced: string }
interface Tax { rows: TaxRow[]; by_property: (TaxSum & { property: string | null })[]; totals: TaxSum }
interface IneSettings { address: string | null; type: string; category: string | null; registry: string; postal_code: string | null; municipality: string | null; phone: string | null; url: string | null; beds: number | null; staff_unpaid: number | null; staff_fixed: number | null; staff_temporary: number | null }
interface IneResidence { code: string; kind: 'province' | 'country'; label: string; entries: number; nights: number }
interface IneSurvey {
  property_id: string; month: string; days: number; open_days: number
  header: { rooms: number; beds: number; type: string; category: string | null }
  residences: IneResidence[]
  rooms: { day: number; extra_beds: number; double_double: number; double_single: number; other: number }[]
  prices: { adr: string; revpar: string; segments: Record<string, { nights: number; adr: string; pct: string }> }
  staff: { unpaid: number; fixed: number; temporary: number } | null
  totals: { entries: number; nights: number; rooms: number; unknown: number; pending_arrivals: number }
  settings: IneSettings; issues: string[]
}
interface Ine { properties: { id: string; name: string }[]; property: string | null; survey: IneSurvey | null; types: Record<string, string[]>; segments: Record<string, string>; can_settings: boolean }

interface Props {
  report: Report; from: string; to: string
  data: Occupancy | Channels | Board | Cash | Invoicing | Tax | Ine
  methods: Record<string, string>; invoice_types: Record<string, string>
}

const TABS = lazy<Record<Report, string>>({ occupancy: 'Ocupación, ADR y RevPAR', channels: 'Producción por canal', board: 'Régimen (comidas)', cash: 'Caja', invoicing: 'Facturación para la gestoría', 'tourist-tax': 'Tasa turística', ine: 'Encuesta del INE' })
const STATUS = lazy<Record<string, string>>({ issued: 'Emitida', rectified: 'Rectificada', voided: 'Anulada' })

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
function presets(report: Report): { label: string; from: string; to: string }[] {
  const n = new Date()
  const y = n.getFullYear(), m = n.getMonth(), d = n.getDate(), q = Math.floor(m / 3) * 3
  // El régimen mira hacia delante: lo que va a servir la cocina.
  if (report === 'board') return [
    { label: t('Hoy'), from: todayIso(), to: todayIso() },
    { label: t('Mañana'), from: iso(new Date(y, m, d + 1)), to: iso(new Date(y, m, d + 1)) },
    { label: t('Próximos 7 días'), from: todayIso(), to: iso(new Date(y, m, d + 6)) },
    { label: t('Próximas 2 semanas'), from: todayIso(), to: iso(new Date(y, m, d + 13)) },
    { label: t('Este mes'), from: iso(new Date(y, m, 1)), to: iso(new Date(y, m + 1, 0)) },
    { label: t('Mes que viene'), from: iso(new Date(y, m + 1, 1)), to: iso(new Date(y, m + 2, 0)) },
  ]
  return [
    { label: t('Hoy'), from: todayIso(), to: todayIso() },
    { label: t('Este mes'), from: iso(new Date(y, m, 1)), to: iso(new Date(y, m + 1, 0)) },
    { label: t('Mes pasado'), from: iso(new Date(y, m - 1, 1)), to: iso(new Date(y, m, 0)) },
    { label: t('Este trimestre'), from: iso(new Date(y, q, 1)), to: iso(new Date(y, q + 3, 0)) },
    { label: t('Trimestre pasado'), from: iso(new Date(y, q - 3, 1)), to: iso(new Date(y, q, 0)) },
    { label: t('Este año'), from: iso(new Date(y, 0, 1)), to: iso(new Date(y, 11, 31)) },
    { label: t('Año pasado'), from: iso(new Date(y - 1, 0, 1)), to: iso(new Date(y - 1, 11, 31)) },
  ]
}
const pct = (n: number) => `${n.toLocaleString(intlLocale(), { maximumFractionDigits: 1 })} %`
const monthLabel = (ym: string) => new Date(+ym.slice(0, 4), +ym.slice(5, 7) - 1, 1).toLocaleDateString(intlLocale(), { month: 'long', year: 'numeric' })
const time = (s: string) => new Date(s).toLocaleTimeString(intlLocale(), { hour: '2-digit', minute: '2-digit' })

/** Informes de gestión, para el alojamiento elegido en la barra lateral (o todos). */
export default function Reports({ report, from, to, data, methods, invoice_types }: Props) {
  const [range, setRange] = useState({ from, to })
  const go = (params: Partial<{ report: Report; from: string; to: string }>) =>
    router.get('/reports', { report, ...range, ...params }, { preserveScroll: true, replace: true })
  const ine = report === 'ine' ? (data as Ine) : null
  const csv = `/reports/${report}.csv?${new URLSearchParams({ from, to, ...(ine?.property ? { property: ine.property } : {}) })}`

  return (
    <Layout title={t('Informes')} actions={<a className="btn ghost" href={csv} download>{t('Descargar para Excel')}</a>}>
      <section className="settings wide">
        <div className="seg tabs" role="tablist">
          {(Object.keys(TABS) as Report[]).map(k => (
            <button key={k} role="tab" aria-selected={k === report} className={`btn ghost ${k === report ? 'on' : ''}`}
              onClick={() => router.get('/reports', { report: k }, { preserveScroll: true })}>{TABS[k]}</button>
          ))}
        </div>

        {report !== 'ine' && <form className="row gap wrap report-range" onSubmit={e => { e.preventDefault(); go({}) }}>
          <label>{t('Desde')}<input type="date" value={range.from} onChange={e => setRange(r => ({ ...r, from: e.target.value }))} /></label>
          <label>{t('Hasta')}<input type="date" value={range.to} min={range.from} onChange={e => setRange(r => ({ ...r, to: e.target.value }))} /></label>
          <button className="btn primary sm">{t('Ver')}</button>
          <div className="presets">
            {presets(report).map(p => (
              <button type="button" key={p.label} className={`btn ghost sm ${p.from === from && p.to === to ? 'on' : ''}`}
                onClick={() => { setRange({ from: p.from, to: p.to }); go({ from: p.from, to: p.to }) }}>{p.label}</button>
            ))}
          </div>
        </form>}

        {report === 'occupancy' && <OccupancyReport d={data as Occupancy} />}
        {report === 'channels' && <ChannelsReport d={data as Channels} />}
        {report === 'board' && <BoardReport d={data as Board} />}
        {report === 'cash' && <CashReport d={data as Cash} methods={methods} />}
        {report === 'invoicing' && <InvoicingReport d={data as Invoicing} types={invoice_types} />}
        {report === 'tourist-tax' && <TaxReport d={data as Tax} />}
        {ine && <IneReport d={ine} from={from} />}
      </section>
    </Layout>
  )
}

const MEALS = lazy<Record<Meal, string>>({ breakfast: 'Desayunos', lunch: 'Comidas', dinner: 'Cenas' })
const MEAL_ONE = lazy<Record<Meal, string>>({ breakfast: 'Desayuno', lunch: 'Comida', dinner: 'Cena' })
const sum = (x: AC) => x[0] + x[1]
const people = ([a, c]: AC) => [a ? tn(a, '1 adulto', ':n adultos') : '', c ? tn(c, '1 niño', ':n niños') : ''].filter(Boolean).join(t(' y '))

/** Régimen: comidas a servir cada día (adultos y niños), con el detalle por reserva al pulsar un día. */
function BoardReport({ d }: { d: Board }) {
  const [open, setOpen] = useState<string | null>(null)
  const today = todayIso()
  const meals = (['breakfast', 'lunch', 'dinner'] as Meal[])
  const ac = (x: AC) => <><td className="num">{x[0] || '—'}</td><td className="num muted">{x[1] || '—'}</td></>
  return (
    <>
      <div className="kpis">
        {meals.map(m => <Kpi key={m} label={MEALS[m]} value={String(sum(d.totals[m]))} hint={t(':a adultos · :c niños', { a: d.totals[m][0], c: d.totals[m][1] })} />)}
        <Kpi label={t('Noches de huésped')} value={String(sum(d.totals.guests))} hint={t(':a adultos · :c niños', { a: d.totals.guests[0], c: d.totals.guests[1] })} />
      </div>
      <p className="small muted">{t('Según el régimen del plan de tarifa de cada reserva y los extras marcados como comida en Productos. El desayuno y la comida cuentan el día siguiente a cada noche; la cena, la noche de estancia.')}</p>
      <table className="data report board-report">
        <thead>
          <tr><th rowSpan={2}>{t('Fecha')}</th><th colSpan={2}>{t('Huéspedes')}</th>{meals.map(m => <th key={m} colSpan={2}>{MEALS[m]}</th>)}</tr>
          <tr className="sub">{[0, 1, 2, 3].map(i => <Fragment key={i}><th className="num">{t('Adultos')}</th><th className="num">{t('Niños')}</th></Fragment>)}</tr>
        </thead>
        <tbody>
          {d.rows.map(r => {
            const items = d.detail?.[r.date] ?? []
            const canOpen = items.length > 0
            return (
              <Fragment key={r.date}>
                <tr key={r.date} className={`${r.date === today ? 'is-today' : ''} ${canOpen ? 'clickable' : ''} ${open === r.date ? 'open' : ''}`}
                  onClick={() => canOpen && setOpen(open === r.date ? null : r.date)} aria-expanded={canOpen ? open === r.date : undefined}>
                  <td>{canOpen && <span className="caret">{open === r.date ? '▾' : '▸'}</span>} {fmtDay(fromIso(r.date))}</td>
                  {ac(r.guests)}{ac(r.breakfast)}{ac(r.lunch)}{ac(r.dinner)}
                </tr>
                {open === r.date && (
                  <tr key={r.date + '-d'} className="board-detail"><td colSpan={9}>
                    <ul>
                      {items.map(i => (
                        <li key={i.reservation_id}>
                          <b>{i.holder}</b> <small className="muted">{i.code} · {i.property}{i.unit ? ` · ${i.unit}` : ''} · {i.plan ?? d.boards[i.board]}</small>
                          <span className="board-meals">
                            {meals.filter(m => i.meals[m]).map(m => <span key={m} className="tag">{MEAL_ONE[m]}: {people(i.meals[m]!)}</span>)}
                          </span>
                        </li>
                      ))}
                    </ul>
                  </td></tr>
                )}
              </Fragment>
            )
          })}
        </tbody>
        <tfoot><tr><th>{t('Total')}</th>{ac(d.totals.guests)}{ac(d.totals.breakfast)}{ac(d.totals.lunch)}{ac(d.totals.dinner)}</tr></tfoot>
      </table>
      {!d.detail && <p className="small muted">{t('Elige un periodo más corto (hasta dos meses) para ver el detalle por reserva de cada día.')}</p>}
    </>
  )
}

function Kpi({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return <div className="kpi"><small>{label}</small><b>{value}</b>{hint && <span className="muted">{hint}</span>}</div>
}

function OccupancyReport({ d }: { d: Occupancy }) {
  const tot = d.totals
  return (
    <>
      <div className="kpis">
        <Kpi label={t('Ocupación')} value={pct(tot.occupancy)} hint={t(':sold de :available noches', { sold: tot.sold, available: tot.available })} />
        <Kpi label={t('Ingresos de alojamiento')} value={eur(tot.revenue)} hint={t('IVA incluido, sin extras')} />
        <Kpi label={t('ADR (precio medio por noche)')} value={eur(tot.adr)} />
        <Kpi label={t('RevPAR (ingreso por noche disponible)')} value={eur(tot.revpar)} />
      </div>
      <table className="data report">
        <thead><tr>
          <th>{d.group === 'month' ? t('Mes') : t('Día')}</th><th className="num">{t('Disponibles')}</th><th className="num">{t('Vendidas')}</th>
          <th>{t('Ocupación')}</th><th className="num">{t('Ingresos')}</th><th className="num">ADR</th><th className="num">RevPAR</th>
        </tr></thead>
        <tbody>
          {d.rows.map(r => (
            <tr key={r.period}>
              <td className="nowrap">{d.group === 'month' ? monthLabel(r.period!) : fmtDay(fromIso(r.period!))}</td>
              <td className="num">{r.available}</td><td className="num">{r.sold}</td>
              <td><span className="meter" aria-hidden><i style={{ width: `${Math.min(100, r.occupancy)}%` }} /></span> {pct(r.occupancy)}</td>
              <td className="num">{eur(r.revenue)}</td><td className="num">{eur(r.adr)}</td><td className="num">{eur(r.revpar)}</td>
            </tr>
          ))}
        </tbody>
        <tfoot><tr>
          <th>{t('Total')}</th><th className="num">{tot.available}</th><th className="num">{tot.sold}</th><th>{pct(tot.occupancy)}</th>
          <th className="num">{eur(tot.revenue)}</th><th className="num">{eur(tot.adr)}</th><th className="num">{eur(tot.revpar)}</th>
        </tr></tfoot>
      </table>
      <p className="muted small">{t('Noches disponibles: todas las unidades cada noche. Vendidas: noches de reservas confirmadas, en casa o terminadas. Ingresos: el precio de cada noche al reservar (o el total de la reserva repartido entre sus noches).')}</p>
    </>
  )
}

function ChannelsReport({ d }: { d: Channels }) {
  if (!d.rows.length) return <p className="muted">{t('No hay noches vendidas en este periodo.')}</p>
  return (
    <>
      <table className="data report">
        <thead><tr>
          <th>{t('Canal')}</th><th className="num">{t('Reservas')}</th><th className="num">{t('Noches')}</th><th className="num">{t('Ingresos')}</th>
          <th className="num">ADR</th><th>{t('% de ingresos')}</th><th className="num">{t('Cancelaciones')}</th>
        </tr></thead>
        <tbody>
          {d.rows.map(r => {
            const c = CHANNELS[r.channel] ?? { label: r.channel, color: '#888' }
            return (
              <tr key={r.channel}>
                <td><i className="dot" style={{ background: c.color }} aria-hidden /> {c.label}</td>
                <td className="num">{r.reservations}</td><td className="num">{r.nights}</td><td className="num">{eur(r.revenue)}</td><td className="num">{eur(r.adr)}</td>
                <td><span className="meter" aria-hidden><i style={{ width: `${r.share}%`, background: c.color }} /></span> {pct(r.share)}</td>
                <td className="num">{r.cancelled || '—'}</td>
              </tr>
            )
          })}
        </tbody>
        <tfoot><tr>
          <th>{t('Total')}</th><th className="num">{d.totals.reservations}</th><th className="num">{d.totals.nights}</th><th className="num">{eur(d.totals.revenue)}</th>
          <th className="num">{eur(d.totals.adr)}</th><th /><th className="num">{d.totals.cancelled || '—'}</th>
        </tr></tfoot>
      </table>
      <p className="muted small">{t('Cuenta las noches del periodo de cada reserva. Los importes de los canales son los que mandan las OTAs (antes de su comisión).')}</p>
    </>
  )
}

function CashReport({ d, methods }: { d: Cash; methods: Record<string, string> }) {
  const ui = useUi()
  return (
    <>
      <div className="kpis">
        <Kpi label={t('Total cobrado')} value={eur(d.total)} hint={t(':n movimientos', { n: d.movements.length })} />
        {Object.entries(d.by_method).map(([m, v]) => <Kpi key={m} label={methods[m] ?? m} value={eur(v)} />)}
      </div>
      {d.by_day.length > 1 && (
        <table className="data report">
          <thead><tr><th>{t('Día')}</th>{Object.keys(d.by_method).map(m => <th key={m} className="num">{methods[m] ?? m}</th>)}<th className="num">{t('Total')}</th></tr></thead>
          <tbody>
            {d.by_day.map(day => (
              <tr key={day.date}>
                <td className="nowrap">{fmtDay(fromIso(day.date))}</td>
                {Object.keys(d.by_method).map(m => <td key={m} className="num">{day.methods[m] ? eur(day.methods[m]) : '—'}</td>)}
                <td className="num"><b>{eur(day.total)}</b></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {d.movements.length === 0
        ? <p className="muted">{t('No hay cobros en este periodo.')}</p>
        : <table className="data report">
            <thead><tr><th>{t('Hora')}</th><th>{t('Reserva')}</th><th>{t('Forma de pago')}</th><th className="num">{t('Importe')}</th><th>{t('Cobrado por')}</th></tr></thead>
            <tbody>
              {d.movements.map(m => (
                <tr key={m.id} className={+m.amount < 0 ? 'neg' : ''}>
                  <td className="nowrap">{d.by_day.length > 1 && <small className="muted">{fmtDay(fromIso(m.at.slice(0, 10)))} · </small>}{time(m.at)}</td>
                  <td>{m.reservation_id
                    ? <button className="link-btn" onClick={() => ui.openReservation(m.reservation_id!)}>{m.code}</button>
                    : m.invoice_id ? <a href={`/invoices/${m.invoice_id}`}>{m.code}</a> : m.code} {m.holder}<br /><small className="muted">{m.property}{m.note ? ` · ${m.note}` : ''}</small></td>
                  <td>{methods[m.method] ?? m.method}</td>
                  <td className="num">{eur(m.amount)}</td>
                  <td>{m.user ?? <span className="muted">{t('automático')}</span>}</td>
                </tr>
              ))}
            </tbody>
          </table>}
    </>
  )
}

function InvoicingReport({ d, types }: { d: Invoicing; types: Record<string, string> }) {
  if (!d.rows.length) return <p className="muted">{t('No hay facturas emitidas en este periodo.')}</p>
  return (
    <>
      <div className="kpis">
        <Kpi label={t('Base imponible')} value={eur(d.totals.base)} />
        {d.rates.map(r => <Kpi key={r} label={t('IVA :rate %', { rate: r })} value={eur(d.totals.by_rate[r]?.vat ?? 0)} hint={t('Base :amount', { amount: eur(d.totals.by_rate[r]?.base ?? 0) })} />)}
        {parseFloat(d.totals.not_subject ?? '0') !== 0 && <Kpi label={t('No sujeto a IVA')} value={eur(d.totals.not_subject!)} hint={t('Tasa turística')} />}
        <Kpi label={t('Total facturado')} value={eur(d.totals.total)} hint={t(':n facturas', { n: d.rows.length })} />
      </div>
      <div className="table-scroll">
        <table className="data report">
          <thead><tr>
            <th>{t('Fecha')}</th><th>{t('Número')}</th><th>{t('Cliente')}</th>
            {d.rates.map(r => <th key={r} className="num">{t('Base :rate %', { rate: r })}</th>)}
            <th className="num">{t('IVA')}</th><th className="num">{t('Total')}</th><th>{t('Estado')}</th>
          </tr></thead>
          <tbody>
            {d.rows.map(r => (
              <tr key={r.id} className={r.status === 'voided' ? 'dim-row' : ''}>
                <td className="nowrap">{fmtDay(fromIso(r.issue_date))}</td>
                <td className="nowrap"><a href={`/invoices/${r.id}`}><b>{r.number}</b></a><br /><small className="muted">{types[r.type] ?? r.type}{r.rectifies ? ` · ${r.rectifies}` : ''}</small></td>
                <td>{r.customer ?? <span className="muted">{t('Simplificada')}</span>}{r.customer_tax_id && <><br /><small className="muted">{r.customer_tax_id}</small></>}</td>
                {d.rates.map(rate => <td key={rate} className="num">{r.by_rate[rate] ? eur(r.by_rate[rate].base) : '—'}</td>)}
                <td className="num">{eur(r.vat)}</td><td className="num">{eur(r.total)}</td>
                <td>{STATUS[r.status] ?? r.status}</td>
              </tr>
            ))}
          </tbody>
          <tfoot><tr>
            <th colSpan={3}>{t('Total (sin anuladas)')}</th>
            {d.rates.map(r => <th key={r} className="num">{eur(d.totals.by_rate[r]?.base ?? 0)}</th>)}
            <th className="num">{eur(d.totals.vat)}</th><th className="num">{eur(d.totals.total)}</th><th />
          </tr></tfoot>
        </table>
      </div>
      <p className="muted small">{t('El fichero para Excel lleva además el emisor, los NIF y la cuota de IVA de cada tipo.')}</p>
    </>
  )
}

/** Liquidación de la tasa turística: estancias con llegada en el periodo (el impuesto se devenga al empezar). */
function TaxReport({ d }: { d: Tax }) {
  const ui = useUi()
  if (d.rows.length === 0) return <p className="muted">{t('No hay estancias con tasa turística en este periodo. Se configura en Configuración → Tasa turística.')}</p>
  return (
    <>
      <div className="kpis">
        <Kpi label={t('A liquidar')} value={eur(d.totals.amount)} hint={t('Facturado: :amount', { amount: eur(d.totals.invoiced) })} />
        <Kpi label={t('Estancias')} value={String(d.totals.stays)} hint={t('personas × noches gravadas')} />
        <Kpi label={t('Personas')} value={String(d.totals.persons)} hint={t(':n exentas', { n: d.totals.exempt })} />
      </div>
      {d.by_property.length > 1 && (
        <table className="data">
          <thead><tr><th>{t('Alojamiento')}</th><th className="num">{t('Personas')}</th><th className="num">{t('Exentas')}</th><th className="num">{t('Estancias')}</th><th className="num">{t('Importe')}</th></tr></thead>
          <tbody>{d.by_property.map(p => <tr key={p.property ?? ''}><td>{p.property}</td><td className="num">{p.persons}</td><td className="num">{p.exempt}</td><td className="num">{p.stays}</td><td className="num">{eur(p.amount)}</td></tr>)}</tbody>
        </table>
      )}
      <table className="data">
        <thead><tr><th>{t('Llegada')}</th><th>{t('Reserva')}</th><th>{t('Alojamiento')}</th><th className="num">{t('Personas')}</th><th className="num">{t('Exentas')}</th><th className="num">{t('Noches gravadas')}</th><th className="num">{t('Estancias')}</th><th className="num">{t('Importe')}</th></tr></thead>
        <tbody>
          {d.rows.map(r => (
            <tr key={r.id}>
              <td>{fmtDay(fromIso(r.arrival))} → {fmtDay(fromIso(r.departure))}</td>
              <td>{r.reservation_id ? <a href="#" onClick={e => { e.preventDefault(); ui.openReservation(r.reservation_id!) }}>{r.holder}</a> : r.holder}<br /><small className="muted">{r.code}{r.unit ? ` · ${r.unit}` : ''}</small></td>
              <td>{r.property}</td>
              <td className="num">{r.persons}</td><td className="num">{r.exempt}</td><td className="num">{r.taxable_nights}</td><td className="num">{r.stays}</td>
              <td className="num">{eur(r.amount)}{!r.invoiced && <><br /><small className="muted">{t('sin facturar')}</small></>}</td>
            </tr>
          ))}
        </tbody>
        <tfoot><tr><th colSpan={3}>{t('Total')}</th><th className="num">{d.totals.persons}</th><th className="num">{d.totals.exempt}</th><th /><th className="num">{d.totals.stays}</th><th className="num">{eur(d.totals.amount)}</th></tr></tfoot>
      </table>
    </>
  )
}

/** Encuesta de Ocupación Hotelera del INE: un alojamiento y un mes, con el fichero XML para IRIA. */
function IneReport({ d, from }: { d: Ine; from: string }) {
  const s = d.survey
  const [month, setMonth] = useState(from.slice(0, 7))
  const [open, setOpen] = useState(String(s?.open_days ?? ''))
  const go = (params: Record<string, string>) => router.get('/reports', { report: 'ine', from: `${month}-01`, property: d.property ?? '', open_days: open, ...params }, { preserveScroll: true, replace: true })
  if (!s) return <p className="muted">{t('No hay alojamientos.')}</p>
  const xml = `/reports/ine/${s.property_id}.xml?${new URLSearchParams({ month: s.month, open_days: String(s.open_days) })}`
  const blocked = s.issues.length > 0

  return (
    <>
      <form className="row gap wrap report-range" onSubmit={e => { e.preventDefault(); go({}) }}>
        {d.properties.length > 1 && (
          <label>{t('Alojamiento')}
            <select value={d.property ?? ''} onChange={e => go({ property: e.target.value })}>
              {d.properties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          </label>
        )}
        <label><Req>{t('Mes')}</Req><input type="month" value={month} onChange={e => setMonth(e.target.value)} /></label>
        <label>{t('Días abierto')}<input inputMode="numeric" className="narrow" value={open} onChange={e => setOpen(e.target.value.replace(/\D/g, ''))} /></label>
        <button className="btn primary sm">{t('Ver')}</button>
        <a className={`btn sm ${blocked ? 'ghost disabled' : 'primary'}`} href={blocked ? undefined : xml} aria-disabled={blocked} download>{t('Descargar XML para el INE')}</a>
      </form>

      {blocked
        ? <div className="banner warn-banner"><b>{t('Antes de enviarla:')}</b><ul>{s.issues.map(i => <li key={i}>{i}</li>)}</ul></div>
        : <p className="muted small">{t('Sube el fichero en IRIA (iria.ine.es) → Encuesta de Ocupación Hotelera → «Enviar fichero XML», antes del día 5 del mes siguiente. Ya va validado con el esquema del INE.')}</p>}
      {s.totals.unknown > 0 && <p className="small">{t(':n viajeros sin residencia registrada (reservas sin check-in completo) se cuentan en la provincia del establecimiento.', { n: s.totals.unknown })}</p>}
      {s.totals.pending_arrivals > 0 && <p className="small">{t(':n reservas confirmadas del mes no llegaron a hacer el check-in: si fueron no shows, márcalas para que no cuenten.', { n: s.totals.pending_arrivals })}</p>}

      <div className="kpis">
        <Kpi label={t('Viajeros entrados')} value={String(s.totals.entries)} />
        <Kpi label={t('Pernoctaciones')} value={String(s.totals.nights)} hint={t(':beds plazas', { beds: s.header.beds })} />
        <Kpi label={t('Habitaciones ocupadas')} value={String(s.totals.rooms)} hint={t(':rooms habitaciones × :days días', { rooms: s.header.rooms, days: s.open_days })} />
        <Kpi label={t('ADR sin IVA')} value={eur(s.prices.adr)} hint={t('RevPAR :amount', { amount: eur(s.prices.revpar) })} />
      </div>

      <div className="row gap wrap ine-cols">
        <table className="data report">
          <thead><tr><th>{t('Residencia')}</th><th>{t('Código')}</th><th className="num">{t('Viajeros')}</th><th className="num">{t('Pernoctaciones')}</th></tr></thead>
          <tbody>
            {s.residences.length === 0 && <tr><td colSpan={4} className="muted">{t('Sin viajeros este mes.')}</td></tr>}
            {s.residences.map(r => (
              <tr key={r.code}>
                <td>{r.kind === 'province' ? r.label : (new Intl.DisplayNames([intlLocale()], { type: 'region' }).of(alpha2(r.code)) ?? r.code)}</td>
                <td><small className="muted">{r.code}</small></td>
                <td className="num">{r.entries}</td><td className="num">{r.nights}</td>
              </tr>
            ))}
          </tbody>
          <tfoot><tr><th colSpan={2}>{t('Total')}</th><th className="num">{s.totals.entries}</th><th className="num">{s.totals.nights}</th></tr></tfoot>
        </table>

        <table className="data report">
          <thead><tr><th>{t('Tipo de cliente')}</th><th className="num">{t('ADR sin IVA')}</th><th className="num">{t('% habitaciones')}</th></tr></thead>
          <tbody>
            {Object.entries(d.segments).map(([k, label]) => {
              const seg = s.prices.segments[k]
              return <tr key={k} className={seg.nights ? '' : 'dim-row'}><td>{label}</td><td className="num">{eur(seg.adr)}</td><td className="num">{pct(parseFloat(seg.pct))}</td></tr>
            })}
          </tbody>
        </table>
      </div>
      <p className="muted small">{t('El tipo de cliente sale del canal: directa → particulares, web propia → contratación en la web, Booking/Expedia/Airbnb → agencia on-line, grupos → grupos. El ADR es solo alojamiento, sin IVA.')}</p>

      {d.can_settings && <IneSettingsForm key={s.property_id} propertyId={s.property_id} settings={s.settings} types={d.types} beds={s.header.beds} />}
    </>
  )
}

/** ISO alfa-3 → alfa-2 para mostrar el nombre del país (los más habituales; si no, el código). */
const A3: Record<string, string> = { DEU: 'DE', FRA: 'FR', GBR: 'GB', ITA: 'IT', PRT: 'PT', NLD: 'NL', BEL: 'BE', CHE: 'CH', AUT: 'AT', IRL: 'IE', USA: 'US', CAN: 'CA', MEX: 'MX', ARG: 'AR', BRA: 'BR', CHN: 'CN', JPN: 'JP', SWE: 'SE', NOR: 'NO', DNK: 'DK', FIN: 'FI', POL: 'PL', RUS: 'RU', CZE: 'CZ', ROU: 'RO', MAR: 'MA', AUS: 'AU', KOR: 'KR', ISR: 'IL', COL: 'CO', CHL: 'CL', LUX: 'LU', GRC: 'GR', HUN: 'HU', UKR: 'UA', TUR: 'TR', IND: 'IN' }
const alpha2 = (a3: string) => A3[a3] ?? a3

function IneSettingsForm({ propertyId, settings, types, beds }: { propertyId: string; settings: IneSettings; types: Record<string, string[]>; beds: number }) {
  const [open, setOpen] = useState(!settings.phone || !settings.category || !settings.address)
  const num = (v: number | null) => v == null ? '' : String(v)
  const f = useForm({ ...settings, address: settings.address ?? '', category: settings.category ?? '', postal_code: settings.postal_code ?? '', municipality: settings.municipality ?? '', phone: settings.phone ?? '', url: settings.url ?? '', beds: num(settings.beds), staff_unpaid: num(settings.staff_unpaid), staff_fixed: num(settings.staff_fixed), staff_temporary: num(settings.staff_temporary) })
  const d = f.data
  const digits = (k: 'beds' | 'staff_unpaid' | 'staff_fixed' | 'staff_temporary') => (e: React.ChangeEvent<HTMLInputElement>) => f.setData(k, e.target.value.replace(/\D/g, ''))
  const save = (e: React.FormEvent) => {
    e.preventDefault()
    f.put(`/reports/ine/${propertyId}`, { preserveScroll: true, onSuccess: () => setOpen(false) })
  }
  const err = (k: keyof typeof f.errors) => f.errors[k] && <span className="err">{f.errors[k]}</span>

  return (
    <div className="card">
      <header>
        <div><h3>{t('Datos del establecimiento para el INE')}</h3><small className="muted">{t('Cabecera de la encuesta y personal ocupado')}</small></div>
        {!open && <button className="btn ghost sm" onClick={() => setOpen(true)}>{t('Editar')}</button>}
      </header>
      {open && (
        <form className="panel-form" onSubmit={save}>
          <div className="row gap wrap">
            <label><Req>{t('Tipo')}</Req>
              <select value={d.type} onChange={e => f.setData({ ...d, type: e.target.value, category: types[e.target.value]?.[0] ?? '' })}>
                {Object.keys(types).map(k => <option key={k} value={k}>{k}</option>)}
              </select>
            </label>
            <label><Req>{t('Categoría')}</Req>
              <select value={d.category} onChange={e => f.setData('category', e.target.value)}>
                <option value="">—</option>
                {(types[d.type] ?? []).map(c => <option key={c} value={c}>{c}</option>)}
              </select>{err('category')}
            </label>
            <label>{t('N.º de registro')}<input value={d.registry} maxLength={50} onChange={e => f.setData('registry', e.target.value)} /></label>
          </div>
          <div className="row gap wrap">
            <label><Req>{t('Dirección')}</Req><input value={d.address} maxLength={100} onChange={e => f.setData('address', e.target.value)} />{err('address')}</label>
            <label><Req>{t('Código postal')}</Req><input inputMode="numeric" className="narrow" maxLength={5} value={d.postal_code} onChange={e => f.setData('postal_code', e.target.value.replace(/\D/g, ''))} />{err('postal_code')}</label>
            <label><Req>{t('Municipio')}</Req><input value={d.municipality} maxLength={33} onChange={e => f.setData('municipality', e.target.value)} />{err('municipality')}</label>
            <label><Req>{t('Teléfono')}</Req><input type="tel" value={d.phone} onChange={e => f.setData('phone', e.target.value)} />{err('phone')}</label>
            <label>{t('Web')}<input type="url" value={d.url} placeholder="https://" onChange={e => f.setData('url', e.target.value)} />{err('url')}</label>
          </div>
          <div className="row gap wrap">
            <label>{t('Plazas (sin supletorias)')}<input inputMode="numeric" className="narrow" value={d.beds} placeholder={String(beds)} onChange={digits('beds')} /></label>
            <label>{t('Personal no remunerado')}<input inputMode="numeric" className="narrow" value={d.staff_unpaid} onChange={digits('staff_unpaid')} /></label>
            <label>{t('Personal fijo')}<input inputMode="numeric" className="narrow" value={d.staff_fixed} onChange={digits('staff_fixed')} /></label>
            <label>{t('Personal eventual')}<input inputMode="numeric" className="narrow" value={d.staff_temporary} onChange={digits('staff_temporary')} /></label>
          </div>
          <p className="small muted">{t('Las plazas, si no las indicas, son la suma de la capacidad de las unidades. El personal es el de este mes: si lo dejas vacío no se envía.')}</p>
          <div className="row gap">
            <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
            <button type="button" className="btn ghost sm" onClick={() => { f.reset(); setOpen(false) }}>{t('Cancelar')}</button>
          </div>
        </form>
      )}
    </div>
  )
}
