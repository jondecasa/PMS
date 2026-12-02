// Tipos, utilidades de fecha y datos de ejemplo del prototipo.
// Los días se guardan como número de día absoluto (días desde 1970-01-01, UTC)
// para que mover reservas sea aritmética simple.

export type Channel = 'booking' | 'airbnb' | 'directo' | 'expedia'
export type Status = 'confirmada' | 'en-casa' | 'salida' | 'cancelada'

export interface UnitType { id: string; name: string; rate: number; capacity: number }
export interface Unit { id: string; name: string; typeId: string; clean: 'limpia' | 'sucia' | 'inspeccion' }

export interface Guest {
  nombre: string
  apellidos: string
  tipoDoc: 'DNI' | 'Pasaporte' | 'NIE'
  numDoc: string
  nacionalidad: string
  nacimiento: string
  sexo: 'M' | 'F' | 'X'
  expedicion: string
}

export interface Charge { id: string; concept: string; amount: number }

export interface Reservation {
  id: string
  code: string
  unitId: string
  start: number
  nights: number
  holder: string
  email: string
  phone: string
  adults: number
  children: number
  channel: Channel
  status: Status
  total: number
  paid: number
  notes: string
  charges: Charge[]
  guests: Guest[]
  signed: boolean
  ses: 'no-aplica' | 'pendiente' | 'enviado'
  sesAck?: string
  onlineCheckin: boolean
}

export const CHANNELS: Record<Channel, { label: string; color: string }> = {
  booking: { label: 'Booking.com', color: '#2459c7' },
  airbnb: { label: 'Airbnb', color: '#d9365a' },
  expedia: { label: 'Expedia', color: '#c78a05' },
  directo: { label: 'Web directa', color: '#0f7a62' },
}

export const STATUS_LABEL: Record<Status, string> = {
  confirmada: 'Confirmada',
  'en-casa': 'En casa',
  salida: 'Salida hecha',
  cancelada: 'Cancelada',
}

export const PROPERTY = {
  name: 'Casa Rural El Olivar',
  place: 'Valle del Jerte, Cáceres',
}

export const UNIT_TYPES: UnitType[] = [
  { id: 'dbl', name: 'Habitación doble', rate: 85, capacity: 2 },
  { id: 'sup', name: 'Suite con chimenea', rate: 130, capacity: 3 },
  { id: 'apt', name: 'Apartamento 4 pax', rate: 150, capacity: 4 },
]

export const UNITS: Unit[] = [
  { id: 'u1', name: 'Almendro', typeId: 'dbl', clean: 'limpia' },
  { id: 'u2', name: 'Castaño', typeId: 'dbl', clean: 'limpia' },
  { id: 'u3', name: 'Cerezo', typeId: 'dbl', clean: 'sucia' },
  { id: 'u4', name: 'Encina', typeId: 'dbl', clean: 'limpia' },
  { id: 'u5', name: 'Nogal', typeId: 'dbl', clean: 'inspeccion' },
  { id: 'u6', name: 'Roble', typeId: 'dbl', clean: 'limpia' },
  { id: 'u7', name: 'Suite Olivo', typeId: 'sup', clean: 'limpia' },
  { id: 'u8', name: 'Suite Higuera', typeId: 'sup', clean: 'sucia' },
  { id: 'u9', name: 'El Pajar', typeId: 'apt', clean: 'limpia' },
  { id: 'u10', name: 'La Cuadra', typeId: 'apt', clean: 'limpia' },
]

// ---------- fechas ----------
const DAY = 86400000
export function todayNum(): number {
  const d = new Date()
  return Math.floor(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()) / DAY)
}
export const toDate = (n: number) => new Date(n * DAY)
const WD = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb']
const MO = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
export const weekday = (n: number) => WD[toDate(n).getUTCDay()]
export const isWeekend = (n: number) => [0, 6].includes(toDate(n).getUTCDay())
export const dayOfMonth = (n: number) => toDate(n).getUTCDate()
export const monthShort = (n: number) => MO[toDate(n).getUTCMonth()]
export const fmtDay = (n: number) => `${weekday(n)} ${dayOfMonth(n)} ${monthShort(n)}`
export const fmtRange = (a: number, b: number) => `${dayOfMonth(a)} ${monthShort(a)} – ${dayOfMonth(b)} ${monthShort(b)}`
export const isoDay = (n: number) => toDate(n).toISOString().slice(0, 10)
export const fromIso = (s: string) => Math.floor(Date.UTC(+s.slice(0, 4), +s.slice(5, 7) - 1, +s.slice(8, 10)) / DAY)
export const eur = (v: number) =>
  v.toLocaleString('es-ES', { style: 'currency', currency: 'EUR', maximumFractionDigits: v % 1 ? 2 : 0 })

export const uid = () => Math.random().toString(36).slice(2, 9)
export const unitType = (u: Unit) => UNIT_TYPES.find(t => t.id === u.typeId)!
export const unitById = (id: string) => UNITS.find(u => u.id === id)!

export const nightlyRate = (unitId: string, start: number, nights: number) => {
  const base = unitType(unitById(unitId)).rate
  let total = 0
  for (let d = start; d < start + nights; d++) total += isWeekend(d) || toDate(d).getUTCDay() === 5 ? base * 1.2 : base
  return Math.round(total)
}

export function overlaps(a: { unitId: string; start: number; nights: number; id: string }, list: Reservation[]) {
  return list.find(
    r => r.id !== a.id && r.status !== 'cancelada' && r.unitId === a.unitId && r.start < a.start + a.nights && a.start < r.start + r.nights,
  )
}

// ---------- muestra de documentos para el OCR simulado ----------
export const SAMPLE_DOCS: Guest[] = [
  { nombre: 'Lucía', apellidos: 'Martín Herrero', tipoDoc: 'DNI', numDoc: '48213765K', nacionalidad: 'España', nacimiento: '1988-04-12', sexo: 'F', expedicion: '2021-06-03' },
  { nombre: 'Javier', apellidos: 'Ortega Ruiz', tipoDoc: 'DNI', numDoc: '50981234T', nacionalidad: 'España', nacimiento: '1986-11-30', sexo: 'M', expedicion: '2020-02-17' },
  { nombre: 'Emma', apellidos: 'Schneider', tipoDoc: 'Pasaporte', numDoc: 'C4K7M2P91', nacionalidad: 'Alemania', nacimiento: '1992-08-21', sexo: 'F', expedicion: '2022-09-14' },
  { nombre: 'Thomas', apellidos: 'Becker', tipoDoc: 'Pasaporte', numDoc: 'C8R3T6Z44', nacionalidad: 'Alemania', nacimiento: '1990-01-05', sexo: 'M', expedicion: '2023-03-28' },
]

// ---------- reservas de ejemplo ----------
type Seed = [unit: string, offset: number, nights: number, holder: string, channel: Channel, adults: number, children?: number, notes?: string]
const SEEDS: Seed[] = [
  ['u1', -2, 4, 'Marta Gil Sánchez', 'booking', 2],
  ['u1', 3, 2, 'Andrés Vidal', 'directo', 2],
  ['u1', 7, 5, 'Familie Wagner', 'booking', 2],
  ['u2', 0, 2, 'Lucía Martín Herrero', 'directo', 2, 0, 'Aniversario: dejar cava en la habitación'],
  ['u2', 4, 3, 'Pierre Lefèvre', 'expedia', 2],
  ['u2', 12, 2, 'Sara Domínguez', 'airbnb', 2],
  ['u3', -1, 1, 'Raúl Peña', 'booking', 1],
  ['u3', 1, 3, 'Emma Schneider', 'airbnb', 2, 0, 'Llegada tarde, sobre las 22:00'],
  ['u3', 9, 4, 'Carmen Ruiz', 'booking', 2],
  ['u4', -3, 3, 'Iñigo Etxeberria', 'directo', 2],
  ['u4', 2, 2, 'Nuria Castells', 'booking', 2],
  ['u4', 6, 6, 'John Miller', 'expedia', 2],
  ['u5', 0, 3, 'Alberto Sanz', 'booking', 2],
  ['u5', 5, 2, 'Patricia León', 'directo', 1],
  ['u6', 1, 2, 'Diego Fernández', 'airbnb', 2],
  ['u6', 10, 3, 'Ana Belén Moreno', 'booking', 2],
  ['u7', -1, 3, 'Sofía y Marc Puig', 'directo', 2, 0, 'Cliente repetidor'],
  ['u7', 4, 4, 'Giulia Romano', 'booking', 2],
  ['u8', 0, 1, 'Héctor Navarro', 'expedia', 2],
  ['u8', 3, 5, 'Elena Vázquez', 'airbnb', 3],
  ['u9', -4, 6, 'Familia Ortega', 'directo', 2, 2, 'Cuna para bebé'],
  ['u9', 5, 7, 'Laura Jiménez', 'airbnb', 4],
  ['u10', 0, 4, 'Grupo senderismo Gredos', 'booking', 4],
  ['u10', 8, 3, 'Miguel Á. Torres', 'directo', 3, 1],
]

export function seedReservations(): Reservation[] {
  const t = todayNum()
  return SEEDS.map(([unitId, off, nights, holder, channel, adults, children = 0, notes = ''], i) => {
    const start = t + off
    const total = nightlyRate(unitId, start, nights)
    const end = start + nights
    // Las estancias que acaban hoy siguen "en casa" para que haya salidas pendientes en la demo.
    const status: Status = end < t ? 'salida' : start < t ? 'en-casa' : 'confirmada'
    const inHouse = status === 'en-casa'
    const paid = channel === 'airbnb' || channel === 'expedia' ? total : inHouse ? total : channel === 'directo' ? Math.round(total * 0.3) : 0
    const first = holder.split(' ')[0]
    return {
      id: uid(),
      code: `OLV-${(24180 + i * 7).toString()}`,
      unitId,
      start,
      nights,
      holder,
      email: `${first.toLowerCase().normalize('NFD').replace(/[^a-z]/g, '')}@ejemplo.com`,
      phone: `+34 6${(10000000 + i * 1234567).toString().slice(0, 8)}`,
      adults,
      children,
      channel,
      status,
      total,
      paid,
      notes,
      charges: inHouse && i % 3 === 0 ? [{ id: uid(), concept: 'Desayuno x2', amount: 18 }] : [],
      guests: [],
      signed: inHouse,
      ses: inHouse ? 'enviado' : 'pendiente',
      sesAck: inHouse ? `SES-${(880000 + i * 31).toString()}` : undefined,
      onlineCheckin: !inHouse && i % 4 === 1,
    }
  })
}
