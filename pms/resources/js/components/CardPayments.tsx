import { router } from '@inertiajs/react'
import { useState } from 'react'
import { eur, type ReservationDetail, type Shared } from '../lib'
import { useCan } from './useCan'
import { t } from '../i18n'

/**
 * Cobro con tarjeta desde la ficha: enlace de pago (email, copiar o abrir en
 * recepción), fianzas (retener, cobrar, liberar) y devoluciones. El dinero va
 * a la cuenta de la sociedad (Stripe o Redsys), nunca al PMS.
 */
export default function CardPayments({ r, onChanged }: { r: ReservationDetail; onChanged: () => void }) {
  const can = useCan()
  const balance = Math.max(0, parseFloat(r.balance))
  const [kind, setKind] = useState<'charge' | 'preauth'>(balance > 0 ? 'charge' : 'preauth')
  const [amount, setAmount] = useState(balance > 0 ? balance.toFixed(2) : '100.00')
  const [link, setLink] = useState<string | null>(null)
  const [copied, setCopied] = useState(false)
  const [busy, setBusy] = useState(false)
  const [action, setAction] = useState<{ id: string; type: 'capture' | 'refund'; value: string } | null>(null)

  if (!can('folio.manage') || ['cancelled', 'no_show'].includes(r.status)) return null

  const post = (url: string, data: Record<string, string | boolean>, after?: () => void) => {
    setBusy(true)
    router.post(url, data as never, {
      preserveScroll: true, preserveState: true,
      onSuccess: page => {
        const l = (page.props as unknown as Shared).flash?.payment_link
        if (l) { setLink(l); setCopied(false) }
        after?.(); onChanged()
      },
      onFinish: () => setBusy(false),
    })
  }

  return (
    <section className="card-box">
      <h3>{t('Cobro con tarjeta')}</h3>
      {!r.payment_account ? (
        <p className="small muted">{t('La sociedad de este alojamiento no tiene cuenta de cobro. El propietario la configura en Configuración → Cobros a huéspedes (Stripe o Redsys).')}</p>
      ) : (
        <>
          <p className="small muted">{t('Cobra en:')} {r.payment_account.summary}</p>
          <div className="row gap wrap">
            <div className="seg" role="radiogroup" aria-label={t('Tipo de cobro')}>
              <button type="button" className={`btn sm ghost ${kind === 'charge' ? 'on' : ''}`} onClick={() => { setKind('charge'); setAmount(balance.toFixed(2)) }} disabled={balance <= 0}>{t('Cobro')}</button>
              <button type="button" className={`btn sm ghost ${kind === 'preauth' ? 'on' : ''}`} onClick={() => setKind('preauth')}>{t('Fianza')}</button>
            </div>
            <input className="amount-input" inputMode="decimal" value={amount} onChange={e => setAmount(e.target.value.replace(',', '.'))} aria-label={t('Importe')} />
            <span className="muted small">€</span>
          </div>
          <div className="row gap wrap">
            <button className="btn sm primary" disabled={busy || !r.holder_email} title={r.holder_email ? '' : t('La reserva no tiene email')}
              onClick={() => post(`/reservations/${r.id}/card-payments`, { amount, kind, send: true })}>{t('Enviar enlace por email')}</button>
            <button className="btn sm ghost" disabled={busy} onClick={() => post(`/reservations/${r.id}/card-payments`, { amount, kind })}>{t('Generar enlace')}</button>
          </div>
          {link && (
            <div className="link-row">
              <input readOnly value={link} aria-label={t('Enlace de pago')} onFocus={e => e.target.select()} />
              <button className="btn sm ghost" onClick={() => navigator.clipboard.writeText(link).then(() => setCopied(true)).catch(() => setCopied(false))}>{copied ? t('Copiado') : t('Copiar')}</button>
              <a className="btn sm primary" href={link} target="_blank" rel="noreferrer">{t('Cobrar aquí')}</a>
            </div>
          )}
          <small className="muted">{kind === 'preauth' ? t('La fianza retiene el importe en la tarjeta sin cobrarlo; se cobra o se libera después.') : t('El huésped paga en la página segura de la pasarela (3D Secure).')}</small>
        </>
      )}

      {r.card_payments.length > 0 && (
        <ul className="pay-list">
          {r.card_payments.map(p => (
            <li key={p.id}>
              <div>
                <b>{p.kind === 'preauth' ? t('Fianza') : t('Cobro')} {eur(p.amount)}</b>
                <span className={`charge-st ${p.status === 'paid' ? 'paid' : p.status === 'failed' ? 'failed' : 'open'}`}>{p.status_label}</span>
                {parseFloat(p.refunded_amount) > 0 && <small className="muted"> {t('· devuelto')} {eur(p.refunded_amount)}</small>}
                {p.kind === 'preauth' && p.status === 'paid' && <small className="muted"> {t('· cobrado')} {eur(p.captured_amount)}</small>}
                {p.failure_message && <small className="err"> · {p.failure_message}</small>}
              </div>
              <div className="row gap">
                {p.status === 'authorized' && (
                  <>
                    <button className="btn sm ghost" disabled={busy} onClick={() => setAction({ id: p.id, type: 'capture', value: p.amount })}>{t('Cobrar fianza')}</button>
                    <button className="btn sm ghost" disabled={busy} onClick={() => post(`/card-payments/${p.id}/release`, {})}>{t('Liberar')}</button>
                  </>
                )}
                {can('payments.refund') && p.status === 'paid' && parseFloat(p.refundable) > 0 && (
                  <button className="btn sm ghost" disabled={busy} onClick={() => setAction({ id: p.id, type: 'refund', value: p.refundable })}>{t('Devolver')}</button>
                )}
              </div>
              {action?.id === p.id && (
                <div className="link-row">
                  <input inputMode="decimal" value={action.value} onChange={e => setAction({ ...action, value: e.target.value.replace(',', '.') })} aria-label={t('Importe')} autoFocus />
                  <button className={`btn sm ${action.type === 'refund' ? 'danger' : 'primary'}`} disabled={busy}
                    onClick={() => post(`/card-payments/${p.id}/${action.type === 'refund' ? 'refund' : 'capture'}`, { amount: action.value }, () => setAction(null))}>
                    {action.type === 'refund' ? t('Devolver') : t('Cobrar')}
                  </button>
                  <button className="btn sm ghost" onClick={() => setAction(null)}>{t('No')}</button>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
