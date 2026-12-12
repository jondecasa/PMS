import { router } from '@inertiajs/react'
import { useState } from 'react'
import { CHANNELS, type ReservationDetail } from '../lib'
import { confirmThen } from './confirm'
import { intlLocale, t } from '../i18n'

type Act = (url: string, data?: Record<string, unknown>, close?: boolean, onDone?: () => void) => void

const fmtDateTime = (iso: string) => new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

/**
 * Reserva de OTA: cambios hechos aquí que hay que repetir en el canal y, en
 * Booking.com, los avisos de tarjeta no válida.
 */
export function OtaBox({ r, canManage, busy, act, error, onChanged }: { r: ReservationDetail; canManage: boolean; busy: boolean; act: Act; error?: string; onChanged: () => void }) {
  const o = r.ota
  if (!o || (!o.notice && !o.invalid_card && !o.card_invalid_at && !error)) return null
  const channel = CHANNELS[r.channel]?.label ?? t('el canal')

  return (
    <div className="ota-box">
      {o.notice && (
        <div className="ota-notice" role="status">
          <b>{t('Cambios por hacer en :channel', { channel })}</b>
          <p className="small muted">{t('Channex no deja comunicar estos cambios a la OTA desde el PMS: hazlos en su extranet o app.')}</p>
          <ul>{o.notice.lines.map(l => <li key={l}>{l}</li>)}</ul>
          {o.notice.at && <small className="muted">{o.notice.by ? t('Cambio hecho por :name el :date', { name: o.notice.by, date: fmtDateTime(o.notice.at) }) : t('Cambio hecho el :date', { date: fmtDateTime(o.notice.at) })}</small>}
          {canManage && (
            <p><button className="btn sm ghost" disabled={busy} onClick={() => router.delete(`/reservations/${r.id}/channel-notice`, { preserveScroll: true, preserveState: true, onSuccess: onChanged })}>{t('Ya está hecho en el canal')}</button></p>
          )}
        </div>
      )}

      {canManage && o.invalid_card && (
        <div className="row gap wrap">
          <button className="btn sm ghost" disabled={busy} onClick={() => confirmThen(
            t('Booking.com pedirá al huésped otra tarjeta. Si no la da a tiempo, podrás cancelar la reserva sin coste para el alojamiento.'),
            { title: t('Avisar de tarjeta no válida'), confirm: t('Avisar a Booking.com'), cancel: t('No, volver') },
            () => act(`/reservations/${r.id}/invalid-card`),
          )}>{t('Tarjeta no válida')}</button>
          <small className="muted">{t('Se puede avisar hasta el día de llegada.')}</small>
        </div>
      )}

      {o.card_invalid_at && (
        <div className="row gap wrap">
          <small>{t('Tarjeta no válida comunicada a Booking.com el :date.', { date: fmtDateTime(o.card_invalid_at) })}</small>
          {canManage && o.cancel_invalid_card && (
            <button className="btn sm danger" disabled={busy || !o.cancel_invalid_card.allowed}
              title={o.cancel_invalid_card.allowed ? '' : t('A partir del :date', { date: fmtDateTime(o.cancel_invalid_card.from) })}
              onClick={() => confirmThen(
                t('Se cancela la reserva aquí y en Booking.com porque el huésped no ha dado una tarjeta válida. No se puede deshacer.'),
                { title: t('Cancelar por tarjeta no válida'), confirm: t('Cancelar la reserva'), cancel: t('No, volver'), danger: true },
                () => act(`/reservations/${r.id}/cancel-invalid-card`, {}, true),
              )}>{t('Cancelar por tarjeta no válida')}</button>
          )}
          {canManage && o.cancel_invalid_card && !o.cancel_invalid_card.allowed && (
            <small className="muted">{t('Si no da otra, se podrá cancelar a partir del :date.', { date: fmtDateTime(o.cancel_invalid_card.from) })}</small>
          )}
        </div>
      )}

      {error && <p className="err" role="alert">{error}</p>}
    </div>
  )
}

/** Botón «No presentado» del pie de la reserva, con el aviso a Booking.com si se puede. */
export function NoShowButton({ r, busy, act }: { r: ReservationDetail; busy: boolean; act: Act }) {
  const [open, setOpen] = useState(false)
  const ns = r.ota?.no_show
  const [report, setReport] = useState(true)
  const [waived, setWaived] = useState(false)
  if (!ns?.allowed) return null
  const ota = !!r.channel_booking_id
  const channel = CHANNELS[r.channel]?.label ?? t('el canal')

  if (!open) return <button className="btn ghost" disabled={busy} onClick={() => setOpen(true)}>{t('No presentado')}</button>

  return (
    <span className="noshow-confirm" role="group" aria-label={t('No presentado')}>
      {ns.report ? (
        <>
          <label className="check"><input type="checkbox" checked={report} onChange={e => setReport(e.target.checked)} /> {t('Avisar a Booking.com')}</label>
          {report && <label className="check"><input type="checkbox" checked={waived} onChange={e => setWaived(e.target.checked)} /> {t('Sin cobrarle la penalización')}</label>}
        </>
      ) : ota ? <small className="muted">{t('Márcalo también en :channel.', { channel })}</small> : null}
      <button className="btn danger" disabled={busy} onClick={() => act(`/reservations/${r.id}/no-show`, { report: ns.report && report, waived_fees: ns.report && report && waived }, false, () => setOpen(false))}>{t('Marcar no presentado')}</button>
      <button className="btn ghost" onClick={() => setOpen(false)}>{t('No')}</button>
    </span>
  )
}
