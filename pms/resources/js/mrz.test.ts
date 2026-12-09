// Tests del lector de MRZ: `npm run test:js` (Node ejecuta TypeScript directamente).
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { alpha2, checkDigit, columnize, parseMrz } from './mrz.ts'

/** DNI español con los dígitos de control bien calculados. */
function dni(support: string, number: string, birth: string, sex: string, expiry: string, names: string): string {
  const l1 = `IDESP${support}${checkDigit(support)}${number}`.padEnd(30, '<')
  const l2a = `${birth}${checkDigit(birth)}${sex}${expiry}${checkDigit(expiry)}ESP`.padEnd(29, '<')
  const composite = l1.slice(5, 30) + l2a.slice(0, 7) + l2a.slice(8, 15) + l2a.slice(18, 29)
  return [l1, l2a + checkDigit(composite), names.padEnd(30, '<')].join('\n')
}

test('dígito de control ICAO', () => {
  assert.equal(checkDigit('L898902C3'), '6')
  assert.equal(checkDigit('740812'), '2')
  assert.equal(checkDigit('120415'), '9')
  assert.equal(checkDigit('D23145890'), '7')
})

test('pasaporte de ejemplo de la ICAO (TD3)', () => {
  const r = parseMrz('PASSPORT\nP<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\nL898902C36UTO7408122F1204159ZE184226B<<<<<10\n')!
  assert.equal(r.format, 'TD3')
  assert.equal(r.valid, true, r.invalid.join())
  assert.equal(r.document_type, 'PASAPORTE')
  assert.equal(r.document_number, 'L898902C3')
  assert.equal(r.first_name, 'Anna Maria')
  assert.equal(r.last_name, 'Eriksson')
  assert.equal(r.birth_date, '1974-08-12')
  assert.equal(r.expiry_date, '2012-04-15')
  assert.equal(r.sex, 'F')
})

test('tarjeta de identidad de ejemplo de la ICAO (TD1)', () => {
  const r = parseMrz('I<UTOD231458907<<<<<<<<<<<<<<<\n7408122F1204159UTO<<<<<<<<<<<6\nERIKSSON<<ANNA<MARIA<<<<<<<<<<')!
  assert.equal(r.format, 'TD1')
  assert.equal(r.valid, true, r.invalid.join())
  assert.equal(r.document_number, 'D23145890')
  assert.equal(r.first_name, 'Anna Maria')
})

test('DNI español: soporte, número, dos apellidos y fecha de expedición estimada', () => {
  const r = parseMrz(dni('BAA123456', '48213765K', '880412', 'F', '310603', 'MARTIN<HERRERO<<LUCIA'))!
  assert.equal(r.valid, true, r.invalid.join())
  assert.deepEqual(
    [r.document_type, r.document_number, r.document_support, r.first_name, r.last_name, r.second_last_name, r.nationality, r.birth_date, r.sex],
    ['DNI', '48213765K', 'BAA123456', 'Lucia', 'Martin', 'Herrero', 'ES', '1988-04-12', 'F'],
  )
  // Con 33 años al expedirlo, el DNI vale 10 años.
  assert.equal(r.document_issued_at, '2021-06-03')
})

test('DNI con apellido compuesto y joven (validez de 5 años)', () => {
  const r = parseMrz(dni('BAB654321', '50981234T', '050101', 'M', '280315', 'DE<LA<FUENTE<SAN<JUAN<<JOSE'))!
  assert.equal(r.last_name, 'De la Fuente')
  assert.equal(r.second_last_name, 'San Juan')
  assert.equal(r.first_name, 'Jose')
  assert.equal(r.document_issued_at, '2023-03-15')
})

test('NIE en la TIE', () => {
  const r = parseMrz(dni('E01234567', 'X1234567L', '900520', 'M', '300101', 'SMITH<<JOHN'))!
  assert.equal(r.document_type, 'NIE')
  assert.equal(r.document_number, 'X1234567L')
  assert.equal(r.document_support, 'E01234567')
  assert.equal(r.document_issued_at, '') // la TIE no sigue las reglas del DNI
})

test('corrige lo que el OCR suele confundir y avisa si no cuadra', () => {
  const good = dni('BAA123456', '48213765K', '880412', 'F', '310603', 'MARTIN<HERRERO<<LUCIA').split('\n')
  // Espacios, minúsculas, una O en lugar de un 0 en la fecha, «<» leídos como K y ruido alrededor.
  const noisy = ['REINO DE ESPAÑA', good[0].toLowerCase(), good[1].replace('880412', '88O412').replace('<<<', '<K<'), ' ' + good[2].split('').join(' ') + ' ', 'firma'].join('\n')
  const r = parseMrz(noisy)!
  assert.equal(r.birth_date, '1988-04-12')
  assert.equal(r.valid, true, r.invalid.join())

  const wrong = parseMrz(good.join('\n').replace('48213765K', '48213766K'))!
  assert.equal(wrong.valid, false)
  assert.deepEqual(wrong.invalid, ['composite'])
})

test('sin MRZ no devuelve nada', () => {
  assert.equal(parseMrz('DOCUMENTO NACIONAL DE IDENTIDAD\nAPELLIDOS MARTIN\nNOMBRE LUCIA'), null)
})

test('nacionalidades', () => {
  assert.equal(alpha2('ESP'), 'ES')
  assert.equal(alpha2('D<<'), 'DE')
  assert.equal(alpha2('GBR'), 'GB')
  assert.equal(alpha2('USA'), 'US')
  assert.equal(alpha2('XXX'), '')
})

/** Símbolos tal como los devolvió Tesseract con una foto de prueba: «texto:confianza:x0-x1». */
const sym = (line: string) => line.split(' ').map(t => { const [text, c, x] = t.split(':'); const [x0, x1] = x.split('-').map(Number); return { text, confidence: Number(c), x0, x1 } })

test('recompone las líneas por columnas (símbolos partidos, repetidos o que faltan)', () => {
  const l1 = sym('I:98:54-73 D:98:77-101 E:98:103-127 S:99:132-153 P:98:158-181 B:99:182-207 A:98:207-263 A:98:237-263 1:98:265-284 2:98:290-310 3:99:317-337 4:99:344-363 5:99:370-390 6:99:398-417 2:98:422-442 4:98:449-469 8:98:476-495 2:99:501-521 1:98:529-548 3:98:555-575 7:98:581-601 6:98:609-628 5:99:634-654 K:90:658-670 R:89:658-684 <:97:684-708 <:97:710-735 <:92:736-761 <:90:763-788 <:92:789-840')
  assert.equal(columnize(l1), 'IDESPBAA123456248213765K<<<<<<')
  // Los «<» que el OCR lee como K o L se corrigen antes por su forma (ocr.ts); aquí llegan ya como «<».
  const l3 = sym('M:98:49-77 A:98:49-130 R:98:104-129 T:98:131-154 I:98:159-178 N:99:181-208 <:96:208-233 H:97:235-260 E:99:262-286 R:99:290-315 R:99:288-365 E:99:342-367 R:99:367-395 O:98:394-419 <:91:419-430 <:93:420-445 <:98:444-458 <:89:446-471 L:98:474-498 U:98:499-525 C:99:527-550 I:98:555-575 A:98:577-606 <:93:604-629 <:89:631-656 <:96:657-682 <:96:684-709 <:97:710-735 <:94:736-761 <:95:763-788 <:93:789-814 <:93:816-841')
  assert.equal(columnize(l3), 'MARTIN<HERRERO<<LUCIA<<<<<<<<<')
})

test('las letras con la caja mal medida solo rellenan huecos', () => {
  // Pasaporte de prueba: «N» y «A» con cajas que abarcan varias letras; los «<» leídos como L o K ya corregidos.
  const l1 = sym('P:98:59-89 <:98:90-123 U:99:126-160 T:98:163-193 O:98:196-229 E:98:231-261 R:99:266-301 I:98:305-330 K:99:336-370 S:98:373-401 S:99:408-436 O:99:441-473 N:98:473-509 <:98:509-542 <:95:527-546 <:97:545-582 A:98:581-613 N:99:544-683 N:99:649-681 A:99:682-720 <:98:716-735 <:95:734-753 M:98:752-789 A:98:718-860 R:99:820-856 I:98:863-889 A:98:891-929 <:91:928-960 <:95:962-995 <:96:997-1030 <:96:1033-1065 <:97:1067-1100 <:97:1102-1135 <:97:1137-1170 <:97:1172-1205 <:95:1207-1240 <:97:1242-1274 <:96:1277-1310 <:97:1311-1344 <:96:1346-1379 <:95:1381-1414 <:96:1416-1449 <:95:1451-1484 <:94:1486-1519 <:94:1521-1554 <:89:1549-1563 <:96:1556-1588')
  assert.equal(columnize(l1), 'P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<')
})
