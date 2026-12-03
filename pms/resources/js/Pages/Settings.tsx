import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import { eur } from '../lib'
import PricingCalculator, { groupLines, lineLabel, type PriceListData } from '../components/PricingCalculator'

interface QuoteData {
  units: number; cycle: string; base_fee: string; variable: string; monthly: string; gross: string; discount: string
  net: string; vat: string; total: string; per_unit: string | null
  lines: { from: number; to: number; units: number; unit_price: string; subtotal: string }[]
}
interface Sub {
  units: number; properties: number; cycle: string
  price_list: PriceListData; quote: QuoteData; annual: QuoteData; newer_price_list: PriceListData | null
  history: { period: string; billable_units: number; properties: number; monthly_amount: string; price_list: string }[]
  billing: {
    mode: 'stripe' | 'simulated'; status: 'no_method' | 'active' | 'past_due'; payment_method: string | null; email: string | null
    charges: { id: number; period: string; net: string; vat: string; total: string; status: string; status_label: string; hosted_invoice_url: string | null; failure_message: string | null; invoice_number: string | null }[]
    details: { name: string | null; tax_id: string | null; address: string | null; country: string; custom: boolean } | null
  }
}

// ---------- cobros a huéspedes ----------

interface PayAccount {
  provider: 'stripe' | 'redsys'; status: 'pending' | 'active' | 'disabled'; stripe_account_id: string | null
  redsys_merchant_code: string | null; redsys_terminal: string | null; environment: 'test' | 'live'; summary: string; has_secret: boolean
}
interface PayItem {
  entity: { id: string; name: string; tax_id: string | null }
  account: PayAccount | null
  properties: { property: { id: string; name: string }; account: PayAccount | null }[]
}

/**
 * Dónde cobra cada sociedad (y, si se quiere, cada alojamiento) los pagos con
 * tarjeta de sus huéspedes. El dinero va directo a su cuenta; el PMS no cobra comisión.
 */
function GuestPaymentAccounts({ items, mode }: { items: PayItem[]; mode: 'stripe' | 'simulated' }) {
  return (
    <section className="settings">
      <p className="muted">
        Cada sociedad cobra en su propia cuenta: <b>Stripe</b> (conectas tu cuenta de Stripe) o <b>Redsys</b> (el TPV virtual que te da tu banco).
        Un alojamiento puede tener además <b>su propia cuenta</b> (por ejemplo, su TPV): entonces cobra en ella y no en la de su sociedad.
        El dinero de tus huéspedes va directo a tu banco. El PMS no lo toca ni cobra comisión.
      </p>
      {mode === 'simulated' && <p className="banner warn-banner">Stripe en modo simulado (sin STRIPE_SECRET): la conexión y los pagos con Stripe se simulan. Redsys puede usar su entorno de pruebas real.</p>}
      {items.map(it => (
        <article key={it.entity.id} className="card">
          <header>
            <div>
              <h2>{it.entity.name}</h2>
              <p className="muted small">NIF {it.entity.tax_id ?? '—'} · cuenta general de la sociedad</p>
            </div>
            <PayStatus a={it.account} />
          </header>
          <PayAccountEditor a={it.account} base={`/configuracion/cobros/${it.entity.id}`} />
          {it.properties.length > 0 && (
            <div className="pay-props">
              <h3 className="small muted">Alojamientos de esta sociedad</h3>
              {it.properties.map(p => <PropertyPayRow key={p.property.id} p={p} entityAccount={it.account} />)}
            </div>
          )}
        </article>
      ))}
    </section>
  )
}

function PayStatus({ a }: { a: PayAccount | null }) {
  const active = a?.status === 'active'
  return (
    <span className={`charge-st ${active ? 'paid' : a?.status === 'pending' ? 'open' : ''}`}>
      {active ? 'Cobrando' : a?.status === 'pending' ? 'Alta pendiente' : 'Sin configurar'}
    </span>
  )
}

/** Un alojamiento: usa la cuenta de su sociedad o tiene una propia. */
function PropertyPayRow({ p, entityAccount }: { p: PayItem['properties'][number]; entityAccount: PayAccount | null }) {
  const own = p.account && p.account.status !== 'disabled' ? p.account : null
  const [open, setOpen] = useState(false)
  const base = `/configuracion/cobros/alojamiento/${p.property.id}`
  return (
    <div className="pay-prop">
      <div className="row gap wrap pay-prop-head">
        <b>{p.property.name}</b>
        {own
          ? <><PayStatus a={own} /><span className="small">Cuenta propia · {own.summary}</span></>
          : <span className="small muted">Cobra en la cuenta de la sociedad{entityAccount?.status === 'active' ? ` (${entityAccount.summary})` : ' (sin configurar)'}</span>}
        <span className="spacer" />
        {own
          ? <button className="btn sm ghost" onClick={() => confirm(`¿Quitar la cuenta propia de ${p.property.name}? Volverá a cobrar en la de su sociedad.`) && router.delete(base, { preserveScroll: true })}>Usar la de la sociedad</button>
          : !open && <button className="btn sm ghost" onClick={() => setOpen(true)}>Cuenta propia…</button>}
      </div>
      {(own || open) && <PayAccountEditor a={own} base={base} onCancel={own ? undefined : () => setOpen(false)} compact />}
    </div>
  )
}

/** Alta o cambio de una cuenta de cobro (Stripe o Redsys) en la ruta base indicada. */
function PayAccountEditor({ a, base, onCancel, compact }: { a: PayAccount | null; base: string; onCancel?: () => void; compact?: boolean }) {
  const [choice, setChoice] = useState<'stripe' | 'redsys' | null>(null)
  const f = useForm({
    merchant_code: a?.redsys_merchant_code ?? '', terminal: a?.redsys_terminal ?? '1', secret: '', environment: a?.environment ?? 'test', use_test: false,
  })
  const active = a?.status === 'active'
  const configured = a && a.status !== 'disabled'
  const saveRedsys = (useTest: boolean) => {
    f.transform(d => ({ ...d, use_test: useTest }))
    f.put(`${base}/redsys`, { preserveScroll: true, onSuccess: () => setChoice(null) })
  }

  return (
    <div className={compact ? 'pay-editor compact' : 'pay-editor'}>
      {configured && !compact && <p className="small">{a.summary}</p>}
      {(!configured || choice) ? (
        <>
          <div className="row gap wrap">
            <div className="seg" role="radiogroup" aria-label="Pasarela">
              <button className={`btn sm ghost ${choice === 'stripe' ? 'on' : ''}`} onClick={() => setChoice('stripe')}>Stripe</button>
              <button className={`btn sm ghost ${choice === 'redsys' ? 'on' : ''}`} onClick={() => setChoice('redsys')}>Redsys</button>
            </div>
            {(choice || onCancel) && <button className="btn sm ghost" onClick={() => { setChoice(null); if (!configured) onCancel?.() }}>Cancelar</button>}
          </div>
          {choice === 'stripe' && (
            <div className="role-box">
              <p className="role-help">Te llevamos a Stripe para conectar tu cuenta (o crearla): datos de la empresa e IBAN. Las comisiones de Stripe las cobra Stripe; el PMS no añade ninguna.</p>
              <button className="btn sm primary" onClick={() => router.post(`${base}/stripe`)}>Conectar con Stripe</button>
            </div>
          )}
          {choice === 'redsys' && (
            <form className="grid2" onSubmit={e => { e.preventDefault(); saveRedsys(false) }}>
              <label>Nº de comercio (FUC)<input inputMode="numeric" value={f.data.merchant_code} onChange={e => f.setData('merchant_code', e.target.value)} />{f.errors.merchant_code && <span className="err">{f.errors.merchant_code}</span>}</label>
              <label>Terminal<input inputMode="numeric" value={f.data.terminal} onChange={e => f.setData('terminal', e.target.value)} />{f.errors.terminal && <span className="err">{f.errors.terminal}</span>}</label>
              <label className="span2">Clave secreta SHA-256 {a?.has_secret && <small className="muted">(guardada; déjala vacía para no cambiarla)</small>}
                <input type="password" autoComplete="off" value={f.data.secret} onChange={e => f.setData('secret', e.target.value)} />
                {f.errors.secret && <span className="err">{f.errors.secret}</span>}
              </label>
              <label>Entorno
                <select value={f.data.environment} onChange={e => f.setData('environment', e.target.value as 'test' | 'live')}>
                  <option value="test">Pruebas</option><option value="live">Real</option>
                </select>
              </label>
              <p className="small muted span2">Los datos te los da tu banco con el TPV virtual. La clave se guarda cifrada con la clave de tu cuenta.</p>
              <div className="row gap wrap span2">
                <button className="btn sm primary" disabled={f.processing}>Guardar Redsys</button>
                <button type="button" className="btn sm ghost" disabled={f.processing} onClick={() => saveRedsys(true)}>Usar datos de prueba de Redsys</button>
              </div>
            </form>
          )}
        </>
      ) : (
        <div className="row gap wrap">
          {a?.provider === 'stripe' && a.status === 'pending' && (
            <button className="btn sm primary" onClick={() => router.post(`${base}/stripe`)}>Completar alta en Stripe</button>
          )}
          <button className="btn sm ghost" onClick={() => setChoice(a?.provider ?? 'stripe')}>Cambiar</button>
          {active && !compact && <button className="btn sm ghost" onClick={() => router.delete(base, { preserveScroll: true })}>Desactivar</button>}
        </div>
      )}
    </div>
  )
}

// ---------- suscripción ----------

/** Datos fiscales con los que se emite la factura de la suscripción. */
function BillingDetails({ d }: { d: NonNullable<Sub['billing']['details']> }) {
  const [open, setOpen] = useState(false)
  const f = useForm({ billing_name: d.name ?? '', billing_tax_id: d.tax_id ?? '', billing_address: d.address ?? '', billing_country: d.country ?? 'ES' })
  return (
    <div className="role-box">
      <p className="role-help">
        <b>Facturamos a:</b> {d.name ?? '—'} · NIF {d.tax_id ?? <span className="err">sin NIF</span>}{d.address ? ` · ${d.address}` : ''}
        {!d.custom && d.tax_id && ' (tomado de tu primera sociedad)'}
      </p>
      {!d.tax_id && <p className="err">Sin NIF solo podemos emitir factura simplificada (hasta 400 €). Añade tus datos fiscales.</p>}
      {!open ? (
        <button className="btn sm ghost" onClick={() => setOpen(true)}>Cambiar datos de facturación</button>
      ) : (
        <form className="grid2" onSubmit={e => { e.preventDefault(); f.put('/configuracion/suscripcion/datos', { preserveScroll: true, onSuccess: () => setOpen(false) }) }}>
          <label>Razón social<input value={f.data.billing_name} onChange={e => f.setData('billing_name', e.target.value)} /><Err m={f.errors.billing_name} /></label>
          <label>NIF<input value={f.data.billing_tax_id} onChange={e => f.setData('billing_tax_id', e.target.value.toUpperCase())} /><Err m={f.errors.billing_tax_id} /></label>
          <label className="span2">Dirección fiscal<input value={f.data.billing_address} onChange={e => f.setData('billing_address', e.target.value)} /></label>
          <div className="row gap span2">
            <button className="btn sm primary" disabled={f.processing}>Guardar</button>
            <button type="button" className="btn sm ghost" onClick={() => setOpen(false)}>Cancelar</button>
          </div>
        </form>
      )}
    </div>
  )
}

/** Cobro con Stripe: método de pago, portal y recibos mensuales. */
function Billing({ b }: { b: Sub['billing'] }) {
  const [busy, setBusy] = useState(false)
  const go = (url: string) => { setBusy(true); router.post(url, {}, { onFinish: () => setBusy(false) }) }
  const portalSim = typeof location !== 'undefined' && location.search.includes('portal=simulado')
  return (
    <section className="billing-box">
      <h2>Cobro</h2>
      {b.mode === 'simulated' && <p className="banner warn-banner">Stripe en modo simulado: no se hacen cobros reales. Configura STRIPE_SECRET para usar Stripe.</p>}
      {b.status === 'past_due' && <p className="banner danger-banner">No hemos podido cobrar tu última cuota. Actualiza el método de pago y lo reintentaremos.</p>}
      {portalSim && <p className="banner">Portal de Stripe (simulado): con Stripe real aquí cambiarías la tarjeta y descargarías los recibos.</p>}
      <div className="row gap wrap">
        <span><b>Método de pago:</b> {b.payment_method ?? 'ninguno'}{b.email ? ` · recibos a ${b.email}` : ''}</span>
        <button className="btn sm primary" disabled={busy} onClick={() => go('/configuracion/suscripcion/metodo-pago')}>{b.payment_method ? 'Cambiar método de pago' : 'Añadir tarjeta o domiciliación'}</button>
        {b.payment_method && <button className="btn sm ghost" disabled={busy} onClick={() => go('/configuracion/suscripcion/portal')}>Recibos y datos de pago</button>}
      </div>
      {b.details && <BillingDetails d={b.details} />}
      {b.charges.length > 0 && (
        <table className="data">
          <thead><tr><th>Mes</th><th>Factura</th><th className="num">Base</th><th className="num">IVA</th><th className="num">Total</th><th>Estado</th></tr></thead>
          <tbody>
            {b.charges.map(c => (
              <tr key={c.period}>
                <td>{c.period}</td>
                <td>{c.invoice_number ? <Link href={`/configuracion/suscripcion/facturas/${c.id}`}>{c.invoice_number}</Link> : <span className="muted">—</span>}</td>
                <td className="num">{eur(c.net)}</td><td className="num">{eur(c.vat)}</td><td className="num">{eur(c.total)}</td>
                <td>
                  <span className={`charge-st ${c.status}`}>{c.status_label}</span>
                  {c.failure_message && <small className="muted"> · {c.failure_message}</small>}
                  {c.hosted_invoice_url && <> · <a href={c.hosted_invoice_url} target="_blank" rel="noreferrer">recibo</a></>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  )
}

function Subscription({ s }: { s: Sub }) {
  const q = s.quote
  return (
    <section className="settings">
      <p className="muted">
        Tu suscripción es una cuota fija más un precio por unidad (habitación o apartamento) que baja por tramos cuanto más grande es tu alojamiento,
        sin bajar nunca de {eur(s.price_list.floor_per_unit)} por unidad. Se cuentan las unidades de todos tus alojamientos.
      </p>
      <div className="sub-head">
        <div className="kpi"><small>Unidades facturables</small><b>{s.units}</b><span>en {s.properties} {s.properties === 1 ? 'alojamiento' : 'alojamientos'}</span></div>
        <div className="kpi"><small>Cuota mensual</small><b>{eur(q.monthly)}</b><span>+ IVA ({s.price_list.vat_rate.replace('.00', '')} %)</span></div>
        <div className="kpi"><small>Por unidad</small><b>{q.per_unit ? eur(q.per_unit) : '—'}</b><span>de media al mes</span></div>
        <div className="kpi"><small>Con pago anual</small><b>{eur(s.annual.net)}</b><span>al año, ahorras {eur(s.annual.discount)}</span></div>
      </div>

      <table className="folio calc-lines">
        <tbody>
          <tr><td>Cuota fija</td><td className="num">{eur(q.base_fee)}</td></tr>
          {groupLines(q.lines.map(l => ({ ...l, price: parseFloat(l.unit_price), subtotal: parseFloat(l.subtotal) }))).map(l => (
            <tr key={l.from}><td>{lineLabel(l)}</td><td className="num">{eur(l.subtotal)}</td></tr>
          ))}
          <tr className="tot"><td>Total mensual (sin IVA)</td><td className="num">{eur(q.monthly)}</td></tr>
        </tbody>
      </table>
      <p className="small muted">Tarifa: {s.price_list.name}. Se mantiene aunque cambien los precios para clientes nuevos.</p>
      {s.newer_price_list && <p className="banner warn-banner">Hay una tarifa más reciente ({s.newer_price_list.name}). Tu precio no cambia salvo que lo acordemos.</p>}

      <h2>¿Y si creces?</h2>
      <PricingCalculator pl={s.price_list} initial={Math.max(1, s.units)} current={s.units} />

      <Billing b={s.billing} />

      {s.history.length > 0 && (
        <>
          <h2>Histórico</h2>
          <table className="data">
            <thead><tr><th>Mes</th><th className="num">Unidades</th><th className="num">Alojamientos</th><th className="num">Cuota (sin IVA)</th></tr></thead>
            <tbody>
              {s.history.map(h => (
                <tr key={h.period}><td>{h.period}</td><td className="num">{h.billable_units}</td><td className="num">{h.properties}</td><td className="num">{eur(h.monthly_amount)}</td></tr>
              ))}
            </tbody>
          </table>
        </>
      )}
    </section>
  )
}

interface Entity { id: string; name: string; tax_id: string | null; address: string | null; postal_code: string | null; city: string | null; province: string | null; properties_count: number }
interface PType { id: string; name: string; capacity: number; base_rate: string; description: string | null; units_count: number; properties: string[] }
interface PUnit {
  id: string; name: string; unit_type_id: string; base_rate: string | null; maintenance: boolean; maintenance_reason: string | null
  maintenance_since: string | null; housekeeping_status: string; upcoming_count: number
}
interface Prop { id: string; name: string; type: string; legal_entity_id: string | null; ses_establishment_code: string | null; address: string | null; city: string | null; province: string | null; invoice_prefix: string | null; units: PUnit[] }
interface User { id: number; name: string; email: string; role: string; all_properties: boolean; property_ids: string[] }

interface Role { label: string; description: string }

interface Props {
  entities: Entity[]
  properties: Prop[]
  unit_types: PType[]
  users: User[]
  types: Record<string, string>
  roles: Record<string, Role>
  permissions: Record<string, string[]>
  permission_labels: Record<string, string>
  subscription: Sub
  payment_accounts: PayItem[]
  payments_mode: 'stripe' | 'simulated'
}

const TABS = [['alojamientos', 'Alojamientos'], ['sociedades', 'Sociedades fiscales'], ['equipo', 'Equipo'], ['cobros', 'Cobros a huéspedes'], ['suscripcion', 'Suscripción']] as const
type Tab = (typeof TABS)[number][0]

/** Configuración del cliente: solo administradores. */
export default function Settings(props: Props) {
  const [tab, setTab] = useState<Tab>(() => (new URLSearchParams(location.search).get('tab') as Tab) || 'alojamientos')
  return (
    <Layout title="Configuración">
      <div className="seg tabs" role="tablist">
        {TABS.map(([k, label]) => (
          <button key={k} role="tab" aria-selected={tab === k} className={`btn ghost ${tab === k ? 'on' : ''}`} onClick={() => setTab(k)}>{label}</button>
        ))}
      </div>
      {tab === 'alojamientos' && <Properties {...props} />}
      {tab === 'sociedades' && <Entities {...props} />}
      {tab === 'equipo' && <Team {...props} />}
      {tab === 'cobros' && <GuestPaymentAccounts items={props.payment_accounts} mode={props.payments_mode} />}
      {tab === 'suscripcion' && <Subscription s={props.subscription} />}
    </Layout>
  )
}

const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)

// ---------- alojamientos ----------

function Properties({ properties, entities, types, unit_types }: Props) {
  const [editing, setEditing] = useState<Prop | 'new' | null>(null)
  return (
    <section className="settings">
      <p className="muted">Cada alojamiento tiene su planning, sus unidades y su código de SES.Hospedajes, y factura a través de su sociedad fiscal. Las tipologías son comunes a todos tus alojamientos.</p>
      {entities.length === 0 && <p className="banner warn-banner">Crea antes una sociedad fiscal.</p>}

      <UnitTypes types={unit_types} properties={properties} />

      {properties.map(p => (
        <article key={p.id} className="card prop-block">
          <header>
            <div>
              <h2>{p.name}</h2>
              <p className="muted small">
                {types[p.type]} · {entities.find(e => e.id === p.legal_entity_id)?.name ?? 'sin sociedad'}{p.city ? ` · ${p.city}` : ''} · SES {p.ses_establishment_code || 'sin código'}
                {p.invoice_prefix && ` · serie de facturas ${p.invoice_prefix}`}
                {' · '}{p.units.length} {p.units.length === 1 ? 'unidad' : 'unidades'}
                {p.units.some(u => u.maintenance) && <> · <span className="mnt-tag">{p.units.filter(u => u.maintenance).length} en mantenimiento</span></>}
              </p>
            </div>
            <button className="btn sm ghost" onClick={() => setEditing(p)}>Editar alojamiento</button>
          </header>
          <UnitsTable property={p} types={unit_types} />
          <NewUnits property={p} types={unit_types} />
        </article>
      ))}
      {entities.length > 0 && <button className="btn primary" onClick={() => setEditing('new')}>Nuevo alojamiento</button>}
      {editing && <PropertyForm p={editing === 'new' ? null : editing} entities={entities} types={types} onDone={() => setEditing(null)} />}
    </section>
  )
}

const opts = { preserveScroll: true, preserveState: true }

/** Catálogo de tipologías de la cuenta: se reutilizan en todos los alojamientos. */
function UnitTypes({ types, properties }: { types: PType[]; properties: Prop[] }) {
  const [editing, setEditing] = useState<PType | 'new' | null>(null)
  const used = (t: PType) => t.properties.map(id => properties.find(p => p.id === id)?.name).filter(Boolean).join(', ')
  return (
    <article className="card">
      <header>
        <div>
          <h2>Tipologías</h2>
          <p className="muted small">Capacidad y precio base por noche. Cada unidad puede tener su propio precio.</p>
        </div>
        <button className="btn sm primary" onClick={() => setEditing('new')}>Nueva tipología</button>
      </header>
      {types.length === 0 ? <p className="muted small">Aún no hay tipologías. Crea la primera (por ejemplo «Doble» o «Apartamento 4 pax»).</p> : (
        <table className="data">
          <thead><tr><th>Tipología</th><th className="num">Capacidad</th><th className="num">Precio base</th><th>Se usa en</th><th className="num">Unidades</th><th /></tr></thead>
          <tbody>
            {types.map(t => (
              <tr key={t.id}>
                <td><b>{t.name}</b>{t.description && <div className="muted small">{t.description}</div>}</td>
                <td className="num">{t.capacity} pax</td>
                <td className="num">{eur(t.base_rate)}</td>
                <td className="small">{used(t) || <span className="muted">Ningún alojamiento</span>}</td>
                <td className="num">{t.units_count}</td>
                <td className="num nowrap">
                  <button className="btn sm ghost" onClick={() => setEditing(t)}>Editar</button>
                  {t.units_count === 0 && (
                    <button className="btn sm ghost" onClick={() => confirm(`¿Borrar la tipología ${t.name}?`) && router.delete(`/configuracion/tipologias/${t.id}`, opts)}>Borrar</button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {editing && <UnitTypeForm t={editing === 'new' ? null : editing} onDone={() => setEditing(null)} />}
    </article>
  )
}

function UnitTypeForm({ t, onDone }: { t: PType | null; onDone: () => void }) {
  const f = useForm({ name: t?.name ?? '', capacity: t?.capacity ?? 2, base_rate: t?.base_rate ?? '', description: t?.description ?? '' })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const o = { ...opts, onSuccess: onDone }
    t ? f.put(`/configuracion/tipologias/${t.id}`, o) : f.post('/configuracion/tipologias', o)
  }
  return (
    <form className="panel-form inline" onSubmit={submit}>
      <h3>{t ? `Editar ${t.name}` : 'Nueva tipología'}</h3>
      <div className="grid2">
        <label>Nombre<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder="Apartamento 2 dormitorios" autoFocus /><Err m={f.errors.name} /></label>
        <label>Capacidad (pax)<input type="number" min={1} max={50} value={f.data.capacity} onChange={e => f.setData('capacity', +e.target.value)} /><Err m={f.errors.capacity} /></label>
        <label>Precio base / noche (€)<input inputMode="decimal" value={f.data.base_rate} onChange={e => f.setData('base_rate', e.target.value.replace(',', '.'))} /><Err m={f.errors.base_rate} /></label>
        <label>Descripción (opcional)<input value={f.data.description} onChange={e => f.setData('description', e.target.value)} placeholder="Cama de matrimonio, baño privado" /><Err m={f.errors.description} /></label>
      </div>
      {t && t.units_count > 0 && <small className="muted">Los cambios de precio afectan a las reservas nuevas de las {t.units_count} unidades que no tienen precio propio. Las reservas hechas no cambian.</small>}
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>Guardar</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>Cancelar</button>
      </div>
    </form>
  )
}

/** Unidades de un alojamiento: editar, ordenar, mantenimiento y borrar. */
function UnitsTable({ property, types }: { property: Prop; types: PType[] }) {
  const [editing, setEditing] = useState<string | null>(null)
  const [mnt, setMnt] = useState<string | null>(null)
  const units = property.units
  if (units.length === 0) return <p className="muted small">Sin unidades todavía. Añádelas abajo eligiendo su tipología.</p>
  const typeOf = (u: PUnit) => types.find(t => t.id === u.unit_type_id)
  return (
    <table className="data units-table">
      <thead><tr><th className="ord" /><th>Unidad</th><th>Tipología</th><th className="num">Precio / noche</th><th>Estado</th><th /></tr></thead>
      <tbody>
        {units.map((u, i) => editing === u.id ? (
          <tr key={u.id}><td colSpan={6}><UnitForm u={u} types={types} onDone={() => setEditing(null)} /></td></tr>
        ) : (
          <tr key={u.id} className={u.maintenance ? 'in-mnt' : ''}>
            <td className="ord">
              <button className="icon-btn" disabled={i === 0} aria-label={`Subir ${u.name}`} onClick={() => router.patch(`/configuracion/unidades/${u.id}/orden`, { direction: 'up' }, opts)}>▲</button>
              <button className="icon-btn" disabled={i === units.length - 1} aria-label={`Bajar ${u.name}`} onClick={() => router.patch(`/configuracion/unidades/${u.id}/orden`, { direction: 'down' }, opts)}>▼</button>
            </td>
            <td><b>{u.name}</b></td>
            <td>{typeOf(u)?.name} <span className="muted small">· {typeOf(u)?.capacity} pax</span></td>
            <td className="num">
              {u.base_rate ? <><b>{eur(u.base_rate)}</b> <span className="muted small">propio</span></> : <span className="muted">{typeOf(u) ? eur(typeOf(u)!.base_rate) : '—'}</span>}
            </td>
            <td>
              {u.maintenance ? (
                <span className="mnt-tag" title={u.maintenance_since ? `Desde el ${u.maintenance_since}` : ''}>Mantenimiento{u.maintenance_reason ? ` · ${u.maintenance_reason}` : ''}</span>
              ) : <span className="ok-tag">Disponible</span>}
              {u.maintenance && u.upcoming_count > 0 && <div className="err small">{u.upcoming_count} {u.upcoming_count === 1 ? 'reserva pendiente' : 'reservas pendientes'}: muévelas en el planning</div>}
            </td>
            <td className="num nowrap">
              <button className="btn sm ghost" onClick={() => setEditing(u.id)}>Editar</button>
              {u.maintenance
                ? <button className="btn sm ghost" onClick={() => router.patch(`/configuracion/unidades/${u.id}/mantenimiento`, { maintenance: false }, opts)}>Quitar mantenimiento</button>
                : <button className="btn sm ghost" onClick={() => setMnt(mnt === u.id ? null : u.id)}>Mantenimiento</button>}
              <button className="btn sm ghost" onClick={() => confirm(`¿Borrar ${u.name}? Solo se puede si nunca ha tenido reservas.`) && router.delete(`/configuracion/unidades/${u.id}`, opts)}>Borrar</button>
              {mnt === u.id && <MaintenanceForm u={u} onDone={() => setMnt(null)} />}
            </td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

function MaintenanceForm({ u, onDone }: { u: PUnit; onDone: () => void }) {
  const [reason, setReason] = useState('')
  return (
    <form className="mnt-form" onSubmit={e => { e.preventDefault(); router.patch(`/configuracion/unidades/${u.id}/mantenimiento`, { maintenance: true, reason }, { ...opts, onSuccess: onDone }) }}>
      <input value={reason} onChange={e => setReason(e.target.value)} placeholder="Motivo (opcional): pintura, avería…" maxLength={200} autoFocus aria-label={`Motivo del mantenimiento de ${u.name}`} />
      <button className="btn sm danger">Poner en mantenimiento</button>
      <button type="button" className="btn sm ghost" onClick={onDone}>Cancelar</button>
      <small className="muted">No admitirá reservas nuevas hasta que la quites de mantenimiento.</small>
    </form>
  )
}

function UnitForm({ u, types, onDone }: { u: PUnit; types: PType[]; onDone: () => void }) {
  const f = useForm({ name: u.name, unit_type_id: u.unit_type_id, base_rate: u.base_rate ?? '' })
  const type = types.find(t => t.id === f.data.unit_type_id)
  return (
    <form className="panel-form inline unit-form" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/unidades/${u.id}`, { ...opts, onSuccess: onDone }) }}>
      <label>Nombre<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
      <label>Tipología
        <select value={f.data.unit_type_id} onChange={e => f.setData('unit_type_id', e.target.value)}>
          {types.map(t => <option key={t.id} value={t.id}>{t.name} ({t.capacity} pax)</option>)}
        </select>
      </label>
      <label>Precio propio / noche (€)
        <input inputMode="decimal" value={f.data.base_rate} onChange={e => f.setData('base_rate', e.target.value.replace(',', '.'))} placeholder={type ? `${type.base_rate} (el de la tipología)` : ''} />
        <Err m={f.errors.base_rate} />
      </label>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>Guardar</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>Cancelar</button>
      </div>
    </form>
  )
}

function PropertyForm({ p, entities, types, onDone }: { p: Prop | null; entities: Entity[]; types: Record<string, string>; onDone: () => void }) {
  const f = useForm({
    name: p?.name ?? '', type: p?.type ?? 'hotel', legal_entity_id: p?.legal_entity_id ?? entities[0]?.id ?? '',
    ses_establishment_code: p?.ses_establishment_code ?? '', address: p?.address ?? '', city: p?.city ?? '', province: p?.province ?? '',
    invoice_prefix: p?.invoice_prefix ?? '',
  })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const opts = { preserveScroll: true, onSuccess: onDone }
    p ? f.put(`/configuracion/alojamientos/${p.id}`, opts) : f.post('/configuracion/alojamientos', opts)
  }
  return (
    <form className="panel-form" onSubmit={submit}>
      <h3>{p ? `Editar ${p.name}` : 'Nuevo alojamiento'}</h3>
      <div className="grid2">
        <label>Nombre<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
        <label>Tipo
          <select value={f.data.type} onChange={e => f.setData('type', e.target.value)}>
            {Object.entries(types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </select>
        </label>
        <label>Sociedad fiscal
          <select value={f.data.legal_entity_id} onChange={e => f.setData('legal_entity_id', e.target.value)}>
            {entities.map(en => <option key={en.id} value={en.id}>{en.name} ({en.tax_id})</option>)}
          </select>
          <Err m={f.errors.legal_entity_id} />
        </label>
        <label>Código SES.Hospedajes<input value={f.data.ses_establishment_code} onChange={e => f.setData('ses_establishment_code', e.target.value)} /></label>
        <label className="span2">Dirección<input value={f.data.address} onChange={e => f.setData('address', e.target.value)} /></label>
        <label>Localidad<input value={f.data.city} onChange={e => f.setData('city', e.target.value)} /></label>
        <label>Provincia<input value={f.data.province} onChange={e => f.setData('province', e.target.value)} /></label>
        <label>Prefijo de facturas (opcional)
          <input value={f.data.invoice_prefix} maxLength={6} onChange={e => f.setData('invoice_prefix', e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))} placeholder="PAJ" />
          <small className="muted">{f.data.invoice_prefix ? `Sus facturas: ${f.data.invoice_prefix}-S${new Date().getFullYear()}-000001` : 'Vacío: usa la serie general de su sociedad'}</small>
          <Err m={f.errors.invoice_prefix} />
        </label>
      </div>
      <div className="row gap">
        <button className="btn primary" disabled={f.processing}>Guardar</button>
        <button type="button" className="btn ghost" onClick={onDone}>Cancelar</button>
      </div>
    </form>
  )
}

/** Alta de unidades en un alojamiento eligiendo una tipología del catálogo. */
function NewUnits({ property, types }: { property: Prop; types: PType[] }) {
  const [open, setOpen] = useState(false)
  const f = useForm({ unit_type_id: types[0]?.id ?? '', names: '', base_rate: '' })
  if (!open) return <div><button className="btn sm ghost" onClick={() => setOpen(true)}>+ Añadir unidades</button></div>
  if (types.length === 0) return <p className="muted small">Crea antes una tipología arriba.</p>
  return (
    <form className="panel-form inline" onSubmit={e => { e.preventDefault(); f.post(`/configuracion/alojamientos/${property.id}/unidades`, { ...opts, onSuccess: () => { f.reset('names', 'base_rate'); setOpen(false) } }) }}>
      <div className="grid2">
        <label>Tipología
          <select value={f.data.unit_type_id} onChange={e => f.setData('unit_type_id', e.target.value)} autoFocus>
            {types.map(t => <option key={t.id} value={t.id}>{t.name} · {t.capacity} pax · {eur(t.base_rate)}</option>)}
          </select>
          <Err m={f.errors.unit_type_id} />
        </label>
        <label>Nombres (separados por comas)<input value={f.data.names} onChange={e => f.setData('names', e.target.value)} placeholder="101, 102, 103" /><Err m={f.errors.names} /></label>
        <label>Precio propio / noche (opcional)<input inputMode="decimal" value={f.data.base_rate} onChange={e => f.setData('base_rate', e.target.value.replace(',', '.'))} placeholder="Vacío = el de la tipología" /><Err m={f.errors.base_rate} /></label>
      </div>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>Añadir</button>
        <button type="button" className="btn ghost sm" onClick={() => setOpen(false)}>Cancelar</button>
      </div>
    </form>
  )
}

// ---------- sociedades ----------

function Entities({ entities }: Props) {
  const [editing, setEditing] = useState<Entity | 'new' | null>(null)
  return (
    <section className="settings">
      <p className="muted">Cada sociedad (NIF) tendrá sus propias series de facturas y su registro en Verifactu. Un hotel y unos apartamentos del mismo dueño pueden ser sociedades distintas.</p>
      <table className="data">
        <thead><tr><th>Razón social</th><th>NIF</th><th>Localidad</th><th className="num">Alojamientos</th><th /></tr></thead>
        <tbody>
          {entities.map(en => (
            <tr key={en.id}>
              <td>{en.name}</td><td>{en.tax_id}</td><td>{en.city}</td><td className="num">{en.properties_count}</td>
              <td className="num"><button className="btn sm ghost" onClick={() => setEditing(en)}>Editar</button></td>
            </tr>
          ))}
        </tbody>
      </table>
      <button className="btn primary" onClick={() => setEditing('new')}>Nueva sociedad</button>
      {editing && <EntityForm en={editing === 'new' ? null : editing} onDone={() => setEditing(null)} />}
    </section>
  )
}

function EntityForm({ en, onDone }: { en: Entity | null; onDone: () => void }) {
  const f = useForm({ name: en?.name ?? '', tax_id: en?.tax_id ?? '', address: en?.address ?? '', postal_code: en?.postal_code ?? '', city: en?.city ?? '', province: en?.province ?? '' })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const opts = { preserveScroll: true, onSuccess: onDone }
    en ? f.put(`/configuracion/sociedades/${en.id}`, opts) : f.post('/configuracion/sociedades', opts)
  }
  return (
    <form className="panel-form" onSubmit={submit}>
      <h3>{en ? `Editar ${en.name}` : 'Nueva sociedad fiscal'}</h3>
      <div className="grid2">
        <label>Razón social<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
        <label>NIF / CIF<input value={f.data.tax_id} onChange={e => f.setData('tax_id', e.target.value.toUpperCase())} /><Err m={f.errors.tax_id} /></label>
        <label className="span2">Dirección fiscal<input value={f.data.address} onChange={e => f.setData('address', e.target.value)} /></label>
        <label>Código postal<input value={f.data.postal_code} onChange={e => f.setData('postal_code', e.target.value)} /></label>
        <label>Localidad<input value={f.data.city} onChange={e => f.setData('city', e.target.value)} /></label>
        <label>Provincia<input value={f.data.province} onChange={e => f.setData('province', e.target.value)} /></label>
      </div>
      <div className="row gap">
        <button className="btn primary" disabled={f.processing}>Guardar</button>
        <button type="button" className="btn ghost" onClick={onDone}>Cancelar</button>
      </div>
    </form>
  )
}

// ---------- equipo ----------

function Team({ users, properties, roles, permissions, permission_labels }: Props) {
  const [editing, setEditing] = useState<User | 'new' | null>(null)
  const names = (ids: string[]) => properties.filter(p => ids.includes(p.id)).map(p => p.name).join(', ')
  return (
    <section className="settings">
      <p className="muted">Cada persona ve solo los alojamientos que le asignes. Los propietarios con acceso a todos gestionan esta configuración.</p>
      <table className="data">
        <thead><tr><th>Nombre</th><th>Email</th><th>Rol</th><th>Alojamientos</th><th /></tr></thead>
        <tbody>
          {users.map(u => (
            <tr key={u.id}>
              <td>{u.name}</td><td>{u.email}</td><td>{roles[u.role]?.label ?? u.role}</td>
              <td>{u.all_properties ? <b>Todos</b> : names(u.property_ids) || <span className="err">Ninguno</span>}</td>
              <td className="num"><button className="btn sm ghost" onClick={() => setEditing(u)}>Editar</button></td>
            </tr>
          ))}
        </tbody>
      </table>
      <button className="btn primary" onClick={() => setEditing('new')}>Nuevo usuario</button>
      {editing && <UserForm u={editing === 'new' ? null : editing} properties={properties} roles={roles} permissions={permissions} labels={permission_labels} onDone={() => setEditing(null)} />}
    </section>
  )
}

function UserForm({ u, properties, roles, permissions, labels, onDone }: {
  u: User | null; properties: Prop[]; roles: Record<string, Role>; permissions: Record<string, string[]>; labels: Record<string, string>; onDone: () => void
}) {
  const f = useForm({
    name: u?.name ?? '', email: u?.email ?? '', password: '', role: u?.role ?? 'recepcion',
    all_properties: u?.all_properties ?? false, property_ids: u?.property_ids ?? ([] as string[]),
  })
  const isOwner = f.data.role === 'propietario'
  const toggle = (id: string) =>
    f.setData('property_ids', f.data.property_ids.includes(id) ? f.data.property_ids.filter(x => x !== id) : [...f.data.property_ids, id])
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const opts = { preserveScroll: true, onSuccess: onDone }
    u ? f.put(`/configuracion/equipo/${u.id}`, opts) : f.post('/configuracion/equipo', opts)
  }
  return (
    <form className="panel-form" onSubmit={submit}>
      <h3>{u ? `Accesos de ${u.name}` : 'Nuevo usuario'}</h3>
      <div className="grid2">
        <label>Nombre<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
        <label>Email<input type="email" value={f.data.email} onChange={e => f.setData('email', e.target.value)} /><Err m={f.errors.email} /></label>
        <label>Rol
          <select value={f.data.role} onChange={e => f.setData('role', e.target.value)}>
            {Object.entries(roles).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
          </select>
        </label>
        <label>{u ? 'Nueva contraseña (opcional)' : 'Contraseña inicial'}
          <input type="password" autoComplete="new-password" value={f.data.password} onChange={e => f.setData('password', e.target.value)} placeholder="Mínimo 10 caracteres" />
          <Err m={f.errors.password} />
        </label>
      </div>
      <div className="role-box">
        <p className="role-help"><b>{roles[f.data.role]?.label}:</b> {roles[f.data.role]?.description}</p>
        <div className="perm-list">{(permissions[f.data.role] ?? []).map(p => <span key={p}>{labels[p]}</span>)}</div>
      </div>
      <fieldset className="access">
        <legend>Alojamientos a los que accede</legend>
        <label className="check">
          <input type="checkbox" checked={isOwner || f.data.all_properties} disabled={isOwner} onChange={e => f.setData('all_properties', e.target.checked)} />
          Todos, también los que se creen en el futuro{isOwner ? ' (el propietario siempre los ve todos)' : ''}
        </label>
        {!isOwner && !f.data.all_properties && properties.map(p => (
          <label key={p.id} className="check"><input type="checkbox" checked={f.data.property_ids.includes(p.id)} onChange={() => toggle(p.id)} /> {p.name}</label>
        ))}
        <Err m={f.errors.property_ids} />
      </fieldset>
      <div className="row gap">
        <button className="btn primary" disabled={f.processing}>Guardar</button>
        <button type="button" className="btn ghost" onClick={onDone}>Cancelar</button>
      </div>
    </form>
  )
}
