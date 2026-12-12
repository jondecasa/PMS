import { Link, router, useForm } from '@inertiajs/react'
import { useMemo, useState } from 'react'
import Layout, { useUi } from '../components/Layout'
import { eur } from '../lib'
import { intlLocale, t } from '../i18n'
import Req from '../components/Req'
import { confirmDialog } from '../components/confirm'

interface Summary { totals: Record<string, string>; cash_in: string; cash_out: string; payments: string; expected_cash: string }
interface PaymentRow { id: string; amount: string; method: string; paid_at: string; holder: string | null; unit: string | null; reservation_id: string | null; invoice_id: string | null; invoice_number: string | null; user: string | null; note: string | null }
interface MovementRow { id: string; amount: string; concept: string; at: string; user: string | null }
interface Shift {
  id: string; property: string | null; property_id: string; user: string | null; closer: string | null
  opened_at: string; closed_at: string | null; opening_float: string
  expected_cash: string | null; counted_cash: string | null; difference: string | null; counted_card: string | null
  totals: Record<string, string> | null; count_detail: Record<string, number> | null; notes: string | null
  summary?: Summary; payments?: PaymentRow[]; movements?: MovementRow[]; mine?: boolean
}
interface PropertyRow { id: string; name: string; require_cash_shift: boolean; suggested_float: string; mine: boolean }
interface Props {
  properties: PropertyRow[]; selected: string | null; open: Shift[]; history: Shift[]; detail: Shift | null
  denominations: string[]; methods: Record<string, string>; manager: boolean; can_settings: boolean
}

const opts = { preserveScroll: true }
const when = (s: string) => new Date(s).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
const time = (s: string) => new Date(s).toLocaleTimeString(intlLocale(), { hour: '2-digit', minute: '2-digit' })
const num = (v: string) => parseFloat(v.replace(',', '.')) || 0

/** Caja por turno y usuario: abrir con fondo, apuntar entradas y salidas, cerrar contando el efectivo. */
export default function Cash(p: Props) {
  if (p.detail) return <ZReport s={p.detail} methods={p.methods} denominations={p.denominations} />
  const toOpen = p.properties.filter(x => !x.mine)

  return (
    <Layout title={t('Caja')}>
      <section className="settings wide cash-page">
        {p.open.length === 0 && <p className="muted">{t('No tienes la caja abierta. Ábrela al empezar el turno con el dinero que hay en el cajón: los cobros que hagas quedarán en tu turno.')}</p>}
        {p.open.map(s => <OpenShift key={s.id} s={s} p={p} />)}
        {toOpen.length > 0 && <OpenForm key={toOpen.map(x => x.id).join()} properties={toOpen} selected={p.selected} multi={p.properties.length > 1} />}

        <h2>{t('Turnos cerrados')}</h2>
        {p.history.length === 0 ? <p className="muted">{t('Aún no hay turnos cerrados.')}</p> : (
          <table className="data">
            <thead><tr><th>{t('Turno')}</th><th>{t('Alojamiento')}</th><th>{t('Usuario')}</th><th className="num">{t('Esperado')}</th><th className="num">{t('Contado')}</th><th className="num">{t('Descuadre')}</th><th /></tr></thead>
            <tbody>
              {p.history.map(s => (
                <tr key={s.id}>
                  <td>{when(s.opened_at)} → {s.closed_at ? time(s.closed_at) : ''}</td>
                  <td>{s.property}</td>
                  <td>{s.user}{s.closer && s.closer !== s.user ? <small className="muted"> · {t('cerró :name', { name: s.closer })}</small> : null}</td>
                  <td className="num">{eur(s.expected_cash ?? 0)}</td>
                  <td className="num">{eur(s.counted_cash ?? 0)}</td>
                  <td className="num"><Diff v={num(s.difference ?? '0')} /></td>
                  <td><Link href={`/cash?shift=${s.id}`}>{t('Ver')}</Link></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}

        {p.can_settings && (
          <div className="card">
            <h3>{t('Ajustes de caja')}</h3>
            {p.properties.map(x => (
              <label key={x.id} className="check">
                <input type="checkbox" checked={x.require_cash_shift} onChange={e => router.put(`/cash/settings/${x.id}`, { require_cash_shift: e.target.checked }, opts)} />
                {p.properties.length > 1 ? `${x.name}: ` : ''}{t('Para cobrar en efectivo hay que tener la caja abierta')}
              </label>
            ))}
          </div>
        )}
      </section>
    </Layout>
  )
}

function Diff({ v }: { v: number }) {
  if (Math.abs(v) < 0.005) return <span className="cash-ok">{t('Cuadra')}</span>
  return <span className={v < 0 ? 'cash-short' : 'cash-over'}>{v > 0 ? '+' : ''}{eur(v)} {v < 0 ? t('(falta)') : t('(sobra)')}</span>
}

function OpenForm({ properties, selected, multi }: { properties: PropertyRow[]; selected: string | null; multi: boolean }) {
  const first = properties.find(x => x.id === selected) ?? properties[0]
  const f = useForm({ property_id: first.id, opening_float: first.suggested_float })
  return (
    <form className="panel-form inline" onSubmit={e => { e.preventDefault(); f.transform(d => ({ ...d, opening_float: d.opening_float.replace(',', '.') })); f.post('/cash/open', opts) }}>
      <h3>{t('Abrir caja')}{multi && properties.length === 1 ? ` · ${properties[0].name}` : ''}</h3>
      <div className="row gap wrap">
        {properties.length > 1 && (
          <label><Req>{t('Alojamiento')}</Req>
            <select value={f.data.property_id} onChange={e => f.setData({ property_id: e.target.value, opening_float: properties.find(x => x.id === e.target.value)?.suggested_float ?? '0.00' })}>
              {properties.map(x => <option key={x.id} value={x.id}>{x.name}</option>)}
            </select>
          </label>
        )}
        <label><Req>{t('Fondo inicial')}</Req><input inputMode="decimal" value={f.data.opening_float} onChange={e => f.setData('opening_float', e.target.value)} />{f.errors.opening_float && <span className="err">{f.errors.opening_float}</span>}</label>
      </div>
      <p className="small muted">{t('Propuesto: lo que se contó al cerrar el último turno.')}</p>
      <button className="btn primary sm" disabled={f.processing}>{t('Abrir caja')}</button>
    </form>
  )
}

function OpenShift({ s, p }: { s: Shift; p: Props }) {
  const [closing, setClosing] = useState(false)
  const sum = s.summary!
  const card = num(sum.totals.card ?? '0')
  const other = Object.entries(sum.totals).filter(([m]) => m !== 'cash' && m !== 'card')
  return (
    <div className="card cash-shift">
      <header>
        <div>
          <h2>{s.mine ? t('Tu caja') : t('Caja de :name', { name: s.user ?? '' })}{p.properties.length > 1 ? ` · ${s.property}` : ''}</h2>
          <small className="muted">{t('Abierta :when con :amount de fondo', { when: when(s.opened_at), amount: eur(s.opening_float) })}</small>
        </div>
        {!closing && <button className="btn primary" onClick={() => setClosing(true)}>{t('Cerrar caja')}</button>}
      </header>

      <div className="kpis">
        <div className="kpi"><small>{t('Efectivo cobrado')}</small><b>{eur(sum.totals.cash ?? 0)}</b></div>
        <div className="kpi"><small>{t('Tarjeta (datáfono)')}</small><b>{eur(card)}</b></div>
        <div className="kpi"><small>{t('Entradas y salidas')}</small><b>{eur(num(sum.cash_in) + num(sum.cash_out))}</b><span>+{eur(sum.cash_in)} / {eur(sum.cash_out)}</span></div>
        <div className="kpi"><small>{t('Efectivo en el cajón')}</small><b>{eur(sum.expected_cash)}</b><span>{t('fondo + efectivo ± entradas y salidas')}</span></div>
      </div>
      {other.length > 0 && <p className="small muted">{other.map(([m, v]) => `${p.methods[m] ?? m}: ${eur(v)}`).join(' · ')}</p>}

      {closing && <CloseForm s={s} denominations={p.denominations} onCancel={() => setClosing(false)} />}

      <div className="grid2 cash-lists">
        <div>
          <h3>{t('Cobros del turno')}</h3>
          <PaymentsTable rows={s.payments!} methods={p.methods} />
        </div>
        <div>
          <h3>{t('Entradas y salidas de efectivo')}</h3>
          <MovementsTable rows={s.movements!} />
          <MovementForm shiftId={s.id} />
        </div>
      </div>
    </div>
  )
}

function PaymentsTable({ rows, methods }: { rows: PaymentRow[]; methods: Record<string, string> }) {
  const ui = useUi()
  if (rows.length === 0) return <p className="muted small">{t('Aún no hay cobros en este turno.')}</p>
  return (
    <table className="data">
      <tbody>
        {rows.map(r => (
          <tr key={r.id}>
            <td>{time(r.paid_at)}</td>
            <td>{r.reservation_id && ui ? <a href="#" onClick={e => { e.preventDefault(); ui.openReservation(r.reservation_id!) }}>{r.holder}</a> : r.holder}{r.unit ? <small className="muted"> · {r.unit}</small> : null}
              {r.invoice_id && <small className="muted"> · <a href={`/invoices/${r.invoice_id}`}>{r.invoice_number}</a></small>}</td>
            <td>{methods[r.method] ?? r.method}</td>
            <td className="num">{eur(r.amount)}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

function MovementsTable({ rows }: { rows: MovementRow[] }) {
  if (rows.length === 0) return <p className="muted small">{t('Ninguna todavía.')}</p>
  return (
    <table className="data">
      <tbody>
        {rows.map(m => (
          <tr key={m.id}>
            <td>{time(m.at)}</td>
            <td>{m.concept}{m.user ? <small className="muted"> · {m.user}</small> : null}</td>
            <td className={`num ${num(m.amount) < 0 ? 'cash-short' : ''}`}>{num(m.amount) > 0 ? '+' : ''}{eur(m.amount)}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

function MovementForm({ shiftId }: { shiftId: string }) {
  const f = useForm({ type: 'out', amount: '', concept: '' })
  return (
    <form className="row gap wrap cash-move" onSubmit={e => {
      e.preventDefault()
      f.transform(d => ({ ...d, amount: d.amount.replace(',', '.') }))
      f.post(`/cash/${shiftId}/movements`, { ...opts, onSuccess: () => f.reset('amount', 'concept') })
    }}>
      <select value={f.data.type} onChange={e => f.setData('type', e.target.value)} aria-label={t('Tipo')}>
        <option value="out">{t('Salida')}</option>
        <option value="in">{t('Entrada')}</option>
      </select>
      <input inputMode="decimal" className="narrow" placeholder={t('Importe')} value={f.data.amount} onChange={e => f.setData('amount', e.target.value)} />
      <input className="grow" placeholder={t('Concepto (p. ej. a la caja fuerte, pago al panadero)')} maxLength={160} value={f.data.concept} onChange={e => f.setData('concept', e.target.value)} />
      <button className="btn ghost sm" disabled={f.processing || !f.data.amount || !f.data.concept.trim()}>{t('Apuntar')}</button>
      {(f.errors.amount || f.errors.concept) && <span className="err">{f.errors.amount ?? f.errors.concept}</span>}
    </form>
  )
}

function CloseForm({ s, denominations, onCancel }: { s: Shift; denominations: string[]; onCancel: () => void }) {
  const [byCount, setByCount] = useState(true)
  const [detail, setDetail] = useState<Record<string, string>>({})
  const [amount, setAmount] = useState('')
  const [cardTotal, setCardTotal] = useState('')
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState(false)
  const expected = num(s.summary!.expected_cash)
  const counted = useMemo(() => byCount
    ? Math.round(denominations.reduce((a, d) => a + parseFloat(d) * (parseInt(detail[d] || '0', 10) || 0), 0) * 100) / 100
    : num(amount), [byCount, detail, amount, denominations])
  const diff = Math.round((counted - expected) * 100) / 100
  const cardExpected = num(s.summary!.totals.card ?? '0')
  const ready = byCount ? Object.values(detail).some(v => parseInt(v, 10) > 0) || expected === 0 : amount.trim() !== ''

  const submit = async () => {
    if (diff !== 0 && !(await confirmDialog(t('Hay un descuadre de :amount. ¿Cerrar la caja igualmente?', { amount: eur(diff) }), { title: t('La caja no cuadra'), confirm: t('Cerrar con descuadre'), cancel: t('Volver a contar'), danger: true }))) return
    setBusy(true)
    router.post(`/cash/${s.id}/close`, {
      ...(byCount ? { count_detail: Object.fromEntries(Object.entries(detail).filter(([, v]) => parseInt(v, 10) > 0).map(([k, v]) => [k, parseInt(v, 10)])) } : { counted_cash: String(counted) }),
      counted_card: cardTotal.trim() ? String(num(cardTotal)) : null, notes: notes.trim() || null,
    }, { ...opts, onFinish: () => setBusy(false) })
  }

  return (
    <div className="panel-form cash-close">
      <div className="row between wrap gap">
        <h3>{t('Cierre de caja')}</h3>
        <div className="seg" role="group">
          <button type="button" className={`btn ghost sm ${byCount ? 'on' : ''}`} onClick={() => setByCount(true)}>{t('Contar billetes y monedas')}</button>
          <button type="button" className={`btn ghost sm ${!byCount ? 'on' : ''}`} onClick={() => setByCount(false)}>{t('Importe total')}</button>
        </div>
      </div>
      {byCount ? (
        <div className="cash-count">
          {denominations.map(d => {
            const n = parseInt(detail[d] || '0', 10) || 0
            return (
              <label key={d} className={parseFloat(d) >= 5 ? 'bill' : 'coin'}>
                <span>{eur(d)}</span>
                <input inputMode="numeric" value={detail[d] ?? ''} placeholder="0" onChange={e => setDetail(x => ({ ...x, [d]: e.target.value.replace(/\D/g, '') }))} />
                <small className="muted">{n > 0 ? eur(n * parseFloat(d)) : ''}</small>
              </label>
            )
          })}
        </div>
      ) : (
        <label>{t('Efectivo contado')}<input inputMode="decimal" value={amount} onChange={e => setAmount(e.target.value)} autoFocus /></label>
      )}
      <div className="cash-result">
        <div><small>{t('Esperado')}</small><b>{eur(expected)}</b></div>
        <div><small>{t('Contado')}</small><b>{eur(counted)}</b></div>
        <div><small>{t('Descuadre')}</small><b><Diff v={ready ? diff : 0} /></b></div>
      </div>
      <div className="row gap wrap">
        <label>{t('Total del datáfono (opcional)')}<input inputMode="decimal" value={cardTotal} placeholder={cardExpected.toFixed(2)} onChange={e => setCardTotal(e.target.value)} />
          {cardTotal.trim() && Math.abs(num(cardTotal) - cardExpected) >= 0.005 && <span className="err">{t('No coincide con los cobros con tarjeta (:amount).', { amount: eur(cardExpected) })}</span>}
        </label>
        <label className="grow">{t('Notas')}<input value={notes} maxLength={1000} onChange={e => setNotes(e.target.value)} placeholder={t('Explica el descuadre, si lo hay')} /></label>
      </div>
      <div className="row gap">
        <button className="btn primary" disabled={busy || !ready} onClick={submit}>{t('Cerrar caja')}</button>
        <button className="btn ghost" onClick={onCancel}>{t('Cancelar')}</button>
      </div>
    </div>
  )
}

/** Informe Z: el resumen de un turno, para imprimir y guardar con el dinero. */
function ZReport({ s, methods, denominations }: { s: Shift; methods: Record<string, string>; denominations: string[] }) {
  const sum = s.summary!
  const closed = !!s.closed_at
  return (
    <Layout title={t('Informe de caja')} actions={<><Link className="btn ghost no-print" href="/cash">{t('Volver a la caja')}</Link><button className="btn primary no-print" onClick={() => window.print()}>{t('Imprimir')}</button></>}>
      <section className="settings cash-z">
        <h2>{t('Informe de caja (Z)')} · {s.property}</h2>
        <p className="muted">{t(':user · abierta :from', { user: s.user ?? '', from: when(s.opened_at) })}{closed ? ` · ${t('cerrada :to por :name', { to: when(s.closed_at!), name: s.closer ?? '' })}` : ` · ${t('todavía abierta')}`}</p>
        <table className="data z-table">
          <tbody>
            <tr><td>{t('Fondo inicial')}</td><td className="num">{eur(s.opening_float)}</td></tr>
            {Object.entries(sum.totals).map(([m, v]) => <tr key={m}><td>{t('Cobros')}: {methods[m] ?? m}</td><td className="num">{eur(v)}</td></tr>)}
            <tr><td>{t('Entradas de efectivo')}</td><td className="num">{eur(sum.cash_in)}</td></tr>
            <tr><td>{t('Salidas de efectivo')}</td><td className="num">{eur(sum.cash_out)}</td></tr>
            <tr className="z-strong"><td>{t('Efectivo esperado')}</td><td className="num">{eur(sum.expected_cash)}</td></tr>
            {closed && <>
              <tr className="z-strong"><td>{t('Efectivo contado')}</td><td className="num">{eur(s.counted_cash ?? 0)}</td></tr>
              <tr className="z-strong"><td>{t('Descuadre')}</td><td className="num"><Diff v={num(s.difference ?? '0')} /></td></tr>
              {s.counted_card && <tr><td>{t('Total del datáfono')}</td><td className="num">{eur(s.counted_card)}</td></tr>}
            </>}
          </tbody>
        </table>
        {s.notes && <p><b>{t('Notas')}:</b> {s.notes}</p>}

        {s.count_detail && Object.keys(s.count_detail).length > 0 && <>
          <h3>{t('Recuento')}</h3>
          <table className="data z-table">
            <tbody>
              {denominations.filter(d => s.count_detail![d]).map(d => <tr key={d}><td>{s.count_detail![d]} × {eur(d)}</td><td className="num">{eur(s.count_detail![d] * parseFloat(d))}</td></tr>)}
            </tbody>
          </table>
        </>}

        <h3>{t('Cobros del turno')}</h3>
        <PaymentsTable rows={s.payments!} methods={methods} />
        {s.movements!.length > 0 && <><h3>{t('Entradas y salidas de efectivo')}</h3><MovementsTable rows={s.movements!} /></>}
      </section>
    </Layout>
  )
}
