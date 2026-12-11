import { Link, usePage } from '@inertiajs/react'
import type { ReactNode } from 'react'
import { lazy, t } from '../i18n'

/**
 * Secciones de Configuración. La portada (/settings) las muestra como
 * tarjetas con icono; cada una se abre en /settings?tab=… salvo «Precios»
 * (temporadas, tarifas, costes y calendario), que tiene sus propias páginas.
 */
export const TAB_LABEL = lazy({
  alojamientos: 'Alojamientos', precios: 'Precios', tarifas: 'Planes de tarifa', productos: 'Productos', tasa: 'Tasa turística', canales: 'Canales',
  emails: 'Correo', club: 'Club de clientes', encuestas: 'Encuestas', whatsapp: 'WhatsApp', web: 'Motor de reservas', sociedades: 'Sociedades fiscales', equipo: 'Equipo', cobros: 'Cobros a huéspedes', suscripcion: 'Suscripción',
  demo: 'Demo',
})
export type SettingsTab = keyof typeof TAB_LABEL
export const SETTINGS_TABS = Object.keys(TAB_LABEL) as SettingsTab[]

const TAB_HINT = lazy<Record<SettingsTab, string>>({
  alojamientos: 'Alojamientos, tipologías, unidades y fotos',
  precios: 'Temporadas, tarifas, restricciones y calendario',
  tarifas: 'No reembolsable, con desayuno, estancias largas…',
  productos: 'Extras y cargos rápidos: desayunos, parking…',
  tasa: 'Impuesto por persona y noche',
  canales: 'Booking.com, Expedia, Airbnb y channel manager',
  emails: 'Cuenta de correo, plantillas, alertas y recibidos',
  club: 'Niveles, reglas y ventajas para los que repiten',
  encuestas: 'Preguntas y resultados de satisfacción',
  whatsapp: 'Mensajes automáticos por WhatsApp',
  web: 'Reservas directas desde tu web',
  sociedades: 'Datos fiscales, series y Verifactu/TicketBAI',
  equipo: 'Usuarios, roles y permisos',
  cobros: 'Stripe o Redsys para cobrar a huéspedes',
  suscripcion: 'Tu plan de Kaku y la facturación',
  demo: 'Demo apartamentos y demo hotel con las fechas de hoy',
})

const GROUP_LABEL = lazy({ casa: 'Alojamiento y precios', ventas: 'Ventas y comunicación', empresa: 'Empresa', demo: 'Demostración' })
const GROUPS: [keyof typeof GROUP_LABEL, SettingsTab[]][] = [
  ['casa', ['alojamientos', 'precios', 'tarifas', 'productos', 'tasa']],
  ['ventas', ['canales', 'web', 'emails', 'club', 'encuestas', 'whatsapp']],
  ['empresa', ['sociedades', 'equipo', 'cobros', 'suscripcion']],
  ['demo', ['demo']], // solo en las cuentas de demostración
]

/** Nombre de cada sección en la URL (?tab=…), en inglés. */
export const TAB_SLUG: Record<SettingsTab, string> = {
  alojamientos: 'properties', precios: 'prices', tarifas: 'rate-plans', productos: 'products', tasa: 'tourist-tax', canales: 'channels',
  emails: 'mail', club: 'club', encuestas: 'surveys', whatsapp: 'whatsapp', web: 'booking-engine', sociedades: 'companies', equipo: 'team',
  cobros: 'payments', suscripcion: 'subscription', demo: 'demo',
}

/** Sección de un ?tab= (en inglés o, de enlaces antiguos, en español). */
export const tabFromSlug = (slug: string | null): SettingsTab | null =>
  (Object.keys(TAB_SLUG) as SettingsTab[]).find(k => TAB_SLUG[k] === slug || k === slug) ?? null

export const settingsHref = (k: SettingsTab) => (k === 'precios' ? '/settings/prices' : `/settings?tab=${TAB_SLUG[k]}`)

/** Iconos de trazo (24×24), con el color del texto. */
const PATHS: Record<SettingsTab, ReactNode> = {
  alojamientos: <><path d="M3 11l9-7 9 7" /><path d="M5 10v10h14V10" /><path d="M10 20v-6h4v6" /></>,
  precios: <><path d="M3 12V4h8l10 10-8 8L3 12z" /><circle cx="7.5" cy="8.5" r="1.5" /></>,
  tarifas: <><rect x="3" y="4" width="18" height="16" rx="2" /><path d="M7 9h10M7 13h6M7 17h4" /></>,
  productos: <><path d="M4 8l8-4 8 4v8l-8 4-8-4V8z" /><path d="M4 8l8 4 8-4M12 12v8" /></>,
  tasa: <><circle cx="12" cy="12" r="9" /><path d="M15 9.5a3 3 0 0 0-5.5 1.5v2a3 3 0 0 0 5.5 1.5M8 11h5M8 13.5h5" /></>,
  canales: <><circle cx="12" cy="12" r="2.5" /><circle cx="4.5" cy="6" r="2" /><circle cx="19.5" cy="6" r="2" /><circle cx="4.5" cy="18" r="2" /><circle cx="19.5" cy="18" r="2" /><path d="M6.2 7.2l3.8 3M17.8 7.2l-3.8 3M6.2 16.8l3.8-3M17.8 16.8l-3.8-3" /></>,
  emails: <><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M3 7l9 6 9-6" /></>,
  club: <><circle cx="12" cy="9" r="6" /><path d="M12 6l1 2.2 2.3.3-1.7 1.6.4 2.3-2-1.1-2 1.1.4-2.3-1.7-1.6 2.3-.3L12 6z" /><path d="M8.5 14l-2 7 5.5-3 5.5 3-2-7" /></>,
  encuestas: <><path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9L12 3z" /></>,
  whatsapp: <><path d="M4 20l1.3-4A8 8 0 1 1 8 18.7L4 20z" /><path d="M9 9.5c0 3 2.5 5.5 5.5 5.5l1-1.5-2-1-1 1a4 4 0 0 1-2-2l1-1-1-2L9 9.5z" /></>,
  web: <><circle cx="12" cy="12" r="9" /><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18" /></>,
  sociedades: <><rect x="4" y="3" width="16" height="18" rx="1" /><path d="M8 7h2M14 7h2M8 11h2M14 11h2M8 15h2M14 15h2M11 21v-3h2v3" /></>,
  equipo: <><circle cx="9" cy="8" r="3.5" /><path d="M2.5 20a6.5 6.5 0 0 1 13 0" /><circle cx="17" cy="9" r="2.5" /><path d="M16 14a5 5 0 0 1 5.5 5" /></>,
  cobros: <><rect x="2.5" y="5" width="19" height="14" rx="2" /><path d="M2.5 10h19M6 15h4" /></>,
  suscripcion: <><path d="M4 7h16v12H4z" /><path d="M8 7V5h8v2M4 12h16" /></>,
  demo: <><path d="M4 12a8 8 0 0 1 14-5.3L20 9" /><path d="M20 4v5h-5" /><path d="M20 12a8 8 0 0 1-14 5.3L4 15" /><path d="M4 20v-5h5" /></>,
}

export function SettingsIcon({ tab }: { tab: SettingsTab }) {
  return (
    <svg className="set-icon" viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      {PATHS[tab]}
    </svg>
  )
}

/** Portada de Configuración: una tarjeta por sección, agrupadas. */
export function SettingsCards() {
  const demo = !!usePage<{ demo?: boolean }>().props.demo
  return (
    <div className="set-home">
      {GROUPS.filter(([g]) => g !== 'demo' || demo).map(([group, tabs]) => (
        <section key={group}>
          <h2 className="set-group">{GROUP_LABEL[group]}</h2>
          <div className="set-grid">
            {tabs.map(k => (
              <Link key={k} href={settingsHref(k)} className="set-card">
                <SettingsIcon tab={k} />
                <span><b>{TAB_LABEL[k]}</b><small>{TAB_HINT[k]}</small></span>
              </Link>
            ))}
          </div>
        </section>
      ))}
    </div>
  )
}

/** Cabecera de una sección: vuelta a la portada y el nombre con su icono. */
export default function SettingsTabs({ current }: { current: SettingsTab }) {
  return (
    <div className="set-crumb">
      <Link href="/settings" className="btn ghost sm">← {t('Configuración')}</Link>
      <span className="set-current"><SettingsIcon tab={current} />{TAB_LABEL[current]}</span>
    </div>
  )
}
