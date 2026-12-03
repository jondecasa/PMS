import { fromIso, monthShort } from '../../lib'
import { lazy } from '../../i18n'

/** Textos compartidos de la sección Plataforma. */
export const CLIENT_STATUS: Record<string, string> = lazy({
  active: 'Activa',
  suspended: 'Suspendida',
  provisioning_failed: 'Alta fallida',
  moving: 'Moviéndose de celda',
  closed: 'Cerrada',
})

export const BILLING_STATUS: Record<string, string> = lazy({
  active: 'Al día',
  past_due: 'Impago',
  no_method: 'Sin método de pago',
})

export const CHARGE_STATUS: Record<string, string> = lazy({
  pending: 'Pendiente',
  open: 'Emitida, pendiente de cobro',
  paid: 'Pagada',
  failed: 'Cobro fallido',
  void: 'Anulada',
})

export const CYCLE: Record<string, string> = lazy({ monthly: 'Mensual', annual: 'Anual' })

/** «2026-12» → «dic 2026». */
export const fmtPeriod = (p: string | null | undefined) => (p ? `${monthShort(fromIso(`${p}-01`))} ${p.slice(0, 4)}` : '—')

/** Tono de la etiqueta según lo que pide atención. */
export const tone = (s: string) => (['failed', 'past_due', 'suspended', 'provisioning_failed'].includes(s) ? 'bad' : ['pending', 'open', 'no_method'].includes(s) ? 'warn' : 'good')
