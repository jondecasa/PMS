import { router } from '@inertiajs/react'
import { useEffect, useMemo, useRef, useState } from 'react'
import Layout, { useUi } from '../components/Layout'
import { useCan } from '../components/useCan'
import {
  CHANNELS, HK_LABEL, dayOfMonth, eur, fmtRange, fromIso, isWeekend, monthShort, nightsOf, toIso, weekday,
  PROPERTY_TYPES, type PropertyRef, type Reservation, type Unit, type UnitType,
} from '../lib'
import { t, tn } from '../i18n'

interface Props {
  today: string
  days: number
  from: string
  properties: PropertyRef[]
  unit_types: UnitType[]
  units: Unit[]
  reservations: Reservation[]
}

export default function PlanningPage(props: Props) {
  const title = props.properties.length === 1 ? t('Planning · :name', { name: props.properties[0].name }) : t('Planning · todos los alojamientos')
  return (
    <Layout title={title} actions={<NewButton {...props} />}>
      <Planning {...props} />
    </Layout>
  )
}

function NewButton({ units, unit_types, today, properties }: Props) {
  const ui = useUi()
  const can = useCan()
  if (!can('reservations.manage')) return null
  return <button className="btn primary" onClick={() => ui.newReservation({ arrival: today }, units, unit_types, properties)}>{t('Nueva reserva')}</button>
}

const LW = 176
const RH = 46
const TH = 30
const PH = 34

type Row =
  | { kind: 'property'; id: string; label: string; y: number }
  | { kind: 'type'; id: string; label: string; y: number }
  | { kind: 'unit'; id: string; label: string; sub: string; y: number; hk: Unit['housekeeping_status']; mnt: string | null }

interface Drag {
  r: Reservation
  mode: 'move' | 'resize'
  x0: number
  y0: number
  start: number
  nights: number
  unitId: string
  moved: boolean
}

function Planning({ today: todayIso, days: span, from: fromIsoStr, properties, unit_types, units, reservations }: Props) {
  const ui = useUi()
  const canManage = useCan()('reservations.manage')
  const today = fromIso(todayIso)
  const from = fromIso(fromIsoStr)
  const [cw, setCw] = useState(52)
  const [drag, setDrag] = useState<Drag | null>(null)
  const [pending, setPending] = useState<Record<string, { start: number; nights: number; unitId: string }>>({})
  const [query, setQuery] = useState('')
  // Celda bajo el ratón: se iluminan la columna de su día y la fila de su unidad.
  const [hover, setHover] = useState<{ day: number; unitId: string } | null>(null)
  const bodyRef = useRef<HTMLDivElement>(null)
  const scrollRef = useRef<HTMLDivElement>(null)

  // Cuando llegan datos nuevos del servidor, se descartan los cambios optimistas.
  useEffect(() => setPending({}), [reservations])

  useEffect(() => {
    const el = scrollRef.current
    if (!el) return
    const ro = new ResizeObserver(() => setCw(Math.max(40, Math.floor((el.clientWidth - LW) / span))))
    ro.observe(el)
    return () => ro.disconnect()
  }, [span])

  const go = (params: { from?: number; days?: number }) =>
    router.get('/planning', { from: toIso(params.from ?? from), days: params.days ?? span }, { preserveState: true, preserveScroll: true, replace: true })

  const dayList = useMemo(() => Array.from({ length: span }, (_, i) => from + i), [from, span])

  const rows = useMemo(() => {
    const out: Row[] = []
    let y = 0
    for (const p of properties) {
      // En la vista conjunta, una banda por alojamiento.
      if (properties.length > 1) {
        out.push({ kind: 'property', id: p.id, label: `${p.name} · ${PROPERTY_TYPES[p.type] ?? p.type}`, y })
        y += PH
      }
      for (const ty of unit_types.filter(ty => ty.property_id === p.id)) {
        // Las tipologías son comunes a la cuenta: la fila es la de este alojamiento.
        out.push({ kind: 'type', id: `${p.id}:${ty.id}`, label: ty.name, y })
        y += TH
        for (const u of units.filter(u => u.unit_type_id === ty.id && u.property_id === p.id)) {
          out.push({
            kind: 'unit', id: u.id, label: u.name, sub: t(':capacity pax · :p1', { capacity: ty.capacity, p1: eur(u.base_rate) }), y, hk: u.housekeeping_status,
            mnt: u.maintenance ? (u.maintenance_reason || t('Sin motivo indicado')) : null,
          })
          y += RH
        }
      }
    }
    return { list: out, height: y }
  }, [properties, unit_types, units])
  const unitRows = rows.list.filter((r): r is Extract<Row, { kind: 'unit' }> => r.kind === 'unit')
  const unitProperty = useMemo(() => Object.fromEntries(units.map(u => [u.id, u.property_id])) as Record<string, string>, [units])

  const placed = (r: Reservation) => {
    const live = drag?.r.id === r.id ? drag : pending[r.id]
    return live ? { start: live.start, nights: live.nights, unitId: live.unitId } : { start: fromIso(r.arrival), nights: nightsOf(r), unitId: r.unit_id }
  }
  const clashWith = (id: string, unitId: string, start: number, nights: number) =>
    reservations.find(o => o.id !== id && ['confirmed', 'checked_in'].includes(o.status) && o.unit_id === unitId
      && fromIso(o.arrival) < start + nights && start < fromIso(o.departure))

  const occupancy = dayList.map(d => {
    const n = reservations.filter(r => r.status !== 'checked_out' && fromIso(r.arrival) <= d && d < fromIso(r.departure)).length
    return units.length ? Math.round((n / units.length) * 100) : 0
  })

  useEffect(() => {
    if (!drag) return
    const move = (e: PointerEvent) => {
      const dx = e.clientX - drag.x0
      const moved = drag.moved || Math.abs(dx) > 4 || Math.abs(e.clientY - drag.y0) > 4
      const dd = Math.round(dx / cw)
      if (drag.mode === 'resize') return setDrag({ ...drag, moved, nights: Math.max(1, nightsOf(drag.r) + dd) })
      const body = bodyRef.current!.getBoundingClientRect()
      const y = e.clientY - body.top
      // Solo unidades del mismo alojamiento: mover a otro no está permitido.
      const hit = unitRows.find(r => y >= r.y && y < r.y + RH && unitProperty[r.id] === drag.r.property_id)
      const inHouse = drag.r.status === 'checked_in'
      setDrag({ ...drag, moved, unitId: hit ? hit.id : drag.unitId, start: inHouse ? fromIso(drag.r.arrival) : fromIso(drag.r.arrival) + dd })
    }
    const up = () => {
      const d = drag
      setDrag(null)
      if (!d.moved) return ui.openReservation(d.r.id)
      const same = d.start === fromIso(d.r.arrival) && d.nights === nightsOf(d.r) && d.unitId === d.r.unit_id
      if (same) return
      // Se ve al instante; el servidor confirma o rechaza (y entonces vuelve a su sitio).
      setPending(p => ({ ...p, [d.r.id]: { start: d.start, nights: d.nights, unitId: d.unitId } }))
      router.patch(`/reservations/${d.r.id}/move`, { unit_id: d.unitId, arrival: toIso(d.start), departure: toIso(d.start + d.nights) }, {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => setPending(p => { const { [d.r.id]: _, ...rest } = p; return rest }),
      })
    }
    addEventListener('pointermove', move)
    addEventListener('pointerup', up, { once: true })
    return () => { removeEventListener('pointermove', move); removeEventListener('pointerup', up) }
  }, [drag, cw, unitRows, unitProperty, ui])

  const startDrag = (e: React.PointerEvent, r: Reservation, mode: Drag['mode']) => {
    if (e.button !== 0) return
    e.stopPropagation()
    e.preventDefault()
    // Sin permiso para mover, o reserva ya cerrada: solo se abre la ficha.
    if (r.status === 'checked_out' || !canManage) return ui.openReservation(r.id)
    setDrag({ r, mode, x0: e.clientX, y0: e.clientY, start: fromIso(r.arrival), nights: nightsOf(r), unitId: r.unit_id, moved: false })
  }

  const clickTrack = (e: React.MouseEvent<HTMLDivElement>, unitId: string) => {
    const start = from + Math.floor((e.clientX - e.currentTarget.getBoundingClientRect().left) / cw)
    if (start < today || !canManage) return
    if (units.find(u => u.id === unitId)?.maintenance) return // en mantenimiento: no admite reservas nuevas
    ui.newReservation({ unit_id: unitId, arrival: toIso(start) }, units, unit_types, properties)
  }

  const q = query.trim().toLowerCase()
  const match = (r: Reservation) => !q || r.holder_name.toLowerCase().includes(q) || r.code.toLowerCase().includes(q)
  const todayX = (today - from) * cw

  const trackHover = (e: React.MouseEvent<HTMLDivElement>) => {
    const box = bodyRef.current!.getBoundingClientRect()
    const x = e.clientX - box.left - LW, y = e.clientY - box.top
    const row = x >= 0 ? unitRows.find(r => y >= r.y && y < r.y + RH) : undefined
    const day = from + Math.floor(x / cw)
    if (!row || day >= from + span) return hover && setHover(null)
    if (hover?.day !== day || hover.unitId !== row.id) setHover({ day, unitId: row.id })
  }

  return (
    <section className="planning">
      <div className="toolbar">
        <div className="row gap">
          <button className="btn ghost" onClick={() => go({ from: today - 2 })}>{t('Hoy')}</button>
          <div className="seg" role="group" aria-label={t('Mover rango')}>
            <button className="btn ghost icon" aria-label={t('Semana anterior')} onClick={() => go({ from: from - 7 })}>‹</button>
            <button className="btn ghost icon" aria-label={t('Semana siguiente')} onClick={() => go({ from: from + 7 })}>›</button>
          </div>
          <strong className="range">{fmtRange(from, from + span - 1)}</strong>
        </div>
        <div className="row gap wrap">
          <input className="search" placeholder={t('Buscar huésped o localizador')} value={query} onChange={e => setQuery(e.target.value)} aria-label={t('Buscar reserva')} />
          <div className="seg" role="group" aria-label={t('Días visibles')}>
            {[14, 21, 30].map(n => (
              <button key={n} className={`btn ghost ${span === n ? 'on' : ''}`} onClick={() => go({ days: n })}>{n} {t('días')}</button>
            ))}
          </div>
        </div>
      </div>

      <div className="legend">
        {Object.entries(CHANNELS).map(([k, c]) => <span key={k}><i style={{ background: c.color }} />{c.label}</span>)}
        <span className="muted">{t('Arrastra para mover · tira del borde derecho para cambiar noches · clic en un hueco para reservar')}</span>
      </div>

      <div className="plan-scroll" ref={scrollRef}>
        <div className="plan" style={{ width: LW + span * cw }}>
          <div className="plan-head" style={{ gridTemplateColumns: `${LW}px repeat(${span}, ${cw}px)` }}>
            <div className="corner">{t('Unidad')}</div>
            {dayList.map(d => (
              <div key={d} className={`dh ${isWeekend(d) ? 'we' : ''} ${d === today ? 'today' : ''} ${hover?.day === d ? 'hover' : ''}`}>
                <small>{weekday(d)}</small>
                <b>{dayOfMonth(d)}</b>
                <small className="mo">{dayOfMonth(d) === 1 || d === from ? monthShort(d) : ' '}</small>
              </div>
            ))}
            <div className="corner occ-l">{t('Ocupación')}</div>
            {occupancy.map((o, i) => (
              <div key={i} className="occ" title={t(':o % ocupado', { o: o })}>
                <span style={{ height: `${o}%`, background: o >= 90 ? 'var(--hot)' : 'var(--brand-soft)' }} />
                <em>{o}</em>
              </div>
            ))}
          </div>

          <div className="plan-body" ref={bodyRef} style={{ height: rows.height }} onMouseMove={trackHover} onMouseLeave={() => setHover(null)}>
            {rows.list.map(r =>
              r.kind === 'property' ? (
                <div key={r.id} className="prow" style={{ top: r.y, height: PH }}><span className="lab">{r.label}</span></div>
              ) : r.kind === 'type' ? (
                <div key={r.id} className="trow" style={{ top: r.y, height: TH }}><span className="lab">{r.label}</span></div>
              ) : (
                <div key={r.id} className={`urow ${r.mnt ? 'mnt' : ''} ${hover?.unitId === r.id ? 'hover' : ''}`} style={{ top: r.y, height: RH }} title={r.mnt ? t('En mantenimiento: :mnt', { mnt: r.mnt }) : undefined}>
                  <div className="lab">
                    <span className={`dot ${r.hk}`} title={HK_LABEL[r.hk]} />
                    <span><b>{r.label}</b><small>{r.mnt ? t('En mantenimiento') : r.sub}</small></span>
                  </div>
                  <div className="track" style={{ left: LW, width: span * cw, backgroundSize: `${cw}px 100%` }} onClick={e => clickTrack(e, r.id)}>
                    {dayList.map((d, i) => (isWeekend(d) ? <span key={d} className="we-col" style={{ left: i * cw, width: cw }} /> : null))}
                  </div>
                </div>
              ),
            )}

            {hover && !drag && <div className="hover-col" style={{ left: LW + (hover.day - from) * cw, width: cw }} aria-hidden />}

            {todayX >= 0 && todayX <= span * cw && <div className="today-line" style={{ left: LW + todayX + cw / 2 }} />}

            {reservations.map(r => {
              const p = placed(r)
              const row = unitRows.find(u => u.id === p.unitId)
              if (!row) return null
              const left = LW + (p.start - from) * cw + cw / 2 + 2
              const w = p.nights * cw - 4
              const isDragging = drag?.r.id === r.id && drag.moved
              const clash = isDragging ? clashWith(r.id, p.unitId, p.start, p.nights) : undefined
              const ch = CHANNELS[r.channel]
              const status = r.status === 'checked_in' ? 'en-casa' : r.status === 'checked_out' ? 'salida' : r.status === 'pending' ? 'pendiente' : 'confirmada'
              return (
                <div
                  key={r.id}
                  className={`bar s-${status} ${isDragging ? 'dragging' : ''} ${clash ? 'clash' : ''} ${pending[r.id] ? 'saving' : ''} ${match(r) ? '' : 'dim'}`}
                  style={{ left, width: w, top: row.y + 6, height: RH - 12, ['--ch' as string]: ch.color }}
                  onPointerDown={e => startDrag(e, r, 'move')}
                  onKeyDown={e => { if (e.key === 'Enter') ui.openReservation(r.id) }}
                  tabIndex={0}
                  role="button"
                  aria-label={`${r.holder_name}, ${fmtRange(fromIso(r.arrival), fromIso(r.departure))}, ${ch.label}`}
                  title={`${r.holder_name} · ${tn(p.nights, ':n noche', ':n noches')} · ${ch.label}`}
                >
                  <span className="bar-name">{r.holder_name}</span>
                  {w > 120 && <span className="bar-meta">{t(':n pax', { n: r.adults + r.children })} · {r.online_checkin_at && r.status === 'confirmed' ? 'pre-check-in' : r.code}</span>}
                  {r.status !== 'checked_out' && <span className="grip" onPointerDown={e => startDrag(e, r, 'resize')} aria-hidden />}
                </div>
              )
            })}
          </div>
        </div>
      </div>
    </section>
  )
}
