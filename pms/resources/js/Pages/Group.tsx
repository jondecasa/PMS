import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import ReservationDialog from '../components/ReservationDialog'
import { useCan } from '../components/useCan'
import { STATUS_LABEL, eur, fmtDay, fromIso, getJson, type Status } from '../lib'
import { t, tn } from '../i18n'
import Req from '../components/Req'
import { confirmThen } from '../components/confirm'

interface Room {
  id: string; code: string; holder_name: string; status: Status; unit: string | null; type: string | null
  adults: number; children: number; total: string; paid: string; balance: string; invoice_id: string | null
}
interface Props {
  group: {
    id: string; code: string; name: string; contact_name: string; contact_email: string | null; contact_phone: string | null; notes: string | null
    customer_id: string | null; property: { id: string; name: string }; arrival: string | null; departure: string | null; nights: number | null; can_invoice: boolean
  }
  rooms: Room[]
  summary: { total: string; paid: string; pending: string; rooms: number }
  invoices: { id: string; number: string; total: string; status: string }[]
  payment_methods: Record<string, string>
}

const opts = { preserveScroll: true, preserveState: true }

/** Ficha de un grupo: rooming list, saldo conjunto, cobro, factura única y cancelación. */
export default function Group({ group: g, rooms, summary, invoices, payment_methods }: Props) {
  const can = useCan()
  const [open, setOpen] = useState<string | null>(null)
  const [names, setNames] = useState<Record<string, string>>(() => Object.fromEntries(rooms.map(r => [r.id, r.holder_name])))
  const dirty = rooms.some(r => names[r.id] !== undefined && names[r.id] !== r.holder_name)
  const active = rooms.filter(r => r.status !== 'cancelled' && r.status !== 'no_show')
  const pending = parseFloat(summary.pending)
  const invoiced = active.length > 0 && active.every(r => r.invoice_id)
  const canCancel = active.some(r => r.status === 'confirmed')

  return (
    <Layout title={g.name}>
      <section className="settings wide group-page">
        <p><Link href="/grupos" className="small">← {t('Grupos')}</Link></p>
        <header className="group-head">
          <div>
            <span className="group-tag">{t('Grupo')} {g.code}</span>
            <h2>{g.name}</h2>
            <p className="muted">
              {g.property.name}{g.arrival && g.departure ? ` · ${fmtDay(fromIso(g.arrival))} → ${fmtDay(fromIso(g.departure))} · ${tn(g.nights ?? 0, ':n noche', ':n noches')}` : ''}
            </p>
            <p className="small">{t('Paga')}: <b>{g.contact_name}</b>{[g.contact_email, g.contact_phone].filter(Boolean).length ? ` · ${[g.contact_email, g.contact_phone].filter(Boolean).join(' · ')}` : ''}
              {g.customer_id && <> · <Link href={`/clientes?c=${g.customer_id}`}>{t('Ficha de cliente')}</Link></>}</p>
            {g.notes && <p className="small note">{g.notes}</p>}
          </div>
          <div className="kpis-mini group-kpis">
            <div><b>{summary.rooms}</b><small>{t('Habitaciones')}</small></div>
            <div><b>{eur(summary.total)}</b><small>{t('Total')}</small></div>
            <div><b>{eur(summary.paid)}</b><small>{t('Pagado')}</small></div>
            <div className={pending > 0 ? 'due' : ''}><b>{eur(Math.max(0, pending))}</b><small>{t('Pendiente')}</small></div>
          </div>
        </header>

        <div className="row between wrap gap">
          <h3>{t('Rooming list')}</h3>
          <span className="row gap">
            <a className="btn ghost sm" href={`/grupos/${g.id}/rooming.csv`}>{t('Descargar CSV')}</a>
            <button className="btn ghost sm" onClick={() => window.print()}>{t('Imprimir')}</button>
          </span>
        </div>
        <table className="data group-rooms">
          <thead><tr><th>{t('Unidad')}</th><th>{t('Huésped')}</th><th>{t('Personas')}</th><th>{t('Estado')}</th><th className="num">{t('Total')}</th><th className="num">{t('Pendiente')}</th><th /></tr></thead>
          <tbody>
            {rooms.map(r => {
              const off = r.status === 'cancelled' || r.status === 'no_show'
              return (
                <tr key={r.id} className={off ? 'dim-row' : ''}>
                  <td><b>{r.unit}</b><br /><small className="muted">{r.type} · {r.code}</small></td>
                  <td>{can('reservations.manage') && !off
                    ? <input value={names[r.id] ?? ''} onChange={e => setNames(n => ({ ...n, [r.id]: e.target.value }))} aria-label={t('Huésped de :unit', { unit: r.unit ?? '' })} />
                    : r.holder_name}</td>
                  <td>{r.adults}{r.children ? ` + ${r.children}` : ''}</td>
                  <td><span className={`chip st-${r.status}`}>{STATUS_LABEL[r.status]}</span></td>
                  <td className="num">{eur(r.total)}</td>
                  <td className="num">{off ? '—' : eur(Math.max(0, parseFloat(r.balance)))}</td>
                  <td className="num"><button className="btn ghost sm" onClick={() => setOpen(r.id)}>{t('Ficha')}</button></td>
                </tr>
              )
            })}
          </tbody>
        </table>
        {can('reservations.manage') && (
          <div className="row gap wrap">
            <button className="btn primary sm" disabled={!dirty} onClick={() => router.put(`/grupos/${g.id}/rooming`, { names }, opts)}>{t('Guardar rooming list')}</button>
            <AddRoom group={g} />
          </div>
        )}

        <div className="group-actions">
          {can('folio.manage') && !invoiced && pending > 0 && <PayForm groupId={g.id} pending={pending} methods={payment_methods} />}
          {can('invoices.issue') && g.can_invoice && !invoiced && active.length > 0 && <InvoiceForm g={g} total={parseFloat(summary.total)} />}
          {invoices.length > 0 && (
            <div className="card">
              <h3>{t('Facturas')}</h3>
              {invoices.map(i => <p key={i.id}><Link href={`/facturas/${i.id}`}><b>{i.number}</b></Link> · {eur(i.total)}{i.status !== 'issued' ? ` · ${t('rectificada o anulada')}` : ''}</p>)}
            </div>
          )}
        </div>

        {can('reservations.manage') && canCancel && (
          <p><button className="btn ghost sm danger-text" onClick={() => confirmThen(t('¿Cancelar todas las habitaciones confirmadas del grupo :name?', { name: g.name }), { title: t('Cancelar el grupo'), confirm: t('Cancelar el grupo'), cancel: t('No, volver'), danger: true }, () => router.post(`/grupos/${g.id}/cancelar`, {}, opts))}>{t('Cancelar el grupo')}</button></p>
        )}
      </section>
      {open && <ReservationDialog id={open} onClose={() => { setOpen(null); router.reload({ only: ['rooms', 'summary', 'invoices'] }) }} />}
    </Layout>
  )
}

function PayForm({ groupId, pending, methods }: { groupId: string; pending: number; methods: Record<string, string> }) {
  const f = useForm({ amount: pending.toFixed(2), method: Object.keys(methods)[0] ?? 'cash' })
  return (
    <form className="card pay-group" onSubmit={e => { e.preventDefault(); f.transform(d => ({ ...d, amount: d.amount.replace(',', '.') })); f.post(`/grupos/${groupId}/cobro`, opts) }}>
      <h3>{t('Cobrar al grupo')}</h3>
      <p className="small muted">{t('Se reparte entre las habitaciones con saldo pendiente. En la caja queda un cobro por habitación.')}</p>
      <div className="row gap wrap">
        <label><Req>{t('Importe')}</Req><input inputMode="decimal" value={f.data.amount} onChange={e => f.setData('amount', e.target.value)} />{f.errors.amount && <span className="err">{f.errors.amount}</span>}</label>
        <label><Req>{t('Forma de pago')}</Req>
          <select value={f.data.method} onChange={e => f.setData('method', e.target.value)}>
            {Object.entries(methods).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </select>
        </label>
      </div>
      <button className="btn primary sm" disabled={f.processing}>{t('Cobrar')}</button>
    </form>
  )
}

function InvoiceForm({ g, total }: { g: Props['group']; total: number }) {
  const f = useForm({ type: total > 3000 ? 'F1' : 'F2', customer_name: g.contact_name, customer_tax_id: '', customer_address: '', customer_country: 'ES' })
  return (
    <form className="card invoice-group" onSubmit={e => { e.preventDefault(); f.post(`/grupos/${g.id}/facturar`, opts) }}>
      <h3>{t('Factura del grupo')}</h3>
      <p className="small muted">{t('Una sola factura con todas las habitaciones y sus extras, a nombre de quien paga.')}</p>
      <div className="seg">
        <button type="button" className={`btn ghost sm ${f.data.type === 'F2' ? 'on' : ''}`} disabled={total > 3000} onClick={() => f.setData('type', 'F2')}>{t('Simplificada')}</button>
        <button type="button" className={`btn ghost sm ${f.data.type === 'F1' ? 'on' : ''}`} onClick={() => f.setData('type', 'F1')}>{t('Completa (con NIF)')}</button>
      </div>
      {f.data.type === 'F1' && (
        <div className="row gap wrap">
          <label className="grow">{t('Nombre o razón social')}<input value={f.data.customer_name} onChange={e => f.setData('customer_name', e.target.value)} /></label>
          <label>{t('NIF')}<input value={f.data.customer_tax_id} onChange={e => f.setData('customer_tax_id', e.target.value.toUpperCase())} /></label>
          <label className="grow">{t('Dirección')}<input value={f.data.customer_address} onChange={e => f.setData('customer_address', e.target.value)} /></label>
          <label>{t('País')}<input value={f.data.customer_country} maxLength={2} className="narrow" onChange={e => f.setData('customer_country', e.target.value.toUpperCase())} /></label>
        </div>
      )}
      <button className="btn primary sm" disabled={f.processing}>{t('Emitir factura de :total', { total: eur(total) })}</button>
    </form>
  )
}

/** Añadir una habitación al grupo, con sus mismas fechas. */
function AddRoom({ group: g }: { group: Props['group'] }) {
  const [open, setOpen] = useState(false)
  const [free, setFree] = useState<{ id: string; name: string; type: string; capacity: number; total: string }[] | null>(null)
  const f = useForm({ unit_id: '', adults: 2, guest_name: '' })
  const show = () => {
    setOpen(true)
    if (!g.arrival || !g.departure) return
    getJson<NonNullable<typeof free>>(`/grupos/disponibles?${new URLSearchParams({ property_id: g.property.id, arrival: g.arrival, departure: g.departure })}`)
      .then(r => { setFree(r); f.setData('unit_id', r[0]?.id ?? '') }).catch(() => setFree([]))
  }
  if (!open) return <button className="btn ghost sm" onClick={show}>{t('Añadir habitación')}</button>
  return (
    <form className="row gap wrap add-room" onSubmit={e => { e.preventDefault(); f.post(`/grupos/${g.id}/habitaciones`, { ...opts, onSuccess: () => setOpen(false) }) }}>
      {free === null ? <span className="muted small">{t('Cargando…')}</span> : free.length === 0 ? <span className="muted small">{t('No hay unidades libres en esas fechas.')}</span> : (
        <>
          <select value={f.data.unit_id} onChange={e => f.setData('unit_id', e.target.value)} aria-label={t('Unidad')}>
            {free.map(u => <option key={u.id} value={u.id}>{u.name} · {u.type} · {eur(u.total)}</option>)}
          </select>
          <input type="number" min={1} max={8} value={f.data.adults} className="narrow" onChange={e => f.setData('adults', Math.max(1, +e.target.value || 1))} aria-label={t('Adultos')} />
          <input value={f.data.guest_name} onChange={e => f.setData('guest_name', e.target.value)} placeholder={t('Nombre del huésped')} />
          <button className="btn primary sm" disabled={f.processing || !f.data.unit_id}>{t('Añadir')}</button>
        </>
      )}
      <button type="button" className="btn ghost sm" onClick={() => setOpen(false)}>{t('Cancelar')}</button>
      {Object.values(f.errors).map(m => <span key={m} className="err small">{m}</span>)}
    </form>
  )
}
