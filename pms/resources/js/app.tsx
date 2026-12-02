import { createInertiaApp } from '@inertiajs/react'
import { createRoot } from 'react-dom/client'
import { StrictMode } from 'react'
import './styles.css'

const pages = import.meta.glob('./Pages/**/*.tsx', { eager: true })

createInertiaApp({
  title: title => (title ? `${title} · Recepción` : 'Recepción'),
  resolve: name => {
    const page = pages[`./Pages/${name}.tsx`]
    if (!page) throw new Error(`Página no encontrada: ${name}`)
    return page as never
  },
  setup({ el, App, props }) {
    createRoot(el).render(
      <StrictMode>
        <App {...props} />
      </StrictMode>,
    )
  },
  progress: { color: '#e8553d' },
})
