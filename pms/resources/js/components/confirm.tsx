import { useEffect, useRef } from 'react'
import { createRoot } from 'react-dom/client'
import { t } from '../i18n'

export interface ConfirmOptions {
  /** Título en negrita; el mensaje va debajo. */
  title?: string
  /** Texto del botón que acepta (por defecto «Aceptar»). */
  confirm?: string
  /** Texto del botón que no hace nada (por defecto «Cancelar»). */
  cancel?: string
  /** Acción que borra o no se puede deshacer: botón rojo. */
  danger?: boolean
}

/**
 * Ventana de confirmación propia, en lugar del confirm() del navegador.
 * Devuelve una promesa que se resuelve con true si se acepta.
 *
 *   if (!(await confirmDialog(t('¿Borrar…?'), { danger: true }))) return
 */
export function confirmDialog(message: string, options: ConfirmOptions = {}): Promise<boolean> {
  return new Promise(resolve => {
    const host = document.createElement('div')
    document.body.appendChild(host)
    const root = createRoot(host)
    const before = document.activeElement as HTMLElement | null
    let closed = false
    const done = (ok: boolean) => {
      if (closed) return
      closed = true
      root.unmount()
      host.remove()
      before?.focus?.()
      resolve(ok)
    }
    root.render(<ConfirmBox message={message} o={options} done={done} />)
  })
}

/** Atajo para los botones: pregunta y, si se acepta, ejecuta la acción. */
export function confirmThen(message: string, options: ConfirmOptions, action: () => void) {
  void confirmDialog(message, options).then(ok => ok && action())
}

function ConfirmBox({ message, o, done }: { message: string; o: ConfirmOptions; done: (ok: boolean) => void }) {
  const ok = useRef<HTMLButtonElement>(null)
  const box = useRef<HTMLDivElement>(null)

  useEffect(() => {
    ok.current?.focus()
    // En captura: que Escape cierre solo esta ventana y no la que haya debajo.
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.preventDefault()
        e.stopPropagation()
        done(false)
      } else if (e.key === 'Tab' && box.current) {
        // El foco no sale de la ventana.
        const items = [...box.current.querySelectorAll<HTMLElement>('button')]
        const i = items.indexOf(document.activeElement as HTMLElement)
        e.preventDefault()
        items[(i + (e.shiftKey ? -1 : 1) + items.length) % items.length]?.focus()
      }
    }
    window.addEventListener('keydown', onKey, true)
    return () => window.removeEventListener('keydown', onKey, true)
  }, [done])

  return (
    <div className="overlay center confirm-overlay" onPointerDown={e => e.target === e.currentTarget && done(false)}>
      <div ref={box} className={`modal confirm-modal ${o.danger ? 'is-danger' : ''}`} role="alertdialog" aria-modal="true" aria-labelledby="confirm-title" aria-describedby="confirm-text">
        <div className="confirm-body">
          <span className="confirm-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
              {o.danger
                ? <><path d="M12 3 2.5 20h19z" /><path d="M12 10v4" /><path d="M12 17.2v.1" /></>
                : <><circle cx="12" cy="12" r="9.5" /><path d="M9.6 9.3a2.5 2.5 0 0 1 4.8.9c0 1.7-2.4 2.2-2.4 3.6" /><path d="M12 17.2v.1" /></>}
            </svg>
          </span>
          <div>
            <h2 id="confirm-title">{o.title ?? t('¿Seguro?')}</h2>
            <p id="confirm-text">{message}</p>
          </div>
        </div>
        <footer className="confirm-actions">
          <button type="button" className="btn ghost" onClick={() => done(false)}>{o.cancel ?? t('Cancelar')}</button>
          <button type="button" ref={ok} className={`btn ${o.danger ? 'danger' : 'primary'}`} onClick={() => done(true)}>{o.confirm ?? t('Aceptar')}</button>
        </footer>
      </div>
    </div>
  )
}
