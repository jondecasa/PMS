import { router } from '@inertiajs/react'
import { useState } from 'react'
import { GUEST_EMAIL_KINDS, type GuestEmailKind, type ReservationDetail } from '../lib'
import { intlLocale, t } from '../i18n'
import { useCan } from './useCan'

const when = (iso: string) => new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

/** Emails al huésped de la reserva: los enviados, idioma y envío manual. */
export default function GuestEmailsBox({ r, onChanged }: { r: ReservationDetail; onChanged: () => void }) {
  const can = useCan()
  const [kind, setKind] = useState<GuestEmailKind>(r.status === 'checked_out' ? 'review' : r.emails.length ? 'arrival' : 'confirmation')
  const [busy, setBusy] = useState(false)
  const manage = can('reservations.manage')
  const opts = { preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onChanged }

  return (
    <section className="emails-box">
      <h3>{t('Emails al huésped')}</h3>
      {r.emails.length === 0
        ? <p className="muted">{t('Todavía no se le ha enviado ningún email.')}</p>
        : <ul className="email-log">
            {r.emails.map(e => (
              <li key={e.id} className={e.status}>
                <span>{GUEST_EMAIL_KINDS[e.kind]}</span>
                <small className="muted">
                  {when(e.at)} · {e.manual ? t('enviado por :user', { user: e.user ?? '—' }) : t('automático')}
                  {e.status === 'sent' && e.to ? ` · ${e.to}` : ''}
                </small>
                {e.status !== 'sent' && <small className="err">{e.status === 'failed' ? t('No se pudo enviar: :error', { error: e.error ?? '' }) : e.error}</small>}
              </li>
            ))}
          </ul>}
      {r.received.length > 0 && (
        <>
          <h4>{t('Recibidos del huésped')}</h4>
          <ul className="email-log received">
            {r.received.map(m => (
              <li key={m.id}>
                <details>
                  <summary><span>{m.subject || t('(sin asunto)')}</span> <small className="muted">{when(m.at)} · {m.from}</small></summary>
                  <p className="mail-body">{m.body || '—'}</p>
                </details>
              </li>
            ))}
          </ul>
        </>
      )}
      {manage && (
        <div className="row gap wrap">
          <select value={kind} onChange={e => setKind(e.target.value as GuestEmailKind)} aria-label={t('Email que enviar')}>
            {Object.entries(GUEST_EMAIL_KINDS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
          </select>
          <button className="btn sm ghost" disabled={busy || !r.holder_email} title={r.holder_email ? '' : t('La reserva no tiene email')}
            onClick={() => router.post(`/reservations/${r.id}/emails`, { kind }, opts)}>{t('Enviar ahora')}</button>
          <label className="inline">{t('Idioma')}
            <select value={r.locale ?? 'es'} disabled={busy} onChange={e => router.patch(`/reservations/${r.id}/language`, { locale: e.target.value }, opts)}>
              <option value="es">Español</option>
              <option value="en">English</option>
            </select>
          </label>
        </div>
      )}
    </section>
  )
}
