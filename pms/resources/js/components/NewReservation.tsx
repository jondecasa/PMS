import { useForm } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { CHANNELS, eur, fmtDay, fromIso, getJson, toIso, todayIso, type Channel, type PropertyRef, type Unit, type UnitType } from '../lib'
import { t } from '../i18n'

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
  const departure = toIso(a + nights)

  // Presupuesto del servidor: calendario de tarifas o, si no hay, el precio por defecto.
  const [total, setTotal] = useState<number | null>(null)
  useEffect(() => {
    if (!data.unit_id) return setTotal(null)
    let alive = true
    setTotal(null)
    const id = setTimeout(() => {
      getJson<{ total: string }>(`/tarifas/presupuesto?${new URLSearchParams({ unit_id: data.unit_id, arrival: data.arrival, departure })}`)
        .then(q => alive && setTotal(parseFloat(q.total)))
        .catch(() => alive && setTotal(null))
    }, 150)
    return () => { alive = false; clearTimeout(id) }
  }, [data.unit_id, data.arrival, departure])

  const setNights = (n: number) => setData('departure', toIso(a + Math.max(1, n)))
  const setArrival = (v: string) => setData(d => ({ ...d, arrival: v, departure: toIso(fromIso(v) + nights) }))

  const save = (e: React.FormEvent) => {
    e.preventDefault()
    form.post('/reservas', { preserveScroll: true, preserveState: true })
  }

  return (
    <div className="overlay center" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <aside className="modal" role="dialog" aria-modal="true" aria-label={t('Nueva reserva')}>
        <form className="newform" onSubmit={save} noValidate>
          <header className="dr-head">
            <div>
              <h2>{t('Nueva reserva')}</h2>
              <p className="muted">{t('Se comprueba en el servidor que la unidad esté libre y que quepan los huéspedes.')}</p>
            </div>
            <button type="button" className="btn ghost icon" aria-label={t('Cerrar')} onClick={onClose}>✕</button>
          </header>
          <div className="dr-body">
            <div className="grid2">
              <label>{t('Llegada')}
                <input type="date" value={data.arrival} min={todayIso()} onChange={e => e.target.value && setArrival(e.target.value)} />
                {errors.arrival && <span className="err">{errors.arrival}</span>}
              </label>
              <label>{t('Noches')}<input type="number" min={1} max={30} value={nights} onChange={e => setNights(+e.target.value || 1)} /></label>
              <label className="span2">{t('Unidad')}
                <select value={data.unit_id} onChange={e => setData('unit_id', e.target.value)}>
                  {types.map(ty => (
                    <optgroup key={`${ty.property_id}:${ty.id}`} label={(many ? `${propName(ty.property_id)} · ` : '') + t(':name · :capacity pax', { name: ty.name, capacity: ty.capacity })}>
                      {units.filter(u => u.unit_type_id === ty.id && u.property_id === ty.property_id).map(u => (
                        <option key={u.id} value={u.id} disabled={u.maintenance}>{u.name}{u.maintenance ? t(' · en mantenimiento') : ''}</option>
                      ))}
                    </optgroup>
                  ))}
                </select>
              </label>
              <label className="span2">{t('Titular')}
                <input value={data.holder_name} onChange={e => setData('holder_name', e.target.value)} placeholder={t('Nombre y apellidos')} autoFocus />
                {errors.holder_name && <span className="err">{errors.holder_name}</span>}
              </label>
              <label>{t('Email')}
                <input type="email" value={data.holder_email} onChange={e => setData('holder_email', e.target.value)} />
                {errors.holder_email && <span className="err">{errors.holder_email}</span>}
              </label>
              <label>{t('Teléfono')}<input type="tel" value={data.holder_phone} onChange={e => setData('holder_phone', e.target.value)} /></label>
              <label>{t('Adultos')}<input type="number" min={1} max={8} value={data.adults} onChange={e => setData('adults', Math.max(1, +e.target.value || 1))} /></label>
              <label>{t('Canal')}
                <select value={data.channel} onChange={e => setData('channel', e.target.value as Channel)}>
                  {Object.entries(CHANNELS).map(([k, c]) => <option key={k} value={k}>{c.label}</option>)}
                </select>
              </label>
              <label className="span2">{t('Notas')}<textarea rows={2} value={data.notes} onChange={e => setData('notes', e.target.value)} /></label>
            </div>
            <div className="quote">
              <span>{fmtDay(a)} → {fmtDay(a + nights)}{type && data.adults > type.capacity ? t(' · máximo :capacity personas', { capacity: type.capacity }) : ''}</span>
              <b>{total === null ? '…' : eur(total)}</b>
            </div>
          </div>
          <footer className="dr-foot">
            <button className="btn primary" disabled={processing}>{processing ? t('Guardando…') : t('Guardar reserva')}</button>
            <button type="button" className="btn ghost" onClick={onClose}>{t('Cancelar')}</button>
          </footer>
        </form>
      </aside>
    </div>
  )
}
