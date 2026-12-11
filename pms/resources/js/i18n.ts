// Traducciones. Los textos se escriben en español (son la clave) y
// lang/en.json, el mismo fichero que usa el servidor con __(), da el inglés.
// Marcadores como en el servidor: t('Reserva :code cancelada.', { code }).
import en from '../../lang/en.json'

export type Locale = 'es' | 'en'
export const LOCALES: Record<Locale, string> = { es: 'Español', en: 'English' }

const DICTS: Record<Locale, Record<string, string>> = { es: {}, en }
let current: Locale = 'es'

export function setLocale(l: string | undefined | null) {
  current = l === 'en' ? 'en' : 'es'
  if (typeof document !== 'undefined') document.documentElement.lang = current
}

export const getLocale = () => current

/** Formato de números y fechas del idioma actual. */
export const intlLocale = () => (current === 'en' ? 'en-IE' : 'es-ES')

export function t(text: string, params?: Record<string, string | number | null | undefined>): string {
  let out = DICTS[current][text] || text
  if (params) {
    // Primero los nombres largos: así :name no pisa a :n.
    for (const k of Object.keys(params).sort((a, b) => b.length - a.length)) {
      out = out.split(`:${k}`).join(String(params[k] ?? ''))
    }
  }
  return out
}

/** Singular o plural: tn(n, ':n noche', ':n noches'). */
export const tn = (n: number, one: string, many: string, params?: Record<string, string | number>) =>
  t(n === 1 ? one : many, { n, ...params })

/**
 * Mapa de etiquetas definido al cargar el módulo (antes de saber el idioma):
 * traduce al leerlo. lazy({ clean: 'Limpia' }).clean -> 'Clean' en inglés.
 * También traduce la propiedad «label» de objetos anidados.
 */
export function lazy<T extends object>(obj: T): T {
  return new Proxy(obj, {
    get(o, k, r) {
      const v = Reflect.get(o, k, r)
      if (typeof v === 'string') return t(v)
      if (v && typeof v === 'object') return lazy(v as object)
      return v
    },
  }) as T
}
