import { router } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import { useUi } from '../components/Layout'
import { CHANNELS, eur, fmtDay, fromIso, todayIso, type Channel } from '../lib'
import { intlLocale, lazy, t } from '../i18n'

type Report = 'ocupacion' | 'canales' | 'caja' | 'facturacion'
interface Kpis { period: string | null; available: number; sold: number; occupancy: number; revenue: string; adr: string; revpar: string }
interface Occupancy { rows: Kpis[]; totals: Kpis; group: 'day' | 'month' }
interface ChannelRow { channel: Channel; reservations: number; nights: number; revenue: string; adr: string; share: number; cancelled: number }
interface Channels { rows: ChannelRow[]; totals: { reservations: number; nights: number; revenue: string; adr: string; cancelled: number } }
interface Movement { id: string; at: string; reservation_id: string; code: string; holder: string; property: string; method: string; amount: string; user: string | null; note: string | null }
interface Cash { movements: Movement[]; by_method: Record<string, string>; by_day: { date: string; total: string; methods: Record<string, string> }[]; total: string }
interface InvoiceRow {
  id: string; issue_date: string; number: string; type: string; entity: string; entity_tax_id: string; property: string
  customer: string | null; customer_tax_id: string | null; rectifies: string | null
  by_rate: Record<string, { base: string; vat: string }>; base: string; vat: string; total: string; status: 'issued' | 'rectified' | 'voided'
}
interface Invoicing { rows: InvoiceRow[]; rates: string[]; totals: { base: string; vat: string; total: string; by_rate: Record<string, { base: string; vat: string }> } }

interface Props {
  report: Report; from: string; to: string
  data: Occupancy | Channels | Cash | Invoicing
  methods: Record<string, string>; invoice_types: Record<string, string>
}

const TABS = lazy<Record<Report, string>>({ ocupacion: 'Ocupación, ADR y RevPAR', canales: 'Producción por canal', caja: 'Caja', facturacion: 'Facturación para la gestoría' })
const STATUS = lazy<Record<string, string>>({ issued: 'Emitida', rectified: 'Rectificada', voided: 'Anulada' })

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
function presets(): { label: string; from: string; to: string }[] {
  const n = new Date()
  const y = n.getFullYear(), m = n.getMonth(), q = Math.floor(m / 3) * 3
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
    router.get('/informes', { report, ...range, ...params }, { preserveScroll: true, replace: true })
  const csv = `/informes/${report}.csv?${new URLSearchParams({ from, to })}`

  return (
    <Layout title={t('Informes')} actions={<a className="btn ghost" href={csv} download>{t('Descargar para Excel')}</a>}>
      <section className="settings wide">
        <div className="seg tabs" role="tablist">
          {(Object.keys(TABS) as Report[]).map(k => (
            <button key={k} role="tab" aria-selected={k === report} className={`btn ghost ${k === report ? 'on' : ''}`}
              onClick={() => router.get('/informes', { report: k }, { preserveScroll: true })}>{TABS[k]}</button>
          ))}
        </div>

        <form className="row gap wrap report-range" onSubmit={e => { e.preventDefault(); go({}) }}>
          <label>{t('Desde')}<input type="date" value={range.from} onChange={e => setRange(r => ({ ...r, from: e.target.value }))} /></label>
          <label>{t('Hasta')}<input type="date" value={range.to} min={range.from} onChange={e => setRange(r => ({ ...r, to: e.target.value }))} /></label>
          <button className="btn primary sm">{t('Ver')}</button>
          <div className="presets">
            {presets().map(p => (
              <button type="button" key={p.label} className={`btn ghost sm ${p.from === from && p.to === to ? 'on' : ''}`}
                onClick={() => { setRange({ from: p.from, to: p.to }); go({ from: p.from, to: p.to }) }}>{p.label}</button>
            ))}
          </div>
        </form>

        {report === 'ocupacion' && <OccupancyReport d={data as Occupancy} />}
        {report === 'canales' && <ChannelsReport d={data as Channels} />}
        {report === 'caja' && <CashReport d={data as Cash} methods={methods} />}
        {report === 'facturacion' && <InvoicingReport d={data as Invoicing} types={invoice_types} />}
      </section>
    </Layout>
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
                  <td><button className="link-btn" onClick={() => ui.openReservation(m.reservation_id)}>{m.code}</button> {m.holder}<br /><small className="muted">{m.property}{m.note ? ` · ${m.note}` : ''}</small></td>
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
                <td className="nowrap"><a href={`/facturas/${r.id}`}><b>{r.number}</b></a><br /><small className="muted">{types[r.type] ?? r.type}{r.rectifies ? ` · ${r.rectifies}` : ''}</small></td>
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
