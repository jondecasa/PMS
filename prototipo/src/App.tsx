import { createContext, useContext, useEffect, useState } from 'react'
import { PROPERTY, fmtDay, todayNum } from './data'
import { useStore } from './store'
import Planning from './Planning'
import Today from './Today'
import ReservationDrawer, { type NewPrefill } from './ReservationDrawer'
import CheckinWizard from './CheckinWizard'
import GuestPortal from './GuestPortal'

type View = 'hoy' | 'planning' | 'checkin-online'
const VIEWS: { id: View; label: string; hint: string }[] = [
  { id: 'hoy', label: 'Hoy', hint: 'Llegadas, salidas y tareas' },
  { id: 'planning', label: 'Planning', hint: 'Calendario de ocupación' },
  { id: 'checkin-online', label: 'Check-in online', hint: 'Lo que ve el huésped' },
]

interface Ui {
  openReservation: (id: string) => void
  newReservation: (p: NewPrefill) => void
  startCheckin: (id: string) => void
}
const UiCtx = createContext<Ui | null>(null)
export const useUi = () => useContext(UiCtx)!

const readHash = (): View => {
  const h = location.hash.slice(1) as View
  return VIEWS.some(v => v.id === h) ? h : 'planning'
}

export default function App() {
  const [view, setView] = useState<View>(readHash)
  const [drawer, setDrawer] = useState<{ id?: string; prefill?: NewPrefill } | null>(null)
  const [checkin, setCheckin] = useState<string | null>(null)
  const [confirmReset, setConfirmReset] = useState(false)
  const { dispatch, toast } = useStore()

  useEffect(() => {
    const on = () => setView(readHash())
    addEventListener('hashchange', on)
    return () => removeEventListener('hashchange', on)
  }, [])

  const ui: Ui = {
    openReservation: id => setDrawer({ id }),
    newReservation: prefill => setDrawer({ prefill }),
    startCheckin: id => { setDrawer(null); setCheckin(id) },
  }

  return (
    <UiCtx.Provider value={ui}>
      <div className="shell">
        <aside className="side">
          <div className="brand">
            <span className="logo" aria-hidden>
              <svg viewBox="0 0 32 32"><rect width="32" height="32" rx="9" fill="currentColor" /><path d="M8 22V12l8-5 8 5v10h-5v-6h-6v6z" fill="#fff" /></svg>
            </span>
            <div>
              <strong>Recepción</strong>
              <small>{PROPERTY.name}</small>
            </div>
          </div>
          <nav>
            {VIEWS.map(v => (
              <a key={v.id} href={`#${v.id}`} className={view === v.id ? 'on' : ''} aria-current={view === v.id ? 'page' : undefined}>
                <span>{v.label}</span>
                <small>{v.hint}</small>
              </a>
            ))}
          </nav>
          <div className="side-foot">
            <p>Prototipo con datos de ejemplo. Nada se envía a ningún sitio.</p>
            {confirmReset ? (
              <div className="row gap">
                <button className="btn sm danger" onClick={() => { dispatch({ type: 'reset' }); setConfirmReset(false); toast('Demo reiniciada') }}>Sí, reiniciar</button>
                <button className="btn sm ghost" onClick={() => setConfirmReset(false)}>No</button>
              </div>
            ) : (
              <button className="btn sm ghost" onClick={() => setConfirmReset(true)}>Reiniciar demo</button>
            )}
          </div>
        </aside>

        <main className="main">
          <header className="top">
            <div>
              <h1>{VIEWS.find(v => v.id === view)!.label}</h1>
              <p className="muted">{fmtDay(todayNum())} · {PROPERTY.place}</p>
            </div>
            {view !== 'checkin-online' && (
              <button className="btn primary" onClick={() => ui.newReservation({})}>Nueva reserva</button>
            )}
          </header>
          {view === 'hoy' && <Today />}
          {view === 'planning' && <Planning />}
          {view === 'checkin-online' && <GuestPortal />}
        </main>
      </div>

      {drawer && <ReservationDrawer id={drawer.id} prefill={drawer.prefill} onClose={() => setDrawer(null)} />}
      {checkin && <CheckinWizard id={checkin} onClose={() => setCheckin(null)} />}
    </UiCtx.Provider>
  )
}
