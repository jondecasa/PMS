import type { ReactNode } from 'react'
import { t } from '../i18n'

/**
 * Texto de la etiqueta de un campo obligatorio, con su asterisco rojo.
 * Va en un solo elemento para que no se separe en las etiquetas en rejilla.
 * Con `when={false}` se pinta sin asterisco (campos obligatorios solo a veces).
 */
export default function Req({ children, when = true }: { children: ReactNode; when?: boolean }) {
  if (!when) return <span>{children}</span>
  return <span className="req-label">{children}<abbr className="req" title={t('Obligatorio')}>*</abbr></span>
}
