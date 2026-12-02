import { CHANNELS, STATUS_LABEL, UNITS, eur, todayNum, unitById, type Reservation } from './data'
import { useStore } from './store'
import { useUi } from './App'

export default function Today() {
  const { reservations } = useStore()
  const ui = useUi()
  const t = todayNum()
  const live = reservations.filter(r => r.status !== 'cancelada')
  const arrivals = live.filter(r => r.start === t && r.status === 'confirmada')
  const arrivedToday = live.filter(r => r.start === t && r.status === 'en-casa')
  const departures = live.filter(r => r.start + r.nights === t && r.status === 'en-casa')
  const departedToday = live.filter(r => r.start + r.nights === t && r.status === 'salida')
  const inHouse = live.filter(r => r.status === 'en-casa' && r.start + r.nights > t)
  const occupied = live.filter(r => r.start <= t && t < r.start + r.nights).length
  const sesPending = live.filter(r => r.status === 'en-casa' && r.ses !== 'enviado').length
  const due = (r: Reservation) => r.total + r.charges.reduce((s, c) => s + c.amount, 0) - r.paid
  const pendingMoney = live.filter(r => r.status === 'en-casa').reduce((s, r) => s + Math.max(0, due(r)), 0)
  const dirty = UNITS.filter(u => u.clean !== 'limpia' || departedToday.some(r => r.unitId === u.id))

  const kpis = [
    { label: 'Ocupación esta noche', value: `${Math.round((occupied / UNITS.length) * 100)} %`, sub: `${occupied} de ${UNITS.length} unidades` },
    { label: 'Llegadas', value: `${arrivals.length}`, sub: `${arrivedToday.length} ya en casa` },
    { label: 'Salidas', value: `${departures.length}`, sub: `${departedToday.length} hechas` },
    { label: 'Partes SES pendientes', value: `${sesPending}`, sub: sesPending ? 'Plazo de 24 h' : 'Todo enviado', warn: sesPending > 0 },
    { label: 'Pendiente de cobro', value: eur(pendingMoney), sub: 'Huéspedes en casa' },
  ]

  return (
    <section className="today">
      <div className="kpis">
        {kpis.map(k => (
          <div key={k.label} className={`kpi ${k.warn ? 'warn' : ''}`}>
            <small>{k.label}</small>
            <b>{k.value}</b>
            <span>{k.sub}</span>
          </div>
        ))}
      </div>

      <div className="cols">
        <List title="Llegadas de hoy" empty="No quedan llegadas pendientes" items={arrivals} action="Check-in" onAction={r => ui.startCheckin(r.id)} />
        <List title="Salidas de hoy" empty="No quedan salidas pendientes" items={departures} action="Ver folio" onAction={r => ui.openReservation(r.id)} money={due} />
        <List title="En casa" empty="Nadie alojado" items={inHouse} />
      </div>

      <div className="hk">
        <h2>Limpieza</h2>
        <div className="hk-grid">
          {UNITS.map(u => {
            const st = departedToday.some(r => r.unitId === u.id) ? 'sucia' : u.clean
            return (
              <div key={u.id} className={`hk-tile ${st}`}>
                <b>{u.name}</b>
                <small>{st === 'limpia' ? 'Limpia' : st === 'sucia' ? 'Por limpiar' : 'Por revisar'}</small>
              </div>
            )
          })}
        </div>
        <p className="muted small">{dirty.length} unidades necesitan atención. En el producto, el personal de limpieza las marca desde el móvil.</p>
      </div>
    </section>
  )

  function List({ title, items, empty, action, onAction, money }: {
    title: string; items: Reservation[]; empty: string; action?: string; onAction?: (r: Reservation) => void; money?: (r: Reservation) => number
  }) {
    return (
      <div className="list">
        <h2>{title} <span className="count">{items.length}</span></h2>
        {items.length === 0 && <p className="muted empty">{empty}</p>}
        <ul>
          {items.map(r => (
            <li key={r.id}>
              <button className="li-main" onClick={() => ui.openReservation(r.id)}>
                <i style={{ background: CHANNELS[r.channel].color }} aria-hidden />
                <span>
                  <b>{r.holder}</b>
                  <small>
                    {unitById(r.unitId).name} · {r.nights} n · {r.adults + r.children} pax
                    {r.onlineCheckin && r.status === 'confirmada' ? ' · pre-check-in hecho' : ''}
                    {r.status !== 'confirmada' ? ` · ${STATUS_LABEL[r.status]}` : ''}
                    {money && money(r) > 0 ? ` · debe ${eur(money(r))}` : ''}
                  </small>
                </span>
              </button>
              {action && onAction && <button className="btn sm primary" onClick={() => onAction(r)}>{action}</button>}
            </li>
          ))}
        </ul>
      </div>
    )
  }
}
