import { router } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { eur, fmtDay, fromIso, getJson, type ReservationDetail } from '../lib'
import { DocScanner, GuestFields, SignaturePad, emptyGuest, guestOk, sampleGuest, type GuestForm } from './checkinParts'

const STEPS = ['Huéspedes', 'Firma', 'Pago', 'Listo']
type Pay = 'card' | 'cash' | 'later'

export default function CheckinWizard({ id, onClose }: { id: string; onClose: () => void }) {
  const [r, setR] = useState<ReservationDetail | null>(null)
  const [step, setStep] = useState(0)
  const [guests, setGuests] = useState<GuestForm[]>([])
  const [signed, setSigned] = useState(false)
  const [pay, setPay] = useState<Pay>('card')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [saving, setSaving] = useState(false)
  const [due, setDue] = useState(0)

  useEffect(() => {
    getJson<ReservationDetail>(`/reservas/${id}`).then(d => {
      setR(d)
      setGuests(Array.from({ length: Math.max(1, d.adults) }, emptyGuest))
      // Si el huésped hizo el check-in online, se cargan sus datos para revisarlos y la firma ya consta.
      if (d.online_checkin_at) {
        setSigned(true)
        getJson<GuestForm[]>(`/reservas/${id}/huespedes`).then(gs => gs.length && setGuests(gs))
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
    router.post(`/reservas/${id}/checkin`, { guests: guests as never, signed, payment: pay }, {
      preserveScroll: true,
      preserveState: true,
      onSuccess: page => {
        if ((page.props as { flash?: { checked_in?: string } }).flash?.checked_in !== id) return
        setStep(3)
        getJson<ReservationDetail>(`/reservas/${id}`).then(setR)
      },
      onError: errs => {
        setErrors(errs)
        setStep(Object.keys(errs).some(k => k.startsWith('guests')) ? 0 : Object.keys(errs).includes('signed') ? 1 : 2)
      },
      onFinish: () => setSaving(false),
    })
  }

  if (!r) {
    return <div className="overlay center"><div className="wizard"><div className="wz-body"><p className="muted">Cargando…</p></div></div></div>
  }

  const canNext = step === 0 ? guests.every(guestOk) : step === 1 ? signed : true

  return (
    <div className="overlay center">
      <div className="wizard" role="dialog" aria-modal="true" aria-label={`Check-in de ${r.holder_name}`}>
        <header className="wz-head">
          <div>
            <h2>Check-in · {r.holder_name}</h2>
            <p className="muted">{r.unit.name} · {fmtDay(fromIso(r.arrival))} → {fmtDay(fromIso(r.departure))} · {r.code}</p>
          </div>
          {step < 3 && <button className="btn ghost icon" aria-label="Cerrar" onClick={onClose}>✕</button>}
        </header>

        <ol className="steps">
          {STEPS.map((s, i) => <li key={s} className={i === step ? 'on' : i < step ? 'done' : ''}><span>{i + 1}</span>{s}</li>)}
        </ol>

        <div className="wz-body">
          {step === 0 && (
            <>
              {r.online_checkin_at && <p className="banner">El huésped completó el check-in online{r.eta ? ` (llega ${r.eta})` : ''}. Revisa sus datos con el documento original y continúa.</p>}
              {guests.map((g, i) => (
                <section key={i} className="guest-card">
                  <h3>Huésped {i + 1}{i === 0 ? ' · titular' : ''} {guestOk(g) && <span className="ok">Datos completos</span>}</h3>
                  {!g.document_number && <DocScanner onScan={() => setGuests(gs => gs.map((x, j) => (j === i ? sampleGuest(i, r.holder_name) : x)))} />}
                  <GuestFields g={g} errors={guestErrors(i)} onChange={ng => setGuests(gs => gs.map((x, j) => (j === i ? ng : x)))} />
                </section>
              ))}
              <p className="muted small">Datos del parte de viajeros (RD 933/2021). El número de documento y la fecha de nacimiento se guardan cifrados con la clave de este alojamiento.</p>
            </>
          )}

          {step === 1 && (
            <>
              <p>Firma del titular, {guests[0].first_name} {guests[0].last_name}, aceptando las condiciones de la estancia y el tratamiento de datos.</p>
              {r.online_checkin_at ? <p className="banner">Firmado online por el huésped antes de llegar.</p> : <SignaturePad onChange={setSigned} />}
              {errors.signed && <p className="err">{errors.signed}</p>}
            </>
          )}

          {step === 2 && (
            <>
              <div className="due"><span>Pendiente de cobro</span><b>{eur(due)}</b></div>
              {due > 0 ? (
                <div className="options" role="radiogroup" aria-label="Forma de pago">
                  {([['card', 'Tarjeta', 'Datáfono o enlace de pago con 3DS'], ['cash', 'Efectivo', 'Se registra en el cierre de caja'], ['later', 'Cobrar a la salida', 'Queda pendiente en el folio']] as const).map(([k, t, d]) => (
                    <label key={k} className={`opt ${pay === k ? 'on' : ''}`}>
                      <input type="radio" name="pay" checked={pay === k} onChange={() => setPay(k)} />
                      <span><b>{t}</b><small>{d}</small></span>
                    </label>
                  ))}
                </div>
              ) : (
                <p className="banner">La estancia ya está pagada.</p>
              )}
              {Object.keys(errors).length > 0 && <p className="err">Revisa los datos marcados.</p>}
            </>
          )}

          {step === 3 && (
            <div className="done-box">
              <div className="big-ok" aria-hidden><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg></div>
              <h3>{r.holder_name} está en casa</h3>
              <ul className="checks">
                <li className="ok">{guests.length} {guests.length === 1 ? 'huésped registrado' : 'huéspedes registrados'} con documento cifrado</li>
                <li className={r.ses_status === 'sent' ? 'ok' : ''}>
                  {r.ses_status === 'sent' ? `Parte enviado a SES.Hospedajes · acuse ${r.ses_reference}` : 'Parte de viajeros en cola de envío'}
                </li>
                <li className="ok">{pay === 'later' || due === 0 ? 'Sin cobro ahora' : `Cobrados ${eur(due)} (${pay === 'card' ? 'tarjeta' : 'efectivo'})`}</li>
              </ul>
            </div>
          )}
        </div>

        <footer className="wz-foot">
          {step > 0 && step < 3 && <button className="btn ghost" onClick={() => setStep(s => s - 1)}>Atrás</button>}
          <span className="grow" />
          {step < 2 && <button className="btn primary" disabled={!canNext} onClick={() => setStep(s => s + 1)}>Continuar</button>}
          {step === 2 && <button className="btn primary" disabled={saving} onClick={submit}>{saving ? 'Guardando…' : 'Completar check-in'}</button>}
          {step === 3 && <button className="btn primary" onClick={onClose}>Cerrar</button>}
        </footer>
      </div>
    </div>
  )
}
