import { useForm } from '@inertiajs/react'
import { useEffect } from 'react'
import { CHANNELS, eur, fmtDay, fromIso, quote, toIso, todayIso, type Channel, type PropertyRef, type Unit, type UnitType } from '../lib'

export interface Prefill { unit_id?: string; arrival?: string }

export default function NewReservation({ prefill, units, types, properties, onClose }: {
  prefill: Prefill; units: Unit[]; types: UnitType[]; properties: PropertyRef[]; onClose: () => void
}) {
  const many = properties.length > 1
  const propName = (id: string) => properties.find(p => p.id === id)?.name ?? ''
  const arrival0 = prefill.arrival ?? todayIso()
  const form = useForm({
    unit_id: prefill.unit_id ?? units.find(u => !u.maintenance)?.id ?? '',
    arrival: arrival0,
    departure: toIso(fromIso(arrival0) + 2),
    holder_name: '',
    holder_email: '',
    holder_phone: '',
    adults: 2,
    channel: 'direct' as Channel,
    notes: '',
  })
  const { data, setData, errors, processing } = form

  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose])

  const unit = units.find(u => u.id === data.unit_id)
  const type = types.find(t => t.id === unit?.unit_type_id)
  const a = fromIso(data.arrival)
  const nights = Math.max(1, fromIso(data.departure) - a)
  const total = unit && type ? quote(unit.base_rate, a, a + nights) : 0

  const setNights = (n: number) => setData('departure', toIso(a + Math.max(1, n)))
  const setArrival = (v: string) => setData(d => ({ ...d, arrival: v, departure: toIso(fromIso(v) + nights) }))

  const save = (e: React.FormEvent) => {
    e.preventDefault()
    form.post('/reservas', { preserveScroll: true, preserveState: true })
  }

  return (
    <div className="overlay center" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <aside className="modal" role="dialog" aria-modal="true" aria-label="Nueva reserva">
        <form className="newform" onSubmit={save} noValidate>
          <header className="dr-head">
            <div>
              <h2>Nueva reserva</h2>
              <p className="muted">Se comprueba en el servidor que la unidad esté libre y que quepan los huéspedes.</p>
            </div>
            <button type="button" className="btn ghost icon" aria-label="Cerrar" onClick={onClose}>✕</button>
          </header>
          <div className="dr-body">
            <div className="grid2">
              <label>Llegada
                <input type="date" value={data.arrival} min={todayIso()} onChange={e => e.target.value && setArrival(e.target.value)} />
                {errors.arrival && <span className="err">{errors.arrival}</span>}
              </label>
              <label>Noches<input type="number" min={1} max={30} value={nights} onChange={e => setNights(+e.target.value || 1)} /></label>
              <label className="span2">Unidad
                <select value={data.unit_id} onChange={e => setData('unit_id', e.target.value)}>
                  {types.map(t => (
                    <optgroup key={`${t.property_id}:${t.id}`} label={`${many ? `${propName(t.property_id)} · ` : ''}${t.name} · ${t.capacity} pax`}>
                      {units.filter(u => u.unit_type_id === t.id && u.property_id === t.property_id).map(u => (
                        <option key={u.id} value={u.id} disabled={u.maintenance}>{u.name}{u.maintenance ? ' · en mantenimiento' : ''}</option>
                      ))}
                    </optgroup>
                  ))}
                </select>
              </label>
              <label className="span2">Titular
                <input value={data.holder_name} onChange={e => setData('holder_name', e.target.value)} placeholder="Nombre y apellidos" autoFocus />
                {errors.holder_name && <span className="err">{errors.holder_name}</span>}
              </label>
              <label>Email
                <input type="email" value={data.holder_email} onChange={e => setData('holder_email', e.target.value)} />
                {errors.holder_email && <span className="err">{errors.holder_email}</span>}
              </label>
              <label>Teléfono<input type="tel" value={data.holder_phone} onChange={e => setData('holder_phone', e.target.value)} /></label>
              <label>Adultos<input type="number" min={1} max={8} value={data.adults} onChange={e => setData('adults', Math.max(1, +e.target.value || 1))} /></label>
              <label>Canal
                <select value={data.channel} onChange={e => setData('channel', e.target.value as Channel)}>
                  {Object.entries(CHANNELS).map(([k, c]) => <option key={k} value={k}>{c.label}</option>)}
                </select>
              </label>
              <label className="span2">Notas<textarea rows={2} value={data.notes} onChange={e => setData('notes', e.target.value)} /></label>
            </div>
            <div className="quote">
              <span>{fmtDay(a)} → {fmtDay(a + nights)}{type && data.adults > type.capacity ? ` · máximo ${type.capacity} personas` : ''}</span>
              <b>{eur(total)}</b>
            </div>
          </div>
          <footer className="dr-foot">
            <button className="btn primary" disabled={processing}>{processing ? 'Guardando…' : 'Guardar reserva'}</button>
            <button type="button" className="btn ghost" onClick={onClose}>Cancelar</button>
          </footer>
        </form>
      </aside>
    </div>
  )
}
