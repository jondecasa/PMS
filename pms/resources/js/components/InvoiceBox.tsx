import { Link } from '@inertiajs/react'
import { useState } from 'react'
import { eur, type ReservationDetail } from '../lib'
import { lazy, t } from '../i18n'
import Req from './Req'

type Act = (url: string, data?: Record<string, unknown>, close?: boolean, onDone?: () => void) => void

const STATUS = lazy({ issued: '', rectified: ' · rectificada', voided: ' · anulada' } as Record<string, string>)
const round2 = (n: number) => Math.round(n * 100) / 100

/**
 * Facturación desde la ficha: emitir (simplificada o completa) todo lo
 * pendiente o, dividiendo la cuenta, solo una parte (p. ej. la empresa paga el
 * alojamiento y el huésped los extras), y ver las facturas de la reserva.
 */
export default function InvoiceBox({ r, busy, act, errors }: { r: ReservationDetail; busy: boolean; act: Act; errors: Record<string, string> }) {
  const stayPending = !r.stay_invoice_id && parseFloat(r.total) > 0
  const charges = r.charges.filter(c => !c.voided_at && !c.invoice_id)
  const [open, setOpen] = useState(false)
  const [split, setSplit] = useState(false)
  const [stay, setStay] = useState(stayPending)
  const [picked, setPicked] = useState<string[]>(() => charges.map(c => c.id))
  const [type, setType] = useState<'F2' | 'F1'>('F2')
  const [name, setName] = useState(r.holder_name)
  const [taxId, setTaxId] = useState('')
  const [address, setAddress] = useState('')
  const [country, setCountry] = useState('ES')

  const pendingTotal = parseFloat(r.pending_total)
  const total = split
    ? round2((stay && stayPending ? parseFloat(r.total) : 0) + charges.filter(c => picked.includes(c.id)).reduce((s, c) => s + parseFloat(c.amount), 0))
    : pendingTotal
  const tooBig = total > 3000
  const partial = r.invoices.some(i => i.status === 'issued') && !r.invoice

  const start = (asSplit: boolean) => {
    setSplit(asSplit)
    setStay(stayPending)
    setPicked(charges.map(c => c.id))
    setType(pendingTotal > 3000 ? 'F1' : 'F2')
    setOpen(true)
  }
  /** Atajos: la estancia para quien paga el alojamiento, los extras para el huésped. */
  const preset = (which: 'stay' | 'extras') => {
    setStay(which === 'stay' && stayPending)
    setPicked(which === 'extras' ? charges.map(c => c.id) : [])
  }

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const customer = type === 'F2' ? {} : { customer_name: name, customer_tax_id: taxId.toUpperCase(), customer_address: address, customer_country: country.toUpperCase() }
    const parts = split ? { split: true, stay: stay && stayPending, charges: picked } : {}
    act(`/reservations/${r.id}/invoice`, { type, ...customer, ...parts }, false, () => setOpen(false))
  }

  return (
    <section className="invoice-box">
      <h3>{t('Factura')}</h3>
      {r.invoices.length > 0 && (
        <ul className="inv-list">
          {r.invoices.map(i => (
            <li key={i.id}>
              <Link href={`/invoices/${i.id}`}><b>{i.number}</b></Link> · {eur(i.total)}{STATUS[i.status]}
            </li>
          ))}
        </ul>
      )}
      {r.invoice && <p className="small muted">{t('La ficha queda cerrada. Para cambiar importes, rectifica la factura.')}</p>}
      {partial && r.can_invoice && <p className="small muted">{t('Cuenta dividida: queda :amount por facturar.', { amount: eur(pendingTotal) })}</p>}
      {!r.invoice && !r.can_invoice && r.invoices.length === 0 && <p className="small muted">{t('Sin factura. El alojamiento necesita una sociedad con NIF para facturar.')}</p>}

      {r.can_invoice && !open && (
        <div className="row gap wrap">
          <button className="btn sm primary" disabled={busy} onClick={() => start(false)}>{partial ? t('Facturar lo pendiente') : t('Facturar')} {eur(pendingTotal)}</button>
          {Number(stayPending) + charges.length > 1 && <button className="btn sm ghost" disabled={busy} onClick={() => start(true)}>{t('Dividir la cuenta')}</button>}
        </div>
      )}

      {r.can_invoice && open && (
        <form className="charge-form" onSubmit={submit}>
          {split && (
            <fieldset className="split-pick span2">
              <legend>{t('Qué va en esta factura')}</legend>
              <div className="row gap wrap">
                {stayPending && <button type="button" className="btn ghost sm" onClick={() => preset('stay')}>{t('Solo el alojamiento')}</button>}
                {charges.length > 0 && <button type="button" className="btn ghost sm" onClick={() => preset('extras')}>{t('Solo los extras')}</button>}
              </div>
              {stayPending && (
                <label className="check split-line"><input type="checkbox" checked={stay} onChange={e => setStay(e.target.checked)} />
                  <span className="grow">{t('Alojamiento')}{r.rate_plan ? ` · ${r.rate_plan}` : ''}</span><span className="num">{eur(r.total)}</span></label>
              )}
              {charges.map(c => (
                <label key={c.id} className="check split-line"><input type="checkbox" checked={picked.includes(c.id)} onChange={e => setPicked(p => e.target.checked ? [...p, c.id] : p.filter(id => id !== c.id))} />
                  <span className="grow">{c.concept}{parseFloat(c.quantity) !== 1 ? ` × ${parseFloat(c.quantity)}` : ''}</span><span className="num">{eur(c.amount)}</span></label>
              ))}
              <p className="split-total"><span>{t('Esta factura')}</span><b>{eur(total)}</b></p>
              {total < pendingTotal && <small className="muted">{t('Lo demás (:amount) queda pendiente para otra factura, a nombre de quien sea.', { amount: eur(round2(pendingTotal - total)) })}</small>}
            </fieldset>
          )}
          <div className="options span2" role="radiogroup" aria-label={t('Tipo de factura')}>
            <label className={`opt ${type === 'F2' ? 'on' : ''}`}>
              <input type="radio" checked={type === 'F2'} disabled={tooBig} onChange={() => setType('F2')} />
              <span><b>{t('Simplificada')}</b><small>{tooBig ? t('No disponible: más de 3.000 €') : t('Sin datos del cliente (ticket)')}</small></span>
            </label>
            <label className={`opt ${type === 'F1' ? 'on' : ''}`}>
              <input type="radio" checked={type === 'F1'} onChange={() => setType('F1')} />
              <span><b>{t('Completa')}</b><small>{t('Con nombre y NIF del cliente (empresas, autónomos)')}</small></span>
            </label>
          </div>
          {type === 'F1' && (
            <>
              <label className="span2"><Req>{t('Nombre o razón social')}</Req><input value={name} onChange={e => setName(e.target.value)} />{errors.customer_name && <span className="err">{errors.customer_name}</span>}</label>
              <label><Req>{t('NIF / VAT')}</Req><input value={taxId} onChange={e => setTaxId(e.target.value)} placeholder="B12345678" />{errors.customer_tax_id && <span className="err">{errors.customer_tax_id}</span>}</label>
              <label>{t('País (ISO)')}<input value={country} maxLength={2} onChange={e => setCountry(e.target.value.toUpperCase())} /></label>
              <label className="span2">{t('Dirección')}<input value={address} onChange={e => setAddress(e.target.value)} /></label>
            </>
          )}
          <p className="small muted span2">{t('La factura no se puede modificar después: queda registrada y encadenada en Verifactu.')}</p>
          <div className="row gap span2">
            <button className="btn primary" disabled={busy || total <= 0}>{t('Emitir factura de :total', { total: eur(total) })}</button>
            <button type="button" className="btn ghost" onClick={() => setOpen(false)}>{t('Cancelar')}</button>
          </div>
        </form>
      )}
    </section>
  )
}
