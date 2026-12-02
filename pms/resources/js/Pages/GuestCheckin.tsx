import { Head, router } from '@inertiajs/react'
import { Fragment, useState } from 'react'
import { fmtDay, fromIso } from '../lib'
import { DocScanner, GuestFields, SignaturePad, emptyGuest, guestOk, sampleGuest, type GuestForm } from '../components/checkinParts'

interface Props {
  token: string
  property: string
  reservation: { first_name: string; arrival: string; departure: string; unit: string; adults: number; completed: boolean; eta: string | null }
  etas: string[]
  errors: Record<string, string>
}

const STEPS = 4

/** Check-in online desde el móvil del huésped. No muestra datos guardados: solo permite enviarlos. */
export default function GuestCheckin({ token, property, reservation: r, etas, errors }: Props) {
  const [step, setStep] = useState(r.completed ? STEPS : 0)
  const [eta, setEta] = useState(etas[2])
  const [guests, setGuests] = useState<GuestForm[]>(() => Array.from({ length: Math.max(1, r.adults) }, emptyGuest))
  const [current, setCurrent] = useState(0)
  const [signed, setSigned] = useState(false)
  const [consent, setConsent] = useState(false)
  const [sending, setSending] = useState(false)

  const g = guests[current]
  const setGuest = (ng: GuestForm) => setGuests(gs => gs.map((x, i) => (i === current ? ng : x)))
  const guestErrors = Object.fromEntries(
    Object.entries(errors).filter(([k]) => k.startsWith(`guests.${current}.`)).map(([k, v]) => [k.split('.')[2], v]),
  )

  const nextGuest = () => (current < guests.length - 1 ? setCurrent(c => c + 1) : setStep(2))

  const send = () => {
    setSending(true)
    router.post(`/checkin/${token}`, { guests: guests as never, eta, signed, consent }, {
      preserveScroll: true,
      onSuccess: () => setStep(STEPS),
      onError: errs => {
        const k = Object.keys(errs)[0] ?? ''
        if (k.startsWith('guests.')) { setCurrent(+k.split('.')[1] || 0); setStep(1) } else if (k === 'signed') setStep(2)
      },
      onFinish: () => setSending(false),
    })
  }

  return (
    <div className="guest-page">
      <Head title={`Check-in online · ${property}`} />
      <div className="guest-shell">
        <header className="flow-hero">
          <small>{property}</small>
          <b>Hola, {r.first_name}</b>
          <span>{fmtDay(fromIso(r.arrival))} → {fmtDay(fromIso(r.departure))} · {r.unit}</span>
        </header>

        {step < STEPS && (
          <div className="dots" aria-label={`Paso ${step + 1} de ${STEPS}`}>
            {Array.from({ length: STEPS }, (_, i) => <i key={i} className={i <= step ? 'on' : ''} />)}
          </div>
        )}

        <main className="pad">
          {step === 0 && (
            <>
              <h1>Agiliza tu llegada</h1>
              <p>Completa ahora los datos de {guests.length === 1 ? 'tu documento' : `los ${guests.length} adultos`} y al llegar solo tendrás que recoger la llave. Son 2 minutos.</p>
              <label>¿A qué hora llegarás?
                <select value={eta} onChange={e => setEta(e.target.value)}>
                  {etas.map(x => <option key={x} value={x}>{x}</option>)}
                </select>
              </label>
              <button className="btn primary block" onClick={() => setStep(1)}>Empezar</button>
            </>
          )}

          {step === 1 && (
            <>
              <h1>{guests.length > 1 ? `Huésped ${current + 1} de ${guests.length}` : 'Tu documento'}</h1>
              {!g.document_number && <DocScanner onScan={() => { const s = sampleGuest(current); if (current === 0) s.first_name = r.first_name; setGuest(s) }} />}
              <GuestFields g={g} onChange={setGuest} errors={guestErrors} />
              <div className="row gap">
                {current > 0 && <button className="btn ghost" onClick={() => setCurrent(c => c - 1)}>Anterior</button>}
                <button className="btn primary grow" disabled={!guestOk(g)} onClick={nextGuest}>Continuar</button>
              </div>
            </>
          )}

          {step === 2 && (
            <>
              <h1>Firma</h1>
              <p className="small">Firma como titular de la reserva, aceptando las normas del alojamiento.</p>
              <SignaturePad onChange={setSigned} />
              {errors.signed && <p className="err">{errors.signed}</p>}
              <button className="btn primary block" disabled={!signed} onClick={() => setStep(3)}>Continuar</button>
            </>
          )}

          {step === 3 && (
            <>
              <h1>Resumen</h1>
              <dl className="kv">
                <dt>Llegada</dt><dd>{fmtDay(fromIso(r.arrival))}, {eta}</dd>
                {guests.map((x, i) => (
                  <Fragment key={i}><dt>Huésped {i + 1}</dt><dd>{x.first_name} {x.last_name} · {x.document_type} ···{x.document_number.slice(-3)}</dd></Fragment>
                ))}
              </dl>
              <label className="check">
                <input type="checkbox" checked={consent} onChange={e => setConsent(e.target.checked)} />
                <span>Acepto que {property} registre estos datos para el parte de viajeros obligatorio (RD 933/2021). Se guardan cifrados y se conservan 3 años.</span>
              </label>
              {errors.consent && <p className="err">{errors.consent}</p>}
              {Object.keys(errors).length > 0 && !errors.consent && <p className="err">Revisa los datos: hay algún campo incorrecto.</p>}
              <button className="btn primary block" disabled={!consent || sending} onClick={send}>{sending ? 'Enviando…' : 'Enviar'}</button>
              <button className="btn ghost block" onClick={() => setStep(1)}>Corregir datos</button>
            </>
          )}

          {step === STEPS && (
            <div className="done-box">
              <div className="big-ok" aria-hidden><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg></div>
              <h1>¡Todo listo!</h1>
              <p>Te esperamos el {fmtDay(fromIso(r.arrival))}{r.eta || eta ? ` entre las ${r.eta ?? eta}` : ''}. Al llegar solo tendrás que recoger la llave.</p>
              <p className="muted small">Si necesitas cambiar algún dato, díselo a recepción al llegar.</p>
            </div>
          )}
        </main>
      </div>
    </div>
  )
}
