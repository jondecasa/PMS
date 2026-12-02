import { useEffect, useState } from 'react'
import { SAMPLE_DOCS, eur, fmtDay, unitById, type Guest } from './data'
import { useStore } from './store'
import { DocScanner, GuestFields, SignaturePad, asHolder, emptyGuest, guestOk } from './checkinParts'

const STEPS = ['Huéspedes', 'Firma', 'Pago', 'Listo']

export default function CheckinWizard({ id, onClose }: { id: string; onClose: () => void }) {
  const { reservations, dispatch } = useStore()
  const r = reservations.find(x => x.id === id)!
  const [step, setStep] = useState(0)
  const [guests, setGuests] = useState<Guest[]>(() =>
    Array.from({ length: r.adults }, (_, i) => (r.onlineCheckin ? { ...SAMPLE_DOCS[(i + 2) % SAMPLE_DOCS.length] } : emptyGuest())),
  )
  const [signed, setSigned] = useState(r.onlineCheckin)
  // Importe pendiente fijado al abrir: tras cobrar, el resumen debe seguir mostrando lo cobrado.
  const [due] = useState(() => Math.max(0, r.total + r.charges.reduce((s, c) => s + c.amount, 0) - r.paid))
  const [pay, setPay] = useState<'tarjeta' | 'efectivo' | 'salida'>(due > 0 ? 'tarjeta' : 'salida')
  const [ses, setSes] = useState(0) // 0 nada · 1 generado · 2 enviado · 3 acuse
  const u = unitById(r.unitId)
  const [ack] = useState(() => `SES-${Math.floor(900000 + Math.random() * 99999)}`)
  const [doorCode] = useState(() => String(Math.floor(1000 + Math.random() * 9000)))

  const canNext = step === 0 ? guests.every(guestOk) : step === 1 ? signed : true

  useEffect(() => {
    if (step !== 3) return
    dispatch({
      type: 'patch', id: r.id,
      patch: { status: 'en-casa', guests, signed: true, paid: pay === 'salida' ? r.paid : r.paid + due, ses: 'pendiente' },
    })
    const ts = [400, 1200, 2000].map((ms, i) => setTimeout(() => {
      setSes(i + 1)
      if (i === 2) dispatch({ type: 'patch', id: r.id, patch: { ses: 'enviado', sesAck: ack } })
    }, ms))
    return () => ts.forEach(clearTimeout)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [step])

  return (
    <div className="overlay center">
      <div className="wizard" role="dialog" aria-modal="true" aria-label={`Check-in de ${r.holder}`}>
        <header className="wz-head">
          <div>
            <h2>Check-in · {r.holder}</h2>
            <p className="muted">{u.name} · {fmtDay(r.start)} → {fmtDay(r.start + r.nights)} · {r.code}</p>
          </div>
          {step < 3 && <button className="btn ghost icon" aria-label="Cerrar" onClick={onClose}>✕</button>}
        </header>

        <ol className="steps">
          {STEPS.map((s, i) => (
            <li key={s} className={i === step ? 'on' : i < step ? 'done' : ''}><span>{i + 1}</span>{s}</li>
          ))}
        </ol>

        <div className="wz-body">
          {step === 0 && (
            <>
              {r.onlineCheckin && <p className="banner">El huésped completó el check-in online: revisa los datos y continúa.</p>}
              {guests.map((g, i) => (
                <section key={i} className="guest-card">
                  <h3>Huésped {i + 1}{i === 0 ? ' · titular' : ''} {guestOk(g) && <span className="ok">Datos completos</span>}</h3>
                  {!g.numDoc && <DocScanner index={i} onResult={ng => setGuests(gs => gs.map((x, j) => (j === i ? (i === 0 ? asHolder(ng, r.holder) : ng) : x)))} />}
                  <GuestFields g={g} onChange={ng => setGuests(gs => gs.map((x, j) => (j === i ? ng : x)))} />
                </section>
              ))}
              <p className="muted small">Estos datos forman el parte de viajeros que exige el RD 933/2021 y se conservan 3 años.</p>
            </>
          )}

          {step === 1 && (
            <>
              <p>Firma del titular, {guests[0].nombre} {guests[0].apellidos}, aceptando las condiciones de la estancia y el tratamiento de datos.</p>
              {r.onlineCheckin ? <p className="banner">Firmado online por el huésped antes de la llegada.</p> : <SignaturePad onChange={setSigned} />}
            </>
          )}

          {step === 2 && (
            <>
              <div className="due"><span>Pendiente de cobro</span><b>{eur(due)}</b></div>
              {due > 0 ? (
                <div className="options" role="radiogroup" aria-label="Forma de pago">
                  {([['tarjeta', 'Tarjeta en TPV', 'Cobro con datáfono o enlace de pago 3DS'], ['efectivo', 'Efectivo', 'Se registra en el cierre de caja'], ['salida', 'Cobrar a la salida', 'Se deja una preautorización en la tarjeta']] as const).map(([k, t, d]) => (
                    <label key={k} className={`opt ${pay === k ? 'on' : ''}`}>
                      <input type="radio" name="pay" checked={pay === k} onChange={() => setPay(k)} />
                      <span><b>{t}</b><small>{d}</small></span>
                    </label>
                  ))}
                </div>
              ) : (
                <p className="banner">La estancia ya está pagada{r.channel !== 'directo' ? ' a través del canal' : ''}.</p>
              )}
            </>
          )}

          {step === 3 && (
            <div className="done-box">
              <div className="big-ok" aria-hidden>
                <svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg>
              </div>
              <h3>{r.holder} está en casa</h3>
              <ul className="checks">
                <li className={ses >= 1 ? 'ok' : ''}>Parte de viajeros generado ({guests.length} {guests.length === 1 ? 'persona' : 'personas'})</li>
                <li className={ses >= 2 ? 'ok' : ''}>Enviado a SES.Hospedajes (Ministerio del Interior)</li>
                <li className={ses >= 3 ? 'ok' : ''}>{ses >= 3 ? `Acuse recibido · ${ack}` : 'Esperando acuse…'}</li>
                <li className="ok">{pay === 'salida' || due === 0 ? 'Pago: sin cobro ahora' : `Cobrados ${eur(due)} (${pay})`}</li>
                <li className="ok">Código de acceso a {u.name}: <b>{doorCode}</b></li>
              </ul>
            </div>
          )}
        </div>

        <footer className="wz-foot">
          {step > 0 && step < 3 && <button className="btn ghost" onClick={() => setStep(s => s - 1)}>Atrás</button>}
          <span className="grow" />
          {step < 2 && <button className="btn primary" disabled={!canNext} onClick={() => setStep(s => s + 1)}>Continuar</button>}
          {step === 2 && <button className="btn primary" onClick={() => setStep(3)}>Completar check-in</button>}
          {step === 3 && <button className="btn primary" disabled={ses < 3} onClick={onClose}>Cerrar</button>}
        </footer>
      </div>
    </div>
  )
}
