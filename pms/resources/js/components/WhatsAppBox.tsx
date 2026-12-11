import { router } from '@inertiajs/react'
import { useState } from 'react'
import { GUEST_EMAIL_KINDS, getJson, type GuestEmailKind, type ReservationDetail, type WhatsAppMessage } from '../lib'
import { intlLocale, lazy, t } from '../i18n'
import { useCan } from './useCan'

const when = (iso: string) => new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

const STATUS = lazy<Record<WhatsAppMessage['status'], string>>({
  sent: 'Enviado', delivered: 'Entregado', read: 'Leído', failed: 'No entregado', skipped: 'No enviado', received: 'Recibido',
})

/**
 * WhatsApp con el huésped: conversación, plantillas de Meta, respuesta libre
 * (24 h desde su último mensaje) y, sin API, abrir WhatsApp con el texto del email.
 */
export default function WhatsAppBox({ r, onChanged }: { r: ReservationDetail; onChanged: () => void }) {
  const can = useCan()
  const wa = r.whatsapp
  const [kind, setKind] = useState<GuestEmailKind>(wa.templates[0] ?? 'arrival')
  const [linkKind, setLinkKind] = useState<GuestEmailKind>(r.status === 'checked_out' ? 'review' : 'arrival')
  const [text, setText] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const manage = can('reservations.manage')
  const opts = { preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onChanged }

  const openLink = async () => {
    setErr('')
    // La ventana se abre antes de pedir el enlace: si no, el navegador la bloquea.
    const w = window.open('', '_blank')
    try {
      const { url } = await getJson<{ url: string }>(`/reservations/${r.id}/whatsapp/link?kind=${linkKind}`)
      if (w) w.location.href = url
      else window.location.href = url
    } catch {
      w?.close()
      setErr(t('No se pudo preparar el mensaje.'))
    }
  }

  return (
    <section className="emails-box whatsapp-box">
      <h3>{t('WhatsApp')}{wa.phone && <small className="muted"> · +{wa.phone}</small>}</h3>
      {!wa.phone && <p className="muted">{t('La reserva no tiene un móvil válido.')}</p>}

      {wa.messages.length > 0 && (
        <ul className="wa-chat">
          {wa.messages.map(m => (
            <li key={m.id} className={`${m.direction} ${m.status}`}>
              {m.kind && <b>{GUEST_EMAIL_KINDS[m.kind]}</b>}
              {m.body && <span className="wa-body">{m.body}</span>}
              <small className="muted">
                {when(m.at)}
                {m.direction === 'out' && <> · {m.manual ? t('enviado por :user', { user: m.user ?? '—' }) : t('automático')} · {STATUS[m.status]}</>}
              </small>
              {m.error && <small className="err">{m.error}</small>}
            </li>
          ))}
        </ul>
      )}

      {manage && wa.phone && wa.configured && (
        <>
          {wa.window_open ? (
            <form className="wa-reply" onSubmit={e => { e.preventDefault(); router.post(`/reservations/${r.id}/whatsapp/reply`, { text }, { ...opts, onSuccess: () => { setText(''); onChanged() } }) }}>
              <textarea rows={2} value={text} onChange={e => setText(e.target.value)} placeholder={t('Escribe la respuesta…')} aria-label={t('Respuesta por WhatsApp')} />
              <button className="btn sm primary" disabled={busy || !text.trim()}>{t('Enviar')}</button>
            </form>
          ) : wa.messages.some(m => m.direction === 'in') && (
            <p className="small muted">{t('Han pasado más de 24 horas desde su último mensaje: WhatsApp solo deja enviar una plantilla.')}</p>
          )}
          {wa.templates.length > 0 ? (
            <div className="row gap wrap">
              <label className="inline">{t('Plantilla')}
                <select value={kind} onChange={e => setKind(e.target.value as GuestEmailKind)}>
                  {wa.templates.map(k => <option key={k} value={k}>{GUEST_EMAIL_KINDS[k]}</option>)}
                </select>
              </label>
              <button className="btn sm ghost" disabled={busy} onClick={() => router.post(`/reservations/${r.id}/whatsapp`, { kind }, opts)}>{t('Enviar plantilla')}</button>
            </div>
          ) : <p className="small muted">{t('Aún no hay plantillas de WhatsApp: se configuran en Configuración → WhatsApp.')}</p>}
        </>
      )}

      {manage && wa.phone && (
        <div className="row gap wrap">
          <label className="inline">{t('Texto del email')}
            <select value={linkKind} onChange={e => setLinkKind(e.target.value as GuestEmailKind)}>
              {Object.entries(GUEST_EMAIL_KINDS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </select>
          </label>
          <button className="btn sm ghost" onClick={openLink} title={t('Abre WhatsApp en este equipo con el texto del email ya escrito')}>{t('Abrir en WhatsApp')}</button>
          {err && <small className="err">{err}</small>}
        </div>
      )}
    </section>
  )
}
