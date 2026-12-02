import { useState } from 'react'
import { PROPERTY, eur, fmtDay, todayNum, unitById, type Guest } from './data'
import { useStore } from './store'
import { DocScanner, GuestFields, SignaturePad, asHolder, emptyGuest, guestOk } from './checkinParts'

export default function GuestPortal() {
  const { reservations } = useStore()
  const t = todayNum()
  const candidates = reservations
    .filter(r => r.status === 'confirmada' && r.start >= t)
    .sort((a, b) => a.start - b.start)
  const [id, setId] = useState(candidates[0]?.id ?? '')
  const r = reservations.find(x => x.id === id)

  return (
    <section className="portal">
      <div className="portal-side">
        <h2>Así lo ve el huésped</h2>
        <p>Unos días antes de llegar, el huésped recibe un enlace por email o WhatsApp. Escanea su documento, firma y elige la hora de llegada desde el móvil.</p>
        <p>Al llegar solo recoge la llave: la recepción ya tiene el parte de viajeros listo para enviar a SES.Hospedajes.</p>
        <label>Simular el enlace de la reserva
          <select value={id} onChange={e => setId(e.target.value)}>
            {candidates.map(c => (
              <option key={c.id} value={c.id}>{c.holder} · {fmtDay(c.start)}{c.onlineCheckin ? ' (ya completado)' : ''}</option>
            ))}
          </select>
        </label>
        <p className="muted small">Al terminar, la reserva aparece en el planning con «pre-check-in» y la recepción solo tiene que confirmar.</p>
      </div>
      <div className="phone">
        <div className="phone-screen">
          {r ? <Flow key={r.id} id={r.id} /> : <p className="pad muted">No hay reservas futuras.</p>}
        </div>
      </div>
    </section>
  )
}

function Flow({ id }: { id: string }) {
  const { reservations, dispatch, toast } = useStore()
  const r = reservations.find(x => x.id === id)!
  const u = unitById(r.unitId)
  const [step, setStep] = useState(r.onlineCheckin ? 4 : 0)
  const [eta, setEta] = useState('16:00 – 18:00')
  const [g, setG] = useState<Guest>(emptyGuest())
  const [signed, setSigned] = useState(false)

  const finish = () => {
    dispatch({ type: 'patch', id: r.id, patch: { onlineCheckin: true, guests: [g], notes: [r.notes, `Llegada prevista ${eta}`].filter(Boolean).join(' · ') } })
    toast(`${r.holder} completó el check-in online`)
    setStep(4)
  }

  return (
    <div className="flow">
      <div className="flow-hero">
        <small>{PROPERTY.name}</small>
        <b>Hola, {r.holder.split(' ')[0]}</b>
        <span>{fmtDay(r.start)} → {fmtDay(r.start + r.nights)} · {u.name}</span>
      </div>
      {step < 4 && <div className="dots" aria-label={`Paso ${step + 1} de 4`}>{[0, 1, 2, 3].map(i => <i key={i} className={i <= step ? 'on' : ''} />)}</div>}

      <div className="pad">
        {step === 0 && (
          <>
            <h3>Agiliza tu llegada</h3>
            <p>Completa tus datos ahora y al llegar solo tendrás que recoger la llave. Te llevará 2 minutos.</p>
            <label>¿A qué hora llegarás?
              <select value={eta} onChange={e => setEta(e.target.value)}>
                {['12:00 – 14:00', '14:00 – 16:00', '16:00 – 18:00', '18:00 – 20:00', '20:00 – 22:00', 'Después de las 22:00'].map(x => <option key={x}>{x}</option>)}
              </select>
            </label>
            <button className="btn primary block" onClick={() => setStep(1)}>Empezar</button>
          </>
        )}
        {step === 1 && (
          <>
            <h3>Tu documento</h3>
            {!g.numDoc && <DocScanner index={0} onResult={ng => setG(asHolder(ng, r.holder))} />}
            {g.numDoc && <GuestFields g={g} onChange={setG} />}
            {g.numDoc && <button className="btn primary block" disabled={!guestOk(g)} onClick={() => setStep(2)}>Continuar</button>}
          </>
        )}
        {step === 2 && (
          <>
            <h3>Firma</h3>
            <p className="small">Acepto las normas de la casa y el tratamiento de mis datos para el registro obligatorio de viajeros.</p>
            <SignaturePad onChange={setSigned} />
            <button className="btn primary block" disabled={!signed} onClick={() => setStep(3)}>Continuar</button>
          </>
        )}
        {step === 3 && (
          <>
            <h3>Resumen</h3>
            <dl className="kv">
              <dt>Titular</dt><dd>{g.nombre} {g.apellidos}</dd>
              <dt>Documento</dt><dd>{g.tipoDoc} {g.numDoc}</dd>
              <dt>Llegada</dt><dd>{eta}</dd>
              <dt>Importe</dt><dd>{eur(r.total)}{r.paid >= r.total ? ' · pagado' : ` · pendiente ${eur(r.total - r.paid)}`}</dd>
            </dl>
            <button className="btn primary block" onClick={finish}>Enviar</button>
          </>
        )}
        {step === 4 && (
          <div className="done-box">
            <div className="big-ok" aria-hidden><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg></div>
            <h3>¡Todo listo!</h3>
            <p>Te esperamos el {fmtDay(r.start)}. El día de llegada recibirás el código de acceso.</p>
          </div>
        )}
      </div>
    </div>
  )
}
