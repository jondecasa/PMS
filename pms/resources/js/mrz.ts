/**
 * Lectura de la zona MRZ (las líneas con «<<<») de documentos de viaje según
 * el estándar ICAO 9303: DNI y tarjetas de identidad (TD1, 3 × 30), algunos
 * documentos antiguos (TD2, 2 × 36) y pasaportes (TD3, 2 × 44).
 *
 * Recibe el texto tal como lo da el OCR, busca las líneas de la MRZ, corrige
 * las confusiones típicas (O/0, I/1, B/8…) donde el campo solo puede llevar
 * cifras o letras y comprueba los dígitos de control. Sin dependencias: lo
 * usan el navegador y los tests de Node.
 */

export interface MrzResult {
  format: 'TD1' | 'TD2' | 'TD3'
  document_type: 'DNI' | 'NIE' | 'PASAPORTE'
  document_number: string
  /** Número de soporte del DNI/TIE español (el que va en la MRZ como número de documento). */
  document_support: string
  first_name: string
  last_name: string
  second_last_name: string
  nationality: string
  issuing_country: string
  birth_date: string
  expiry_date: string | null
  /** Solo para el DNI español, calculada a partir de la caducidad: hay que revisarla. */
  document_issued_at: string
  sex: 'M' | 'F' | 'X'
  /** Todos los dígitos de control cuadran. */
  valid: boolean
  /** Campos cuyo dígito de control no cuadra. */
  invalid: string[]
  lines: string[]
}

const VALUES: Record<string, number> = { '<': 0 }
for (let i = 0; i < 10; i++) VALUES[String(i)] = i
for (let i = 0; i < 26; i++) VALUES[String.fromCharCode(65 + i)] = 10 + i

/** Dígito de control ICAO: pesos 7, 3, 1. */
export function checkDigit(s: string): string {
  let sum = 0
  for (let i = 0; i < s.length; i++) sum += (VALUES[s[i]] ?? 0) * [7, 3, 1][i % 3]
  return String(sum % 10)
}

const TO_DIGIT: Record<string, string> = { O: '0', Q: '0', D: '0', U: '0', I: '1', L: '1', T: '1', Z: '2', B: '8', S: '5', G: '6' }
const TO_LETTER: Record<string, string> = { '0': 'O', '1': 'I', '2': 'Z', '5': 'S', '6': 'G', '8': 'B' }
const digits = (s: string) => s.replace(/[^0-9<]/g, c => TO_DIGIT[c] ?? c)
const letters = (s: string) => s.replace(/[0-9]/g, c => TO_LETTER[c] ?? c)

/** Una línea del OCR tal como podría ser en la MRZ (mayúsculas, sin espacios, «<» mal leídos). */
function clean(line: string): string {
  return line.toUpperCase()
    .replace(/[«‹＜ᐸ]/g, '<')
    .replace(/\s+/g, '')
    .replace(/[^A-Z0-9<]/g, '')
    // «<» que el OCR suele leer como K, C o L dentro de una ristra de «<».
    .replace(/<[KCL](?=<)/g, '<<').replace(/(?<=<)[KCL]</g, '<<')
}

const fit = (s: string, n: number) => (s.length >= n ? s.slice(0, n) : s + '<'.repeat(n - s.length))

export interface OcrSymbol { text: string; confidence: number; x0: number; x1: number }

/**
 * Recompone una línea de la MRZ a partir de los símbolos del OCR y su posición.
 * La letra de la MRZ (OCR-B) es de ancho fijo: cada símbolo cae en una columna,
 * y así se corrigen los símbolos partidos o repetidos que da Tesseract y los
 * «<» que se come (las columnas vacías son relleno).
 */
export function columnize(symbols: OcrSymbol[]): string {
  const syms = symbols.filter(s => s.text && s.x1 > s.x0)
  if (syms.length < 20) return syms.map(s => s.text).join('')
  const x0 = Math.min(...syms.map(s => s.x0)), x1 = Math.max(...syms.map(s => s.x1))
  const steps = syms.slice(1).map((s, i) => s.x0 - syms[i].x0).filter(d => d > 0).sort((a, b) => a - b)
  const raw = (x1 - x0) / (steps[Math.floor(steps.length / 2)] || 1)
  const n = [30, 36, 44].find(k => Math.abs(k - raw) <= Math.max(3, k * 0.1))
  if (!n) return syms.map(s => s.text).join('')
  const pitch = (x1 - x0) / n
  const cols: OcrSymbol[][] = Array.from({ length: n }, () => [])
  const col = (x: number) => Math.min(n - 1, Math.max(0, Math.floor((x - x0) / pitch)))
  const wide: OcrSymbol[] = []
  for (const s of syms) {
    const span = Math.round((s.x1 - s.x0) / pitch)
    if (span < 2) { cols[col((s.x0 + s.x1) / 2)].push(s); continue }
    // Un «<» ancho suele ser dos de relleno leídos como uno.
    if (s.text === '<') {
      const first = Math.round((s.x0 - x0) / pitch)
      for (let k = first; k < first + span && k < n; k++) cols[k].push(s)
    } else wide.push(s)
  }
  // Una letra con la caja mal medida (abarca varias) solo ocupa un hueco que haya en ella.
  for (const s of wide) {
    for (let k = col(s.x0 + pitch / 2); k <= col(s.x1 - pitch / 2); k++) if (!cols[k].length) { cols[k].push(s); break }
  }
  return cols.map(c => (c.length ? c.reduce((a, b) => (b.confidence > a.confidence ? b : a)).text : '<')).join('')
}

/** Busca las líneas de la MRZ en el texto del OCR. */
export function findMrz(text: string): { format: MrzResult['format']; lines: string[] } | null {
  const rows = text.split(/\r?\n/).map(clean).filter(l => l.length >= 25 && (l.match(/</g)?.length ?? 0) >= 2)
  // Pasaporte: P + país, y la segunda línea con fechas.
  for (let i = 0; i + 1 < rows.length; i++) {
    if (/^P[A-Z<]/.test(rows[i]) && rows[i].length >= 40 && rows[i + 1].length >= 40) return { format: 'TD3', lines: [fit(rows[i], 44), fit(rows[i + 1], 44)] }
  }
  // DNI y tarjetas: tres líneas de 30; la primera empieza por I, A o C.
  for (let i = 0; i + 2 < rows.length; i++) {
    if (/^[IAC][A-Z0-9<]/.test(rows[i]) && rows.slice(i, i + 3).every(l => l.length >= 27 && l.length <= 34)) {
      return { format: 'TD1', lines: rows.slice(i, i + 3).map(l => fit(l, 30)) }
    }
  }
  for (let i = 0; i + 1 < rows.length; i++) {
    if (/^[IAC][A-Z0-9<]/.test(rows[i]) && rows[i].length >= 33 && rows[i].length <= 40 && rows[i + 1].length >= 33) {
      return { format: 'TD2', lines: [fit(rows[i], 36), fit(rows[i + 1], 36)] }
    }
  }
  return null
}

const PARTICLES = new Set(['DE', 'DEL', 'LA', 'LAS', 'LOS', 'Y', 'I', 'SAN', 'SANTA', 'DA', 'DO', 'DOS', 'DAS', 'VAN', 'VON', 'DER', 'DI', 'DU', 'LE'])

/** «DE<LA<FUENTE<GARCIA» → ['De la Fuente', 'Garcia']: las partículas van con el apellido que sigue. */
function splitSurnames(words: string[]): string[] {
  const out: string[] = []
  let pending: string[] = []
  for (const w of words) {
    pending.push(w)
    if (!PARTICLES.has(w)) { out.push(pending.join(' ')); pending = [] }
  }
  if (pending.length) out.push(pending.join(' '))
  return out
}

const title = (s: string) => s.toLowerCase().replace(/(^|[\s'-])(\p{L})/gu, (_, a: string, b: string) => a + b.toUpperCase())
  .replace(/\b(De|Del|La|Las|Los|Y|Da|Do|Dos|Das|Van|Von|Der|Di|Du|Le)\b(?=\s)/g, w => w.toLowerCase())
  .replace(/^(\p{Ll})/u, c => c.toUpperCase())

function names(field: string): { surnames: string[]; given: string } {
  const f = letters(field).replace(/<+$/, '')
  const cut = f.indexOf('<<')
  const sur = cut < 0 ? f : f.slice(0, cut), giv = cut < 0 ? '' : f.slice(cut + 2)
  return { surnames: sur.split('<').filter(Boolean), given: giv.split('<').filter(Boolean).join(' ') }
}

/** YYMMDD → YYYY-MM-DD. Las de nacimiento no pueden ser futuras; las de caducidad son de este siglo. */
function date(yymmdd: string, kind: 'birth' | 'expiry'): string | null {
  if (!/^\d{6}$/.test(yymmdd)) return null
  const yy = Number(yymmdd.slice(0, 2)), mm = Number(yymmdd.slice(2, 4)), dd = Number(yymmdd.slice(4, 6))
  if (mm < 1 || mm > 12 || dd < 1 || dd > 31) return null
  const now = new Date().getUTCFullYear() % 100
  const year = kind === 'birth' ? (yy > now ? 1900 + yy : 2000 + yy) : 2000 + yy
  return `${year}-${yymmdd.slice(2, 4)}-${yymmdd.slice(4, 6)}`
}

/**
 * Fecha de expedición del DNI español: caduca el mismo día y mes en que se
 * expidió, a los 5 años (menores de 30), 10 (de 30 a 69) o 2 (menores de 5).
 */
function dniIssued(birth: string, expiry: string | null): string {
  if (!expiry || !birth) return ''
  for (const years of [10, 5, 2]) {
    const issued = `${Number(expiry.slice(0, 4)) - years}${expiry.slice(4)}`
    const age = Number(issued.slice(0, 4)) - Number(birth.slice(0, 4)) - (issued.slice(5) < birth.slice(5) ? 1 : 0)
    if ((years === 10 && age >= 30 && age < 70) || (years === 5 && age >= 5 && age < 30) || (years === 2 && age < 5)) return issued
  }
  return ''
}

const DNI_NIE = /^[0-9XYZ]\d{7}[A-Z]$/

/** Lee la MRZ de un texto de OCR. Null si no hay ninguna. */
export function parseMrz(text: string): MrzResult | null {
  const found = findMrz(text)
  if (!found) return null
  const { format, lines } = found
  const invalid: string[] = []
  const check = (name: string, value: string, digit: string) => { if (checkDigit(value) !== digits(digit)) invalid.push(name) }

  let issuing: string, number: string, nationality: string, birth: string, sex: string, expiry: string, optional: string, nameField: string
  if (format === 'TD1') {
    const [l1, l2, l3] = lines
    issuing = letters(l1.slice(2, 5)); number = l1.slice(5, 14); optional = l1.slice(15, 30)
    check('document_number', number, l1[14])
    birth = digits(l2.slice(0, 6)); check('birth_date', birth, l2[6])
    sex = l2[7]; expiry = digits(l2.slice(8, 14)); check('expiry_date', expiry, l2[14])
    nationality = letters(l2.slice(15, 18))
    const composite = l1.slice(5, 30) + birth + l2[6] + expiry + l2[14] + l2.slice(18, 29)
    if (checkDigit(composite) !== digits(l2[29])) invalid.push('composite')
    nameField = l3
  } else {
    const [l1, l2] = lines
    const long = format === 'TD3'
    issuing = letters(l1.slice(2, 5)); nameField = l1.slice(5)
    number = l2.slice(0, 9); check('document_number', number, l2[9])
    nationality = letters(l2.slice(10, 13))
    birth = digits(l2.slice(13, 19)); check('birth_date', birth, l2[19])
    sex = l2[20]; expiry = digits(l2.slice(21, 27)); check('expiry_date', expiry, l2[27])
    optional = l2.slice(28, long ? 42 : 35)
    if (long && optional.replace(/</g, '') && checkDigit(optional) !== digits(l2[42]) && l2[42] !== '<') invalid.push('personal_number')
    const composite = long
      ? number + l2[9] + birth + l2[19] + expiry + l2[27] + l2.slice(28, 43)
      : number + l2[9] + birth + l2[19] + expiry + l2[27] + l2.slice(28, 35)
    if (checkDigit(composite) !== digits(l2[long ? 43 : 35])) invalid.push('composite')
  }

  const docNumber = number.replace(/</g, '')
  const opt = optional.replace(/</g, '')
  const { surnames, given } = names(nameField)
  const parts = splitSurnames(surnames)
  const spanishId = issuing === 'ESP' && format !== 'TD3'
  // En el DNI y la TIE españoles el número de la MRZ es el del soporte; el DNI/NIE va en el campo opcional.
  const idNumber = spanishId && DNI_NIE.test(opt.slice(0, 9)) ? opt.slice(0, 9) : ''
  const birthDate = date(birth, 'birth') ?? ''
  const expiryDate = date(expiry, 'expiry')

  return {
    format,
    document_type: format === 'TD3' ? 'PASAPORTE' : idNumber && /^[XYZ]/.test(idNumber) ? 'NIE' : spanishId ? 'DNI' : 'PASAPORTE',
    document_number: idNumber || docNumber,
    document_support: idNumber ? docNumber : '',
    first_name: title(given),
    // Los españoles llevan dos apellidos; el resto, todo junto en el primero.
    last_name: title(spanishId || nationality === 'ESP' ? (parts[0] ?? '') : parts.join(' ')),
    second_last_name: spanishId || nationality === 'ESP' ? title(parts.slice(1).join(' ')) : '',
    nationality: alpha2(nationality),
    issuing_country: alpha2(issuing),
    birth_date: birthDate,
    expiry_date: expiryDate,
    document_issued_at: spanishId && !idNumber.match(/^[XYZ]/) ? dniIssued(birthDate, expiryDate) : '',
    sex: sex === 'M' ? 'M' : sex === 'F' ? 'F' : 'X',
    valid: invalid.length === 0 && !!birthDate,
    invalid,
    lines,
  }
}

/** ISO 3166 alfa-3 (el de la MRZ) → alfa-2. */
export function alpha2(code: string): string {
  const c = code.replace(/</g, '')
  return SPECIAL[c] ?? A3[c] ?? ''
}

// Códigos propios de la MRZ: Alemania es «D», y los británicos tienen varios.
const SPECIAL: Record<string, string> = { D: 'DE', GBD: 'GB', GBN: 'GB', GBO: 'GB', GBP: 'GB', GBS: 'GB', RKS: 'XK', EUE: '' }

const A3: Record<string, string> = Object.fromEntries(
  ('AFG AF ALA AX ALB AL DZA DZ ASM AS AND AD AGO AO AIA AI ATA AQ ATG AG ARG AR ARM AM ABW AW AUS AU AUT AT AZE AZ BHS BS BHR BH '
  + 'BGD BD BRB BB BLR BY BEL BE BLZ BZ BEN BJ BMU BM BTN BT BOL BO BES BQ BIH BA BWA BW BVT BV BRA BR IOT IO BRN BN BGR BG BFA BF '
  + 'BDI BI CPV CV KHM KH CMR CM CAN CA CYM KY CAF CF TCD TD CHL CL CHN CN CXR CX CCK CC COL CO COM KM COG CG COD CD COK CK CRI CR '
  + 'CIV CI HRV HR CUB CU CUW CW CYP CY CZE CZ DNK DK DJI DJ DMA DM DOM DO ECU EC EGY EG SLV SV GNQ GQ ERI ER EST EE SWZ SZ ETH ET '
  + 'FLK FK FRO FO FJI FJ FIN FI FRA FR GUF GF PYF PF ATF TF GAB GA GMB GM GEO GE DEU DE GHA GH GIB GI GRC GR GRL GL GRD GD GLP GP '
  + 'GUM GU GTM GT GGY GG GIN GN GNB GW GUY GY HTI HT HMD HM VAT VA HND HN HKG HK HUN HU ISL IS IND IN IDN ID IRN IR IRQ IQ IRL IE '
  + 'IMN IM ISR IL ITA IT JAM JM JPN JP JEY JE JOR JO KAZ KZ KEN KE KIR KI PRK KP KOR KR KWT KW KGZ KG LAO LA LVA LV LBN LB LSO LS '
  + 'LBR LR LBY LY LIE LI LTU LT LUX LU MAC MO MDG MG MWI MW MYS MY MDV MV MLI ML MLT MT MHL MH MTQ MQ MRT MR MUS MU MYT YT MEX MX '
  + 'FSM FM MDA MD MCO MC MNG MN MNE ME MSR MS MAR MA MOZ MZ MMR MM NAM NA NRU NR NPL NP NLD NL NCL NC NZL NZ NIC NI NER NE NGA NG '
  + 'NIU NU NFK NF MKD MK MNP MP NOR NO OMN OM PAK PK PLW PW PSE PS PAN PA PNG PG PRY PY PER PE PHL PH PCN PN POL PL PRT PT PRI PR '
  + 'QAT QA REU RE ROU RO RUS RU RWA RW BLM BL SHN SH KNA KN LCA LC MAF MF SPM PM VCT VC WSM WS SMR SM STP ST SAU SA SEN SN SRB RS '
  + 'SYC SC SLE SL SGP SG SXM SX SVK SK SVN SI SLB SB SOM SO ZAF ZA SGS GS SSD SS ESP ES LKA LK SDN SD SUR SR SJM SJ SWE SE CHE CH '
  + 'SYR SY TWN TW TJK TJ TZA TZ THA TH TLS TL TGO TG TKL TK TON TO TTO TT TUN TN TUR TR TKM TM TCA TC TUV TV UGA UG UKR UA ARE AE '
  + 'GBR GB USA US UMI UM URY UY UZB UZ VUT VU VEN VE VNM VN VGB VG VIR VI WLF WF ESH EH YEM YE ZMB ZM ZWE ZW')
    .split(' ').reduce<[string, string][]>((acc, v, i, all) => (i % 2 ? acc : [...acc, [v, all[i + 1]]]), []),
)
