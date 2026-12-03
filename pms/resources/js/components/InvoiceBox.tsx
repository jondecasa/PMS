import { Link } from '@inertiajs/react'
import { useState } from 'react'
import { eur, type ReservationDetail } from '../lib'
import { lazy, t } from '../i18n'

type Act = (url: string, data?: Record<string, string>, close?: boolean, onDone?: () => void) => void

const STATUS = lazy({ issued: '', rectified: ' · rectificada', voided: ' · anulada' } as Record<string, string>)

/** Facturación desde la ficha: emitir (simplificada o completa) y ver las facturas de la reserva. */
export default function InvoiceBox({ r, busy, act, errors }: { r: ReservationDetail; busy: boolean; act: Act; errors: Record<string, string> }) {
  const [open, setOpen] = useState(false)
  const [type, setType] = useState<'F2' | 'F1'>('F2')
  const [name, setName] = useState(r.holder_name)
  const [taxId, setTaxId] = useState('')
  const [address, setAddress] = useState('')
  const [country, setCountry] = useState('ES')
  const total = parseFloat(r.total) + parseFloat(r.extras ?? '0')
  const tooBig = total > 3000

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    act(`/reservas/${r.id}/facturar`, type === 'F2' ? { type } : {
      type, customer_name: name, customer_tax_id: taxId.toUpperCase(), customer_address: address, customer_country: country.toUpperCase(),
    }, false, () => setOpen(false))
  }

  return (
    <section className="invoice-box">
      <h3>{t('Factura')}</h3>
      {r.invoices.length > 0 && (
        <ul className="inv-list">
          {r.invoices.map(i => (
            <li key={i.id}>
              <Link href={`/facturas/${i.id}`}><b>{i.number}</b></Link> · {eur(i.total)}{STATUS[i.status]}
            </li>
          ))}
        </ul>
      )}
      {r.invoice && <p className="small muted">{t('El folio queda cerrado. Para cambiar importes, rectifica la factura.')}</p>}
      {!r.invoice && !r.can_invoice && r.invoices.length === 0 && <p className="small muted">{t('Sin factura. El alojamiento necesita una sociedad con NIF para facturar.')}</p>}

      {r.can_invoice && !open && (
        <button className="btn sm primary" disabled={busy} onClick={() => { setType(tooBig ? 'F1' : 'F2'); setOpen(true) }}>{t('Facturar')} {eur(total)}</button>
      )}

      {r.can_invoice && open && (
        <form className="charge-form" onSubmit={submit}>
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
              <label className="span2">{t('Nombre o razón social')}<input value={name} onChange={e => setName(e.target.value)} />{errors.customer_name && <span className="err">{errors.customer_name}</span>}</label>
              <label>{t('NIF / VAT')}<input value={taxId} onChange={e => setTaxId(e.target.value)} placeholder="B12345678" />{errors.customer_tax_id && <span className="err">{errors.customer_tax_id}</span>}</label>
              <label>{t('País (ISO)')}<input value={country} maxLength={2} onChange={e => setCountry(e.target.value.toUpperCase())} /></label>
              <label className="span2">{t('Dirección')}<input value={address} onChange={e => setAddress(e.target.value)} /></label>
            </>
          )}
          <p className="small muted span2">{t('La factura no se puede modificar después: queda registrada y encadenada en Verifactu.')}</p>
          <div className="row gap span2">
            <button className="btn primary" disabled={busy}>{t('Emitir factura')}</button>
            <button type="button" className="btn ghost" onClick={() => setOpen(false)}>{t('Cancelar')}</button>
          </div>
        </form>
      )}
    </section>
  )
}
