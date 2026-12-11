import { useEffect, useRef, useState } from 'react'
import { lazy, t } from '../i18n'
import MunicipalityPicker from './MunicipalityPicker'
import type { MrzResult } from '../mrz'
import type { OcrProgress } from '../ocr'
import Req from './Req'

export interface GuestForm {
  first_name: string
  last_name: string
  second_last_name: string
  document_type: 'DNI' | 'NIE' | 'PASAPORTE'
  document_number: string
  document_support: string
  nationality: string
  birth_date: string
  document_issued_at: string
  sex: 'M' | 'F' | 'X'
  // Domicilio y contacto: obligatorios en el parte de viajeros (SES.Hospedajes).
  address: string
  postal_code: string
  country: string
  municipality_code: string
  municipality_name: string
  phone: string
  email: string
  kinship: string
}

/** Parentesco del menor con un adulto del grupo (códigos de SES.Hospedajes). */
export const KINSHIP: Record<string, string> = lazy({
  HJ: 'Hijo/a', NI: 'Nieto/a', HR: 'Hermano/a', SB: 'Sobrino/a', BN: 'Bisnieto/a', TU: 'Tutelado/a', OT: 'Otro',
})

const ADDRESS_KEYS = ['address', 'postal_code', 'country', 'municipality_code', 'municipality_name'] as const

export const emptyGuest = (): GuestForm => ({
  first_name: '', last_name: '', second_last_name: '', document_type: 'DNI', document_number: '', document_support: '',
  nationality: 'ES', birth_date: '', document_issued_at: '', sex: 'F',
  address: '', postal_code: '', country: 'ES', municipality_code: '', municipality_name: '', phone: '', email: '', kinship: '',
})

/** Menor de edad el día de la llegada. */
export const isMinor = (g: Pick<GuestForm, 'birth_date'>, arrival?: string) => {
  if (!g.birth_date) return false
  const on = new Date(`${arrival ?? new Date().toISOString().slice(0, 10)}T12:00:00Z`)
  on.setUTCFullYear(on.getUTCFullYear() - 18)
  return g.birth_date > on.toISOString().slice(0, 10)
}

const spanishDoc = (g: GuestForm) => g.document_type === 'DNI' || g.document_type === 'NIE'

/** Datos mínimos para el parte de viajeros. El contacto basta con que lo tenga el primer huésped. */
export const guestOk = (g: GuestForm, arrival?: string, first = false) => {
  const minor = isMinor(g, arrival)
  return !!(g.first_name && g.last_name && g.birth_date && g.nationality.length === 2
    && (minor || g.document_number)
    && (!spanishDoc(g) || !g.document_number || (g.second_last_name && g.document_support))
    && g.address && g.postal_code && g.country.length === 2
    && (g.country === 'ES' ? /^\d{5}$/.test(g.municipality_code) : g.municipality_name)
    && (!minor || g.kinship)
    && (!first || g.phone || g.email))
}

const HOME = { address: 'C/ Mayor 12, 3º B', postal_code: '28013', country: 'ES', municipality_code: '28079', municipality_name: '' }
const HOME_DE = { address: 'Hauptstraße 5', postal_code: '10115', country: 'DE', municipality_code: '', municipality_name: 'Berlin' }
const CONTACT = { phone: '', email: '', kinship: '' }

// Documentos de ejemplo para las cuentas de demostración (datos inventados).
const SAMPLES: GuestForm[] = [
  { first_name: 'Lucía', last_name: 'Martín', second_last_name: 'Herrero', document_type: 'DNI', document_number: '48213765K', document_support: 'BAA123456', nationality: 'ES', birth_date: '1988-04-12', document_issued_at: '2021-06-03', sex: 'F', ...HOME, ...CONTACT, phone: '600123456' },
  { first_name: 'Javier', last_name: 'Ortega', second_last_name: 'Ruiz', document_type: 'DNI', document_number: '50981234T', document_support: 'BAB654321', nationality: 'ES', birth_date: '1986-11-30', document_issued_at: '2020-02-17', sex: 'M', ...HOME, ...CONTACT },
  { first_name: 'Emma', last_name: 'Schneider', second_last_name: '', document_type: 'PASAPORTE', document_number: 'C4K7M2P91', document_support: '', nationality: 'DE', birth_date: '1992-08-21', document_issued_at: '2022-09-14', sex: 'F', ...HOME_DE, ...CONTACT, email: 'emma@example.com' },
  { first_name: 'Thomas', last_name: 'Becker', second_last_name: '', document_type: 'PASAPORTE', document_number: 'C8R3T6Z44', document_support: '', nationality: 'DE', birth_date: '1990-01-05', document_issued_at: '2023-03-28', sex: 'M', ...HOME_DE, ...CONTACT },
]

/** El titular de la reserva aparece con su nombre en el documento de ejemplo. */
export function sampleGuest(index: number, holder?: string): GuestForm {
  const g = { ...SAMPLES[index % SAMPLES.length] }
  if (index === 0 && holder) {
    const [first, ...rest] = holder.split(' ')
    if (rest.length) Object.assign(g, { first_name: first, last_name: rest[0], second_last_name: rest.slice(1).join(' ') || g.second_last_name })
  }
  return g
}

/** Datos leídos del documento sobre el formulario del huésped (se conservan domicilio y contacto). */
export function applyMrz(g: GuestForm, m: MrzResult): GuestForm {
  return {
    ...g,
    first_name: m.first_name || g.first_name,
    last_name: m.last_name || g.last_name,
    second_last_name: m.second_last_name,
    document_type: m.document_type,
    document_number: m.document_number,
    document_support: m.document_support,
    nationality: m.nationality || g.nationality,
    birth_date: m.birth_date || g.birth_date,
    document_issued_at: m.document_issued_at || g.document_issued_at,
    sex: m.sex === 'X' ? g.sex : m.sex,
  }
}

/**
 * Lectura del documento con OCR en el propio dispositivo: foto de la parte de
 * atrás del DNI (o de la página de la foto del pasaporte) y se rellenan los
 * datos con lo que dice la MRZ. En las cuentas de demostración queda además
 * un documento de ejemplo.
 */
export function DocScanner({ onScan, onSample }: { onScan: (m: MrzResult) => void; onSample?: () => void }) {
  const [img, setImg] = useState<string | null>(null)
  const [progress, setProgress] = useState<OcrProgress | null>(null)
  const [msg, setMsg] = useState<{ kind: 'err' | 'warn' | 'ok'; text: string } | null>(null)
  const cameraRef = useRef<HTMLInputElement>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  useEffect(() => () => { if (img) URL.revokeObjectURL(img) }, [img])

  const read = async (file: File) => {
    setImg(URL.createObjectURL(file))
    setMsg(null)
    setProgress({ stage: 'loading', progress: 0 })
    try {
      const { readDocument } = await import('../ocr')
      const m = await readDocument(file, setProgress)
      if (!m) {
        setMsg({ kind: 'err', text: t('No encuentro las líneas con «<<<» del documento. Haz la foto de la parte de atrás del DNI (o de la página de la foto del pasaporte), de cerca, recta y con buena luz.') })
        return
      }
      onScan(m)
      setMsg(m.valid
        ? { kind: 'ok', text: t('Documento leído. Comprueba los datos y completa lo que falte.') }
        : { kind: 'warn', text: t('Algún carácter no se ha leído bien: revisa con cuidado el número de documento y las fechas, o repite la foto.') })
    } catch {
      setMsg({ kind: 'err', text: t('No se pudo leer el documento en este dispositivo. Escribe los datos a mano.') })
    } finally {
      setProgress(null)
    }
  }
  const pick = (e: React.ChangeEvent<HTMLInputElement>) => { const f = e.target.files?.[0]; if (f) void read(f); e.target.value = '' }
  const pct = progress ? Math.round(progress.progress * 100) : 0

  return (
    <div className="scanner">
      <div className={`doc-frame ${progress ? 'scanning' : ''}`}>
        {img ? <img src={img} alt={t('Documento subido')} /> : <DocIllustration />}
        {progress?.stage === 'reading' && <div className="scanline" style={{ top: `${pct}%` }} />}
      </div>
      <div className="scan-actions">
        {progress ? (
          <p className="muted" role="status">{progress.stage === 'loading' ? t('Preparando el lector…') : t('Leyendo documento…')} {pct} %</p>
        ) : (
          <>
            <button type="button" className="btn primary" onClick={() => cameraRef.current?.click()}>{t('Hacer foto del documento')}</button>
            <button type="button" className="btn ghost" onClick={() => fileRef.current?.click()}>{t('Subir foto')}</button>
            {onSample && <button type="button" className="btn ghost sm" onClick={onSample}>{t('Usar un documento de ejemplo (demo)')}</button>}
            <input ref={cameraRef} type="file" accept="image/*" capture="environment" hidden onChange={pick} />
            <input ref={fileRef} type="file" accept="image/*" hidden onChange={pick} />
          </>
        )}
        {msg && <small className={msg.kind === 'err' ? 'err' : msg.kind === 'warn' ? 'warn-text' : 'ok-text'} role="alert">{msg.text}</small>}
        <small className="muted">{t('Foto de la parte de atrás del DNI o de la página de la foto del pasaporte. Se lee en este dispositivo: la foto no se envía ni se guarda.')}</small>
      </div>
    </div>
  )
}

function DocIllustration() {
  return (
    <svg viewBox="0 0 320 200" role="img" aria-label={t('Documento de identidad de ejemplo')}>
      <rect x="4" y="4" width="312" height="192" rx="14" fill="#eeece5" stroke="#c9cfc4" />
      <rect x="4" y="4" width="312" height="34" rx="14" fill="#3d5a48" />
      <rect x="4" y="24" width="312" height="14" fill="#3d5a48" />
      <text x="18" y="27" fill="#fff" fontSize="13" fontWeight="700" fontFamily="Figtree, sans-serif">{t('DOCUMENTO DE IDENTIDAD')}</text>
      <rect x="20" y="54" width="78" height="100" rx="8" fill="#d6ddd3" />
      <circle cx="59" cy="88" r="18" fill="#adbaab" />
      <path d="M30 150c4-22 18-32 29-32s25 10 29 32z" fill="#adbaab" />
      {[60, 82, 104, 126].map((y, i) => (
        <g key={y}>
          <rect x="114" y={y - 10} width="50" height="6" rx="3" fill="#adbaab" />
          <rect x="114" y={y} width={[150, 120, 90, 130][i]} height="9" rx="4" fill="#5f7364" />
        </g>
      ))}
      <rect x="20" y="166" width="280" height="8" rx="4" fill="#d6ddd3" />
      <rect x="20" y="180" width="240" height="8" rx="4" fill="#d6ddd3" />
    </svg>
  )
}

export function GuestFields({ g, onChange, errors, arrival, first, contactRequired = false }: {
  g: GuestForm
  onChange: (g: GuestForm) => void
  errors: Record<string, string | undefined>
  /** Día de llegada (YYYY-MM-DD): decide si es menor de edad. */
  arrival?: string
  /** Primer huésped, para copiar su domicilio. */
  first?: GuestForm
  /** El primer huésped debe dar un teléfono o un email. */
  contactRequired?: boolean
}) {
  const set = <K extends keyof GuestForm>(k: K) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) =>
    onChange({ ...g, [k]: ['nationality', 'country'].includes(k) ? e.target.value.toUpperCase().slice(0, 2) : e.target.value })
  const err = (k: keyof GuestForm) => errors[k] && <span className="err">{errors[k]}</span>
  const minor = isMinor(g, arrival)
  const spanish = spanishDoc(g)
  const copyHome = first && first !== g && first.address
    ? () => onChange({ ...g, ...Object.fromEntries(ADDRESS_KEYS.map(k => [k, first[k]])) })
    : null
  return (
    <div className="grid2">
      <label><Req>{t('Nombre')}</Req><input value={g.first_name} onChange={set('first_name')} autoComplete="given-name" />{err('first_name')}</label>
      <label><Req>{t('Primer apellido')}</Req><input value={g.last_name} onChange={set('last_name')} autoComplete="family-name" />{err('last_name')}</label>
      <label><Req when={spanish}>{spanish ? t('Segundo apellido') : t('Segundo apellido (si tiene)')}</Req><input value={g.second_last_name} onChange={set('second_last_name')} />{err('second_last_name')}</label>
      <label>{t('Sexo')}
        <select value={g.sex} onChange={set('sex')}>
          <option value="F">{t('Mujer')}</option><option value="M">{t('Hombre')}</option><option value="X">{t('Otro')}</option>
        </select>
      </label>
      <label><Req>{t('Tipo de documento')}</Req>
        <select value={g.document_type} onChange={set('document_type')}>
          <option value="DNI">DNI</option><option value="NIE">NIE</option><option value="PASAPORTE">{t('Pasaporte')}</option>
        </select>
      </label>
      <label><Req when={!minor}>{minor ? t('Número (si tiene)') : t('Número')}</Req><input value={g.document_number} onChange={set('document_number')} />{err('document_number')}</label>
      {spanish && (
        <label><Req>{t('Número de soporte')}</Req><input value={g.document_support} maxLength={9} placeholder="BAA000000" onChange={e => onChange({ ...g, document_support: e.target.value.toUpperCase() })} />
          <small className="muted">{t('En el DNI, el código de 9 caracteres junto a la foto o en el reverso.')}</small>{err('document_support')}</label>
      )}
      <label><Req>{t('Nacionalidad (código ISO)')}</Req><input value={g.nationality} maxLength={2} onChange={set('nationality')} />{err('nationality')}</label>
      <label><Req>{t('Fecha de nacimiento')}</Req><input type="date" value={g.birth_date} onChange={set('birth_date')} />{err('birth_date')}</label>
      <label>{t('Fecha de expedición')}<input type="date" value={g.document_issued_at} onChange={set('document_issued_at')} />{err('document_issued_at')}</label>
      {minor && (
        <label className="span2"><Req>{t('Parentesco con un adulto del grupo')}</Req>
          <select value={g.kinship} onChange={set('kinship')}>
            <option value="">{t('Elige…')}</option>
            {Object.entries(KINSHIP).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </select>{err('kinship')}</label>
      )}

      <h4 className="span2 guest-sub">{t('Domicilio')} {copyHome && <button type="button" className="btn sm ghost" onClick={copyHome}>{t('El mismo que el primer huésped')}</button>}</h4>
      <label className="span2"><Req>{t('Dirección')}</Req><input value={g.address} onChange={set('address')} autoComplete="street-address" placeholder={t('Calle, número, piso y puerta')} />{err('address')}</label>
      <label><Req>{t('País (código ISO)')}</Req><input value={g.country} maxLength={2} onChange={set('country')} autoComplete="country" />{err('country')}</label>
      <label><Req>{t('Código postal')}</Req><input value={g.postal_code} onChange={set('postal_code')} autoComplete="postal-code" />{err('postal_code')}</label>
      {g.country === 'ES' ? (
        <label className="span2"><Req>{t('Municipio')}</Req><MunicipalityPicker code={g.municipality_code} postalCode={g.postal_code} onChange={code => onChange({ ...g, municipality_code: code })} />
          <small className="muted">{t('Escribe el nombre y elígelo de la lista (código del INE).')}</small>{err('municipality_code')}</label>
      ) : (
        <label className="span2"><Req>{t('Ciudad')}</Req><input value={g.municipality_name} onChange={set('municipality_name')} autoComplete="address-level2" />{err('municipality_name')}</label>
      )}

      <h4 className="span2 guest-sub">{contactRequired ? t('Contacto (teléfono o email)') : t('Contacto (opcional)')}</h4>
      <label>{t('Teléfono')}<input type="tel" value={g.phone} onChange={set('phone')} autoComplete="tel" />{err('phone')}</label>
      <label>{t('Email')}<input type="email" value={g.email} onChange={set('email')} autoComplete="email" />{err('email')}</label>
    </div>
  )
}

/** Firma con el dedo o el ratón. */
export function SignaturePad({ onChange }: { onChange: (signed: boolean) => void }) {
  const ref = useRef<HTMLCanvasElement>(null)
  const drawing = useRef(false)
  const [has, setHas] = useState(false)

  useEffect(() => {
    const c = ref.current!
    const fit = () => {
      const r = c.getBoundingClientRect()
      c.width = r.width * devicePixelRatio
      c.height = r.height * devicePixelRatio
      const ctx = c.getContext('2d')!
      ctx.scale(devicePixelRatio, devicePixelRatio)
      ctx.lineWidth = 2.4; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#161816'
      setHas(false); onChange(false)
    }
    fit()
    const ro = new ResizeObserver(fit)
    ro.observe(c)
    return () => ro.disconnect()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const pos = (e: React.PointerEvent) => { const r = ref.current!.getBoundingClientRect(); return [e.clientX - r.left, e.clientY - r.top] as const }

  return (
    <div className="sign">
      <canvas
        ref={ref}
        aria-label={t('Zona de firma')}
        onPointerDown={e => {
          drawing.current = true
          try { ref.current!.setPointerCapture(e.pointerId) } catch { /* puntero sintético */ }
          const ctx = ref.current!.getContext('2d')!; const [x, y] = pos(e); ctx.beginPath(); ctx.moveTo(x, y)
        }}
        onPointerMove={e => {
          if (!drawing.current) return
          const ctx = ref.current!.getContext('2d')!; const [x, y] = pos(e); ctx.lineTo(x, y); ctx.stroke()
          if (!has) { setHas(true); onChange(true) }
        }}
        onPointerUp={() => { drawing.current = false }}
      />
      <span className="sign-hint">{has ? '' : t('Firme aquí')}</span>
      <button type="button" className="btn ghost sm"
        onClick={() => { const c = ref.current!; c.getContext('2d')!.clearRect(0, 0, c.width, c.height); setHas(false); onChange(false) }}>
        {t('Borrar')}
      </button>
    </div>
  )
}
