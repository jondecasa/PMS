import { useEffect, useState } from 'react'
import {
  CHANNELS, STATUS_LABEL, UNITS, eur, fmtDay, fromIso, isoDay, nightlyRate, overlaps, todayNum, uid, unitById, unitType,
  type Channel, type Reservation,
} from './data'
import { useStore } from './store'
import { useUi } from './App'

export interface NewPrefill { unitId?: string; start?: number }

export default function ReservationDrawer({ id, prefill, onClose }: { id?: string; prefill?: NewPrefill; onClose: () => void }) {
  const { reservations } = useStore()
  const r = id ? reservations.find(x => x.id === id) : undefined

  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose])

  return (
    <div className="overlay" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <aside className="drawer" role="dialog" aria-modal="true" aria-label={r ? `Reserva ${r.code}` : 'Nueva reserva'}>
        {r ? <Detail r={r} onClose={onClose} /> : <NewForm prefill={prefill ?? {}} onClose={onClose} />}
      </aside>
    </div>
  )
}

function Detail({ r, onClose }: { r: Reservation; onClose: () => void }) {
  const { dispatch, toast, undoable } = useStore()
  const ui = useUi()
  const [concept, setConcept] = useState('')
  const [amount, setAmount] = useState('')
  const [confirmCancel, setConfirmCancel] = useState(false)
  const u = unitById(r.unitId)
  const extras = r.charges.reduce((s, c) => s + c.amount, 0)
  const due = r.total + extras - r.paid
  const ch = CHANNELS[r.channel]
  const today = todayNum()

  const addCharge = (e: React.FormEvent) => {
    e.preventDefault()
    const v = parseFloat(amount.replace(',', '.'))
    if (!concept.trim() || !(v > 0)) return toast('Indica concepto e importe', 'error')
    dispatch({ type: 'patch', id: r.id, patch: { charges: [...r.charges, { id: uid(), concept: concept.trim(), amount: v }] } })
    setConcept(''); setAmount('')
  }

  return (
    <>
      <header className="dr-head" style={{ ['--ch' as string]: ch.color }}>
        <div>
          <span className="chip" style={{ background: ch.color }}>{ch.label}</span>
          <span className={`chip st-${r.status}`}>{STATUS_LABEL[r.status]}</span>
          <h2>{r.holder}</h2>
          <p className="muted">{r.code} · {u.name} ({unitType(u).name})</p>
        </div>
        <button className="btn ghost icon" aria-label="Cerrar" onClick={onClose}>✕</button>
      </header>

      <div className="dr-body">
        <div className="stay">
          <div><small>Llegada</small><b>{fmtDay(r.start)}</b></div>
          <div className="nights">{r.nights} {r.nights === 1 ? 'noche' : 'noches'}</div>
          <div><small>Salida</small><b>{fmtDay(r.start + r.nights)}</b></div>
        </div>

        <dl className="kv">
          <dt>Huéspedes</dt><dd>{r.adults} adultos{r.children ? ` · ${r.children} niños` : ''}</dd>
          <dt>Email</dt><dd>{r.email}</dd>
          <dt>Teléfono</dt><dd>{r.phone}</dd>
          {r.notes && (<><dt>Notas</dt><dd className="note">{r.notes}</dd></>)}
          <dt>Check-in online</dt><dd>{r.onlineCheckin ? 'Completado por el huésped' : 'Pendiente · enlace enviado'}</dd>
          <dt>Parte de viajeros</dt>
          <dd>{r.ses === 'enviado' ? `Enviado a SES.Hospedajes · acuse ${r.sesAck}` : 'Se envía al hacer el check-in (plazo 24 h)'}</dd>
        </dl>

        <h3>Folio</h3>
        <table className="folio">
          <tbody>
            <tr><td>Alojamiento · {r.nights} noches</td><td className="num">{eur(r.total)}</td></tr>
            {r.charges.map(c => (
              <tr key={c.id}><td>{c.concept}</td><td className="num">{eur(c.amount)}</td></tr>
            ))}
            <tr className="sub"><td>Pagado{r.channel === 'airbnb' || r.channel === 'expedia' ? ` (cobrado por ${ch.label})` : ''}</td><td className="num">−{eur(r.paid)}</td></tr>
            <tr className="tot"><td>Pendiente</td><td className="num">{eur(Math.max(0, due))}</td></tr>
          </tbody>
        </table>

        {r.status !== 'cancelada' && r.status !== 'salida' && (
          <form className="charge" onSubmit={addCharge}>
            <input placeholder="Cargo extra (p. ej. cena)" value={concept} onChange={e => setConcept(e.target.value)} aria-label="Concepto" />
            <input placeholder="€" inputMode="decimal" value={amount} onChange={e => setAmount(e.target.value)} aria-label="Importe" />
            <button className="btn ghost">Añadir</button>
          </form>
        )}
      </div>

      <footer className="dr-foot">
        {r.status === 'confirmada' && (
          <button className="btn primary" disabled={r.start > today} title={r.start > today ? 'La llegada es otro día' : ''} onClick={() => ui.startCheckin(r.id)}>
            Hacer check-in
          </button>
        )}
        {r.status === 'en-casa' && (
          <button
            className="btn primary"
            onClick={() => {
              if (due > 0.005) return toast(`Queda ${eur(due)} pendiente: cóbralo antes de la salida`, 'error')
              undoable(`Salida de ${r.holder} · ${u.name} pasa a limpieza`, { type: 'patch', id: r.id, patch: { status: 'salida' } }, r)
              onClose()
            }}
          >
            Hacer check-out
          </button>
        )}
        {r.status === 'en-casa' && due > 0.005 && (
          <button className="btn ghost" onClick={() => { dispatch({ type: 'patch', id: r.id, patch: { paid: r.paid + due } }); toast(`Cobrados ${eur(due)} con tarjeta`) }}>
            Cobrar {eur(due)}
          </button>
        )}
        {r.status === 'confirmada' && (confirmCancel ? (
          <span className="row gap">
            <button className="btn danger" onClick={() => { undoable(`Reserva ${r.code} cancelada`, { type: 'patch', id: r.id, patch: { status: 'cancelada' } }, r); onClose() }}>Confirmar cancelación</button>
            <button className="btn ghost" onClick={() => setConfirmCancel(false)}>No</button>
          </span>
        ) : (
          <button className="btn ghost" onClick={() => setConfirmCancel(true)}>Cancelar reserva</button>
        ))}
      </footer>
    </>
  )
}

function NewForm({ prefill, onClose }: { prefill: NewPrefill; onClose: () => void }) {
  const { reservations, dispatch, toast } = useStore()
  const ui = useUi()
  const today = todayNum()
  const [unitId, setUnitId] = useState(prefill.unitId ?? UNITS[0].id)
  const [start, setStart] = useState(prefill.start ?? today)
  const [nights, setNights] = useState(2)
  const [holder, setHolder] = useState('')
  const [email, setEmail] = useState('')
  const [phone, setPhone] = useState('')
  const [adults, setAdults] = useState(2)
  const [channel, setChannel] = useState<Channel>('directo')
  const [notes, setNotes] = useState('')
  const [err, setErr] = useState('')

  const total = nightlyRate(unitId, start, nights)
  const cap = unitType(unitById(unitId)).capacity
  const clash = overlaps({ id: '', unitId, start, nights }, reservations)
  const free = UNITS.filter(u => !overlaps({ id: '', unitId: u.id, start, nights }, reservations))

  const save = (e: React.FormEvent) => {
    e.preventDefault()
    if (!holder.trim()) return setErr('Falta el nombre del titular')
    if (clash) return setErr('La unidad está ocupada en esas fechas')
    if (adults > cap) return setErr(`La capacidad máxima es ${cap} personas`)
    const r: Reservation = {
      id: uid(), code: `OLV-${Math.floor(25000 + Math.random() * 9000)}`, unitId, start, nights, holder: holder.trim(),
      email: email.trim() || '—', phone: phone.trim() || '—', adults, children: 0, channel, status: 'confirmada', total, paid: 0,
      notes: notes.trim(), charges: [], guests: [], signed: false, ses: 'pendiente', onlineCheckin: false,
    }
    dispatch({ type: 'upsert', r })
    toast(`Reserva ${r.code} creada · disponibilidad enviada a los canales`)
    ui.openReservation(r.id)
  }

  return (
    <form className="newform" onSubmit={save} noValidate>
      <header className="dr-head">
        <div>
          <h2>Nueva reserva</h2>
          <p className="muted">La disponibilidad se actualiza en Booking, Airbnb y Expedia al guardar.</p>
        </div>
        <button type="button" className="btn ghost icon" aria-label="Cerrar" onClick={onClose}>✕</button>
      </header>
      <div className="dr-body">
        <div className="grid2">
          <label>Llegada<input type="date" value={isoDay(start)} min={isoDay(today)} onChange={e => e.target.value && setStart(fromIso(e.target.value))} /></label>
          <label>Noches<input type="number" min={1} max={30} value={nights} onChange={e => setNights(Math.max(1, +e.target.value || 1))} /></label>
          <label className="span2">Unidad
            <select value={unitId} onChange={e => setUnitId(e.target.value)}>
              {UNITS.map(u => (
                <option key={u.id} value={u.id}>{u.name} · {unitType(u).name}{free.includes(u) ? '' : ' (ocupada)'}</option>
              ))}
            </select>
          </label>
          <label className="span2">Titular<input value={holder} onChange={e => setHolder(e.target.value)} placeholder="Nombre y apellidos" autoFocus /></label>
          <label>Email<input type="email" value={email} onChange={e => setEmail(e.target.value)} /></label>
          <label>Teléfono<input type="tel" value={phone} onChange={e => setPhone(e.target.value)} /></label>
          <label>Adultos<input type="number" min={1} max={8} value={adults} onChange={e => setAdults(Math.max(1, +e.target.value || 1))} /></label>
          <label>Canal
            <select value={channel} onChange={e => setChannel(e.target.value as Channel)}>
              {Object.entries(CHANNELS).map(([k, c]) => <option key={k} value={k}>{c.label}</option>)}
            </select>
          </label>
          <label className="span2">Notas<textarea rows={2} value={notes} onChange={e => setNotes(e.target.value)} /></label>
        </div>
        <div className={`quote ${clash ? 'bad' : ''}`}>
          {clash ? (
            <span>Ocupada por {clash.holder}. Libres esas fechas: {free.map(u => u.name).join(', ') || 'ninguna'}</span>
          ) : (
            <><span>{fmtDay(start)} → {fmtDay(start + nights)}</span><b>{eur(total)}</b></>
          )}
        </div>
        {err && <p className="err" role="alert">{err}</p>}
      </div>
      <footer className="dr-foot">
        <button className="btn primary">Guardar reserva</button>
        <button type="button" className="btn ghost" onClick={onClose}>Cancelar</button>
      </footer>
    </form>
  )
}
