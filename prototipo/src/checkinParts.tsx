import { useEffect, useRef, useState } from 'react'
import { SAMPLE_DOCS, type Guest } from './data'

export const emptyGuest = (): Guest => ({ nombre: '', apellidos: '', tipoDoc: 'DNI', numDoc: '', nacionalidad: 'España', nacimiento: '', sexo: 'F', expedicion: '' })
export const guestOk = (g: Guest) => !!(g.nombre && g.apellidos && g.numDoc && g.nacimiento && g.expedicion)

/** Escaneo de documento con OCR simulado: rellena los campos con un documento de ejemplo. */
export function DocScanner({ index, onResult }: { index: number; onResult: (g: Guest) => void }) {
  const [img, setImg] = useState<string | null>(null)
  const [progress, setProgress] = useState<number | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  useEffect(() => () => { if (img) URL.revokeObjectURL(img) }, [img])

  const run = () => {
    setProgress(0)
    const t0 = performance.now()
    const tick = () => {
      const p = Math.min(1, (performance.now() - t0) / 1400)
      setProgress(p)
      if (p < 1) requestAnimationFrame(tick)
      else { setProgress(null); onResult({ ...SAMPLE_DOCS[index % SAMPLE_DOCS.length] }) }
    }
    requestAnimationFrame(tick)
  }

  return (
    <div className="scanner">
      <div className={`doc-frame ${progress !== null ? 'scanning' : ''}`}>
        {img ? <img src={img} alt="Documento subido" /> : <DocIllustration />}
        {progress !== null && <div className="scanline" style={{ top: `${progress * 100}%` }} />}
      </div>
      <div className="scan-actions">
        {progress !== null ? (
          <p className="muted">Leyendo documento… {Math.round(progress * 100)} %</p>
        ) : (
          <>
            <button type="button" className="btn primary" onClick={run}>Escanear documento de ejemplo</button>
            <button type="button" className="btn ghost" onClick={() => fileRef.current?.click()}>Subir foto</button>
            <input
              ref={fileRef} type="file" accept="image/*" hidden
              onChange={e => { const f = e.target.files?.[0]; if (f) { setImg(URL.createObjectURL(f)); run() } e.target.value = '' }}
            />
          </>
        )}
        <small className="muted">OCR simulado: en el producto lo hará un proveedor externo.</small>
      </div>
    </div>
  )
}

function DocIllustration() {
  return (
    <svg viewBox="0 0 320 200" role="img" aria-label="Documento de identidad de ejemplo">
      <rect x="4" y="4" width="312" height="192" rx="14" fill="#e9f1f3" stroke="#b8ccd2" />
      <rect x="4" y="4" width="312" height="34" rx="14" fill="#0f4c5c" />
      <rect x="4" y="24" width="312" height="14" fill="#0f4c5c" />
      <text x="18" y="27" fill="#fff" fontSize="13" fontWeight="700" fontFamily="Figtree, sans-serif">DOCUMENTO DE IDENTIDAD</text>
      <rect x="20" y="54" width="78" height="100" rx="8" fill="#c9dade" />
      <circle cx="59" cy="88" r="18" fill="#9fb9c0" />
      <path d="M30 150c4-22 18-32 29-32s25 10 29 32z" fill="#9fb9c0" />
      {[60, 82, 104, 126].map((y, i) => (
        <g key={y}>
          <rect x="114" y={y - 10} width="50" height="6" rx="3" fill="#9fb9c0" />
          <rect x="114" y={y} width={[150, 120, 90, 130][i]} height="9" rx="4" fill="#5d7f88" />
        </g>
      ))}
      <rect x="20" y="166" width="280" height="8" rx="4" fill="#c9dade" />
      <rect x="20" y="180" width="240" height="8" rx="4" fill="#c9dade" />
    </svg>
  )
}

export function GuestFields({ g, onChange }: { g: Guest; onChange: (g: Guest) => void }) {
  const set = <K extends keyof Guest>(k: K) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => onChange({ ...g, [k]: e.target.value })
  return (
    <div className="grid2">
      <label>Nombre<input value={g.nombre} onChange={set('nombre')} /></label>
      <label>Apellidos<input value={g.apellidos} onChange={set('apellidos')} /></label>
      <label>Tipo de documento
        <select value={g.tipoDoc} onChange={set('tipoDoc')}>
          <option>DNI</option><option>NIE</option><option>Pasaporte</option>
        </select>
      </label>
      <label>Número<input value={g.numDoc} onChange={set('numDoc')} /></label>
      <label>Nacionalidad<input value={g.nacionalidad} onChange={set('nacionalidad')} /></label>
      <label>Sexo
        <select value={g.sexo} onChange={set('sexo')}>
          <option value="F">Mujer</option><option value="M">Hombre</option><option value="X">Otro</option>
        </select>
      </label>
      <label>Fecha de nacimiento<input type="date" value={g.nacimiento} onChange={set('nacimiento')} /></label>
      <label>Fecha de expedición<input type="date" value={g.expedicion} onChange={set('expedicion')} /></label>
    </div>
  )
}

/** Panel de firma con el dedo o el ratón. */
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
      ctx.lineWidth = 2.4; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#13293d'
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
        aria-label="Zona de firma"
        onPointerDown={e => { drawing.current = true; try { ref.current!.setPointerCapture(e.pointerId) } catch { /* puntero sintético */ } const ctx = ref.current!.getContext('2d')!; const [x, y] = pos(e); ctx.beginPath(); ctx.moveTo(x, y) }}
        onPointerMove={e => {
          if (!drawing.current) return
          const ctx = ref.current!.getContext('2d')!; const [x, y] = pos(e); ctx.lineTo(x, y); ctx.stroke()
          if (!has) { setHas(true); onChange(true) }
        }}
        onPointerUp={() => { drawing.current = false }}
      />
      <span className="sign-hint">{has ? '' : 'Firme aquí'}</span>
      <button
        type="button" className="btn ghost sm"
        onClick={() => { const c = ref.current!; c.getContext('2d')!.clearRect(0, 0, c.width, c.height); setHas(false); onChange(false) }}
      >Borrar</button>
    </div>
  )
}

/** Pone el nombre del titular de la reserva en el documento de ejemplo, para que la demo cuadre. */
export function asHolder(g: Guest, holder: string): Guest {
  const [nombre, ...rest] = holder.split(' ')
  return rest.length ? { ...g, nombre, apellidos: rest.join(' ') } : g
}
