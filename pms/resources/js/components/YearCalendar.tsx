import { useEffect, useState, type CSSProperties, type ReactNode } from 'react'
import { dayOfMonth, fmtDay, fromIso, toIso, weekday } from '../lib'
import { getLocale } from '../i18n'

/** Lunes de referencia para las iniciales de los días. */
const MONDAY = fromIso('2024-01-01')
const MONTHS = Array.from({ length: 12 }, (_, i) => i)
const monthName = (year: number, month: number) => {
  const name = new Date(Date.UTC(year, month, 1)).toLocaleDateString(getLocale(), { month: 'long', timeZone: 'UTC' })
  return name.charAt(0).toUpperCase() + name.slice(1)
}

export interface DayLook { className?: string; style?: CSSProperties; label?: string; content?: ReactNode }

/**
 * Calendario de un año, mes a mes, en el que se eligen días arrastrando
 * (o con Intro sobre un día). `look` decide cómo se ve cada día; `onRange`
 * recibe el periodo elegido (de `from` a `to`, ambos incluidos).
 */
export default function YearCalendar({ year, today, look, onRange, selected, disabled }: {
  year: number
  today: string
  look: (iso: string) => DayLook
  onRange: (from: string, to: string) => void
  /** Periodo que se queda marcado (por ejemplo, mientras se rellena un formulario). */
  selected?: { from: string; to: string } | null
  disabled?: boolean
}) {
  const todayN = fromIso(today)
  const [drag, setDrag] = useState<{ a: number; b: number } | null>(null)
  const done = (r: { a: number; b: number }) => {
    setDrag(null)
    onRange(toIso(Math.min(r.a, r.b)), toIso(Math.max(r.a, r.b)))
  }

  // Soltar en cualquier parte de la página termina el trazo.
  useEffect(() => {
    if (!drag) return
    const up = () => done(drag)
    window.addEventListener('pointerup', up)
    return () => window.removeEventListener('pointerup', up)
  }, [drag]) // eslint-disable-line react-hooks/exhaustive-deps

  const lo = drag ? Math.min(drag.a, drag.b) : selected ? fromIso(selected.from) : 0
  const hi = drag ? Math.max(drag.a, drag.b) : selected ? fromIso(selected.to) : -1

  return (
    <div className="year-cal">
      {MONTHS.map(mi => {
        const first = fromIso(`${year}-${String(mi + 1).padStart(2, '0')}-01`)
        const last = fromIso(mi === 11 ? `${year + 1}-01-01` : `${year}-${String(mi + 2).padStart(2, '0')}-01`) - 1
        const offset = (new Date(first * 86400000).getUTCDay() + 6) % 7
        const cells = Array.from({ length: last - first + 1 }, (_, i) => first + i)
        return (
          <div key={mi} className="month">
            <b>{monthName(year, mi)}</b>
            <div className="mgrid">
              {[0, 1, 2, 3, 4, 5, 6].map(i => <small key={i} className="wd">{weekday(MONDAY + i).slice(0, 2)}</small>)}
              {Array.from({ length: offset }, (_, i) => <span key={`e${i}`} />)}
              {cells.map(n => {
                const iso = toIso(n)
                const l = look(iso)
                const label = [fmtDay(n), l.label].filter(Boolean).join(' · ')
                return (
                  <button key={n} type="button" title={label} aria-label={label} style={l.style}
                    className={`day ${l.className ?? ''} ${n >= lo && n <= hi ? 'sel' : ''} ${n === todayN ? 'today' : ''} ${n < todayN ? 'past' : ''}`}
                    onPointerDown={e => { if (disabled) return; e.preventDefault(); (e.target as HTMLElement).releasePointerCapture?.(e.pointerId); setDrag({ a: n, b: n }) }}
                    onPointerEnter={() => drag && setDrag({ ...drag, b: n })}
                    onKeyDown={e => { if ((e.key === 'Enter' || e.key === ' ') && !disabled) { e.preventDefault(); done({ a: n, b: n }) } }}>
                    {dayOfMonth(n)}{l.content}
                  </button>
                )
              })}
            </div>
          </div>
        )
      })}
    </div>
  )
}
