import { router, usePage } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { eur, fmtDay, fromIso, getJson, type ReservationDetail, type Shared } from '../lib'
import { DocScanner, GuestFields, SignaturePad, applyMrz, emptyGuest, guestOk, sampleGuest, type GuestForm } from './checkinParts'
import { lazy, t, tn } from '../i18n'

const STEPS = lazy(['Huéspedes', 'Firma', 'Pago', 'Listo'])
type Pay = 'card' | 'cash' | 'later'

export default function CheckinWizard({ id, onClose }: { id: string; onClose: () => void }) {
  const [r, setR] = useState<ReservationDetail | null>(null)
  const demo = usePage<Shared>().props.demo_account
  const [step, setStep] = useState(0)
  const [guests, setGuests] = useState<GuestForm[]>([])
  // Huéspedes con el documento ya leído: el lector sigue a la vista con su aviso.
  const [scanned, setScanned] = useState<number[]>([])
  const [signed, setSigned] = useState(false)
  const [pay, setPay] = useState<Pay>('card')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [saving, setSaving] = useState(false)
  const [due, setDue] = useState(0)

  useEffect(() => {
    getJson<ReservationDetail>(`/reservations/${id}`).then(d => {
      setR(d)
      // El primer huésped hereda el contacto de la reserva.
      setGuests(Array.from({ length: Math.max(1, d.adults + (d.children ?? 0)) }, (_, i) => i === 0 ? { ...emptyGuest(), phone: d.holder_phone ?? '', email: d.holder_email ?? '' } : emptyGuest()))
      // Si el huésped hizo el check-in online, se cargan sus datos para revisarlos y la firma ya consta.
      if (d.online_checkin_at) {
        setSigned(true)
        getJson<GuestForm[]>(`/reservations/${id}/guests`).then(gs => gs.length && setGuests(gs.map(g => ({ ...emptyGuest(), ...g }))))
      }
      const b = Math.max(0, parseFloat(d.balance))
      setDue(b)
      setPay(b > 0 ? 'card' : 'later')
    })
  }, [id])

  const guestErrors = (i: number) =>
    Object.fromEntries(Object.entries(errors).filter(([k]) => k.startsWith(`guests.${i}.`)).map(([k, v]) => [k.split('.')[2], v]))

  const submit = () => {
    setSaving(true)
    router.post(`/reservations/${id}/checkin`, { guests: guests as never, signed, payment: pay }, {
      preserveScroll: true,
      preserveState: true,
      onSuccess: page => {
        if ((page.props as { flash?: { checked_in?: string } }).flash?.checked_in !== id) return
        setStep(3)
        getJson<ReservationDetail>(`/reservations/${id}`).then(setR)
      },
      onError: errs => {
        setErrors(errs)
        setStep(Object.keys(errs).some(k => k.startsWith('guests')) ? 0 : Object.keys(errs).includes('signed') ? 1 : 2)
      },
      onFinish: () => setSaving(false),
    })
  }

  if (!r) {
    return <div className="overlay center"><div className="wizard"><div className="wz-body"><p className="muted">{t('Cargando…')}</p></div></div></div>
  }

  const canNext = step === 0 ? guests.every((g, i) => guestOk(g, r.arrival, i === 0)) : step === 1 ? signed : true

  return (
    <div className="overlay center">
      <div className="wizard" role="dialog" aria-modal="true" aria-label={t('Check-in de :holder_name', { holder_name: r.holder_name })}>
        <header className="wz-head">
          <div>
            <h2>{t('Check-in · :name', { name: r.holder_name })}</h2>
            <p className="muted">{r.unit.name} · {fmtDay(fromIso(r.arrival))} → {fmtDay(fromIso(r.departure))} · {r.code}</p>
          </div>
          {step < 3 && <button className="btn ghost icon" aria-label={t('Cerrar')} onClick={onClose}>✕</button>}
        </header>

        <ol className="steps">
          {STEPS.map((s, i) => <li key={s} className={i === step ? 'on' : i < step ? 'done' : ''}><span>{i + 1}</span>{s}</li>)}
        </ol>

        <div className="wz-body">
          {step === 0 && (
            <>
              {r.online_checkin_at && <p className="banner">{r.eta ? t('El huésped completó el check-in online (llega :eta). Revisa sus datos con el documento original y continúa.', { eta: r.eta }) : t('El huésped completó el check-in online. Revisa sus datos con el documento original y continúa.')}</p>}
              {guests.map((g, i) => (
                <section key={i} className="guest-card">
                  <h3>{t('Huésped')} {i + 1}{i === 0 ? t(' · titular') : ''} {guestOk(g, r.arrival, i === 0) && <span className="ok">{t('Datos completos')}</span>}</h3>
                  {(!g.document_number || scanned.includes(i)) && <DocScanner onScan={m => { setScanned(s => [...s, i]); setGuests(gs => gs.map((x, j) => (j === i ? applyMrz(x, m) : x))) }}
                    onSample={demo ? () => setGuests(gs => gs.map((x, j) => (j === i ? sampleGuest(i, r.holder_name) : x))) : undefined} />}
                  <GuestFields g={g} errors={guestErrors(i)} arrival={r.arrival} first={guests[0]} contactRequired={i === 0} onChange={ng => setGuests(gs => gs.map((x, j) => (j === i ? ng : x)))} />
                </section>
              ))}
              <p className="muted small">{t('Datos del parte de viajeros (RD 933/2021). El número de documento y la fecha de nacimiento se guardan cifrados con la clave de este alojamiento.')}</p>
            </>
          )}

          {step === 1 && (
            <>
              <p>{t('Firma del titular, :name, aceptando las condiciones de la estancia y el tratamiento de datos.', { name: `${guests[0].first_name} ${guests[0].last_name}` })}</p>
              {r.online_checkin_at ? <p className="banner">{t('Firmado online por el huésped antes de llegar.')}</p> : <SignaturePad onChange={setSigned} />}
              {errors.signed && <p className="err">{errors.signed}</p>}
            </>
          )}

          {step === 2 && (
            <>
              <div className="due"><span>{t('Pendiente de cobro')}</span><b>{eur(due)}</b></div>
              {due > 0 ? (
                <div className="options" role="radiogroup" aria-label={t('Forma de pago')}>
                  {([['card', t('Tarjeta'), t('Datáfono o enlace de pago con 3DS')], ['cash', t('Efectivo'), t('Se registra en el cierre de caja')], ['later', t('Cobrar a la salida'), t('Queda pendiente en la ficha')]] as const).map(([k, t, d]) => (
                    <label key={k} className={`opt ${pay === k ? 'on' : ''}`}>
                      <input type="radio" name="pay" checked={pay === k} onChange={() => setPay(k)} />
                      <span><b>{t}</b><small>{d}</small></span>
                    </label>
                  ))}
                </div>
              ) : (
                <p className="banner">{t('La estancia ya está pagada.')}</p>
              )}
              {Object.keys(errors).length > 0 && <p className="err">{t('Revisa los datos marcados.')}</p>}
            </>
          )}

          {step === 3 && (
            <div className="done-box">
              <div className="big-ok" aria-hidden><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg></div>
              <h3>{t(':name está en casa', { name: r.holder_name })}</h3>
              <ul className="checks">
                <li className="ok">{tn(guests.length, ':n huésped registrado con documento cifrado', ':n huéspedes registrados con documento cifrado')}</li>
                <li className={r.ses_status === 'sent' ? 'ok' : ''}>
                  {r.ses_status === 'sent' ? t('Parte enviado a SES.Hospedajes · comunicación :ses_reference', { ses_reference: r.ses_reference })
                    : r.ses_status === 'failed' ? <span className="err">{t('Parte no enviado: :error', { error: r.ses_error ?? '' })}</span>
                      : t('Parte de viajeros enviado; esperando la respuesta del Ministerio')}
                </li>
                <li className="ok">{pay === 'later' || due === 0 ? t('Sin cobro ahora') : (pay === 'card' ? t('Cobrados :amount con tarjeta', { amount: eur(due) }) : t('Cobrados :amount en efectivo', { amount: eur(due) }))}</li>
              </ul>
            </div>
          )}
        </div>

        <footer className="wz-foot">
          {step > 0 && step < 3 && <button className="btn ghost" onClick={() => setStep(s => s - 1)}>{t('Atrás')}</button>}
          <span className="grow" />
          {step < 2 && <button className="btn primary" disabled={!canNext} onClick={() => setStep(s => s + 1)}>{t('Continuar')}</button>}
          {step === 2 && <button className="btn primary" disabled={saving} onClick={submit}>{saving ? t('Guardando…') : t('Completar check-in')}</button>}
          {step === 3 && <button className="btn primary" onClick={onClose}>{t('Cerrar')}</button>}
        </footer>
      </div>
    </div>
  )
}
