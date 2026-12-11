import { useForm } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { CHANNELS, customerDocument, eur, fmtDay, fromIso, getJson, toIso, todayIso, type Channel, type CustomerSummary, type PropertyRef, type Unit, type UnitType } from '../lib'
import { BOARDS } from './RatesSettings'
import { getLocale, t, tn } from '../i18n'
import Req from './Req'

export interface Prefill { unit_id?: string; arrival?: string }

interface PlanQuote {
  id: string | null; name: string; board: string; refundable: boolean; is_default: boolean
  total: string; nights: { date: string; price: string; season: string | null }[]; violations: string[]
}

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
    children: 0,
    channel: 'direct' as Channel,
    locale: (getLocale() === 'en' ? 'en' : 'es') as 'es' | 'en',
    notes: '',
    rate_plan_id: '' as string,
    override_restrictions: false,
    customer_id: '' as string,
  })
  const { data, setData, processing } = form
  const errors = form.errors as Record<string, string | undefined>

  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose])

  // Buscador de clientes: al escribir el titular se proponen fichas existentes (nombre, email o teléfono).
  type Found = CustomerSummary & { stays: number; preferences: string | null }
  const [found, setFound] = useState<Found[]>([])
  const [picked, setPicked] = useState<Found | null>(null)
  useEffect(() => {
    const q = data.holder_name.trim()
    if (picked || q.length < 2) { setFound([]); return }
    let live = true
    const timer = setTimeout(() => {
      getJson<Found[]>(`/clientes/buscar?${new URLSearchParams({ q })}`).then(r => live && setFound(r)).catch(() => live && setFound([]))
    }, 200)
    return () => { live = false; clearTimeout(timer) }
  }, [data.holder_name, picked])
  const pick = (c: Found) => {
    setPicked(c); setFound([])
    form.setData(d => ({ ...d, customer_id: c.id, holder_name: c.name, holder_email: c.email ?? d.holder_email, holder_phone: c.phone ?? d.holder_phone, locale: c.locale ?? d.locale }))
  }
  const typeName = (v: string) => {
    if (picked) { setPicked(null); form.setData(d => ({ ...d, holder_name: v, customer_id: '' })) } else setData('holder_name', v)
  }

  const unit = units.find(u => u.id === data.unit_id)
  const type = types.find(t => t.id === unit?.unit_type_id)
  const a = fromIso(data.arrival)
  const nights = Math.max(1, fromIso(data.departure) - a)
  // Presupuesto del servidor (temporadas, fin de semana, personas extra y planes).
  const [plans, setPlans] = useState<PlanQuote[] | null>(null)
  useEffect(() => {
    if (!data.unit_id) return
    const q = new URLSearchParams({ unit_id: data.unit_id, arrival: data.arrival, departure: data.departure, adults: String(data.adults), children: String(data.children), channel: data.channel })
    let live = true
    const timer = setTimeout(() => {
      getJson<{ plans: PlanQuote[] }>(`/presupuesto?${q}`).then(r => {
        if (!live) return
        setPlans(r.plans)
        if (!r.plans.some(p => p.id === data.rate_plan_id)) setData('rate_plan_id', r.plans.find(p => p.is_default)?.id ?? r.plans[0]?.id ?? '')
      }).catch(() => live && setPlans(null))
    }, 250)
    return () => { live = false; clearTimeout(timer) }
  }, [data.unit_id, data.arrival, data.departure, data.adults, data.children, data.channel]) // eslint-disable-line react-hooks/exhaustive-deps
  const chosen = plans?.find(p => p.id === (data.rate_plan_id || null)) ?? plans?.[0]
  const total = chosen ? +chosen.total : 0
  const violations = chosen?.violations ?? []

  // Solo las unidades libres en esas fechas (sin reservas que se solapen ni mantenimiento).
  const [free, setFree] = useState<string[] | null>(null)
  useEffect(() => {
    let live = true
    const timer = setTimeout(() => {
      getJson<{ free: string[] }>(`/unidades-libres?${new URLSearchParams({ arrival: data.arrival, departure: data.departure })}`)
        .then(r => {
          if (!live) return
          setFree(r.free)
          // Si la unidad elegida está ocupada, otra libre de la misma tipología (o la primera libre).
          setData(d => {
            if (r.free.includes(d.unit_id)) return d
            const cur = units.find(u => u.id === d.unit_id)
            const same = units.find(u => r.free.includes(u.id) && u.unit_type_id === cur?.unit_type_id && u.property_id === cur?.property_id)
            return { ...d, unit_id: same?.id ?? units.find(u => r.free.includes(u.id))?.id ?? '' }
          })
        })
        .catch(() => live && setFree(null))
    }, 150)
    return () => { live = false; clearTimeout(timer) }
  }, [data.arrival, data.departure]) // eslint-disable-line react-hooks/exhaustive-deps
  const shown = units.filter(u => (free ? free.includes(u.id) : !u.maintenance))

  // Salida como fecha: nunca antes del día siguiente a la llegada.
  const setDeparture = (v: string) => setData('departure', toIso(Math.max(a + 1, fromIso(v))))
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
              <label><Req>{t('Llegada')}</Req>
                <input type="date" value={data.arrival} min={todayIso()} onChange={e => e.target.value && setArrival(e.target.value)} />
                {errors.arrival && <span className="err">{errors.arrival}</span>}
              </label>
              <label><Req>{t('Salida')}</Req>
                <input type="date" value={data.departure} min={toIso(a + 1)} onChange={e => e.target.value && setDeparture(e.target.value)} />
                <small className="muted">{tn(nights, ':n noche', ':n noches')}</small>
                {errors.departure && <span className="err">{errors.departure}</span>}
              </label>
              <label className="span2"><Req>{free ? tn(shown.length, 'Unidad (:n libre en esas fechas)', 'Unidad (:n libres en esas fechas)') : t('Unidad')}</Req>
                {free && shown.length === 0
                  ? <span className="err">{t('No hay ninguna unidad libre en esas fechas. Prueba con otras.')}</span>
                  : <select value={data.unit_id} onChange={e => setData('unit_id', e.target.value)}>
                      {types.map(ty => {
                        const list = shown.filter(u => u.unit_type_id === ty.id && u.property_id === ty.property_id)
                        return list.length > 0 && (
                          <optgroup key={`${ty.property_id}:${ty.id}`} label={(many ? `${propName(ty.property_id)} · ` : '') + t(':name · :capacity pax', { name: ty.name, capacity: ty.capacity })}>
                            {list.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
                          </optgroup>
                        )
                      })}
                    </select>}
                {errors.unit_id && <span className="err">{errors.unit_id}</span>}
              </label>
              <div className="span2 holder-field">
                <label><Req>{t('Titular')}</Req>
                  <input value={data.holder_name} onChange={e => typeName(e.target.value)} placeholder={t('Nombre, email o teléfono de un cliente')} autoFocus autoComplete="off"
                    role="combobox" aria-expanded={found.length > 0} aria-controls="customer-results" />
                </label>
                {errors.holder_name && <span className="err">{errors.holder_name}</span>}
                {found.length > 0 && (
                  <ul className="customer-results" id="customer-results" role="listbox">
                    {found.map(c => (
                      <li key={c.id} role="option" aria-selected={false}>
                        <button type="button" onClick={() => pick(c)}>
                          <span><b>{c.name}</b>{c.vip && <span className="vip-tag">VIP</span>}{c.blocked && <span className="blocked-tag">{t('Lista negra')}</span>}</span>
                          <small className="muted">{[customerDocument(c), c.email, c.phone].filter(Boolean).join(' · ')}{c.stays ? ` · ${t(':n estancias', { n: c.stays })}` : ''}</small>
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
                {picked && (
                  <p className={`small customer-picked ${picked.blocked ? 'err' : 'muted'}`}>
                    {picked.blocked ? t('Cliente en la lista negra: :reason', { reason: picked.blocked_reason ?? '—' }) : t('Cliente existente: la reserva irá a su ficha.')}
                    {picked.preferences && <> · <b>{t('Preferencias')}:</b> {picked.preferences}</>}
                  </p>
                )}
              </div>
              <label>{t('Email')}
                <input type="email" value={data.holder_email} onChange={e => setData('holder_email', e.target.value)} />
                {errors.holder_email && <span className="err">{errors.holder_email}</span>}
              </label>
              <label>{t('Teléfono')}<input type="tel" value={data.holder_phone} onChange={e => setData('holder_phone', e.target.value)} /></label>
              <label>{t('Idioma de los emails')}
                <select value={data.locale} onChange={e => setData('locale', e.target.value as 'es' | 'en')}>
                  <option value="es">Español</option>
                  <option value="en">English</option>
                </select>
              </label>
              <label><Req>{t('Adultos')}</Req><input type="number" min={1} max={8} value={data.adults} onChange={e => setData('adults', Math.max(1, +e.target.value || 1))} /></label>
              <label>{t('Niños')}<input type="number" min={0} max={8} value={data.children} onChange={e => setData('children', Math.max(0, +e.target.value || 0))} /></label>
              <label><Req>{t('Canal')}</Req>
                <select value={data.channel} onChange={e => setData('channel', e.target.value as Channel)}>
                  {Object.entries(CHANNELS).filter(([k]) => k !== 'web').map(([k, c]) => <option key={k} value={k}>{c.label}</option>)}
                </select>
              </label>
              {plans && plans.length > 1 && (
                <fieldset className="span2 plans">
                  <legend>{t('Plan de tarifa')}</legend>
                  {plans.map(p => (
                    <label key={p.id ?? 'base'} className={`plan-opt ${(data.rate_plan_id || null) === p.id ? 'on' : ''}`}>
                      <input type="radio" name="rate_plan" checked={(data.rate_plan_id || null) === p.id} onChange={() => setData('rate_plan_id', p.id ?? '')} />
                      <span><b>{p.name}</b><small className="muted">{[BOARDS[p.board], p.refundable ? null : t('No reembolsable')].filter(Boolean).join(' · ')}</small></span>
                      <b>{eur(p.total)}</b>
                    </label>
                  ))}
                  {errors.rate_plan_id && <span className="err">{errors.rate_plan_id}</span>}
                </fieldset>
              )}
              <label className="span2">{t('Notas')}<textarea rows={2} value={data.notes} onChange={e => setData('notes', e.target.value)} /></label>
            </div>
            <div className="quote">
              <span>{fmtDay(a)} → {fmtDay(a + nights)}{type && data.adults > type.capacity ? t(' · máximo :capacity personas', { capacity: type.capacity }) : ''}</span>
              <b title={chosen?.nights.map(n => `${fmtDay(fromIso(n.date))}: ${eur(n.price)}${n.season ? ` (${n.season})` : ''}`).join('\n')}>{eur(total)}</b>
            </div>
            {(violations.length > 0 || errors.restrictions) && (
              <div className="quote bad restrictions">
                <span>{violations.join(' ') || errors.restrictions}</span>
                <label className="check"><input type="checkbox" checked={data.override_restrictions} onChange={e => setData('override_restrictions', e.target.checked)} /><span>{t('Reservar igualmente')}</span></label>
              </div>
            )}
          </div>
          <footer className="dr-foot">
            <button className="btn primary" disabled={processing || !data.unit_id}>{processing ? t('Guardando…') : t('Guardar reserva')}</button>
            <button type="button" className="btn ghost" onClick={onClose}>{t('Cancelar')}</button>
          </footer>
        </form>
      </aside>
    </div>
  )
}
