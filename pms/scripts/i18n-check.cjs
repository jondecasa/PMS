// Comprueba el diccionario: claves usadas (t, tn, lazy, __, trans_choice y etiquetas PHP)
// que faltan en lang/en.json y claves que ya no se usan. Sale con error si falta alguna.
// Uso: npm run i18n:check  [-- --write-missing fichero]
const root = require('path').resolve(__dirname, '..')
const req = m => require(require.resolve(m, { paths: [root] }))
const parser = req('@babel/parser'); const traverse = req('@babel/traverse').default
const fs = require('fs'); const path = require('path'); const { execSync } = require('child_process')

const keys = new Map() // clave -> primer sitio
const add = (k, where) => { if (k && /[A-Za-zÁÉÍÓÚáéíóúñÑ¿¡]/.test(k) && !keys.has(k)) keys.set(k, where) }

function walk(dir, ext, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name)
    if (e.isDirectory()) walk(p, ext, out); else if (ext.test(e.name)) out.push(p)
  }
  return out
}

// ---- TS/TSX
for (const f of walk(path.join(root, 'resources/js'), /\.(tsx?|ts)$/)) {
  if (f.endsWith('i18n.ts')) continue
  const src = fs.readFileSync(f, 'utf8')
  const ast = parser.parse(src, { sourceType: 'module', plugins: ['jsx', 'typescript'] })
  const rel = path.relative(root, f)
  traverse(ast, {
    CallExpression(p) {
      const c = p.node.callee
      if (c.type !== 'Identifier') return
      const a = p.node.arguments
      const lit = n => n && n.type === 'StringLiteral' ? n.value : null
      if (c.name === 't') add(lit(a[0]), rel)
      if (c.name === 'tn') { add(lit(a[1]), rel); add(lit(a[2]), rel) }
      if (c.name === 'lazy') {
        p.traverse({ StringLiteral(q) {
          if (q.parentPath.isObjectProperty() && q.parentPath.node.key === q.node) return
          const v = q.node.value
          if (/^#|^[a-z0-9_./-]+$/.test(v) || /^[A-Z0-9_]{1,6}$/.test(v)) return
          add(v, rel + ' (lazy)')
        } })
      }
    },
  })
}

// ---- PHP: __('...'), trans_choice('...')
for (const f of [...walk(path.join(root, 'app'), /\.php$/), ...walk(path.join(root, 'resources/views'), /\.php$/)]) {
  const src = fs.readFileSync(f, 'utf8')
  const rel = path.relative(root, f)
  for (const m of src.matchAll(/(?:__|trans_choice|@lang)\(\s*'((?:[^'\\]|\\.)*)'/g)) add(m[1].replace(/\\'/g, "'"), rel)
}

// ---- Constantes PHP con etiquetas
const php = `
require 'vendor/autoload.php';
$out = [];
foreach (App\\Modules\\Access\\Roles::PERMISSIONS as $v) $out[] = $v;
foreach (App\\Modules\\Access\\Roles::ROLES as $r) { $out[] = $r['label']; $out[] = $r['description']; }
foreach (App\\Modules\\Properties\\Models\\Property::TYPES as $v) $out[] = $v;
foreach (App\\Modules\\Reservations\\Models\\Payment::METHODS as $v) $out[] = $v;
foreach (App\\Modules\\Payments\\Models\\GuestPayment::STATUS as $v) $out[] = $v;
foreach (App\\Modules\\Billing\\SubscriptionCharge::STATUS as $v) $out[] = $v;
foreach (App\\Modules\\Products\\Models\\Product::PRICING as $v) $out[] = $v;
foreach (App\\Modules\\Properties\\Models\\UnitType::AMENITIES as $v) $out[] = $v;
foreach (App\\Modules\\BookingEngine\\BookingDesign::FONTS as $v) $out[] = $v;
foreach (App\\Modules\\BookingEngine\\BookingDesign::LAYOUTS as $v) $out[] = $v;
foreach (App\\Modules\\Rates\\Models\\RatePlan::BOARDS as $v) $out[] = $v;
foreach (App\\Modules\\Housekeeping\\Models\\HousekeepingTask::TASKS as $v) $out[] = $v;
foreach (App\\Modules\\Rates\\Models\\UnitCost::PER as $v) $out[] = $v;
foreach (App\\Modules\\Rates\\Tariffs::CHANNELS as $v) $out[] = $v;
foreach (App\\Modules\\Mail\\MailAlerts::KINDS as $v) $out[] = $v;
foreach (App\\Modules\\Loyalty\\Models\\LoyaltyLevel::MATCH as $v) $out[] = $v;
foreach (App\\Modules\\TouristTax\\TouristTax::REGIONS as $v) { $out[] = $v['label']; $out[] = $v['concept']; }
foreach (App\\Modules\\IneSurvey\\IneSurvey::SEGMENTS as $v) $out[] = $v[0];
foreach (App\\Modules\\IneSurvey\\IneSurvey::MISSING as $v) $out[] = $v;
foreach (App\\Http\\Controllers\\Web\\ActivityController::CATEGORIES as $v) $out[] = $v[0];
foreach (['TYPES', 'ACTIONS', 'AUTH', 'METHODS', 'FIELDS'] as $c) foreach (constant('App\\Http\\Controllers\\Web\\ActivityController::'.$c) as $v) $out[] = $v;
foreach (App\\Modules\\GuestEmails\\GuestEmails::KINDS as $k) foreach (App\\Modules\\GuestEmails\\GuestEmails::defaultText($k) as $v) $out[] = $v;
echo json_encode($out);`
const tmp = path.join(require('os').tmpdir(), 'i18n-consts.php')
fs.writeFileSync(tmp, '<?php chdir(' + JSON.stringify(root) + '); ' + php)
for (const v of JSON.parse(execSync(`php "${tmp}"`, { cwd: root }).toString())) add(v, 'php const')

const en = JSON.parse(fs.readFileSync(path.join(root, 'lang/en.json'), 'utf8'))
const missing = [...keys.keys()].filter(k => !(k in en))
const unused = Object.keys(en).filter(k => !keys.has(k))
console.log(`keys ${keys.size}, translated ${keys.size - missing.length}, missing ${missing.length}, unused ${unused.length}`)
if (unused.length) console.log('UNUSED:', unused.slice(0, 30))
const w = process.argv.indexOf('--write-missing')
if (w > 0) fs.writeFileSync(process.argv[w + 1], missing.map(k => JSON.stringify(k)).join('\n') + '\n')
else if (missing.length) console.log('MISSING:', missing)
if (missing.length) process.exitCode = 1
