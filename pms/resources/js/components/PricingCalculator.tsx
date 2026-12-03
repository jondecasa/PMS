import { useEffect, useMemo, useRef, useState } from 'react'
import { eur } from '../lib'
import { t } from '../i18n'

export interface PriceListData {
  version: string
  name: string
  base_fee: string
  floor_per_unit: string
  tiers: { up_to: number | null; price: string }[]
  annual_discount: string
  vat_rate: string
}

/**
 * Mismo cálculo que App\Modules\Billing\PriceList (fijo + tramos graduados).
 * Solo para simular en pantalla: lo que se cobra lo calcula el servidor.
 */
export function quote(pl: PriceListData, units: number) {
  let variable = 0
  let from = 1
  const lines: { from: number; to: number; units: number; price: number; subtotal: number }[] = []
  for (const t of pl.tiers) {
    if (from > units) break
    const to = t.up_to === null ? units : Math.min(t.up_to, units)
    const n = to - from + 1
    const price = parseFloat(t.price)
    lines.push({ from, to, units: n, price, subtotal: Math.round(n * price * 100) / 100 })
    variable += n * price
    from = to + 1
  }
  const monthly = Math.round((parseFloat(pl.base_fee) + variable) * 100) / 100
  return { lines, variable: Math.round(variable * 100) / 100, monthly, perUnit: units > 0 ? monthly / units : null }
}

const MAX = 200

/**
 * Agrupa para mostrar: las líneas de una sola unidad seguidas (escalado
 * habitación a habitación) se ven como un tramo "1–30, de 10 € a 7,05 €".
 */
export function groupLines(lines: { from: number; to: number; units: number; price: number; subtotal: number }[]) {
  const out: { from: number; to: number; units: number; priceFrom: number; priceTo: number; subtotal: number }[] = []
  for (const l of lines) {
    const prev = out[out.length - 1]
    if (prev && l.units === 1 && prev.to === l.from - 1 && prev.units === prev.to - prev.from + 1 && lines.find(x => x.from === prev.from)?.units === 1) {
      Object.assign(prev, { to: l.to, units: prev.units + 1, priceTo: l.price, subtotal: Math.round((prev.subtotal + l.subtotal) * 100) / 100 })
    } else {
      out.push({ from: l.from, to: l.to, units: l.units, priceFrom: l.price, priceTo: l.price, subtotal: l.subtotal })
    }
  }
  return out
}

export function lineLabel(g: ReturnType<typeof groupLines>[number]) {
  const range = g.from === g.to ? t('Unidad :from', { from: g.from }) : t('Unidades :from–:to', { from: g.from, to: g.to })
  return g.priceFrom === g.priceTo
    ? `${range} · ${g.units} × ${eur(g.priceFrom)}`
    : t(':range · escalado de :from a :to', { range, from: eur(g.priceFrom), to: eur(g.priceTo) })
}

export default function PricingCalculator({ pl, initial = 20, current }: { pl: PriceListData; initial?: number; current?: number }) {
  const [units, setUnits] = useState(initial)
  const q = quote(pl, units)
  const annual = q.monthly * 12 * (1 - parseFloat(pl.annual_discount))
  const floor = parseFloat(pl.floor_per_unit)

  return (
    <div className="calc">
      <div className="calc-input">
        <label>{t('Habitaciones o unidades')}
          <input type="number" min={1} max={2000} value={units} onChange={e => setUnits(Math.max(1, Math.min(2000, +e.target.value || 1)))} />
        </label>
        <input type="range" min={1} max={MAX} value={Math.min(units, MAX)} onChange={e => setUnits(+e.target.value)} aria-label={t('Unidades')} />
      </div>

      <div className="calc-result">
        <div><small>{t('Al mes')}</small><b>{eur(q.monthly)}</b><span>{t('+ IVA')}</span></div>
        <div><small>{t('Por unidad')}</small><b>{q.perUnit !== null ? eur(Math.round(q.perUnit * 100) / 100) : '—'}</b><span>{t('de media al mes')}</span></div>
        <div><small>{t('Pago anual')}</small><b>{eur(Math.round(annual * 100) / 100)}</b><span>−{Math.round(parseFloat(pl.annual_discount) * 100)} % · {eur(Math.round(annual / 12 * 100) / 100)}{t('/mes')}</span></div>
      </div>

      <table className="folio calc-lines">
        <tbody>
          <tr><td>{t('Cuota fija')}</td><td className="num">{eur(pl.base_fee)}</td></tr>
          {groupLines(q.lines).map(l => (
            <tr key={l.from}>
              <td>{lineLabel(l)}</td>
              <td className="num">{eur(l.subtotal)}</td>
            </tr>
          ))}
          <tr className="tot"><td>{t('Total mensual (sin IVA)')}</td><td className="num">{eur(q.monthly)}</td></tr>
        </tbody>
      </table>

      <PerUnitChart pl={pl} units={units} current={current} floor={floor} />
    </div>
  )
}

/** Precio medio por unidad según el tamaño: baja con el volumen y nunca cruza el suelo. */
function PerUnitChart({ pl, units, current, floor }: { pl: PriceListData; units: number; current?: number; floor: number }) {
  const ref = useRef<HTMLDivElement>(null)
  const [w, setW] = useState(600)
  useEffect(() => {
    const el = ref.current
    if (!el) return
    const ro = new ResizeObserver(() => setW(el.clientWidth))
    ro.observe(el)
    return () => ro.disconnect()
  }, [])

  const H = 220
  const pad = { l: 44, r: 12, t: 14, b: 30 }
  const pts = useMemo(() => Array.from({ length: MAX }, (_, i) => ({ n: i + 1, v: quote(pl, i + 1).perUnit! })), [pl])
  const yMax = Math.ceil(Math.min(pts[2].v, 30) / 5) * 5 // recorta los primeros puntos (el fijo pesa mucho con 1-2 unidades)
  const x = (n: number) => pad.l + ((n - 1) / (MAX - 1)) * (w - pad.l - pad.r)
  const y = (v: number) => pad.t + (1 - Math.min(v, yMax) / yMax) * (H - pad.t - pad.b)
  const path = pts.map((p, i) => `${i ? 'L' : 'M'}${x(p.n).toFixed(1)},${y(p.v).toFixed(1)}`).join('')
  const sel = Math.min(units, MAX)
  const selV = quote(pl, sel).perUnit!
  const ticksY = Array.from({ length: yMax / 5 + 1 }, (_, i) => i * 5)
  const ticksX = w < 420 ? [1, 100, 200] : [1, 25, 50, 100, 150, 200]

  return (
    <figure className="calc-chart" ref={ref}>
      <svg width={w} height={H} role="img" aria-label={t('Precio medio por unidad: :price con :n unidades; nunca baja de :floor', { price: eur(selV), n: sel, floor: eur(floor) })}>
        {ticksY.map(t => (
          <g key={t}>
            <line x1={pad.l} x2={w - pad.r} y1={y(t)} y2={y(t)} className="grid" />
            <text x={pad.l - 6} y={y(t) + 4} textAnchor="end" className="tick">{t} €</text>
          </g>
        ))}
        {ticksX.map(t => <text key={t} x={x(t)} y={H - 8} textAnchor="middle" className="tick">{t}</text>)}
        <line x1={pad.l} x2={w - pad.r} y1={y(floor)} y2={y(floor)} className="floor" />
        {/* Debajo de la línea: la curva se acerca por arriba y taparía la etiqueta. */}
        <text x={w - pad.r} y={y(floor) + 15} textAnchor="end" className="floor-label">{t('suelo')} {floor} {t('€/unidad')}</text>
        <path d={path} className="curve" />
        {current && current <= MAX && <circle cx={x(current)} cy={y(quote(pl, current).perUnit!)} r={5} className="dot-current" />}
        <line x1={x(sel)} x2={x(sel)} y1={pad.t} y2={H - pad.b} className="sel-line" />
        <circle cx={x(sel)} cy={y(selV)} r={6} className="dot-sel" />
      </svg>
      <figcaption className="muted small">
        {t('Precio medio por unidad al mes (fijo incluido) según el número de unidades.')}{current ? t(' El punto pequeño es tu tamaño actual.') : ''}
      </figcaption>
    </figure>
  )
}
