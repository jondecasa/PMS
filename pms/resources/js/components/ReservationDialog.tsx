import { router } from '@inertiajs/react'
import { useCallback, useEffect, useState } from 'react'
import { CHANNELS, STATUS_LABEL, eur, fmtDay, fromIso, getJson, todayIso, type ReservationDetail, type Shared } from '../lib'
import { useUi } from './Layout'
import FolioSection from './FolioSection'
import InvoiceBox from './InvoiceBox'
import CardPayments from './CardPayments'
import { useCan } from './useCan'

export default function ReservationDialog({ id, onClose }: { id: string; onClose: () => void }) {
  const ui = useUi()
  const can = useCan()
  const [r, setR] = useState<ReservationDetail | null>(null)
  const [failed, setFailed] = useState(false)
  const [busy, setBusy] = useState(false)
  const [confirmCancel, setConfirmCancel] = useState(false)
  const [link, setLink] = useState<string | null>(null)
  const [copied, setCopied] = useState(false)

  const load = useCallback(() => {
    getJson<ReservationDetail>(`/reservas/${id}`).then(setR).catch(() => setFailed(true))
  }, [id])
  useEffect(load, [load])

  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose])

  const [errors, setErrors] = useState<Record<string, string>>({})

  const act = (url: string, data: Record<string, string> = {}, close = false, onDone?: () => void) => {
    setBusy(true)
    setErrors({})
    router.post(url, data, {
      preserveScroll: true,
      preserveState: true,
      onSuccess: page => {
        const l = (page.props as unknown as Shared).flash?.checkin_link
        if (l) { setLink(l); setCopied(false) }
        if (Object.keys((page.props as unknown as Shared).errors ?? {}).length) return
        onDone?.()
        close ? onClose() : load()
      },
      onError: errs => setErrors(errs),
      onFinish: () => setBusy(false),
    })
  }

  const balance = r ? parseFloat(r.balance) : 0
  const ch = r ? CHANNELS[r.channel] : null

  return (
    <div className="overlay center" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <div className="modal res-modal" role="dialog" aria-modal="true" aria-label={r ? `Reserva ${r.code}` : 'Reserva'}>
        {!r ? (
          <div className="dr-body">
            <p className="muted">{failed ? 'No se pudo cargar la reserva.' : 'Cargando…'}</p>
            <button className="btn ghost" onClick={onClose}>Cerrar</button>
          </div>
        ) : (
          <>
            <header className="dr-head">
              <div>
                <span className="chip" style={{ background: ch!.color }}>{ch!.label}</span>
                <span className={`chip st-${r.status}`}>{STATUS_LABEL[r.status]}</span>
                <h2>{r.holder_name}</h2>
                <p className="muted">{r.code} · {r.property?.name} · {r.unit.name} ({r.unit.unit_type.name})</p>
              </div>
              <button className="btn ghost icon" aria-label="Cerrar" onClick={onClose}>✕</button>
            </header>

            <div className="dr-body">
              <div className="stay">
                <div><small>Llegada</small><b>{fmtDay(fromIso(r.arrival))}</b></div>
                <div className="nights">{r.nights} {r.nights === 1 ? 'noche' : 'noches'}</div>
                <div><small>Salida</small><b>{fmtDay(fromIso(r.departure))}</b></div>
              </div>

              <dl className="kv">
                <dt>Huéspedes</dt><dd>{r.adults} adultos{r.children ? ` · ${r.children} niños` : ''}</dd>
                <dt>Email</dt><dd>{r.holder_email ?? '—'}</dd>
                <dt>Teléfono</dt><dd>{r.holder_phone ?? '—'}</dd>
                {r.notes && (<><dt>Notas</dt><dd className="note">{r.notes}</dd></>)}
                <dt>Registrados</dt>
                <dd>{r.guests.length ? r.guests.map(g => `${g.first_name} ${g.last_name} (${g.document_type}, ${g.nationality})`).join(' · ') : 'Se registran en el check-in'}</dd>
                <dt>Check-in online</dt>
                <dd>
                  {r.online_checkin_at ? `Completado por el huésped${r.eta ? ` · llega ${r.eta}` : ''}`
                    : r.checkin_link_sent_at ? 'Enlace enviado, pendiente de completar' : 'Sin enviar'}
                </dd>
                <dt>Parte de viajeros</dt>
                <dd>
                  {r.ses_status === 'sent' ? `Enviado a SES.Hospedajes · acuse ${r.ses_reference}`
                    : r.ses_status === 'queued' ? 'En cola de envío a SES.Hospedajes'
                      : r.ses_status === 'failed' ? 'Envío fallido: revisar'
                        : 'Se envía al hacer el check-in (plazo 24 h)'}
                </dd>
              </dl>

              {can('reservations.manage') && r.status === 'confirmed' && !r.online_checkin_at && r.departure >= todayIso() && (
                <div className="online-box">
                  <div className="row gap wrap">
                    <button className="btn sm ghost" disabled={busy || !r.holder_email} title={r.holder_email ? '' : 'La reserva no tiene email'} onClick={() => act(`/reservas/${r.id}/enlace-checkin`, { send: '1' })}>Enviar enlace por email</button>
                    <button className="btn sm ghost" disabled={busy} onClick={() => act(`/reservas/${r.id}/enlace-checkin`)}>Generar enlace para copiar</button>
                  </div>
                  {link && (
                    <div className="link-row">
                      <input readOnly value={link} aria-label="Enlace de check-in online" onFocus={e => e.target.select()} />
                      <button className="btn sm primary" onClick={() => navigator.clipboard.writeText(link).then(() => setCopied(true)).catch(() => setCopied(false))}>{copied ? 'Copiado' : 'Copiar'}</button>
                    </div>
                  )}
                  <small className="muted">El enlace caduca el día de salida. Generar uno nuevo anula el anterior.</small>
                </div>
              )}

              <FolioSection r={{ ...r, folio_open: r.folio_open && can('folio.manage') }} busy={busy} act={act} errors={errors} />
              <CardPayments r={r} onChanged={load} />
              <InvoiceBox r={{ ...r, can_invoice: r.can_invoice && can('invoices.issue') }} busy={busy} act={act} errors={errors} />
            </div>

            <footer className="dr-foot">
              {can('reservations.manage') && r.status === 'confirmed' && (
                <button className="btn primary" disabled={r.arrival > todayIso()} title={r.arrival > todayIso() ? 'La llegada es otro día' : ''} onClick={() => ui.startCheckin(r.id)}>
                  Hacer check-in
                </button>
              )}
              {can('reservations.manage') && r.status === 'checked_in' && (
                <button className="btn primary" disabled={busy} onClick={() => act(`/reservas/${r.id}/checkout`, {}, true)}>Hacer check-out</button>
              )}
              {can('folio.manage') && ['confirmed', 'checked_in'].includes(r.status) && balance > 0 && (
                <button className="btn ghost" disabled={busy} onClick={() => act(`/reservas/${r.id}/cobro`, { amount: r.balance })}>Cobrar {eur(balance)}</button>
              )}
              {can('reservations.manage') && r.status === 'confirmed' && (confirmCancel ? (
                <span className="row gap">
                  <button className="btn danger" disabled={busy} onClick={() => act(`/reservas/${r.id}/cancelar`, {}, true)}>Confirmar cancelación</button>
                  <button className="btn ghost" onClick={() => setConfirmCancel(false)}>No</button>
                </span>
              ) : (
                <button className="btn ghost" onClick={() => setConfirmCancel(true)}>Cancelar reserva</button>
              ))}
            </footer>
          </>
        )}
      </div>
    </div>
  )
}
