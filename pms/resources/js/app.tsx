import { createInertiaApp } from '@inertiajs/react'
import { createRoot } from 'react-dom/client'
import { StrictMode } from 'react'
import './styles.css'
import { setLocale, t } from './i18n'

const pages = import.meta.glob('./Pages/**/*.tsx', { eager: true })

createInertiaApp({
  // Las páginas del huésped no llevan el sufijo "Recepción".
  // El título lo traduce cada página; aquí solo el sufijo.
  title: title => (!title ? t('Recepción') : title.endsWith(' ·') ? title.slice(0, -2) : `${title} · ${t('Recepción')}`),
  resolve: name => {
    const page = pages[`./Pages/${name}.tsx`]
    if (!page) throw new Error(`Page not found: ${name}`)
    return page as never
  },
  setup({ el, App, props }) {
    setLocale((props.initialPage.props as { locale?: string }).locale)
    createRoot(el).render(
      <StrictMode>
        <App {...props} />
      </StrictMode>,
    )
  },
  progress: { color: '#b2593e' },
})
