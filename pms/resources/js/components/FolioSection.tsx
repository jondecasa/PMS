import { useState } from 'react'
import { CHARGE_CATEGORIES, eur, type ChargeCategory, type ReservationDetail } from '../lib'
import { intlLocale, t, tn } from '../i18n'
import Req from './Req'

type Act = (url: string, data?: Record<string, unknown>, close?: boolean, onDone?: () => void) => void

/** Ficha de la reserva: alojamiento, cargos extra (anulables con motivo), pagos y saldo. */
export default function FolioSection({ r, busy, act, errors }: { r: ReservationDetail; busy: boolean; act: Act; errors: Record<string, string> }) {
  const [adding, setAdding] = useState(false)
  const [concept, setConcept] = useState('')
  const [category, setCategory] = useState<ChargeCategory>('restauracion')
  const [quantity, setQuantity] = useState('1')
  const [price, setPrice] = useState('')
  const [voiding, setVoiding] = useState<string | null>(null)
  const [reason, setReason] = useState('')

  const balance = parseFloat(r.balance)
  const lineTotal = (parseFloat(quantity.replace(',', '.')) || 0) * (parseFloat(price.replace(',', '.')) || 0)

  const reset = () => { setConcept(''); setPrice(''); setQuantity('1'); setAdding(false) }

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    act(`/reservations/${r.id}/charges`, {
      category, concept, quantity: quantity.replace(',', '.'), unit_price: price.replace(',', '.'),
    }, false, reset)
  }

  return (
    <section className="folio-box">
      <h3>{t('Ficha')}</h3>
      <table className="folio">
        <tbody>
          <tr title={r.nightly?.map(n => `${n.date}: ${eur(n.price)}${n.season ? ` (${n.season})` : ''}`).join('\n')}><td>{tn(r.nights, 'Alojamiento · :n noche', 'Alojamiento · :n noches')}{r.rate_plan && <small className="muted"> · {r.rate_plan}</small>}<InvoicedTag r={r} id={r.stay_invoice_id} /></td><td className="num">{eur(r.total)}</td></tr>
          {r.charges.map(c => (
            <tr key={c.id} className={c.voided_at ? 'voided' : ''}>
              <td>
                <span className="line">{c.concept}{parseFloat(c.quantity) !== 1 ? ` × ${parseFloat(c.quantity).toLocaleString(intlLocale())}` : ''}</span>
                <small className="muted">
                  {c.category === 'tasa_turistica'
                    ? `${t('Tasa turística')} · ${t('no sujeta a IVA')}`
                    : `${CHARGE_CATEGORIES[c.category].label} · ${t('IVA :rate %', { rate: parseFloat(c.vat_rate) })}`}{c.author ? ` · ${c.author}` : ''}
                  {c.voided_at ? t(' · anulado por :user: :reason', { user: c.voided_by ?? '—', reason: c.void_reason }) : ''}
                </small>
                <InvoicedTag r={r} id={c.invoice_id} />
                {voiding === c.id && (
                  <span className="void-row">
                    <input autoFocus placeholder={t('Motivo de la anulación')} value={reason} onChange={e => setReason(e.target.value)} aria-label={t('Motivo')} />
                    <button className="btn sm danger" disabled={busy || reason.trim().length < 3}
                      onClick={() => act(`/charges/${c.id}/void`, { reason }, false, () => { setVoiding(null); setReason('') })}>{t('Anular')}</button>
                    <button className="btn sm ghost" onClick={() => setVoiding(null)}>{t('No')}</button>
                  </span>
                )}
              </td>
              <td className="num">
                {eur(c.amount)}
                {r.folio_open && !c.voided_at && !c.invoice_id && voiding !== c.id && (
                  <button className="link-btn" onClick={() => { setVoiding(c.id); setReason('') }} aria-label={t('Anular :concept', { concept: c.concept })}>{t('anular')}</button>
                )}
              </td>
            </tr>
          ))}
          <tr className="sub"><td>{t('Pagado')}</td><td className="num">−{eur(r.paid)}</td></tr>
          {r.payments?.map(p => (
            <tr key={p.id} className="pay-line">
              <td><small className="muted">{new Date(p.paid_at).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })} · {p.method_label}{p.note ? ` · ${p.note}` : ''}{p.user ? ` · ${p.user}` : ''}</small></td>
              <td className="num"><small className="muted">{eur(p.amount)}</small></td>
            </tr>
          ))}
          <tr className="tot"><td>{t('Pendiente')}</td><td className="num">{eur(Math.max(0, balance))}</td></tr>
        </tbody>
      </table>
      {errors.reason && <p className="err">{errors.reason}</p>}
      {r.tourist_tax && r.folio_open && <TouristTaxNote r={r} busy={busy} act={act} />}

      {r.folio_open && (
        <>
          <div className="presets" role="group" aria-label={t('Cargos frecuentes')}>
            {/* Catálogo del alojamiento: un clic carga el producto con la cantidad que toca a la estancia. */}
            {r.products.map(p => (
              <button key={p.id} type="button" className="btn sm ghost" disabled={busy}
                title={p.description ?? undefined}
                onClick={() => act(`/reservations/${r.id}/products`, { product_id: p.id }, false)}>
                {p.name}{p.quantity !== 1 ? ` × ${p.quantity}` : ''} · {eur(Math.round(parseFloat(p.price) * p.quantity * 100) / 100)}
              </button>
            ))}
            {!adding && <button type="button" className="btn sm ghost" onClick={() => setAdding(true)}>{t('Otro cargo…')}</button>}
          </div>

          {adding && (
            <form className="charge-form" onSubmit={submit}>
              <label className="span2"><Req>{t('Concepto')}</Req>
                <input value={concept} onChange={e => setConcept(e.target.value)} placeholder={t('p. ej. Cena para dos')} autoFocus />
                {errors.concept && <span className="err">{errors.concept}</span>}
              </label>
              <label><Req>{t('Categoría')}</Req>
                <select value={category} onChange={e => setCategory(e.target.value as ChargeCategory)}>
                  {Object.entries(CHARGE_CATEGORIES).map(([k, v]) => <option key={k} value={k}>{v.label} ({t('IVA :rate %', { rate: v.vat })})</option>)}
                </select>
              </label>
              <label><Req>{t('Cantidad')}</Req>
                <input inputMode="decimal" value={quantity} onChange={e => setQuantity(e.target.value)} />
                {errors.quantity && <span className="err">{errors.quantity}</span>}
              </label>
              <label><Req>{t('Precio unidad (IVA incl.)')}</Req>
                <input inputMode="decimal" value={price} onChange={e => setPrice(e.target.value)} placeholder="0,00" />
                {errors.unit_price && <span className="err">{errors.unit_price}</span>}
              </label>
              <div className="charge-total">
                <span>{t('Total línea')}</span><b>{eur(Math.round(lineTotal * 100) / 100)}</b>
              </div>
              <div className="row gap span2">
                <button className="btn primary" disabled={busy || !concept.trim() || lineTotal <= 0}>{t('Añadir a la ficha')}</button>
                <button type="button" className="btn ghost" onClick={reset}>{t('Cancelar')}</button>
              </div>
            </form>
          )}
        </>
      )}
    </section>
  )
}

/** Marca «en factura F-…» de una línea ya facturada (cuando la cuenta se divide en varias facturas). */
function InvoicedTag({ r, id }: { r: ReservationDetail; id: string | null }) {
  const issued = r.invoices.filter(i => i.status === 'issued')
  if (!id || (issued.length <= 1 && r.invoice?.id === id)) return null
  const inv = r.invoices.find(i => i.id === id)
  return <small className="inv-tag">{t('en factura :number', { number: inv?.number ?? '…' })}</small>
}

/** Tasa turística: lo que sale ahora y, si aún no está en la ficha o ha cambiado, el botón para ponerla. */
function TouristTaxNote({ r, busy, act }: { r: ReservationDetail; busy: boolean; act: Act }) {
  const tt = r.tourist_tax!
  const charged = r.charges.find(c => c.category === 'tasa_turistica' && !c.voided_at)
  const differs = !charged || parseFloat(charged.amount) !== parseFloat(tt.amount)
  if (charged?.invoice_id || (!differs && charged)) return null
  return (
    <p className="tax-note small">
      <span>
        {t('Tasa turística: :amount', { amount: eur(tt.amount) })}
        <span className="muted"> · {t(':persons pers. × :nights noches', { persons: tt.persons, nights: tt.taxable_nights })}
          {tt.exempt > 0 ? ` · ${t(':n exentas', { n: tt.exempt })}` : ''}
          {tt.source === 'booking' ? ` · ${t('estimada con los adultos de la reserva: se ajusta en el check-in')}` : ''}
        </span>
      </span>
      {parseFloat(tt.amount) > 0 && (
        <button type="button" className="btn sm ghost" disabled={busy} onClick={() => act(`/reservations/${r.id}/tourist-tax`, {}, false)}>
          {charged ? t('Actualizar en la ficha') : t('Añadir a la ficha')}
        </button>
      )}
    </p>
  )
}
