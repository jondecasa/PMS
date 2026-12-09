/**
 * Copia a public/ocr lo que necesita el OCR del navegador (tesseract.js):
 * el worker, el motor en WebAssembly y el idioma. Así se sirve desde nuestro
 * propio servidor: la foto del documento nunca sale del dispositivo y no se
 * depende de ningún CDN. Se ejecuta antes de `npm run build` y `npm run dev`.
 */
const fs = require('fs')
const path = require('path')

const root = path.join(__dirname, '..')
const out = path.join(root, 'public', 'ocr')
const files = [
  ['node_modules/tesseract.js/dist/worker.min.js', 'worker.min.js'],
  // Solo el motor LSTM (el que usamos), en sus tres variantes; tesseract.js elige según el navegador.
  ['node_modules/tesseract.js-core/tesseract-core-relaxedsimd-lstm.wasm.js', 'core/tesseract-core-relaxedsimd-lstm.wasm.js'],
  ['node_modules/tesseract.js-core/tesseract-core-simd-lstm.wasm.js', 'core/tesseract-core-simd-lstm.wasm.js'],
  ['node_modules/tesseract.js-core/tesseract-core-lstm.wasm.js', 'core/tesseract-core-lstm.wasm.js'],
  // Modelo de inglés en versión «best_int»: letras latinas y cifras, que es lo que lleva la MRZ.
  ['node_modules/@tesseract.js-data/eng/4.0.0_best_int/eng.traineddata.gz', 'lang/eng.traineddata.gz'],
]

for (const [from, to] of files) {
  const src = path.join(root, from)
  const dst = path.join(out, to)
  if (!fs.existsSync(src)) {
    console.error(`Falta ${from}: ejecuta npm install.`)
    process.exit(1)
  }
  fs.mkdirSync(path.dirname(dst), { recursive: true })
  fs.copyFileSync(src, dst)
}
console.log(`OCR: ${files.length} ficheros en public/ocr`)
