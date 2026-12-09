import { columnize, parseMrz, type MrzResult, type OcrSymbol } from './mrz'

/**
 * OCR de documentos en el propio navegador con tesseract.js (Tesseract en
 * WebAssembly). El motor y el idioma se sirven desde /ocr (los copia
 * scripts/ocr-assets.cjs al compilar): la foto no sale del dispositivo.
 *
 * Se lee la MRZ (las líneas con «<<<» de la parte de atrás del DNI o de la
 * página de la foto del pasaporte), que lleva todos los datos del parte de
 * viajeros con dígitos de control.
 */

export type OcrProgress = { stage: 'loading' | 'reading'; progress: number }

type Worker = Awaited<ReturnType<typeof import('tesseract.js')['createWorker']>>

let worker: Promise<Worker> | null = null
let report: (p: OcrProgress) => void = () => {}

/** Un solo motor por pestaña: cargarlo cuesta (unos 3 MB la primera vez, luego queda en caché). */
function getWorker(): Promise<Worker> {
  worker ??= (async () => {
    const { createWorker, OEM, PSM } = await import('tesseract.js')
    const w = await createWorker('eng', OEM.LSTM_ONLY, {
      workerPath: '/ocr/worker.min.js',
      corePath: '/ocr/core',
      langPath: '/ocr/lang',
      gzip: true,
      logger: (m: { status: string; progress: number }) => {
        report({ stage: m.status === 'recognizing text' ? 'reading' : 'loading', progress: m.progress ?? 0 })
      },
    })
    await w.setParameters({
      tessedit_char_whitelist: 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789<',
      tessedit_pageseg_mode: PSM.SINGLE_BLOCK,
      preserve_interword_spaces: '0',
    })
    return w
  })().catch(e => { worker = null; throw e })
  return worker
}

/** Imagen preparada para el OCR: en grises, con contraste y a un tamaño que Tesseract lee bien. */
async function prepare(file: Blob, part: 'bottom' | 'all' | 'top'): Promise<HTMLCanvasElement> {
  const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' })
  const y0 = part === 'bottom' ? Math.round(bmp.height * 0.5) : 0
  const h = part === 'all' ? bmp.height : Math.round(bmp.height * 0.5)
  const scale = Math.min(3, Math.max(1, 1800 / bmp.width))
  const c = document.createElement('canvas')
  c.width = Math.round(bmp.width * scale)
  c.height = Math.round(h * scale)
  const ctx = c.getContext('2d', { willReadFrequently: true })!
  ctx.filter = 'grayscale(1) contrast(1.6)'
  ctx.drawImage(bmp, 0, y0, bmp.width, h, 0, 0, c.width, c.height)
  bmp.close()
  return c
}

/**
 * ¿Es un «<» que el OCR ha leído como K, L o C? Esas letras tienen un trazo
 * vertical en la izquierda casi tan alto como la línea; el «<» no.
 */
function isChevron(ctx: CanvasRenderingContext2D, b: { x0: number; x1: number }, y0: number, y1: number): boolean {
  const w = Math.max(1, b.x1 - b.x0), h = Math.max(1, y1 - y0)
  const px = ctx.getImageData(b.x0, y0, w, h).data
  const lum = (x: number, y: number) => px[(y * w + x) * 4]
  let min = 255, max = 0
  for (let k = 0; k < px.length; k += 4) { min = Math.min(min, px[k]); max = Math.max(max, px[k]) }
  if (max - min < 40) return false
  const dark = (min + max) / 2
  let best = 0
  for (let x = 0; x < Math.ceil(w / 2); x++) {
    let run = 0
    for (let y = 0; y < h; y++) { run = lum(x, y) < dark ? run + 1 : 0; best = Math.max(best, run) }
  }
  return best / h < 0.6
}

type Line = { bbox: { y0: number; y1: number }; words: { symbols: { text: string; confidence: number; bbox: { x0: number; x1: number } }[] }[] }

/** Texto de cada línea del OCR, con la MRZ recompuesta por columnas y los «<» corregidos. */
function mrzText(lines: Line[], ctx: CanvasRenderingContext2D): string {
  return lines.map(l => {
    const syms: OcrSymbol[] = l.words.flatMap(w => w.symbols).map(s => ({
      text: 'KLC'.includes(s.text) && isChevron(ctx, s.bbox, l.bbox.y0, l.bbox.y1) ? '<' : s.text,
      confidence: s.confidence, x0: s.bbox.x0, x1: s.bbox.x1,
    }))
    return syms.some(s => s.text === '<') ? columnize(syms) : syms.map(s => s.text).join('')
  }).join('\n')
}

/**
 * Lee la MRZ de una foto del documento. Prueba primero la mitad de abajo
 * (donde está la MRZ), luego la foto entera y, por si está del revés, la de arriba.
 */
export async function readDocument(file: Blob, onProgress: (p: OcrProgress) => void = () => {}): Promise<MrzResult | null> {
  report = onProgress
  onProgress({ stage: 'loading', progress: 0 })
  const w = await getWorker()
  let best: MrzResult | null = null
  for (const part of ['bottom', 'all', 'top'] as const) {
    const canvas = await prepare(file, part)
    const { data } = await w.recognize(canvas, { rotateAuto: true }, { text: true, blocks: true })
    const lines = (data.blocks ?? []).flatMap(b => b.paragraphs.flatMap(p => p.lines)) as unknown as Line[]
    for (const text of [mrzText(lines, canvas.getContext('2d', { willReadFrequently: true })!), data.text]) {
      const r = parseMrz(text)
      if (r?.valid) return r
      if (r && (!best || r.invalid.length < best.invalid.length)) best = r
    }
  }
  return best
}
