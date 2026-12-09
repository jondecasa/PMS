import { Link } from '@inertiajs/react'
import { lazy } from '../i18n'

/**
 * Pestañas de Configuración. «Precios» (temporadas, tarifas, costes y
 * calendario) son sus propias páginas dentro de Configuración; el resto se cambian sin
 * salir de la pantalla de Configuración.
 */
export const TAB_LABEL = lazy({
  alojamientos: 'Alojamientos', precios: 'Precios', tarifas: 'Planes de tarifa', productos: 'Productos', tasa: 'Tasa turística', canales: 'Canales',
  emails: 'Correo', encuestas: 'Encuestas', whatsapp: 'WhatsApp', web: 'Motor de reservas', sociedades: 'Sociedades fiscales', equipo: 'Equipo', cobros: 'Cobros a huéspedes', suscripcion: 'Suscripción',
})
export type SettingsTab = keyof typeof TAB_LABEL
export const SETTINGS_TABS = Object.keys(TAB_LABEL) as SettingsTab[]

/** `onSelect` cambia de pestaña en la propia página; sin él, cada pestaña es un enlace. */
export default function SettingsTabs({ current, onSelect }: { current: SettingsTab; onSelect?: (tab: SettingsTab) => void }) {
  return (
    <div className="seg tabs" role="tablist">
      {SETTINGS_TABS.map(k => {
        const on = current === k
        const cls = `btn ghost ${on ? 'on' : ''}`
        if (k === 'precios' || !onSelect) {
          const href = k === 'precios' ? '/configuracion/precios' : `/configuracion?tab=${k}`
          return <Link key={k} href={href} role="tab" aria-selected={on} className={cls}>{TAB_LABEL[k]}</Link>
        }
        return <button key={k} role="tab" aria-selected={on} className={cls} onClick={() => onSelect(k)}>{TAB_LABEL[k]}</button>
      })}
    </div>
  )
}
