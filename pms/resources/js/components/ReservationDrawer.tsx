import { router } from '@inertiajs/react'
import { useCallback, useEffect, useState } from 'react'
import { CHANNELS, STATUS_LABEL, eur, fmtDay, fromIso, getJson, todayIso, type ReservationDetail } from '../lib'
import { useUi } from './Layout'

export default function ReservationDrawer({ id, onClose }: { id: string; onClose: () => void }) {
  const ui = useUi()
  const [r, setR] = useState<ReservationDetail | null>(null)
  const [failed, setFailed] = useState(false)
  const [busy, setBusy] = useState(false)
  const [confirmCancel, setConfirmCancel] = useState(false)

  const load = useCallback(() => {
    getJson<ReservationDetail>(`/reservas/${id}`).then(setR).catch(() => setFailed(true))
  }, [id])
  useEffect(load, [load])

  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose])

  const act = (url: string, data: Record<string, string> = {}, close = false) => {
    setBusy(true)
    router.post(url, data, {
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => (close ? onClose() : load()),
      onFinish: () => setBusy(false),
    })
  }

  const balance = r ? parseFloat(r.balance) : 0
  const ch = r ? CHANNELS[r.channel] : null

  return (
    <div className="overlay" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <aside className="drawer" role="dialog" aria-modal="true" aria-label={r ? `Reserva ${r.code}` : 'Reserva'}>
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
                <p className="muted">{r.code} · {r.unit.name} ({r.unit.unit_type.name})</p>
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
                <dt>Parte de viajeros</dt>
                <dd>
                  {r.ses_status === 'sent' ? `Enviado a SES.Hospedajes · acuse ${r.ses_reference}`
                    : r.ses_status === 'queued' ? 'En cola de envío a SES.Hospedajes'
                      : r.ses_status === 'failed' ? 'Envío fallido: revisar'
                        : 'Se envía al hacer el check-in (plazo 24 h)'}
                </dd>
              </dl>

              <h3>Folio</h3>
              <table className="folio">
                <tbody>
                  <tr><td>Alojamiento · {r.nights} noches</td><td className="num">{eur(r.total)}</td></tr>
                  <tr className="sub"><td>Pagado</td><td className="num">−{eur(r.paid)}</td></tr>
                  <tr className="tot"><td>Pendiente</td><td className="num">{eur(Math.max(0, balance))}</td></tr>
                </tbody>
              </table>
            </div>

            <footer className="dr-foot">
              {r.status === 'confirmed' && (
                <button className="btn primary" disabled={r.arrival > todayIso()} title={r.arrival > todayIso() ? 'La llegada es otro día' : ''} onClick={() => ui.startCheckin(r.id)}>
                  Hacer check-in
                </button>
              )}
              {r.status === 'checked_in' && (
                <button className="btn primary" disabled={busy} onClick={() => act(`/reservas/${r.id}/checkout`, {}, true)}>Hacer check-out</button>
              )}
              {['confirmed', 'checked_in'].includes(r.status) && balance > 0 && (
                <button className="btn ghost" disabled={busy} onClick={() => act(`/reservas/${r.id}/cobro`, { amount: r.balance })}>Cobrar {eur(balance)}</button>
              )}
              {r.status === 'confirmed' && (confirmCancel ? (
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
      </aside>
    </div>
  )
}
