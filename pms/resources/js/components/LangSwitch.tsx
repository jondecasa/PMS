import { LOCALES, getLocale, t, type Locale } from '../i18n'

/**
 * Selector de idioma de las páginas públicas (acceso, huésped): va en la URL
 * (?lang=) y se recuerda en la sesión. Con sesión iniciada, el idioma es del
 * usuario y se cambia en «Mi perfil».
 * Se recarga la página entera: los textos se resuelven al pintar.
 */
export default function LangSwitch({ className = '' }: { className?: string }) {
  const current = getLocale()
  const go = (l: Locale) => {
    if (l === current) return
    const u = new URL(window.location.href)
    u.searchParams.set('lang', l)
    window.location.href = u.toString()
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
