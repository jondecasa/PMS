import { createContext, useContext, useEffect, useReducer, useRef, useState, type ReactNode } from 'react'
import { seedReservations, todayNum, type Reservation } from './data'

const KEY = 'pms-demo-v1'

interface State { reservations: Reservation[]; seededOn: number }

type Action =
  | { type: 'upsert'; r: Reservation }
  | { type: 'patch'; id: string; patch: Partial<Reservation> }
  | { type: 'reset' }

function initial(): State {
  try {
    const raw = localStorage.getItem(KEY)
    if (raw) {
      const s = JSON.parse(raw) as State
      // Si la demo se abrió otro día, se regenera para que "hoy" tenga movimiento.
      if (s.seededOn === todayNum()) return s
    }
  } catch { /* sin almacenamiento: seguimos con datos nuevos */ }
  return { reservations: seedReservations(), seededOn: todayNum() }
}

function reducer(s: State, a: Action): State {
  switch (a.type) {
    case 'upsert': {
      const exists = s.reservations.some(r => r.id === a.r.id)
      return { ...s, reservations: exists ? s.reservations.map(r => (r.id === a.r.id ? a.r : r)) : [...s.reservations, a.r] }
    }
    case 'patch':
      return { ...s, reservations: s.reservations.map(r => (r.id === a.id ? { ...r, ...a.patch } : r)) }
    case 'reset':
      return { reservations: seedReservations(), seededOn: todayNum() }
  }
}

interface Toast { id: number; text: string; tone: 'ok' | 'error' | 'info' }

interface Ctx {
  reservations: Reservation[]
  dispatch: (a: Action) => void
  toast: (text: string, tone?: Toast['tone']) => void
  undoable: (label: string, a: Action, prev: Reservation) => void
}

const StoreCtx = createContext<Ctx | null>(null)

export function StoreProvider({ children }: { children: ReactNode }) {
  const [state, dispatch] = useReducer(reducer, undefined, initial)
  const [toasts, setToasts] = useState<(Toast & { undo?: () => void })[]>([])
  const seq = useRef(0)

  useEffect(() => {
    try { localStorage.setItem(KEY, JSON.stringify(state)) } catch { /* ignorar */ }
  }, [state])

  const push = (t: Omit<Toast, 'id'> & { undo?: () => void }) => {
    const id = ++seq.current
    setToasts(ts => [...ts.slice(-2), { ...t, id }])
    setTimeout(() => setToasts(ts => ts.filter(x => x.id !== id)), t.undo ? 6000 : 3500)
  }

  const ctx: Ctx = {
    reservations: state.reservations,
    dispatch,
    toast: (text, tone = 'ok') => push({ text, tone }),
    undoable: (label, a, prev) => {
      dispatch(a)
      push({ text: label, tone: 'ok', undo: () => dispatch({ type: 'upsert', r: prev }) })
    },
  }

  return (
    <StoreCtx.Provider value={ctx}>
      {children}
      <div className="toasts" role="status" aria-live="polite">
        {toasts.map(t => (
          <div key={t.id} className={`toast ${t.tone}`}>
            <span>{t.text}</span>
            {t.undo && (
              <button onClick={() => { t.undo!(); setToasts(ts => ts.filter(x => x.id !== t.id)) }}>Deshacer</button>
            )}
          </div>
        ))}
      </div>
    </StoreCtx.Provider>
  )
}

export function useStore() {
  const c = useContext(StoreCtx)
  if (!c) throw new Error('StoreProvider missing')
  return c
}
