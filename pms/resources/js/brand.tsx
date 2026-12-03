/**
 * Marca Kaku: nombre e icono. El nombre sale de APP_NAME (meta application-name).
 * Icono: la K tricolor (asta blanca, brazos en terracota y salvia sobre negro).
 * El mismo dibujo está en public/favicon.svg, en las páginas de error y en docs/marca/kaku.svg.
 */
export const BRAND: string =
  (typeof document !== 'undefined' && document.querySelector<HTMLMetaElement>('meta[name="application-name"]')?.content) || 'Kaku'

export function Logo({ className = 'logo' }: { className?: string }) {
  return (
    <span className={className} aria-hidden>
      <svg viewBox="0 0 32 32">
        <rect width="32" height="32" rx="8" fill="#161816" />
        <path d="M11 8.5v15" stroke="#fff" strokeWidth="3.6" strokeLinecap="round" />
        <path d="M11.5 17 21.5 8.5" stroke="#c8694a" strokeWidth="3.6" strokeLinecap="round" />
        <path d="M15 15.5 21.5 23.5" stroke="#93b39d" strokeWidth="3.6" strokeLinecap="round" />
      </svg>
    </span>
  )
}
