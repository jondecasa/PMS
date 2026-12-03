/**
 * Marca Kaku: nombre e icono. El nombre sale de APP_NAME (meta application-name).
 * Las cuatro propuestas de icono están en docs/marca/; MARK elige la que se usa.
 */
export const BRAND: string =
  (typeof document !== 'undefined' && document.querySelector<HTMLMetaElement>('meta[name="application-name"]')?.content) || 'Kaku'

const MARKS = {
  // 1 · K tricolor: el asta en blanco, los brazos en terracota y salvia.
  k: (
    <>
      <rect width="32" height="32" rx="8" fill="#161816" />
      <path d="M11 8.5v15" stroke="#fff" strokeWidth="3.6" strokeLinecap="round" />
      <path d="M11.5 17 21.5 8.5" stroke="#c8694a" strokeWidth="3.6" strokeLinecap="round" />
      <path d="M15 15.5 21.5 23.5" stroke="#93b39d" strokeWidth="3.6" strokeLinecap="round" />
    </>
  ),
  // 2 · Llave: la de la habitación.
  llave: (
    <>
      <rect width="32" height="32" rx="8" fill="#b2593e" />
      <circle cx="11" cy="16" r="4.6" fill="none" stroke="#fff" strokeWidth="3" />
      <path d="M15.6 16H25M21 16v3.8M24.6 16v3" fill="none" stroke="#fff" strokeWidth="3" strokeLinecap="round" />
    </>
  ),
  // 3 · Planning: tres reservas en el calendario.
  planning: (
    <>
      <rect width="32" height="32" rx="8" fill="#3d5a48" />
      <rect x="7" y="8" width="12" height="4.4" rx="2.2" fill="#fff" />
      <rect x="12" y="13.8" width="13" height="4.4" rx="2.2" fill="#e39a7c" />
      <rect x="7" y="19.6" width="9" height="4.4" rx="2.2" fill="#fff" />
    </>
  ),
  // 4 · Esquina (角, «kaku»): un rincón con la luz encendida.
  esquina: (
    <>
      <rect width="32" height="32" rx="8" fill="#f3efe6" />
      <path d="M9.5 8.5v15h15" fill="none" stroke="#161816" strokeWidth="4" strokeLinecap="round" strokeLinejoin="round" />
      <circle cx="20" cy="13" r="3.4" fill="#b2593e" />
    </>
  ),
}

export type MarkId = keyof typeof MARKS

/** Icono elegido (provisional hasta que se decida entre las cuatro propuestas). */
export const MARK: MarkId = 'k'

export function Logo({ id = MARK, className = 'logo' }: { id?: MarkId; className?: string }) {
  return (
    <span className={className} aria-hidden>
      <svg viewBox="0 0 32 32">{MARKS[id]}</svg>
    </span>
  )
}
