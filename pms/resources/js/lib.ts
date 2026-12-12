// Tipos de datos que llegan del servidor y utilidades de fecha y formato.
import { getLocale, intlLocale, lazy } from './i18n'

export type Channel = 'direct' | 'web' | 'booking' | 'airbnb' | 'expedia' | 'other'
export type Status = 'pending' | 'confirmed' | 'checked_in' | 'checked_out' | 'cancelled' | 'no_show'

export interface Reservation {
  id: string
  property_id: string
  property?: { id: string; name: string }
  unit_id: string
  code: string
  arrival: string
  departure: string
  status: Status
  channel: Channel
  holder_name: string
  holder_email: string | null
  holder_phone: string | null
  adults: number
  children: number
  total: string
  extras: string
  paid: string
  notes: string | null
  ses_status: 'pending' | 'queued' | 'submitted' | 'sent' | 'failed'
  ses_reference: string | null
  ses_error?: string | null
  online_checkin_at: string | null
  eta: string | null
  unit?: { id: string; name: string }
}

export type ChargeCategory = 'restauracion' | 'minibar' | 'parking' | 'lavanderia' | 'actividad' | 'otros'

export const CHARGE_CATEGORIES: Record<ChargeCategory, { label: string; vat: number }> = lazy({
  restauracion: { label: 'Restauración', vat: 10 },
  minibar: { label: 'Minibar', vat: 10 },
  parking: { label: 'Parking', vat: 21 },
  lavanderia: { label: 'Lavandería', vat: 21 },
  actividad: { label: 'Actividad', vat: 21 },
  otros: { label: 'Otros', vat: 21 },
})

export interface Charge {
  id: string
  category: ChargeCategory | 'tasa_turistica'
  concept: string
  quantity: string
  unit_price: string
  amount: string
  vat_rate: string
  service_date: string
  author: string | null
  voided_at: string | null
  voided_by: string | null
  void_reason: string | null
  invoice_id: string | null
}

/** Ficha de cliente: lo que se ve en buscador, listas y ficha de reserva. */
export interface ClubLevel { id: string; name: string; color: string; discount_percent: string }

export interface CustomerSummary {
  id: string; name: string; email: string | null; phone: string | null; locale: 'es' | 'en' | null; country: string | null
  vip: boolean; blocked: boolean; blocked_reason: string | null
  /** Nivel del club de fidelización. */
  loyalty?: ClubLevel | null
  /** Documento del titular la última vez que se registraron sus huéspedes. */
  document_type?: string | null; document_number?: string | null
}

/** «DNI 12345678Z» (o null si no tiene). */
export const customerDocument = (c?: Pick<CustomerSummary, 'document_type' | 'document_number'> | null) =>
  c?.document_number ? `${c.document_type ?? ''} ${c.document_number}`.trim() : null

/** Producto o extra del catálogo de un alojamiento. */
export interface Product {
  id: string; name: string; description: string | null; category: ChargeCategory; price: string
  pricing: 'unit' | 'night' | 'person_night'; active: boolean; online: boolean; vat_rate: number
  /** Comida que es, para el informe de régimen. */
  meal: 'breakfast' | 'lunch' | 'dinner' | null
  /** Venta cruzada: destacado en la ventana del motor de reservas, foto y unidades como mucho. */
  upsell: boolean; image: string | null; max_quantity: number
}

export interface ReservationDetail extends Reservation {
  nights: number
  channel_booking_id: string | null
  /** Avisos al canal (Booking.com) y cambios hechos aquí que hay que repetir en la OTA. */
  ota: {
    reportable: boolean
    no_show: { allowed: boolean; report: boolean; report_until?: string | null } | null
    invalid_card: { allowed: boolean } | null
    card_invalid_at?: string | null
    cancel_invalid_card: { allowed: boolean; from: string } | null
    notice: { lines: string[]; at: string | null; by: string | null } | null
  } | null
  ses_bookings?: { id: string; operation: 'A' | 'B'; status: 'queued' | 'submitted' | 'sent' | 'failed' | 'cancelled' | 'discarded'; reference: string | null; error: string | null; voided: boolean; at: string }[]
  rate_plan: string | null
  nightly: { date: string; price: string; season: string | null }[] | null
  charges: Charge[]
  group: { id: string; code: string; name: string; rooms: number } | null
  customer: (CustomerSummary & { preferences: string | null; notes: string | null; stays: number }) | null
  /** Catálogo del alojamiento, con la cantidad que toca a esta estancia. */
  products: (Product & { quantity: number })[]
  folio_open: boolean
  invoice: { id: string; number: string; type: string; total: string; status: string } | null
  invoices: { id: string; number: string; type: string; total: string; status: string; issue_date: string }[]
  can_invoice: boolean
  stay_invoice_id: string | null
  pending_total: string
  tourist_tax: { persons: number; exempt: number; nights: number; taxable_nights: number; stays: number; rate: string; amount: string; source: 'guests' | 'booking'; charged: boolean } | null
  payment_account: { provider: 'stripe' | 'redsys'; summary: string } | null
  card_payments: {
    id: string; kind: 'charge' | 'preauth'; amount: string; captured_amount: string; refunded_amount: string
    status: string; status_label: string; provider: string; failure_message: string | null; refundable: string; created_at: string
    save_card: boolean; with_saved_card: boolean
  }[]
  /** Tarjetas que el huésped dejó guardadas para cargos de la estancia (blocked: por qué no se puede cobrar). */
  saved_cards: { id: string; label: string; expires: string | null; blocked: string | null; created_at: string }[]
  signed_at: string | null
  checkin_link_sent_at: string | null
  balance: string
  locale: 'es' | 'en' | null
  emails: GuestEmailLog[]
  /** Emails del huésped recibidos en el buzón del alojamiento. */
  received: { id: string; subject: string | null; body: string; at: string; from: string }[]
  whatsapp: WhatsAppData
  payments: { id: string; amount: string; method: string; method_label: string; note: string | null; user: string | null; paid_at: string }[]
  unit: { id: string; name: string; unit_type: { name: string; capacity: number } }
  guests: { id: string; first_name: string; last_name: string; document_type: string; nationality: string; is_holder: boolean }[]
}

export type GuestEmailKind = 'confirmation' | 'reminder' | 'arrival' | 'review' | 'survey'
export interface GuestEmailLog {
  id: string; kind: GuestEmailKind; manual: boolean; to: string | null; subject: string | null
  status: 'sent' | 'failed' | 'skipped'; error: string | null; user: string | null; at: string
}

export interface WhatsAppMessage {
  id: string; direction: 'out' | 'in'; kind: GuestEmailKind | null; manual: boolean; body: string | null
  status: 'sent' | 'delivered' | 'read' | 'failed' | 'skipped' | 'received'; error: string | null; user: string | null; at: string
}
export interface WhatsAppData { phone: string | null; configured: boolean; templates: GuestEmailKind[]; window_open: boolean; messages: WhatsAppMessage[] }

/** Emails al huésped: nombre de cada tipo. */
export const GUEST_EMAIL_KINDS: Record<GuestEmailKind, string> = lazy({
  confirmation: 'Confirmación',
  reminder: 'Recordatorio y check-in online',
  arrival: 'Instrucciones de llegada',
  review: 'Petición de reseña',
  survey: 'Encuesta de satisfacción',
})

export interface PropertyRef { id: string; name: string; type: string }
export interface UnitType { id: string; property_id: string; name: string; capacity: number; base_rate: string }
export interface Unit {
  id: string; property_id: string; name: string; unit_type_id: string; housekeeping_status: 'clean' | 'dirty' | 'inspect'
  /** Precio por noche efectivo (el propio de la unidad o el de su tipología). */
  base_rate: string
  maintenance: boolean; maintenance_reason: string | null
}

export const PROPERTY_TYPES: Record<string, string> = lazy({
  hotel: 'Hotel', apartamentos: 'Apartamentos', rural: 'Casa rural', hostal: 'Hostal', albergue: 'Albergue', camping: 'Camping',
})

export interface Shared {
  tenant: { name: string; slug: string } | null
  auth: { user: { id: number; name: string; email: string; role: string } | null; is_admin: boolean; is_platform: boolean; permissions: Permission[] }
  user_properties: PropertyRef[]
  selected_property: string | null
  /** Impago de la suscripción: mes de gracia con aviso y, después, reservas bloqueadas. */
  billing_alert: { blocked: boolean; blocks_at: string; can_fix: boolean } | null
  demo: boolean
  demo_account: boolean
  /** Cuenta demo: el equipo, para cambiar de usuario desde la barra lateral. */
  demo_users: { id: number; name: string; role: string }[]
  /** Mensajes de huéspedes sin leer. */
  messages_unread: number
  flash: {
    id: string | null
    /** Página de Channex para conectar un canal de venta. */
    channel_iframe?: { code: string; label: string; url: string } | null
    success: string | null
    error: string | null
    undo: { id: string; unit_id: string; arrival: string; departure: string } | null
    opened: string | null
    checked_in: string | null
    checkin_link: string | null
    invoice: string | null
    payment_link: string | null
    credentials: { email: string; password: string; slug: string } | null
    demo_sent: boolean | null
  }
  errors: Record<string, string>
  [key: string]: unknown
}

export const CHANNELS: Record<Channel, { label: string; color: string }> = lazy({
  booking: { label: 'Booking.com', color: '#2459c7' },
  airbnb: { label: 'Airbnb', color: '#d9365a' },
  expedia: { label: 'Expedia', color: '#c78a05' },
  direct: { label: 'Directa', color: '#3d5a48' },
  web: { label: 'Web propia', color: '#1f8a8a' },
  other: { label: 'Otro canal', color: '#6b5b8a' },
})

export const STATUS_LABEL: Record<Status, string> = lazy({
  pending: 'Pendiente de pago',
  confirmed: 'Confirmada',
  checked_in: 'En casa',
  checked_out: 'Salida hecha',
  cancelled: 'Cancelada',
  no_show: 'No presentado',
})

export const HK_LABEL = lazy({ clean: 'Limpia', dirty: 'Por limpiar', inspect: 'Por revisar' } as const)

// ---------- fechas: número de día absoluto (UTC) <-> YYYY-MM-DD ----------
const DAY = 86400000
export const fromIso = (s: string) => Math.floor(Date.UTC(+s.slice(0, 4), +s.slice(5, 7) - 1, +s.slice(8, 10)) / DAY)
export const toIso = (n: number) => new Date(n * DAY).toISOString().slice(0, 10)
const d = (n: number) => new Date(n * DAY)
const WD = { es: ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'], en: ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] }
const MO = { es: ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'], en: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'] }
export const weekday = (n: number) => WD[getLocale()][d(n).getUTCDay()]
export const isWeekend = (n: number) => [0, 6].includes(d(n).getUTCDay())
export const dayOfMonth = (n: number) => d(n).getUTCDate()
export const monthShort = (n: number) => MO[getLocale()][d(n).getUTCMonth()]
export const fmtDay = (n: number) => `${weekday(n)} ${dayOfMonth(n)} ${monthShort(n)}`
export const fmtRange = (a: number, b: number) => `${dayOfMonth(a)} ${monthShort(a)} – ${dayOfMonth(b)} ${monthShort(b)}`
export const nightsOf = (r: Pick<Reservation, 'arrival' | 'departure'>) => fromIso(r.departure) - fromIso(r.arrival)

export const eur = (v: number | string) => {
  const n = typeof v === 'string' ? parseFloat(v) : v
  // useGrouping 'always': en español, sin esto "5650 €" no lleva separador de miles.
  return n.toLocaleString(intlLocale(), { style: 'currency', currency: 'EUR', maximumFractionDigits: n % 1 ? 2 : 0, useGrouping: 'always' } as unknown as Intl.NumberFormatOptions)
}


export async function getJson<T>(url: string): Promise<T> {
  const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
  if (!res.ok) throw new Error(`Error ${res.status}`)
  return res.json() as Promise<T>
}

/** POST con respuesta JSON (CSRF por la cookie XSRF-TOKEN). Lanza los errores de validación. */
export async function postJson<T>(url: string, body: unknown): Promise<T> {
  const xsrf = decodeURIComponent(document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.slice(11) ?? '')
  const res = await fetch(url, {
    method: 'POST', credentials: 'same-origin', body: JSON.stringify(body),
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf },
  })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw Object.assign(new Error(data.message ?? `Error ${res.status}`), { errors: data.errors ?? {} })
  return data as T
}

/** Fecha local de hoy en YYYY-MM-DD (no toISOString, que usa UTC). */
export function todayIso() {
  const n = new Date()
  return `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-${String(n.getDate()).padStart(2, '0')}`
}

export type Permission =
  | 'frontdesk.view' | 'reservations.manage' | 'folio.manage' | 'invoices.view'
  | 'invoices.issue' | 'invoices.correct' | 'housekeeping' | 'settings' | 'payments.refund' | 'rates.manage' | 'reports.view'
