import { useEffect, useRef, useState } from 'react'
import { t } from '../i18n'

export interface GuestForm {
  first_name: string
  last_name: string
  document_type: 'DNI' | 'NIE' | 'PASAPORTE'
  document_number: string
  nationality: string
  birth_date: string
  document_issued_at: string
  sex: 'M' | 'F' | 'X'
}

export const emptyGuest = (): GuestForm => ({
  first_name: '', last_name: '', document_type: 'DNI', document_number: '', nationality: 'ES', birth_date: '', document_issued_at: '', sex: 'F',
})
export const guestOk = (g: GuestForm) => !!(g.first_name && g.last_name && g.document_number && g.birth_date && g.nationality.length === 2)

// Documentos de ejemplo para el OCR simulado (datos inventados).
const SAMPLES: GuestForm[] = [
  { first_name: 'Lucía', last_name: 'Martín Herrero', document_type: 'DNI', document_number: '48213765K', nationality: 'ES', birth_date: '1988-04-12', document_issued_at: '2021-06-03', sex: 'F' },
  { first_name: 'Javier', last_name: 'Ortega Ruiz', document_type: 'DNI', document_number: '50981234T', nationality: 'ES', birth_date: '1986-11-30', document_issued_at: '2020-02-17', sex: 'M' },
  { first_name: 'Emma', last_name: 'Schneider', document_type: 'PASAPORTE', document_number: 'C4K7M2P91', nationality: 'DE', birth_date: '1992-08-21', document_issued_at: '2022-09-14', sex: 'F' },
  { first_name: 'Thomas', last_name: 'Becker', document_type: 'PASAPORTE', document_number: 'C8R3T6Z44', nationality: 'DE', birth_date: '1990-01-05', document_issued_at: '2023-03-28', sex: 'M' },
]

/** El titular de la reserva aparece con su nombre en el documento de ejemplo. */
export function sampleGuest(index: number, holder?: string): GuestForm {
  const g = { ...SAMPLES[index % SAMPLES.length] }
  if (index === 0 && holder) {
    const [first, ...rest] = holder.split(' ')
    if (rest.length) Object.assign(g, { first_name: first, last_name: rest.join(' ') })
  }
  return g
}

/** Escaneo de documento con OCR simulado. */
export function DocScanner({ onScan }: { onScan: () => void }) {
  const [img, setImg] = useState<string | null>(null)
  const [progress, setProgress] = useState<number | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  useEffect(() => () => { if (img) URL.revokeObjectURL(img) }, [img])

  const run = () => {
    setProgress(0)
    const t0 = performance.now()
    const tick = () => {
      const p = Math.min(1, (performance.now() - t0) / 1200)
      setProgress(p)
      if (p < 1) requestAnimationFrame(tick)
      else { setProgress(null); onScan() }
    }
    requestAnimationFrame(tick)
  }

  return (
    <div className="scanner">
      <div className={`doc-frame ${progress !== null ? 'scanning' : ''}`}>
        {img ? <img src={img} alt={t('Documento subido')} /> : <DocIllustration />}
        {progress !== null && <div className="scanline" style={{ top: `${progress * 100}%` }} />}
      </div>
      <div className="scan-actions">
        {progress !== null ? (
          <p className="muted">{t('Leyendo documento…')} {Math.round(progress * 100)} %</p>
        ) : (
          <>
            <button type="button" className="btn primary" onClick={run}>{t('Escanear documento')}</button>
            <button type="button" className="btn ghost" onClick={() => fileRef.current?.click()}>{t('Subir foto')}</button>
            <input ref={fileRef} type="file" accept="image/*" hidden
              onChange={e => { const f = e.target.files?.[0]; if (f) { setImg(URL.createObjectURL(f)); run() } e.target.value = '' }} />
          </>
        )}
        <small className="muted">{t('OCR simulado con un documento de ejemplo. Pendiente: proveedor de OCR real.')}</small>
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

export function GuestFields({ g, onChange, errors }: { g: GuestForm; onChange: (g: GuestForm) => void; errors: Record<string, string | undefined> }) {
  const set = <K extends keyof GuestForm>(k: K) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) =>
    onChange({ ...g, [k]: k === 'nationality' ? e.target.value.toUpperCase().slice(0, 2) : e.target.value })
  const err = (k: keyof GuestForm) => errors[k] && <span className="err">{errors[k]}</span>
  return (
    <div className="grid2">
      <label>{t('Nombre')}<input value={g.first_name} onChange={set('first_name')} />{err('first_name')}</label>
      <label>{t('Apellidos')}<input value={g.last_name} onChange={set('last_name')} />{err('last_name')}</label>
      <label>{t('Tipo de documento')}
        <select value={g.document_type} onChange={set('document_type')}>
          <option value="DNI">DNI</option><option value="NIE">NIE</option><option value="PASAPORTE">{t('Pasaporte')}</option>
        </select>
      </label>
      <label>{t('Número')}<input value={g.document_number} onChange={set('document_number')} />{err('document_number')}</label>
      <label>{t('Nacionalidad (código ISO)')}<input value={g.nationality} maxLength={2} onChange={set('nationality')} />{err('nationality')}</label>
      <label>{t('Sexo')}
        <select value={g.sex} onChange={set('sex')}>
          <option value="F">{t('Mujer')}</option><option value="M">{t('Hombre')}</option><option value="X">{t('Otro')}</option>
        </select>
      </label>
      <label>{t('Fecha de nacimiento')}<input type="date" value={g.birth_date} onChange={set('birth_date')} />{err('birth_date')}</label>
      <label>{t('Fecha de expedición')}<input type="date" value={g.document_issued_at} onChange={set('document_issued_at')} />{err('document_issued_at')}</label>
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
