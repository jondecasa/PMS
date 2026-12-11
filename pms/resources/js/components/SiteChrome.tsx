import { Link } from '@inertiajs/react'
import { useState } from 'react'
import { BRAND, Logo } from '../brand'
import { t } from '../i18n'
import LangSwitch from './LangSwitch'

/**
 * Cabecera y pie de la web pública de Kaku (portada y páginas legales).
 * Fuera de la portada, las anclas apuntan a la portada (/#funciones).
 */
export function SiteHeader({ home = false }: { home?: boolean }) {
  const [open, setOpen] = useState(false)
  const base = home ? '' : '/'
  const links: [string, string][] = [[`${base}#funciones`, t('Funciones')], [`${base}#como-funciona`, t('Cómo funciona')], [`${base}#normativa`, t('Normativa')], [`${base}#precios`, t('Precios')], [`${base}#preguntas`, t('Preguntas')]]
  return (
    <header className="lp-header">
      <div className="lp-wrap lp-header-in">
        <a href={home ? '#' : '/'} className="lp-brand" aria-label={BRAND}><Logo className="logo" /><b>{BRAND}</b></a>
        <button type="button" className="lp-menu-btn" aria-expanded={open} aria-controls="lp-nav" onClick={() => setOpen(!open)}>{open ? '✕' : '☰'}<span className="sr-only">{t('Menú')}</span></button>
        <nav id="lp-nav" className={open ? 'open' : ''} aria-label={t('Secciones')}>
          {links.map(([href, label]) => href.includes('#')
            ? <a key={href} href={href} onClick={() => setOpen(false)}>{label}</a>
            : <Link key={href} href={href}>{label}</Link>)}
          {/* En el móvil, lo que en escritorio va a la derecha de la cabecera. */}
          <div className="lp-nav-extra"><Link href="/sign-in">{t('Entrar')}</Link><LangSwitch /></div>
        </nav>
        <div className="lp-header-cta">
          <LangSwitch />
          <Link href="/sign-in" className="btn ghost sm">{t('Entrar')}</Link>
          <a href={`${base}#demo`} className="btn primary sm">{t('Pide una demo')}</a>
        </div>
      </div>
    </header>
  )
}

export function SiteFooter({ home = false }: { home?: boolean }) {
  const base = home ? '' : '/'
  return (
    <footer className="lp-footer">
      <div className="lp-wrap lp-footer-in">
        <span className="lp-brand"><Logo className="logo" /><b>{BRAND}</b></span>
        <nav aria-label={t('Enlaces')}>
          <a href={`${base}#funciones`}>{t('Funciones')}</a>
          <a href={`${base}#precios`}>{t('Precios')}</a>
          <a href={`${base}#demo`}>{t('Pide una demo')}</a>
          <Link href="/sign-in">{t('Entrar')}</Link>
          <Link href="/legal-notice">{t('Aviso legal')}</Link>
          <Link href="/privacy">{t('Privacidad')}</Link>
        </nav>
        <small className="muted">© {new Date().getFullYear()} {BRAND}</small>
      </div>
    </footer>
  )
}
