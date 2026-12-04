import { router } from '@inertiajs/react'
import { useState } from 'react'
import { getJson, type ReservationDetail } from '../lib'
import { GuestFields, emptyGuest, guestOk, type GuestForm } from './checkinParts'
import { t } from '../i18n'

/**
 * Parte de viajeros de SES.Hospedajes en la ficha de la reserva: estado,
 * motivo del rechazo y, si falló, corregir los datos y reenviarlo.
 */
export default function SesReport({ r, canManage, onDone }: { r: ReservationDetail; canManage: boolean; onDone: () => void }) {
  const [editing, setEditing] = useState<GuestForm[] | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const done = r.status === 'checked_in' || r.status === 'checked_out'
  const canResend = canManage && done && (r.ses_status === 'failed' || r.ses_status === 'pending')

  const send = (guests?: GuestForm[]) => {
    setBusy(true)
    setErrors({})
    router.post(`/reservas/${r.id}/parte-ses`, guests ? { guests: guests as never } : {}, {
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => { setEditing(null); onDone() },
      onError: setErrors,
      onFinish: () => setBusy(false),
    })
  }

  const edit = () => getJson<GuestForm[]>(`/reservas/${r.id}/huespedes`).then(gs => setEditing(gs.map(g => ({ ...emptyGuest(), ...g }))))
  const errorsOf = (i: number) =>
    Object.fromEntries(Object.entries(errors).filter(([k]) => k.startsWith(`guests.${i}.`)).map(([k, v]) => [k.split('.')[2], v]))

  return (
    <>
      <dt>{t('Parte de viajeros')}</dt>
      <dd>
        {r.ses_status === 'sent' ? t('Enviado a SES.Hospedajes · comunicación :ses_reference', { ses_reference: r.ses_reference })
          : r.ses_status === 'submitted' ? t('Enviado; esperando la respuesta del Ministerio')
            : r.ses_status === 'queued' ? t('En cola de envío a SES.Hospedajes')
              : r.ses_status === 'failed' ? <span className="err">{t('No enviado')}</span>
                : t('Se envía al hacer el check-in (plazo 24 h)')}
        {r.ses_error && <p className="ses-error">{r.ses_error}</p>}
        {canResend && !editing && (
          <div className="row gap wrap ses-actions">
            <button className="btn sm ghost" disabled={busy} onClick={edit}>{t('Corregir datos')}</button>
            <button className="btn sm primary" disabled={busy} onClick={() => send()}>{busy ? t('Enviando…') : t('Reenviar parte')}</button>
          </div>
        )}
      </dd>
      {editing && (
        <dd className="span-kv ses-edit">
          {editing.map((g, i) => (
            <fieldset key={i} className="ses-guest">
              <legend>{t('Huésped')} {i + 1} {guestOk(g, r.arrival, i === 0) && <span className="ok">{t('Datos completos')}</span>}</legend>
              <GuestFields g={g} errors={errorsOf(i)} arrival={r.arrival} first={editing[0]} contactRequired={i === 0}
                onChange={ng => setEditing(es => es && es.map((x, j) => (j === i ? ng : x)))} />
            </fieldset>
          ))}
          {errors.guests && <p className="err">{errors.guests}</p>}
          <div className="row gap wrap">
            <button className="btn primary" disabled={busy || !editing.every((g, i) => guestOk(g, r.arrival, i === 0))} onClick={() => send(editing)}>{busy ? t('Enviando…') : t('Guardar y reenviar')}</button>
            <button className="btn ghost" disabled={busy} onClick={() => setEditing(null)}>{t('Cancelar')}</button>
          </div>
        </dd>
      )}
    </>
  )
}
