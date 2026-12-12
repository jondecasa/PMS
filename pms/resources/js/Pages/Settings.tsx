import { Link, router, useForm, usePage } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import DemoSettings from '../components/DemoSettings'
import SettingsTabs, { SettingsCards, TAB_LABEL, tabFromSlug, type SettingsTab } from '../components/SettingsTabs'
import RatesSettings, { type PropertyRates } from '../components/RatesSettings'
import ChannelsSettings, { type ChannelsData } from '../components/ChannelsSettings'
import SurveysSettings, { type SurveysData } from '../components/SurveysSettings'
import LoyaltySettings, { type LoyaltyData } from '../components/LoyaltySettings'
import MailSettings, { type MailData } from '../components/MailSettings'
import GuestEmailsSettings, { type GuestEmailsData } from '../components/GuestEmailsSettings'
import WhatsAppSettings, { type WhatsAppSettingsData } from '../components/WhatsAppSettings'
import BookingSettings, { type BookingSettingsData } from '../components/BookingSettings'
import ProductsSettings, { type ProductsData } from '../components/ProductsSettings'
import TouristTaxSettings, { type TouristTaxData } from '../components/TouristTaxSettings'
import { eur, type Shared } from '../lib'
import { UnitPhotosPanel, type Photo } from '../components/UnitPhotos'
import PricingCalculator, { groupLines, lineLabel, type PriceListData } from '../components/PricingCalculator'
import { LOCALES, lazy, t, tn } from '../i18n'
import Req from '../components/Req'
import { confirmThen } from '../components/confirm'

interface QuoteData {
  units: number; cycle: string; base_fee: string; variable: string; monthly: string; gross: string; discount: string
  net: string; vat: string; total: string; per_unit: string | null
  lines: { from: number; to: number; units: number; unit_price: string; subtotal: string }[]
}
interface Sub {
  units: number; properties: number; cycle: string
  price_list: PriceListData; monthly: string; newer_price_list: PriceListData | null
  by_property: { id: string; name: string; units: number; price_list: string; cycle: string; quote: QuoteData }[]
  history: { period: string; billable_units: number; properties: number; monthly_amount: string; price_list: string }[]
  billing: {
    mode: 'stripe' | 'simulated'; status: 'no_method' | 'active' | 'past_due'; payment_method: string | null; email: string | null
    charges: { id: number; period: string; property_name: string | null; net: string; vat: string; total: string; status: string; status_label: string; hosted_invoice_url: string | null; failure_message: string | null; invoice_number: string | null }[]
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
 * tarjeta de sus huéspedes. El dinero va directo a su cuenta; Kaku no cobra comisión.
 */
function GuestPaymentAccounts({ items, mode }: { items: PayItem[]; mode: 'stripe' | 'simulated' }) {
  return (
    <section className="settings">
      <p className="muted">
        {t('Cada sociedad cobra en su propia cuenta:')} <b>{t('Stripe')}</b> {t('(conectas tu cuenta de Stripe) o')} <b>{t('Redsys')}</b> {t('(el TPV virtual que te da tu banco). Un alojamiento puede tener además')} <b>{t('su propia cuenta')}</b> {t('(por ejemplo, su TPV): entonces cobra en ella y no en la de su sociedad. El dinero de tus huéspedes va directo a tu banco. Kaku no lo toca ni cobra comisión.')}
      </p>
      {mode === 'simulated' && <p className="banner warn-banner">{t('Stripe en modo simulado (sin STRIPE_SECRET): la conexión y los pagos con Stripe se simulan. Redsys puede usar su entorno de pruebas real.')}</p>}
      {items.map(it => (
        <article key={it.entity.id} className="card">
          <header>
            <div>
              <h2>{it.entity.name}</h2>
              <p className="muted small">{t('NIF')} {it.entity.tax_id ?? '—'} {t('· cuenta general de la sociedad')}</p>
            </div>
            <PayStatus a={it.account} />
          </header>
          <PayAccountEditor a={it.account} base={`/settings/payments/${it.entity.id}`} />
          {it.properties.length > 0 && (
            <div className="pay-props">
              <h3 className="small muted">{t('Alojamientos de esta sociedad')}</h3>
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
      {active ? t('Cobrando') : a?.status === 'pending' ? t('Alta pendiente') : t('Sin configurar')}
    </span>
  )
}

/** Un alojamiento: usa la cuenta de su sociedad o tiene una propia. */
function PropertyPayRow({ p, entityAccount }: { p: PayItem['properties'][number]; entityAccount: PayAccount | null }) {
  const own = p.account && p.account.status !== 'disabled' ? p.account : null
  const [open, setOpen] = useState(false)
  const base = `/settings/payments/property/${p.property.id}`
  return (
    <div className="pay-prop">
      <div className="row gap wrap pay-prop-head">
        <b>{p.property.name}</b>
        {own
          ? <><PayStatus a={own} /><span className="small">{t('Cuenta propia ·')} {own.summary}</span></>
          : <span className="small muted">{t('Cobra en la cuenta de la sociedad')}{entityAccount?.status === 'active' ? ` (${entityAccount.summary})` : t(' (sin configurar)')}</span>}
        <span className="spacer" />
        {own
          ? <button className="btn sm ghost" onClick={() => confirmThen(t('¿Quitar la cuenta propia de :name? Volverá a cobrar en la de su sociedad.', { name: p.property.name }), { title: t('Usar la cuenta de la sociedad'), confirm: t('Quitar cuenta propia') }, () => router.delete(base, { preserveScroll: true }))}>{t('Usar la de la sociedad')}</button>
          : !open && <button className="btn sm ghost" onClick={() => setOpen(true)}>{t('Cuenta propia…')}</button>}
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
            <div className="seg" role="radiogroup" aria-label={t('Pasarela')}>
              <button className={`btn sm ghost ${choice === 'stripe' ? 'on' : ''}`} onClick={() => setChoice('stripe')}>{t('Stripe')}</button>
              <button className={`btn sm ghost ${choice === 'redsys' ? 'on' : ''}`} onClick={() => setChoice('redsys')}>{t('Redsys')}</button>
            </div>
            {(choice || onCancel) && <button className="btn sm ghost" onClick={() => { setChoice(null); if (!configured) onCancel?.() }}>{t('Cancelar')}</button>}
          </div>
          {choice === 'stripe' && (
            <div className="role-box">
              <p className="role-help">{t('Te llevamos a Stripe para conectar tu cuenta (o crearla): datos de la empresa e IBAN. Las comisiones de Stripe las cobra Stripe; Kaku no añade ninguna.')}</p>
              <button className="btn sm primary" onClick={() => router.post(`${base}/stripe`)}>{t('Conectar con Stripe')}</button>
            </div>
          )}
          {choice === 'redsys' && (
            <form className="grid2" onSubmit={e => { e.preventDefault(); saveRedsys(false) }}>
              <label><Req>{t('Nº de comercio (FUC)')}</Req><input inputMode="numeric" value={f.data.merchant_code} onChange={e => f.setData('merchant_code', e.target.value)} />{f.errors.merchant_code && <span className="err">{f.errors.merchant_code}</span>}</label>
              <label><Req>{t('Terminal')}</Req><input inputMode="numeric" value={f.data.terminal} onChange={e => f.setData('terminal', e.target.value)} />{f.errors.terminal && <span className="err">{f.errors.terminal}</span>}</label>
              <label className="span2"><Req when={!a?.has_secret}>{t('Clave secreta SHA-256')}</Req> {a?.has_secret && <small className="muted">{t('(guardada; déjala vacía para no cambiarla)')}</small>}
                <input type="password" autoComplete="off" value={f.data.secret} onChange={e => f.setData('secret', e.target.value)} />
                {f.errors.secret && <span className="err">{f.errors.secret}</span>}
              </label>
              <label><Req>{t('Entorno')}</Req>
                <select value={f.data.environment} onChange={e => f.setData('environment', e.target.value as 'test' | 'live')}>
                  <option value="test">{t('Pruebas')}</option><option value="live">{t('Real')}</option>
                </select>
              </label>
              <p className="small muted span2">{t('Los datos te los da tu banco con el TPV virtual. La clave se guarda cifrada con la clave de tu cuenta.')}</p>
              <div className="row gap wrap span2">
                <button className="btn sm primary" disabled={f.processing}>{t('Guardar Redsys')}</button>
                <button type="button" className="btn sm ghost" disabled={f.processing} onClick={() => saveRedsys(true)}>{t('Usar datos de prueba de Redsys')}</button>
              </div>
            </form>
          )}
        </>
      ) : (
        <div className="row gap wrap">
          {a?.provider === 'stripe' && a.status === 'pending' && (
            <button className="btn sm primary" onClick={() => router.post(`${base}/stripe`)}>{t('Completar alta en Stripe')}</button>
          )}
          <button className="btn sm ghost" onClick={() => setChoice(a?.provider ?? 'stripe')}>{t('Cambiar')}</button>
          {active && !compact && <button className="btn sm ghost" onClick={() => router.delete(base, { preserveScroll: true })}>{t('Desactivar')}</button>}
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
        <b>{t('Facturamos a:')}</b> {d.name ?? '—'} {t('· NIF')} {d.tax_id ?? <span className="err">{t('sin NIF')}</span>}{d.address ? ` · ${d.address}` : ''}
        {!d.custom && d.tax_id && t(' (tomado de tu primera sociedad)')}
      </p>
      {!d.tax_id && <p className="err">{t('Sin NIF solo podemos emitir factura simplificada (hasta 400 €). Añade tus datos fiscales.')}</p>}
      {!open ? (
        <button className="btn sm ghost" onClick={() => setOpen(true)}>{t('Cambiar datos de facturación')}</button>
      ) : (
        <form className="grid2" onSubmit={e => { e.preventDefault(); f.put('/settings/subscription/details', { preserveScroll: true, onSuccess: () => setOpen(false) }) }}>
          <label><Req>{t('Razón social')}</Req><input value={f.data.billing_name} onChange={e => f.setData('billing_name', e.target.value)} /><Err m={f.errors.billing_name} /></label>
          <label><Req>{t('NIF')}</Req><input value={f.data.billing_tax_id} onChange={e => f.setData('billing_tax_id', e.target.value.toUpperCase())} /><Err m={f.errors.billing_tax_id} /></label>
          <label className="span2">{t('Dirección fiscal')}<input value={f.data.billing_address} onChange={e => f.setData('billing_address', e.target.value)} /></label>
          <div className="row gap span2">
            <button className="btn sm primary" disabled={f.processing}>{t('Guardar')}</button>
            <button type="button" className="btn sm ghost" onClick={() => setOpen(false)}>{t('Cancelar')}</button>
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
      <h2>{t('Cobro')}</h2>
      {b.mode === 'simulated' && <p className="banner warn-banner">{t('Stripe en modo simulado: no se hacen cobros reales. Configura STRIPE_SECRET para usar Stripe.')}</p>}
      {b.status === 'past_due' && <p className="banner danger-banner">{t('No hemos podido cobrar tu última cuota. Actualiza el método de pago y lo reintentaremos.')}</p>}
      {portalSim && <p className="banner">{t('Portal de Stripe (simulado): con Stripe real aquí cambiarías la tarjeta y descargarías los recibos.')}</p>}
      <div className="row gap wrap">
        <span><b>{t('Método de pago:')}</b> {b.payment_method ?? 'ninguno'}{b.email ? t(' · recibos a :email', { email: b.email }) : ''}</span>
        <button className="btn sm primary" disabled={busy} onClick={() => go('/settings/subscription/payment-method')}>{b.payment_method ? t('Cambiar método de pago') : t('Añadir tarjeta o domiciliación')}</button>
        {b.payment_method && <button className="btn sm ghost" disabled={busy} onClick={() => go('/settings/subscription/portal')}>{t('Recibos y datos de pago')}</button>}
      </div>
      {b.details && <BillingDetails d={b.details} />}
      {b.charges.length > 0 && (
        <table className="data">
          <thead><tr><th>{t('Mes')}</th><th>{t('Factura')}</th><th className="num">{t('Base')}</th><th className="num">{t('IVA')}</th><th className="num">{t('Total')}</th><th>{t('Estado')}</th></tr></thead>
          <tbody>
            {b.charges.map(c => (
              <tr key={c.id}>
                <td>{c.period}{c.property_name && <small className="muted"> · {c.property_name}</small>}</td>
                <td>{c.invoice_number ? <Link href={`/settings/subscription/invoices/${c.id}`}>{c.invoice_number}</Link> : <span className="muted">—</span>}</td>
                <td className="num">{eur(c.net)}</td><td className="num">{eur(c.vat)}</td><td className="num">{eur(c.total)}</td>
                <td>
                  <span className={`charge-st ${c.status}`}>{c.status_label}</span>
                  {c.failure_message && <small className="muted"> · {c.failure_message}</small>}
                  {c.hosted_invoice_url && <> · <a href={c.hosted_invoice_url} target="_blank" rel="noreferrer">{t('recibo')}</a></>}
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
  const perUnit = s.units > 0 ? parseFloat(s.monthly) / s.units : null
  return (
    <section className="settings">
      <p className="muted">
        {t('Cada alojamiento tiene su suscripción y su factura: una cuota fija más un precio por unidad (habitación o apartamento) que baja por tramos cuanto más grande es el alojamiento, sin bajar nunca de')} {eur(s.price_list.floor_per_unit)} {t('por unidad.')}
      </p>
      <div className="sub-head">
        <div className="kpi"><small>{t('Unidades facturables')}</small><b>{s.units}</b><span>{tn(s.properties, 'en :n alojamiento', 'en :n alojamientos')}</span></div>
        <div className="kpi"><small>{t('Cuota mensual')}</small><b>{eur(s.monthly)}</b><span>{t('+ IVA (:rate %)', { rate: s.price_list.vat_rate.replace('.00', '') })}</span></div>
        <div className="kpi"><small>{t('Por unidad')}</small><b>{perUnit !== null ? eur(Math.round(perUnit * 100) / 100) : '—'}</b><span>{t('de media al mes')}</span></div>
      </div>

      {s.by_property.map(p => (
        <details key={p.id} className="card sub-property" open={s.by_property.length === 1}>
          <summary>
            <b>{p.name}</b>
            <span className="muted">{tn(p.units, ':n unidad', ':n unidades')} · {p.price_list}</span>
            <b className="num">{eur(p.quote.monthly)}<small className="muted"> {t('/mes')}</small></b>
          </summary>
          <table className="folio calc-lines">
            <tbody>
              <tr><td>{t('Cuota fija')}</td><td className="num">{eur(p.quote.base_fee)}</td></tr>
              {groupLines(p.quote.lines.map(l => ({ ...l, price: parseFloat(l.unit_price), subtotal: parseFloat(l.subtotal) }))).map(l => (
                <tr key={l.from}><td>{lineLabel(l)}</td><td className="num">{eur(l.subtotal)}</td></tr>
              ))}
              <tr className="tot"><td>{t('Total mensual (sin IVA)')}</td><td className="num">{eur(p.quote.monthly)}</td></tr>
            </tbody>
          </table>
        </details>
      ))}
      <p className="small muted">{t('Cada alojamiento conserva su tarifa aunque cambien los precios para clientes nuevos. Cada mes recibes una factura por alojamiento.')}</p>
      {s.newer_price_list && <p className="banner warn-banner">{t('Hay una tarifa más reciente (:name). Tu precio no cambia salvo que lo acordemos.', { name: s.newer_price_list.name })}</p>}

      <h2>{t('¿Y si creces?')}</h2>
      <PricingCalculator pl={s.price_list} initial={Math.max(1, s.units)} current={s.units} />

      <Billing b={s.billing} />

      {s.history.length > 0 && (
        <>
          <h2>{t('Histórico')}</h2>
          <table className="data">
            <thead><tr><th>{t('Mes')}</th><th className="num">{t('Unidades')}</th><th className="num">{t('Alojamientos')}</th><th className="num">{t('Cuota (sin IVA)')}</th></tr></thead>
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

interface CertInfo { subject: string; tax_id: string | null; issuer: string; valid_to: string; test?: boolean }
interface Entity {
  id: string; name: string; tax_id: string | null; address: string | null; postal_code: string | null; city: string | null; province: string | null; properties_count: number
  tax_system: 'verifactu' | 'ticketbai'; tbai_territory: string | null; tbai_epigrafe: string | null; tbai_certificate_info: CertInfo | null
  invoices_count: number; suggested_territory: string | null
  ses_landlord_code: string | null; ses_ws_user: string | null; ses_has_password: boolean; ses_bookings: 'off' | 'direct' | 'all'
}
interface PType { id: string; name: string; capacity: number; base_rate: string; description: string | null; units_count: number; properties: string[]; included_guests: number | null; extra_adult: string; extra_child: string; size_m2: number | null; amenities: string[] }
interface PUnit {
  id: string; name: string; unit_type_id: string; base_rate: string | null; maintenance: boolean; maintenance_reason: string | null
  maintenance_since: string | null; housekeeping_status: string; upcoming_count: number; photos: Photo[]
}
interface Prop { id: string; name: string; type: string; legal_entity_id: string | null; ses_establishment_code: string | null; address: string | null; city: string | null; province: string | null; postal_code: string | null; latitude: string | null; longitude: string | null; description: string | null; invoice_prefix: string | null; auto_inspect_stayovers: boolean; faucets_idle_days: number; units: PUnit[] }
interface User { id: number; name: string; email: string; role: string; all_properties: boolean; property_ids: string[]; locale: string | null; two_factor: boolean; two_factor_required: boolean; invited_at?: string | null; invitation_expired?: boolean }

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
  tbai: { mode: 'simulated' | 'pruebas' | 'produccion'; territories: Record<string, string> }
  verifactu: { mode: 'simulated' | 'aeat_test' | 'aeat' }
  ses: { mode: 'simulated' | 'pruebas' | 'produccion' }
  rates: PropertyRates[]
  channels: ChannelsData
  guest_emails: GuestEmailsData
  surveys: SurveysData
  loyalty: LoyaltyData
  mail: MailData
  whatsapp: WhatsAppSettingsData
  booking: BookingSettingsData
  products: ProductsData
  tourist_tax: TouristTaxData
  amenities: Record<string, string>
}


/** Configuración del cliente: solo administradores. */
export default function Settings(props: Props) {
  // Sin ?tab, la portada con una tarjeta por sección.
  const asked = tabFromSlug(new URLSearchParams(usePage().url.split('?')[1] ?? '').get('tab'))
  const tab = asked && asked !== 'precios' ? asked : null
  if (!tab) {
    return <Layout title={t('Configuración')}><SettingsCards /></Layout>
  }
  return (
    <Layout title={TAB_LABEL[tab]}>
      <SettingsTabs current={tab} />
      {tab === 'alojamientos' && <Properties {...props} />}
      {tab === 'tarifas' && <RatesSettings rates={props.rates} types={props.unit_types} />}
      {tab === 'productos' && <ProductsSettings data={props.products} />}
      {tab === 'tasa' && <TouristTaxSettings data={props.tourist_tax} />}
      {tab === 'canales' && <ChannelsSettings data={props.channels} />}
      {tab === 'emails' && <MailSettings data={props.mail} templates={<GuestEmailsSettings data={props.guest_emails} />} />}
      {tab === 'encuestas' && <SurveysSettings data={props.surveys} />}
      {tab === 'club' && <LoyaltySettings data={props.loyalty} />}
      {tab === 'whatsapp' && <WhatsAppSettings data={props.whatsapp} />}
      {tab === 'web' && <BookingSettings data={props.booking} />}
      {tab === 'sociedades' && <Entities {...props} />}
      {tab === 'equipo' && <Team {...props} />}
      {tab === 'cobros' && <GuestPaymentAccounts items={props.payment_accounts} mode={props.payments_mode} />}
      {tab === 'suscripcion' && <Subscription s={props.subscription} />}
      {tab === 'demo' && <DemoSettings />}
    </Layout>
  )
}

const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)

// ---------- alojamientos ----------

function Properties({ properties, entities, types, unit_types, amenities }: Props) {
  const [editing, setEditing] = useState<Prop | 'new' | null>(null)
  return (
    <section className="settings">
      <p className="muted">{t('Cada alojamiento tiene su planning, sus unidades y su código de SES.Hospedajes, y factura a través de su sociedad fiscal. Las tipologías son comunes a todos tus alojamientos.')}</p>
      {entities.length === 0 && <p className="banner warn-banner">{t('Crea antes una sociedad fiscal.')}</p>}

      <UnitTypes types={unit_types} properties={properties} amenities={amenities} />

      {properties.map(p => (
        <article key={p.id} className="card prop-block">
          <header>
            <div>
              <h2>{p.name}</h2>
              <p className="muted small">
                {types[p.type]} · {entities.find(e => e.id === p.legal_entity_id)?.name ?? t('sin sociedad')}{p.city ? ` · ${p.city}` : ''} {t('· SES')} {p.ses_establishment_code || t('sin código')}
                {p.invoice_prefix && t(' · serie de facturas :invoice_prefix', { invoice_prefix: p.invoice_prefix })}
                {' · '}{tn(p.units.length, ':n unidad', ':n unidades')}
                {p.units.some(u => u.maintenance) && <> · <span className="mnt-tag">{p.units.filter(u => u.maintenance).length} {t('en mantenimiento')}</span></>}
              </p>
            </div>
            <button className="btn sm ghost" onClick={() => setEditing(p)}>{t('Editar alojamiento')}</button>
          </header>
          <UnitsTable property={p} types={unit_types} />
          <NewUnits property={p} types={unit_types} />
        </article>
      ))}
      {entities.length > 0 && <button className="btn primary" onClick={() => setEditing('new')}>{t('Nuevo alojamiento')}</button>}
      {editing && <PropertyForm p={editing === 'new' ? null : editing} entities={entities} types={types} onDone={() => setEditing(null)} />}
    </section>
  )
}

const opts = { preserveScroll: true, preserveState: true }

/** Catálogo de tipologías de la cuenta: se reutilizan en todos los alojamientos. */
function UnitTypes({ types, properties, amenities }: { types: PType[]; properties: Prop[]; amenities: Record<string, string> }) {
  const [editing, setEditing] = useState<PType | 'new' | null>(null)
  const used = (t: PType) => t.properties.map(id => properties.find(p => p.id === id)?.name).filter(Boolean).join(', ')
  return (
    <article className="card">
      <header>
        <div>
          <h2>{t('Tipologías')}</h2>
          <p className="muted small">{t('Capacidad y precio base por noche. Cada unidad puede tener su propio precio.')}</p>
        </div>
        <button className="btn sm primary" onClick={() => setEditing('new')}>{t('Nueva tipología')}</button>
      </header>
      {types.length === 0 ? <p className="muted small">{t('Aún no hay tipologías. Crea la primera (por ejemplo «Doble» o «Apartamento 4 pax»).')}</p> : (
        <table className="data">
          <thead><tr><th>{t('Tipología')}</th><th className="num">{t('Capacidad')}</th><th className="num">{t('Precio base')}</th><th>{t('Se usa en')}</th><th className="num">{t('Unidades')}</th><th /></tr></thead>
          <tbody>
            {types.map(ty => (
              <tr key={ty.id}>
                <td><b>{ty.name}</b>{ty.size_m2 ? <span className="muted small"> · {ty.size_m2} m²</span> : null}{ty.description && <div className="muted small">{ty.description}</div>}
                  {ty.amenities.length > 0 && <div className="muted small">{ty.amenities.map(a => amenities[a]).filter(Boolean).join(' · ')}</div>}</td>
                <td className="num">{ty.capacity} {t('pax')}</td>
                <td className="num">{eur(ty.base_rate)}</td>
                <td className="small">{used(ty) || <span className="muted">{t('Ningún alojamiento')}</span>}</td>
                <td className="num">{ty.units_count}</td>
                <td className="num nowrap">
                  <button className="btn sm ghost" onClick={() => setEditing(ty)}>{t('Editar')}</button>
                  {ty.units_count === 0 && (
                    <button className="btn sm ghost" onClick={() => confirmThen(t('¿Borrar la tipología :name?', { name: ty.name }), { title: t('Borrar tipología'), confirm: t('Borrar'), danger: true }, () => router.delete(`/settings/room-types/${ty.id}`, opts))}>{t('Borrar')}</button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {editing && <UnitTypeForm t={editing === 'new' ? null : editing} amenities={amenities} onDone={() => setEditing(null)} />}
    </article>
  )
}

function UnitTypeForm({ t: ty, amenities, onDone }: { t: PType | null; amenities: Record<string, string>; onDone: () => void }) {
  const f = useForm({
    name: ty?.name ?? '', capacity: ty?.capacity ?? 2, base_rate: ty?.base_rate ?? '', description: ty?.description ?? '',
    included_guests: ty?.included_guests != null ? String(ty.included_guests) : '', extra_adult: ty?.extra_adult ?? '0', extra_child: ty?.extra_child ?? '0',
    size_m2: ty?.size_m2 != null ? String(ty.size_m2) : '', amenities: ty?.amenities ?? [] as string[],
  })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const o = { ...opts, onSuccess: onDone }
    ty ? f.put(`/settings/room-types/${ty.id}`, o) : f.post('/settings/room-types', o)
  }
  return (
    <form className="panel-form inline" onSubmit={submit}>
      <h3>{ty ? t('Editar :name', { name: ty.name }) : t('Nueva tipología')}</h3>
      <div className="grid2">
        <label><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('Apartamento 2 dormitorios')} autoFocus /><Err m={f.errors.name} /></label>
        <label><Req>{t('Capacidad (pax)')}</Req><input type="number" min={1} max={50} value={f.data.capacity} onChange={e => f.setData('capacity', +e.target.value)} /><Err m={f.errors.capacity} /></label>
        <label><Req>{t('Precio base / noche (€)')}</Req><input inputMode="decimal" value={f.data.base_rate} onChange={e => f.setData('base_rate', e.target.value.replace(',', '.'))} /><Err m={f.errors.base_rate} /></label>
        <label>{t('Descripción (opcional)')}<input value={f.data.description} onChange={e => f.setData('description', e.target.value)} placeholder={t('Cama de matrimonio, baño privado')} /><Err m={f.errors.description} /></label>
        <label>{t('Personas incluidas en el precio')}
          <input type="number" min={1} max={f.data.capacity} value={f.data.included_guests} onChange={e => f.setData('included_guests', e.target.value)} placeholder={t('Todas (hasta :n)', { n: f.data.capacity })} />
          <Err m={f.errors.included_guests} />
        </label>
        <div className="grid2">
          <label>{t('Adulto extra / noche (€)')}<input inputMode="decimal" value={f.data.extra_adult} disabled={!f.data.included_guests} onChange={e => f.setData('extra_adult', e.target.value.replace(',', '.'))} /><Err m={f.errors.extra_adult} /></label>
          <label>{t('Niño extra / noche (€)')}<input inputMode="decimal" value={f.data.extra_child} disabled={!f.data.included_guests} onChange={e => f.setData('extra_child', e.target.value.replace(',', '.'))} /><Err m={f.errors.extra_child} /></label>
        </div>
        <label>{t('Superficie (m²)')}<input type="number" min={5} max={2000} value={f.data.size_m2} onChange={e => f.setData('size_m2', e.target.value)} placeholder={t('opcional')} /><Err m={f.errors.size_m2} /></label>
      </div>
      <fieldset className="amenity-picker">
        <legend>{t('Servicios (se ven en el motor de reservas)')}</legend>
        {Object.entries(amenities).map(([k, label]) => (
          <label key={k} className="check"><input type="checkbox" checked={f.data.amenities.includes(k)} onChange={e => f.setData('amenities', e.target.checked ? [...f.data.amenities, k] : f.data.amenities.filter(a => a !== k))} /> {label}</label>
        ))}
      </fieldset>
      {ty && ty.units_count > 0 && <small className="muted">{t('Los cambios de precio afectan a las reservas nuevas de las :n unidades que no tienen precio propio. Las reservas hechas no cambian.', { n: ty.units_count })}</small>}
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}

/** Unidades de un alojamiento: editar, ordenar, mantenimiento y borrar. */
function UnitsTable({ property, types }: { property: Prop; types: PType[] }) {
  const [editing, setEditing] = useState<string | null>(null)
  const [mnt, setMnt] = useState<string | null>(null)
  const [photos, setPhotos] = useState<string | null>(null)
  const units = property.units
  if (units.length === 0) return <p className="muted small">{t('Sin unidades todavía. Añádelas abajo eligiendo su tipología.')}</p>
  const typeOf = (u: PUnit) => types.find(t => t.id === u.unit_type_id)
  return (
    <table className="data units-table">
      <thead><tr><th className="ord" /><th>{t('Unidad')}</th><th>{t('Tipología')}</th><th className="num">{t('Precio / noche')}</th><th>{t('Estado')}</th><th>{t('Fotos')}</th><th /></tr></thead>
      <tbody>
        {units.flatMap((u, i) => [editing === u.id ? (
          <tr key={u.id}><td colSpan={7}><UnitForm u={u} types={types} onDone={() => setEditing(null)} /></td></tr>
        ) : (
          <tr key={u.id} className={u.maintenance ? 'in-mnt' : ''}>
            <td className="ord">
              <button className="icon-btn" disabled={i === 0} aria-label={t('Subir :name', { name: u.name })} onClick={() => router.patch(`/settings/units/${u.id}/order`, { direction: 'up' }, opts)}>▲</button>
              <button className="icon-btn" disabled={i === units.length - 1} aria-label={t('Bajar :name', { name: u.name })} onClick={() => router.patch(`/settings/units/${u.id}/order`, { direction: 'down' }, opts)}>▼</button>
            </td>
            <td><b>{u.name}</b></td>
            <td>{typeOf(u)?.name} <span className="muted small">· {typeOf(u)?.capacity} {t('pax')}</span></td>
            <td className="num">
              {u.base_rate ? <><b>{eur(u.base_rate)}</b> <span className="muted small">{t('propio')}</span></> : <span className="muted">{typeOf(u) ? eur(typeOf(u)!.base_rate) : '—'}</span>}
            </td>
            <td>
              {u.maintenance ? (
                <span className="mnt-tag" title={u.maintenance_since ? t('Desde el :maintenance_since', { maintenance_since: u.maintenance_since }) : ''}>{t('Mantenimiento')}{u.maintenance_reason ? ` · ${u.maintenance_reason}` : ''}</span>
              ) : <span className="ok-tag">{t('Disponible')}</span>}
              {u.maintenance && u.upcoming_count > 0 && <div className="err small">{tn(u.upcoming_count, ':n reserva pendiente: muévela en el planning', ':n reservas pendientes: muévelas en el planning')}</div>}
            </td>
            <td>
              <button type="button" className={`photo-count ${photos === u.id ? 'on' : ''}`} aria-expanded={photos === u.id} onClick={() => setPhotos(photos === u.id ? null : u.id)}>
                {u.photos[0] ? <img src={u.photos[0].thumb} alt="" /> : <span className="photo-none" aria-hidden>▢</span>}
                {u.photos.length ? tn(u.photos.length, ':n foto', ':n fotos') : t('Añadir')}
              </button>
            </td>
            <td className="num nowrap">
              <button className="btn sm ghost" onClick={() => setEditing(u.id)}>{t('Editar')}</button>
              {u.maintenance
                ? <button className="btn sm ghost" onClick={() => router.patch(`/settings/units/${u.id}/maintenance`, { maintenance: false }, opts)}>{t('Quitar mantenimiento')}</button>
                : <button className="btn sm ghost" onClick={() => setMnt(mnt === u.id ? null : u.id)}>{t('Mantenimiento')}</button>}
              <button className="btn sm ghost" onClick={() => confirmThen(t('¿Borrar :name? Solo se puede si nunca ha tenido reservas.', { name: u.name }), { title: t('Borrar unidad'), confirm: t('Borrar'), danger: true }, () => router.delete(`/settings/units/${u.id}`, opts))}>{t('Borrar')}</button>
              {mnt === u.id && <MaintenanceForm u={u} onDone={() => setMnt(null)} />}
            </td>
          </tr>
        ), photos === u.id && editing !== u.id && (
          <tr key={`${u.id}-photos`} className="photos-row"><td colSpan={7}><UnitPhotosPanel unitId={u.id} unitName={u.name} photos={u.photos} /></td></tr>
        )])}
      </tbody>
    </table>
  )
}

function MaintenanceForm({ u, onDone }: { u: PUnit; onDone: () => void }) {
  const [reason, setReason] = useState('')
  return (
    <form className="mnt-form" onSubmit={e => { e.preventDefault(); router.patch(`/settings/units/${u.id}/maintenance`, { maintenance: true, reason }, { ...opts, onSuccess: onDone }) }}>
      <input value={reason} onChange={e => setReason(e.target.value)} placeholder={t('Motivo (opcional): pintura, avería…')} maxLength={200} autoFocus aria-label={t('Motivo del mantenimiento de :name', { name: u.name })} />
      <button className="btn sm danger">{t('Poner en mantenimiento')}</button>
      <button type="button" className="btn sm ghost" onClick={onDone}>{t('Cancelar')}</button>
      <small className="muted">{t('No admitirá reservas nuevas hasta que la quites de mantenimiento.')}</small>
    </form>
  )
}

function UnitForm({ u, types, onDone }: { u: PUnit; types: PType[]; onDone: () => void }) {
  const f = useForm({ name: u.name, unit_type_id: u.unit_type_id, base_rate: u.base_rate ?? '' })
  const type = types.find(t => t.id === f.data.unit_type_id)
  return (
    <form className="panel-form inline unit-form" onSubmit={e => { e.preventDefault(); f.put(`/settings/units/${u.id}`, { ...opts, onSuccess: onDone }) }}>
      <label><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
      <label><Req>{t('Tipología')}</Req>
        <select value={f.data.unit_type_id} onChange={e => f.setData('unit_type_id', e.target.value)}>
          {types.map(ty => <option key={ty.id} value={ty.id}>{ty.name} ({t(':n pax', { n: ty.capacity })})</option>)}
        </select>
      </label>
      <label>{t('Precio propio / noche (€)')}
        <input inputMode="decimal" value={f.data.base_rate} onChange={e => f.setData('base_rate', e.target.value.replace(',', '.'))} placeholder={type ? t(':base_rate (el de la tipología)', { base_rate: type.base_rate }) : ''} />
        <Err m={f.errors.base_rate} />
      </label>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}

function PropertyForm({ p, entities, types, onDone }: { p: Prop | null; entities: Entity[]; types: Record<string, string>; onDone: () => void }) {
  const f = useForm({
    name: p?.name ?? '', type: p?.type ?? 'hotel', legal_entity_id: p?.legal_entity_id ?? entities[0]?.id ?? '',
    ses_establishment_code: p?.ses_establishment_code ?? '', address: p?.address ?? '', city: p?.city ?? '', province: p?.province ?? '',
    invoice_prefix: p?.invoice_prefix ?? '', auto_inspect_stayovers: p?.auto_inspect_stayovers ?? false, faucets_idle_days: p?.faucets_idle_days ?? 7,
    postal_code: p?.postal_code ?? '', latitude: p?.latitude ?? '', longitude: p?.longitude ?? '', description: p?.description ?? '',
  })
  // Pegar «40.4168, -3.7038» (como lo copia Google Maps) en la latitud rellena las dos.
  const pasteCoords = (v: string) => {
    const m = v.match(/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/)
    if (m) f.setData(d => ({ ...d, latitude: m[1], longitude: m[2] }))
    else f.setData('latitude', v)
  }
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const opts = { preserveScroll: true, onSuccess: onDone }
    p ? f.put(`/settings/properties/${p.id}`, opts) : f.post('/settings/properties', opts)
  }
  return (
    <form className="panel-form" onSubmit={submit}>
      <h3>{p ? t('Editar :name', { name: p.name }) : t('Nuevo alojamiento')}</h3>
      <div className="grid2">
        <label><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
        <label><Req>{t('Tipo')}</Req>
          <select value={f.data.type} onChange={e => f.setData('type', e.target.value)}>
            {Object.entries(types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </select>
        </label>
        <label><Req>{t('Sociedad fiscal')}</Req>
          <select value={f.data.legal_entity_id} onChange={e => f.setData('legal_entity_id', e.target.value)}>
            {entities.map(en => <option key={en.id} value={en.id}>{en.name} ({en.tax_id})</option>)}
          </select>
          <Err m={f.errors.legal_entity_id} />
        </label>
        <label>{t('Código SES.Hospedajes')}<input value={f.data.ses_establishment_code} onChange={e => f.setData('ses_establishment_code', e.target.value)} /></label>
        <label className="span2">{t('Dirección')}<input value={f.data.address} onChange={e => f.setData('address', e.target.value)} /></label>
        <label>{t('Localidad')}<input value={f.data.city} onChange={e => f.setData('city', e.target.value)} /></label>
        <label>{t('Provincia')}<input value={f.data.province} onChange={e => f.setData('province', e.target.value)} /></label>
        <label>{t('Código postal')}<input value={f.data.postal_code} maxLength={10} onChange={e => f.setData('postal_code', e.target.value)} /></label>
        <label>{t('Ubicación en el mapa')}
          <span className="row gap">
            <input inputMode="decimal" value={f.data.latitude} onChange={e => pasteCoords(e.target.value)} placeholder={t('Latitud')} aria-label={t('Latitud')} />
            <input inputMode="decimal" value={f.data.longitude} onChange={e => f.setData('longitude', e.target.value)} placeholder={t('Longitud')} aria-label={t('Longitud')} />
          </span>
          <small className="muted">{t('En Google Maps, botón derecho sobre el alojamiento y copia las coordenadas; pégalas en la latitud.')}</small>
          <Err m={f.errors.latitude || f.errors.longitude} />
        </label>
        <label className="span2">{t('Descripción')}
          <textarea rows={3} maxLength={2000} value={f.data.description} onChange={e => f.setData('description', e.target.value)} placeholder={t('Cómo es el alojamiento y qué lo hace especial. Se publica en Google y en los canales.')} />
        </label>
        <label>{t('Prefijo de facturas (opcional)')}
          <input value={f.data.invoice_prefix} maxLength={6} onChange={e => f.setData('invoice_prefix', e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))} placeholder="PAJ" />
          <small className="muted">{f.data.invoice_prefix ? t('Sus facturas: :invoice_prefix-S:p1-000001', { invoice_prefix: f.data.invoice_prefix, p1: new Date().getFullYear() }) : t('Vacío: usa la serie general de su sociedad')}</small>
          <Err m={f.errors.invoice_prefix} />
        </label>
        <label className="check span2">
          <input type="checkbox" checked={f.data.auto_inspect_stayovers} onChange={e => f.setData('auto_inspect_stayovers', e.target.checked)} />
          <span>
            {t('Revisión nocturna de habitaciones ocupadas')}
            <small className="muted">{t('Cada día a las 4:00, las unidades limpias con huésped que no sale ese día pasan a «Por revisar». Las que están por limpiar no se tocan.')}</small>
          </span>
        </label>
        <label>{t('Grifos: días sin alquilar')}
          <input type="number" min={0} max={90} value={f.data.faucets_idle_days} onChange={e => f.setData('faucets_idle_days', Number(e.target.value))} />
          <small className="muted">{t('Si una unidad pasa estos días sin alquilarse, el parte de gobernanta marca «Grifos» como pendiente en rojo. 0: nunca.')}</small>
          <Err m={f.errors.faucets_idle_days} />
        </label>
      </div>
      <div className="row gap">
        <button className="btn primary" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}

/** Alta de unidades en un alojamiento eligiendo una tipología del catálogo. */
function NewUnits({ property, types }: { property: Prop; types: PType[] }) {
  const [open, setOpen] = useState(false)
  const f = useForm({ unit_type_id: types[0]?.id ?? '', names: '', base_rate: '' })
  if (!open) return <div><button className="btn sm ghost" onClick={() => setOpen(true)}>{t('+ Añadir unidades')}</button></div>
  if (types.length === 0) return <p className="muted small">{t('Crea antes una tipología arriba.')}</p>
  return (
    <form className="panel-form inline" onSubmit={e => { e.preventDefault(); f.post(`/settings/properties/${property.id}/units`, { ...opts, onSuccess: () => { f.reset('names', 'base_rate'); setOpen(false) } }) }}>
      <div className="grid2">
        <label><Req>{t('Tipología')}</Req>
          <select value={f.data.unit_type_id} onChange={e => f.setData('unit_type_id', e.target.value)} autoFocus>
            {types.map(ty => <option key={ty.id} value={ty.id}>{ty.name} · {t(':n pax', { n: ty.capacity })} · {eur(ty.base_rate)}</option>)}
          </select>
          <Err m={f.errors.unit_type_id} />
        </label>
        <label><Req>{t('Nombres (separados por comas)')}</Req><input value={f.data.names} onChange={e => f.setData('names', e.target.value)} placeholder="101, 102, 103" /><Err m={f.errors.names} /></label>
        <label>{t('Precio propio / noche (opcional)')}<input inputMode="decimal" value={f.data.base_rate} onChange={e => f.setData('base_rate', e.target.value.replace(',', '.'))} placeholder={t('Vacío = el de la tipología')} /><Err m={f.errors.base_rate} /></label>
      </div>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>{t('Añadir')}</button>
        <button type="button" className="btn ghost sm" onClick={() => setOpen(false)}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}

// ---------- sociedades ----------

function Entities({ entities, tbai, verifactu, ses: { mode: sesMode } }: Props) {
  const [editing, setEditing] = useState<Entity | 'new' | null>(null)
  const [fiscal, setFiscal] = useState<string | null>(null)
  const [ses, setSes] = useState<string | null>(null)
  const fiscalEntity = entities.find(e => e.id === fiscal)
  const sesEntity = entities.find(e => e.id === ses)
  return (
    <section className="settings">
      <p className="muted">{t('Cada sociedad (NIF) tiene sus propias series de facturas y su sistema fiscal: Verifactu en territorio común o TicketBAI si su domicilio fiscal está en Araba, Bizkaia o Gipuzkoa.')}</p>
      <table className="data">
        <thead><tr><th>{t('Razón social')}</th><th>{t('NIF')}</th><th>{t('Localidad')}</th><th className="num">{t('Alojamientos')}</th><th>{t('Facturación')}</th><th>{t('SES.Hospedajes')}</th><th /></tr></thead>
        <tbody>
          {entities.map(en => (
            <tr key={en.id}>
              <td>{en.name}</td><td>{en.tax_id}</td><td>{en.city}</td><td className="num">{en.properties_count}</td>
              <td>
                {en.tax_system === 'ticketbai' ? <>TicketBAI · {tbai.territories[en.tbai_territory ?? ''] ?? '—'}</> : 'Verifactu'}
                {(en.tax_system === 'ticketbai' || verifactu.mode !== 'simulated') && !en.tbai_certificate_info && <><br /><small className="err">{t('Falta el certificado')}</small></>}
                {en.tax_system === 'verifactu' && en.suggested_territory && <><br /><small className="err">{t('Domicilio en :territory: le corresponde TicketBAI', { territory: tbai.territories[en.suggested_territory] })}</small></>}
              </td>
              <td>{en.ses_landlord_code ? <>{t('Arrendador')} {en.ses_landlord_code}</> : <small className={sesMode === 'simulated' ? 'muted' : 'err'}>{t('Sin credenciales')}</small>}</td>
              <td className="num">
                <button className="btn sm ghost" onClick={() => { setFiscal(null); setSes(null); setEditing(en) }}>{t('Editar')}</button>{' '}
                <button className="btn sm ghost" onClick={() => { setEditing(null); setSes(null); setFiscal(en.id) }}>{t('Sistema fiscal')}</button>{' '}
                <button className="btn sm ghost" onClick={() => { setEditing(null); setFiscal(null); setSes(en.id) }}>{t('SES.Hospedajes')}</button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <button className="btn primary" onClick={() => { setFiscal(null); setEditing('new') }}>{t('Nueva sociedad')}</button>
      {editing && <EntityForm en={editing === 'new' ? null : editing} onDone={() => setEditing(null)} />}
      {fiscalEntity && <FiscalForm key={fiscalEntity.id} en={fiscalEntity} tbai={tbai} verifactu={verifactu} onDone={() => setFiscal(null)} />}
      {sesEntity && <SesForm key={sesEntity.id} en={sesEntity} mode={sesMode} onDone={() => setSes(null)} />}
    </section>
  )
}

/** Credenciales del servicio web de SES.Hospedajes (parte de viajeros) de una sociedad. */
function SesForm({ en, mode, onDone }: { en: Entity; mode: string; onDone: () => void }) {
  const f = useForm({ ses_landlord_code: en.ses_landlord_code ?? '', ses_ws_user: en.ses_ws_user ?? '', ses_ws_password: '', ses_bookings: en.ses_bookings })
  const save = (e: React.FormEvent) => { e.preventDefault(); f.put(`/settings/companies/${en.id}/ses`, { preserveScroll: true, onSuccess: () => f.setData('ses_ws_password', '') }) }
  return (
    <form className="panel-form" onSubmit={save}>
      <h3>{t('SES.Hospedajes de :name', { name: en.name })}</h3>
      <p className="small muted">{t('El parte de viajeros se envía con las credenciales del servicio web que da el Ministerio del Interior al registrar la sociedad como arrendador en SES.Hospedajes (distintas de las del portal). El código de cada establecimiento se pone en el alojamiento.')}</p>
      {mode === 'simulated' && <p className="banner">{t('Modo simulado: los partes se validan pero no se envían al Ministerio.')}</p>}
      <div className="grid2">
        <label>{t('Código de arrendador')}<input value={f.data.ses_landlord_code} maxLength={10} inputMode="numeric" placeholder="0000000000" onChange={e => f.setData('ses_landlord_code', e.target.value.replace(/\D/g, ''))} /><Err m={f.errors.ses_landlord_code} /></label>
        <label><Req when={!!f.data.ses_landlord_code}>{t('Usuario del servicio web')}</Req><input value={f.data.ses_ws_user} onChange={e => f.setData('ses_ws_user', e.target.value)} autoComplete="off" /><Err m={f.errors.ses_ws_user} /></label>
        <label className="span2">{t('Contraseña del servicio web')}<input type="password" value={f.data.ses_ws_password} onChange={e => f.setData('ses_ws_password', e.target.value)} autoComplete="new-password" placeholder={en.ses_has_password ? t('Guardada · déjala vacía para mantenerla') : ''} /><Err m={f.errors.ses_ws_password} /></label>
      </div>
      <p className="small muted">{t('La contraseña se guarda cifrada con la clave de tu cuenta y nunca se muestra. Para quitar las credenciales, vacía el código de arrendador y guarda.')}</p>
      <label>{t('Comunicar las reservas (en 24 h, y sus cambios y anulaciones)')}
        <select value={f.data.ses_bookings} onChange={e => f.setData('ses_bookings', e.target.value as Entity['ses_bookings'])}>
          <option value="direct">{t('Solo las directas (las de Booking.com, Airbnb… las comunica la plataforma)')}</option>
          <option value="all">{t('Todas, también las de los canales')}</option>
          <option value="off">{t('Ninguna')}</option>
        </select><Err m={f.errors.ses_bookings} /></label>
      <div className="row gap">
        <button className="btn primary" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost" onClick={onDone}>{t('Cerrar')}</button>
      </div>
    </form>
  )
}

/** Sistema fiscal de una sociedad: Verifactu o TicketBAI con su territorio y su certificado de firma. */
function FiscalForm({ en, tbai, verifactu, onDone }: { en: Entity; tbai: Props['tbai']; verifactu: Props['verifactu']; onDone: () => void }) {
  const f = useForm({ tax_system: en.tax_system, tbai_territory: en.tbai_territory ?? en.suggested_territory ?? '', tbai_epigrafe: en.tbai_epigrafe ?? '' })
  // Bizkaia: personas físicas y entidades en atribución de rentas presentan el modelo 140, con el epígrafe del IAE.
  const model140 = f.data.tax_system === 'ticketbai' && f.data.tbai_territory === 'bizkaia' && /^[0-9XYZKLMEHJ]/i.test(en.tax_id ?? '')
  const cert = useForm<{ certificate: File | null; password: string }>({ certificate: null, password: '' })
  const locked = en.invoices_count > 0
  const save = (e: React.FormEvent) => { e.preventDefault(); f.put(`/settings/companies/${en.id}/tax`, { preserveScroll: true }) }
  const upload = (e: React.FormEvent) => {
    e.preventDefault()
    cert.post(`/settings/companies/${en.id}/certificate`, { preserveScroll: true, forceFormData: true, onSuccess: () => cert.reset() })
  }
  const info = en.tbai_certificate_info
  const isTbai = en.tax_system === 'ticketbai'
  const simulated = (isTbai ? tbai.mode : verifactu.mode) === 'simulated'
  return (
    <div className="panel-form">
      <h3>{t('Sistema fiscal de :name', { name: en.name })}</h3>
      <form onSubmit={save} className="stack">
        <div className="seg" role="radiogroup">
          {(['verifactu', 'ticketbai'] as const).map(k => (
            <button type="button" key={k} role="radio" aria-checked={f.data.tax_system === k} disabled={locked && en.tax_system !== k}
              className={`btn ghost ${f.data.tax_system === k ? 'on' : ''}`} onClick={() => f.setData('tax_system', k)}>
              {k === 'verifactu' ? t('Verifactu (territorio común)') : t('TicketBAI (País Vasco)')}
            </button>
          ))}
        </div>
        {f.data.tax_system === 'ticketbai' && (
          <label><Req>{t('Territorio (domicilio fiscal)')}</Req>
            <select value={f.data.tbai_territory} onChange={e => f.setData('tbai_territory', e.target.value)} disabled={locked && en.tax_system === 'ticketbai'}>
              <option value="">—</option>
              {Object.entries(tbai.territories).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </select>
            <Err m={f.errors.tbai_territory} />
          </label>
        )}
        {model140 && (
          <label><Req>{t('Epígrafe del IAE')}</Req>
            <input value={f.data.tbai_epigrafe} inputMode="numeric" maxLength={7} onChange={e => f.setData('tbai_epigrafe', e.target.value.replace(/\D/g, ''))} />
            <small className="muted">{t('Con este NIF, en Bizkaia se presenta el modelo 140 (LROE) y cada factura lleva el epígrafe de la actividad, con el formato que pide Batuz.')}</small>
            <Err m={f.errors.tbai_epigrafe} />
          </label>
        )}
        <Err m={f.errors.tax_system} />
        {locked && <p className="small muted">{t('La sociedad ya tiene facturas: su sistema fiscal no se puede cambiar.')}</p>}
        <div className="row gap">
          <button className="btn primary" disabled={f.processing || (locked && f.data.tax_system === en.tax_system && f.data.tbai_territory === (en.tbai_territory ?? '') && f.data.tbai_epigrafe === (en.tbai_epigrafe ?? ''))}>{t('Guardar')}</button>
          <button type="button" className="btn ghost" onClick={onDone}>{t('Cerrar')}</button>
        </div>
      </form>

      <form onSubmit={upload} className="stack">
          <h3>{isTbai ? t('Certificado de firma') : t('Certificado electrónico')}</h3>
          {info ? (
            <p className="small">
              <b>{info.subject}</b>{info.tax_id ? ` · ${info.tax_id}` : ''} · {t('caduca el :date', { date: info.valid_to })}
              {info.test && <> · <span className="err">{t('de pruebas: solo vale en modo simulado')}</span></>}
              {' '}<button type="button" className="link-btn inline" onClick={() => router.delete(`/settings/companies/${en.id}/certificate`, { preserveScroll: true })}>{t('Quitar')}</button>
            </p>
          ) : (
            <p className="small muted">{isTbai
              ? t('Sin certificado: hace falta para firmar cada factura. Sirve el certificado de representante de la sociedad (FNMT, Izenpe, Camerfirma...) en formato .p12 o .pfx.')
              : t('Sin certificado: hace falta para enviar los registros de facturación a la AEAT (VERI*FACTU). Sirve el certificado de representante de la sociedad o uno de sello (FNMT, Camerfirma...) en formato .p12 o .pfx.')}</p>
          )}
          <div className="grid2">
            <label><Req>{t('Fichero (.p12 / .pfx)')}</Req><input type="file" accept=".p12,.pfx,application/x-pkcs12" onChange={e => cert.setData('certificate', e.target.files?.[0] ?? null)} /><Err m={cert.errors.certificate} /></label>
            <label>{t('Contraseña del certificado')}<input type="password" value={cert.data.password} onChange={e => cert.setData('password', e.target.value)} autoComplete="off" /></label>
          </div>
          {!isTbai && simulated && <p className="banner">{t('Modo simulado: los registros no se envían a la AEAT y el certificado aún no se usa.')}</p>}
          <p className="small muted">{t('El certificado se guarda cifrado con la clave de tu cuenta y solo se usa para firmar y enviar tus facturas.')}</p>
          <div className="row gap">
            <button className="btn primary" disabled={cert.processing || !cert.data.certificate}>{info ? t('Sustituir certificado') : t('Subir certificado')}</button>
            {simulated && (
              <button type="button" className="btn ghost" onClick={() => router.post(`/settings/companies/${en.id}/test-certificate`, {}, { preserveScroll: true })}>{t('Generar certificado de pruebas')}</button>
            )}
          </div>
        </form>
    </div>
  )
}

function EntityForm({ en, onDone }: { en: Entity | null; onDone: () => void }) {
  const f = useForm({ name: en?.name ?? '', tax_id: en?.tax_id ?? '', address: en?.address ?? '', postal_code: en?.postal_code ?? '', city: en?.city ?? '', province: en?.province ?? '' })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const opts = { preserveScroll: true, onSuccess: onDone }
    en ? f.put(`/settings/companies/${en.id}`, opts) : f.post('/settings/companies', opts)
  }
  return (
    <form className="panel-form" onSubmit={submit}>
      <h3>{en ? t('Editar :name', { name: en.name }) : t('Nueva sociedad fiscal')}</h3>
      <div className="grid2">
        <label><Req>{t('Razón social')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
        <label><Req>{t('NIF / CIF')}</Req><input value={f.data.tax_id} onChange={e => f.setData('tax_id', e.target.value.toUpperCase())} /><Err m={f.errors.tax_id} /></label>
        <label className="span2">{t('Dirección fiscal')}<input value={f.data.address} onChange={e => f.setData('address', e.target.value)} /></label>
        <label>{t('Código postal')}<input value={f.data.postal_code} onChange={e => f.setData('postal_code', e.target.value)} /></label>
        <label>{t('Localidad')}<input value={f.data.city} onChange={e => f.setData('city', e.target.value)} /></label>
        <label>{t('Provincia')}<input value={f.data.province} onChange={e => f.setData('province', e.target.value)} /></label>
      </div>
      <div className="row gap">
        <button className="btn primary" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost" onClick={onDone}>{t('Cancelar')}</button>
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
      <div className="toolbar">
        <p className="muted">{t('Cada persona ve solo los alojamientos que le asignes. Los propietarios con acceso a todos gestionan esta configuración.')}</p>
        <Link className="btn ghost sm" href="/settings/activity">{t('Registro de actividad')}</Link>
      </div>
      <table className="data">
        <thead><tr><th>{t('Nombre')}</th><th>{t('Email')}</th><th>{t('Rol')}</th><th>{t('Alojamientos')}</th><th>{t('Doble factor')}</th><th /></tr></thead>
        <tbody>
          {users.map(u => (
            <tr key={u.id}>
              <td>{u.name}{u.invited_at && <><br /><span className={`tag ${u.invitation_expired ? 'warn' : ''}`}>{u.invitation_expired ? t('Invitación caducada') : t('Invitación pendiente')}</span></>}</td><td>{u.email}</td><td>{roles[u.role]?.label ?? u.role}</td>
              <td>{u.all_properties ? <b>{t('Todos')}</b> : names(u.property_ids) || <span className="err">{t('Ninguno')}</span>}</td>
              <td>{u.two_factor ? <span className="tag">{t('Activado')}</span> : u.two_factor_required ? <span className="tag warn">{t('Exigido, sin activar')}</span> : <span className="muted">{t('No')}</span>}</td>
              <td className="num">
                {u.invited_at && <>
                  <button className="btn sm ghost" onClick={() => router.post(`/settings/team/${u.id}/invitation`, {}, { preserveScroll: true })}>{t('Reenviar invitación')}</button>{' '}
                  <button className="btn sm ghost" onClick={() => confirmThen(t('¿Cancelar la invitación a :email? Se borra su usuario; podrás invitarle de nuevo.', { email: u.email }), { title: t('Cancelar la invitación'), confirm: t('Cancelar la invitación'), danger: true },
                    () => router.delete(`/settings/team/${u.id}/invitation`, { preserveScroll: true }))}>{t('Cancelar invitación')}</button>{' '}
                </>}
                <button className="btn sm ghost" onClick={() => setEditing(u)}>{t('Editar')}</button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <button className="btn primary" onClick={() => setEditing('new')}>{t('Invitar a alguien')}</button>
      {editing && <UserForm u={editing === 'new' ? null : editing} properties={properties} roles={roles} permissions={permissions} labels={permission_labels} onDone={() => setEditing(null)} />}
    </section>
  )
}

function UserForm({ u, properties, roles, permissions, labels, onDone }: {
  u: User | null; properties: Prop[]; roles: Record<string, Role>; permissions: Record<string, string[]>; labels: Record<string, string>; onDone: () => void
}) {
  const f = useForm({
    name: u?.name ?? '', email: u?.email ?? '', password: '', role: u?.role ?? 'recepcion', locale: u?.locale ?? '',
    all_properties: u?.all_properties ?? false, property_ids: u?.property_ids ?? ([] as string[]), two_factor_required: u?.two_factor_required ?? false,
  })
  const isOwner = f.data.role === 'propietario'
  const me = usePage<Shared>().props.auth.user?.id
  // Alta: por email (elige su contraseña) o con una contraseña puesta ahora.
  const [withPassword, setWithPassword] = useState(false)
  const toggle = (id: string) =>
    f.setData('property_ids', f.data.property_ids.includes(id) ? f.data.property_ids.filter(x => x !== id) : [...f.data.property_ids, id])
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const opts = { preserveScroll: true, onSuccess: onDone }
    u ? f.put(`/settings/team/${u.id}`, opts) : f.post('/settings/team', opts)
  }
  return (
    <form className="panel-form" onSubmit={submit}>
      <h3>{u ? t('Accesos de :name', { name: u.name }) : t('Invitar a alguien')}</h3>
      {!u && <p className="small muted">{withPassword ? t('Se crea ya con la contraseña que pongas: dásela tú por un medio seguro.') : t('Le llegará un email con un enlace para elegir su contraseña (caduca en 7 días).')}</p>}
      <div className="grid2">
        <label><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
        <label><Req>{t('Email')}</Req><input type="email" value={f.data.email} onChange={e => f.setData('email', e.target.value)} /><Err m={f.errors.email} /></label>
        <label><Req>{t('Rol')}</Req>
          <select value={f.data.role} onChange={e => f.setData('role', e.target.value)}>
            {Object.entries(roles).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
          </select>
        </label>
        <label>{t('Idioma')}
          <select value={f.data.locale} onChange={e => f.setData('locale', e.target.value)}>
            <option value="">{t('El de su navegador')}</option>
            {Object.entries(LOCALES).map(([k, label]) => <option key={k} value={k} lang={k}>{label}</option>)}
          </select>
        </label>
        {u ? (
          <label>{t('Nueva contraseña (opcional)')}
            <input type="password" autoComplete="new-password" value={f.data.password} onChange={e => f.setData('password', e.target.value)} placeholder={t('Mínimo 10 caracteres')} />
            <Err m={f.errors.password} />
          </label>
        ) : (
          <div className="stack">
            <label className="check"><input type="checkbox" checked={withPassword} onChange={e => { setWithPassword(e.target.checked); if (!e.target.checked) f.setData('password', '') }} /> {t('Poner yo la contraseña en lugar de enviar la invitación')}</label>
            {withPassword && <label><Req>{t('Contraseña inicial')}</Req>
              <input type="password" autoComplete="new-password" value={f.data.password} onChange={e => f.setData('password', e.target.value)} placeholder={t('Mínimo 10 caracteres')} />
              <Err m={f.errors.password} />
            </label>}
          </div>
        )}
      </div>
      <div className="role-box">
        <p className="role-help"><b>{roles[f.data.role]?.label}:</b> {roles[f.data.role]?.description}</p>
        <div className="perm-list">{(permissions[f.data.role] ?? []).map(p => <span key={p}>{labels[p]}</span>)}</div>
      </div>
      <fieldset className="access">
        <legend>{t('Alojamientos a los que accede')}</legend>
        <label className="check">
          <input type="checkbox" checked={isOwner || f.data.all_properties} disabled={isOwner} onChange={e => f.setData('all_properties', e.target.checked)} />
          {t('Todos, también los que se creen en el futuro')}{isOwner ? t(' (el propietario siempre los ve todos)') : ''}
        </label>
        {!isOwner && !f.data.all_properties && properties.map(p => (
          <label key={p.id} className="check"><input type="checkbox" checked={f.data.property_ids.includes(p.id)} onChange={() => toggle(p.id)} /> {p.name}</label>
        ))}
        <Err m={f.errors.property_ids} />
      </fieldset>
      <fieldset className="access">
        <legend>{t('Doble factor')}</legend>
        <label className="check">
          <input type="checkbox" checked={f.data.two_factor_required} onChange={e => f.setData('two_factor_required', e.target.checked)} />
          {t('Obligatorio: al entrar tendrá que activarlo con una app de autenticación')}
        </label>
        {u?.two_factor && u.id !== me && (
          <p className="small">{t('Lo tiene activado.')}{' '}
            <button type="button" className="btn ghost sm" onClick={() => confirmThen(t('¿Quitar el doble factor a :name? Úsalo si ha perdido el móvil y los códigos de recuperación: tendrá que volver a activarlo.', { name: u.name }), { title: t('Quitar el doble factor'), confirm: t('Quitar'), danger: true },
              () => router.delete(`/settings/team/${u.id}/two-factor`, { preserveScroll: true, onSuccess: onDone }))}>{t('Quitar el doble factor')}</button>
          </p>
        )}
      </fieldset>
      <div className="row gap">
        <button className="btn primary" disabled={f.processing || (!u && withPassword && f.data.password.length < 10)}>{u ? t('Guardar') : withPassword ? t('Crear usuario') : t('Enviar invitación')}</button>
        <button type="button" className="btn ghost" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}
