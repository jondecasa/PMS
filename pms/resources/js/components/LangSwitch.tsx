import { router } from '@inertiajs/react'
import { LOCALES, getLocale, t, type Locale } from '../i18n'

/**
 * Selector de idioma. Con sesión iniciada se guarda en la cuenta del usuario;
 * en páginas públicas (huésped, acceso) va en la URL (?lang=) y se recuerda en la sesión.
 * Se recarga la página entera: los textos se resuelven al pintar.
 */
export default function LangSwitch({ saved = false, className = '' }: { saved?: boolean; className?: string }) {
  const current = getLocale()
  const go = (l: Locale) => {
    if (l === current) return
    if (saved) {
      router.post('/idioma', { locale: l }, { preserveScroll: true, onSuccess: () => window.location.reload() })
    } else {
      const u = new URL(window.location.href)
      u.searchParams.set('lang', l)
      window.location.href = u.toString()
    }
  }
  return (
    <div className={`lang-switch ${className}`} role="group" aria-label={t('Idioma')}>
      {(Object.keys(LOCALES) as Locale[]).map(l => (
        <button key={l} type="button" className={l === current ? 'on' : ''} aria-pressed={l === current} title={LOCALES[l]} lang={l} onClick={() => go(l)}>
          {l.toUpperCase()}
        </button>
      ))}
    </div>
  )
}
