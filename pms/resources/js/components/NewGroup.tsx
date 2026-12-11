import { router, usePage } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { CHANNELS, eur, fromIso, getJson, toIso, todayIso, type Channel, type Shared } from '../lib'
import { getLocale, t, tn } from '../i18n'
import Req from './Req'

interface Free { id: string; name: string; type: string; capacity: number; adults: number; total: string }
interface Room { adults: number; guest_name: string }

/** Alta de un grupo: fechas, contacto que paga y las habitaciones libres que se eligen. */
export default function NewGroup({ onClose }: { onClose: () => void }) {
  const { user_properties: properties, selected_property } = usePage<Shared>().props
  const [f, setF] = useState({
    property_id: selected_property ?? properties[0]?.id ?? '',
    arrival: todayIso(), departure: toIso(fromIso(todayIso()) + 2),
    name: '', contact_name: '', contact_email: '', contact_phone: '',
    channel: 'direct' as Channel, adults: 2, notes: '', locale: (getLocale() === 'en' ? 'en' : 'es') as 'es' | 'en',
  })
  const [free, setFree] = useState<Free[] | null>(null)
  const [rooms, setRooms] = useState<Record<string, Room>>({})
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [override, setOverride] = useState(false)
  const [busy, setBusy] = useState(false)
  const set = (k: keyof typeof f, v: string | number) => setF(s => ({ ...s, [k]: v }))

  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose])

  // Habitaciones libres para esas fechas (se vuelven a pedir al cambiar alojamiento, fechas o adultos).
  useEffect(() => {
    if (!f.property_id || f.departure <= f.arrival) { setFree(null); return }
    let live = true
    const q = new URLSearchParams({ property_id: f.property_id, arrival: f.arrival, departure: f.departure, adults: String(f.adults) })
    const timer = setTimeout(() => getJson<Free[]>(`/grupos/disponibles?${q}`).then(r => {
      if (!live) return
      setFree(r)
      setRooms(cur => Object.fromEntries(Object.entries(cur).filter(([id]) => r.some(u => u.id === id))))
    }).catch(() => live && setFree([])), 250)
    return () => { live = false; clearTimeout(timer) }
  }, [f.property_id, f.arrival, f.departure, f.adults])

  const chosen = (free ?? []).filter(u => rooms[u.id])
  const total = chosen.reduce((s, u) => s + parseFloat(u.total), 0)
  const nights = Math.max(0, fromIso(f.departure) - fromIso(f.arrival))
  const toggle = (u: Free) => setRooms(cur => {
    const next = { ...cur }
    if (next[u.id]) delete next[u.id]
    else next[u.id] = { adults: u.adults, guest_name: '' }
    return next
  })
  const all = () => setRooms(Object.fromEntries((free ?? []).map(u => [u.id, rooms[u.id] ?? { adults: u.adults, guest_name: '' }])))

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setBusy(true)
    router.post('/grupos', {
      ...f, override_restrictions: override,
      rooms: chosen.map(u => ({ unit_id: u.id, adults: rooms[u.id].adults, guest_name: rooms[u.id].guest_name })),
    }, { onError: setErrors, onFinish: () => setBusy(false) })
  }

  return (
    <div className="overlay center" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <form className="modal group-modal" role="dialog" aria-modal="true" aria-label={t('Nuevo grupo')} onSubmit={submit}>
        <header className="dr-head">
          <div><h2>{t('Nuevo grupo')}</h2><p className="muted">{t('Varias habitaciones con las mismas fechas y un contacto que paga. Se crean todas o ninguna.')}</p></div>
          <button type="button" className="btn ghost icon" aria-label={t('Cerrar')} onClick={onClose}>✕</button>
        </header>
        <div className="dr-body group-form">
          {properties.length > 1 && (
            <label><Req>{t('Alojamiento')}</Req>
              <select value={f.property_id} onChange={e => { set('property_id', e.target.value); setRooms({}) }}>
                {properties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select>
            </label>
          )}
          <label><Req>{t('Nombre del grupo')}</Req><input value={f.name} onChange={e => set('name', e.target.value)} placeholder={t('p. ej. Boda García-López')} autoFocus />{errors.name && <span className="err">{errors.name}</span>}</label>
          <div className="row gap wrap">
            <label className="grow"><Req>{t('Llegada')}</Req><input type="date" min={todayIso()} value={f.arrival} onChange={e => { const v = e.target.value; setF(s => ({ ...s, arrival: v, departure: s.departure <= v ? toIso(fromIso(v) + 1) : s.departure })) }} />{errors.arrival && <span className="err">{errors.arrival}</span>}</label>
            <label className="grow"><Req>{t('Salida')}</Req><input type="date" min={toIso(fromIso(f.arrival) + 1)} value={f.departure} onChange={e => set('departure', e.target.value)} /></label>
            <label><Req>{t('Adultos por habitación')}</Req><input type="number" min={1} max={8} value={f.adults} onChange={e => set('adults', Math.max(1, +e.target.value || 1))} /></label>
          </div>
          <div className="row gap wrap">
            <label className="grow"><Req>{t('Contacto que paga')}</Req><input value={f.contact_name} onChange={e => set('contact_name', e.target.value)} placeholder={t('Nombre o empresa')} />{errors.contact_name && <span className="err">{errors.contact_name}</span>}</label>
            <label className="grow">{t('Email')}<input type="email" value={f.contact_email} onChange={e => set('contact_email', e.target.value)} />{errors.contact_email && <span className="err">{errors.contact_email}</span>}</label>
            <label className="grow">{t('Teléfono')}<input type="tel" value={f.contact_phone} onChange={e => set('contact_phone', e.target.value)} /></label>
          </div>
          <div className="row gap wrap">
            <label className="grow"><Req>{t('Canal')}</Req>
              <select value={f.channel} onChange={e => set('channel', e.target.value)}>
                {Object.entries(CHANNELS).filter(([k]) => k !== 'web').map(([k, c]) => <option key={k} value={k}>{c.label}</option>)}
              </select>
            </label>
            <label className="grow">{t('Idioma de los emails')}
              <select value={f.locale} onChange={e => set('locale', e.target.value)}><option value="es">Español</option><option value="en">English</option></select>
            </label>
          </div>

          <div className="row between">
            <h3>{t('Habitaciones')} {chosen.length > 0 && <small className="muted">· {chosen.length}</small>}</h3>
            {free && free.length > 1 && <button type="button" className="btn ghost sm" onClick={all}>{t('Elegir todas')}</button>}
          </div>
          {errors.rooms && <p className="err">{errors.rooms}</p>}
          {free === null ? <p className="muted small">{t('Elige alojamiento y fechas.')}</p>
            : free.length === 0 ? <p className="muted small">{t('No hay unidades libres en esas fechas.')}</p> : (
              <table className="data compact group-rooms">
                <thead><tr><th /><th>{t('Unidad')}</th><th>{t('Adultos')}</th><th>{t('Huésped (rooming list, opcional)')}</th><th className="num">{t('Precio')}</th></tr></thead>
                <tbody>
                  {free.map(u => {
                    const room = rooms[u.id]
                    return (
                      <tr key={u.id} className={room ? 'on' : ''}>
                        <td><input type="checkbox" checked={!!room} onChange={() => toggle(u)} aria-label={t('Elegir :name', { name: u.name })} /></td>
                        <td><b>{u.name}</b><br /><small className="muted">{u.type} · {t(':n pax', { n: u.capacity })}</small></td>
                        <td>{room && <input type="number" min={1} max={u.capacity} value={room.adults} className="narrow" aria-label={t('Adultos en :name', { name: u.name })}
                          onChange={e => setRooms(c => ({ ...c, [u.id]: { ...c[u.id], adults: Math.min(u.capacity, Math.max(1, +e.target.value || 1)) } }))} />}</td>
                        <td>{room && <input value={room.guest_name} placeholder={t('Nombre del huésped')} aria-label={t('Huésped de :name', { name: u.name })}
                          onChange={e => setRooms(c => ({ ...c, [u.id]: { ...c[u.id], guest_name: e.target.value } }))} />}</td>
                        <td className="num">{eur(u.total)}</td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            )}
          <label>{t('Notas')}<textarea rows={2} value={f.notes} onChange={e => set('notes', e.target.value)} /></label>
          {errors.restrictions && (
            <div className="banner warn-banner">
              {errors.restrictions}
              <label className="check"><input type="checkbox" checked={override} onChange={e => setOverride(e.target.checked)} /> {t('Reservar igualmente')}</label>
            </div>
          )}
          {Object.entries(errors).filter(([k]) => k.startsWith('rooms.') || k === 'unit_id' || k === 'property_id').map(([k, v]) => <p key={k} className="err">{v}</p>)}
        </div>
        <footer className="dr-foot row between">
          <span className="muted">{chosen.length ? `${tn(chosen.length, ':n habitación', ':n habitaciones')} · ${tn(nights, ':n noche', ':n noches')} · ` : ''}<b>{chosen.length ? eur(total) : ''}</b></span>
          <span className="row gap">
            <button type="button" className="btn ghost" onClick={onClose}>{t('Cancelar')}</button>
            <button className="btn primary" disabled={busy || chosen.length < 2 || !f.name.trim() || !f.contact_name.trim()}>{busy ? t('Creando…') : t('Crear grupo')}</button>
          </span>
        </footer>
      </form>
    </div>
  )
}
