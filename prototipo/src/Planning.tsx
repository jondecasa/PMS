import { useEffect, useMemo, useRef, useState } from 'react'
import {
  CHANNELS, UNITS, UNIT_TYPES, dayOfMonth, eur, fmtRange, isWeekend, monthShort, nightlyRate, overlaps, todayNum, weekday,
  type Reservation,
} from './data'
import { useStore } from './store'
import { useUi } from './App'

const LW = 176 // ancho de la columna de unidades
const RH = 46 // alto de fila de unidad
const TH = 30 // alto de fila de tipología

type Row = { kind: 'type'; id: string; label: string; y: number } | { kind: 'unit'; id: string; label: string; sub: string; y: number; clean: string }

interface Drag {
  id: string
  mode: 'move' | 'resize'
  x0: number
  y0: number
  orig: Reservation
  start: number
  nights: number
  unitId: string
  moved: boolean
}

export default function Planning() {
  const { reservations, toast, undoable } = useStore()
  const ui = useUi()
  const today = todayNum()
  const [from, setFrom] = useState(today - 2)
  const [span, setSpan] = useState(21)
  const [cw, setCw] = useState(52)
  const [drag, setDrag] = useState<Drag | null>(null)
  const [query, setQuery] = useState('')
  const bodyRef = useRef<HTMLDivElement>(null)
  const scrollRef = useRef<HTMLDivElement>(null)

  // Ajusta el ancho de celda al hueco disponible (mínimo 40 px, luego scroll).
  useEffect(() => {
    const el = scrollRef.current
    if (!el) return
    const ro = new ResizeObserver(() => setCw(Math.max(40, Math.floor((el.clientWidth - LW) / span))))
    ro.observe(el)
    return () => ro.disconnect()
  }, [span])

  const days = useMemo(() => Array.from({ length: span }, (_, i) => from + i), [from, span])

  const rows = useMemo(() => {
    const out: Row[] = []
    let y = 0
    for (const t of UNIT_TYPES) {
      out.push({ kind: 'type', id: t.id, label: t.name, y })
      y += TH
      for (const u of UNITS.filter(u => u.typeId === t.id)) {
        out.push({ kind: 'unit', id: u.id, label: u.name, sub: `${t.capacity} pax · ${eur(t.rate)}`, y, clean: u.clean })
        y += RH
      }
    }
    return { list: out, height: y }
  }, [])

  const unitRow = (id: string) => rows.list.find(r => r.kind === 'unit' && r.id === id)!

  const visible = reservations.filter(r => r.status !== 'cancelada' && r.start < from + span && r.start + r.nights > from)
  const q = query.trim().toLowerCase()
  const match = (r: Reservation) => !q || r.holder.toLowerCase().includes(q) || r.code.toLowerCase().includes(q)

  const occupancy = days.map(d => {
    const n = reservations.filter(r => r.status !== 'cancelada' && r.start <= d && d < r.start + r.nights).length
    return Math.round((n / UNITS.length) * 100)
  })

  // ---------- arrastrar ----------
  useEffect(() => {
    if (!drag) return
    const move = (e: PointerEvent) => {
      const dx = e.clientX - drag.x0
      const dy = e.clientY - drag.y0
      const moved = drag.moved || Math.abs(dx) > 4 || Math.abs(dy) > 4
      const dd = Math.round(dx / cw)
      if (drag.mode === 'resize') {
        setDrag({ ...drag, moved, nights: Math.max(1, drag.orig.nights + dd) })
        return
      }
      const locked = drag.orig.status === 'en-casa'
      let unitId = drag.unitId
      const body = bodyRef.current!.getBoundingClientRect()
      const y = e.clientY - body.top
      const units = rows.list.filter(r => r.kind === 'unit')
      const hit = units.find(r => y >= r.y && y < r.y + RH) ?? (y < 0 ? units[0] : y > rows.height ? units[units.length - 1] : undefined)
      if (hit) unitId = hit.id
      setDrag({ ...drag, moved, unitId, start: locked ? drag.orig.start : drag.orig.start + dd })
    }
    const up = () => {
      const d = drag
      setDrag(null)
      if (!d.moved) return ui.openReservation(d.id)
      const { orig } = d
      if (d.start === orig.start && d.unitId === orig.unitId && d.nights === orig.nights) return
      const clash = overlaps({ id: orig.id, unitId: d.unitId, start: d.start, nights: d.nights }, reservations)
      if (clash) return toast(`No cabe: choca con ${clash.holder} (${fmtRange(clash.start, clash.start + clash.nights)})`, 'error')
      const total = nightlyRate(d.unitId, d.start, d.nights)
      const unit = UNITS.find(u => u.id === d.unitId)!
      const what = d.mode === 'resize'
        ? `${orig.holder}: ${d.nights} noches · ${eur(total)}`
        : d.unitId !== orig.unitId && d.start === orig.start
          ? `${orig.holder} cambia a ${unit.name}`
          : `${orig.holder}: ${fmtRange(d.start, d.start + d.nights)} en ${unit.name}`
      const otaNote = orig.channel !== 'directo' && d.start !== orig.start ? ' · cambio de fechas enviado a ' + CHANNELS[orig.channel].label : ''
      undoable(what + otaNote, { type: 'patch', id: orig.id, patch: { unitId: d.unitId, start: d.start, nights: d.nights, total } }, orig)
    }
    addEventListener('pointermove', move)
    addEventListener('pointerup', up, { once: true })
    return () => { removeEventListener('pointermove', move); removeEventListener('pointerup', up) }
  }, [drag, cw, rows, reservations, toast, undoable, ui])

  const startDrag = (e: React.PointerEvent, r: Reservation, mode: Drag['mode']) => {
    if (e.button !== 0) return
    e.stopPropagation()
    e.preventDefault()
    if (r.status === 'salida') return ui.openReservation(r.id)
    setDrag({ id: r.id, mode, x0: e.clientX, y0: e.clientY, orig: r, start: r.start, nights: r.nights, unitId: r.unitId, moved: false })
  }

  const clickTrack = (e: React.MouseEvent<HTMLDivElement>, unitId: string) => {
    const x = e.clientX - e.currentTarget.getBoundingClientRect().left
    const start = from + Math.floor(x / cw)
    if (start < today) return toast('No se pueden crear reservas en días pasados', 'info')
    ui.newReservation({ unitId, start })
  }

  const width = LW + span * cw
  const todayX = (today - from) * cw

  return (
    <section className="planning">
      <div className="toolbar">
        <div className="row gap">
          <button className="btn ghost" onClick={() => setFrom(today - 2)}>Hoy</button>
          <div className="seg" role="group" aria-label="Mover rango">
            <button className="btn ghost icon" aria-label="Semana anterior" onClick={() => setFrom(f => f - 7)}>‹</button>
            <button className="btn ghost icon" aria-label="Semana siguiente" onClick={() => setFrom(f => f + 7)}>›</button>
          </div>
          <strong className="range">{fmtRange(from, from + span - 1)}</strong>
        </div>
        <div className="row gap wrap">
          <input className="search" placeholder="Buscar huésped o localizador" value={query} onChange={e => setQuery(e.target.value)} aria-label="Buscar reserva" />
          <div className="seg" role="group" aria-label="Días visibles">
            {[14, 21, 30].map(n => (
              <button key={n} className={`btn ghost ${span === n ? 'on' : ''}`} onClick={() => setSpan(n)}>{n} días</button>
            ))}
          </div>
        </div>
      </div>

      <div className="legend">
        {Object.entries(CHANNELS).map(([k, c]) => (
          <span key={k}><i style={{ background: c.color }} />{c.label}</span>
        ))}
        <span className="muted">Arrastra para mover · tira del borde derecho para cambiar noches · clic en un hueco para reservar</span>
      </div>

      <div className="plan-scroll" ref={scrollRef}>
        <div className="plan" style={{ width }}>
          <div className="plan-head" style={{ gridTemplateColumns: `${LW}px repeat(${span}, ${cw}px)` }}>
            <div className="corner">Unidad</div>
            {days.map(d => (
              <div key={d} className={`dh ${isWeekend(d) ? 'we' : ''} ${d === today ? 'today' : ''}`}>
                <small>{weekday(d)}</small>
                <b>{dayOfMonth(d)}</b>
                <small className="mo">{dayOfMonth(d) === 1 || d === from ? monthShort(d) : ' '}</small>
              </div>
            ))}
            <div className="corner occ-l">Ocupación</div>
            {occupancy.map((o, i) => (
              <div key={i} className="occ" title={`${o} % ocupado`}>
                <span style={{ height: `${o}%`, background: o >= 90 ? 'var(--hot)' : 'var(--brand-soft)' }} />
                <em>{o}</em>
              </div>
            ))}
          </div>

          <div className="plan-body" ref={bodyRef} style={{ height: rows.height }}>
            {rows.list.map(r =>
              r.kind === 'type' ? (
                <div key={r.id} className="trow" style={{ top: r.y, height: TH }}>
                  <span className="lab">{r.label}</span>
                </div>
              ) : (
                <div key={r.id} className="urow" style={{ top: r.y, height: RH }}>
                  <div className="lab">
                    <span className={`dot ${r.clean}`} title={r.clean === 'limpia' ? 'Limpia' : r.clean === 'sucia' ? 'Pendiente de limpiar' : 'Pendiente de revisar'} />
                    <span>
                      <b>{r.label}</b>
                      <small>{r.sub}</small>
                    </span>
                  </div>
                  <div
                    className="track"
                    style={{ left: LW, width: span * cw, backgroundSize: `${cw}px 100%` }}
                    onClick={e => clickTrack(e, r.id)}
                  >
                    {days.map((d, i) => (isWeekend(d) ? <span key={d} className="we-col" style={{ left: i * cw, width: cw }} /> : null))}
                  </div>
                </div>
              ),
            )}

            {todayX >= 0 && todayX <= span * cw && <div className="today-line" style={{ left: LW + todayX + cw / 2 }} />}

            {visible.map(r => {
              const live = drag?.id === r.id ? drag : null
              const start = live ? live.start : r.start
              const nights = live ? live.nights : r.nights
              const unitId = live ? live.unitId : r.unitId
              const row = unitRow(unitId)
              const left = LW + (start - from) * cw + cw / 2 + 2
              const w = nights * cw - 4
              const clash = live?.moved ? overlaps({ id: r.id, unitId, start, nights }, reservations) : undefined
              const ch = CHANNELS[r.channel]
              return (
                <div
                  key={r.id}
                  className={`bar s-${r.status} ${live?.moved ? 'dragging' : ''} ${clash ? 'clash' : ''} ${match(r) ? '' : 'dim'}`}
                  style={{ left, width: w, top: row.y + 6, height: RH - 12, ['--ch' as string]: ch.color }}
                  onPointerDown={e => startDrag(e, r, 'move')}
                  onKeyDown={e => { if (e.key === 'Enter') ui.openReservation(r.id) }}
                  tabIndex={0}
                  role="button"
                  aria-label={`${r.holder}, ${fmtRange(r.start, r.start + r.nights)}, ${ch.label}`}
                  title={`${r.holder} · ${r.nights} noches · ${ch.label}`}
                >
                  <span className="bar-name">{r.holder}</span>
                  {w > 120 && <span className="bar-meta">{r.adults + r.children} pax{r.onlineCheckin ? ' · pre-check-in' : ''}</span>}
                  {r.status !== 'salida' && <span className="grip" onPointerDown={e => startDrag(e, r, 'resize')} aria-hidden />}
                </div>
              )
            })}
          </div>
        </div>
      </div>
    </section>
  )
}
