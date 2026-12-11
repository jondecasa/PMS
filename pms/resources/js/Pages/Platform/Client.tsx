import { Link, router, useForm, usePage } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../../components/Layout'
import { eur, type Shared } from '../../lib'
import { t } from '../../i18n'
import { BILLING_STATUS, CHARGE_STATUS, CLIENT_STATUS, CYCLE, fmtPeriod, tone } from './labels'
import Req from '../../components/Req'

interface Charge {
  id: number; period: string; property_name: string | null; net: string; vat: string; total: string; status: string
  invoice_number: string | null; platform_invoice_id: string | null; failure_message: string | null
  invoice_error: string | null; attempts: number; hosted_invoice_url: string | null; paid_at: string | null
}
interface Props {
  client: {
    id: string; slug: string; name: string; status: string; cell_id: string; price_list: string; billing_cycle: string
    billing_status: string; payment_method: string | null; billing_email: string | null; created_at: string | null
    standing: { state: 'ok' | 'grace' | 'blocked'; since: string | null; blocks_at: string | null }
    customer: { name: string | null; tax_id: string | null; address: string | null; country: string | null }
    usage: { units: number; properties: number } | null
    quote: { monthly: string } | null
    properties: ClientProperty[]
    entities: { id: string; name: string; tax_id: string | null }[]
    in_this_cell: boolean
    charges: Charge[]
    snapshots: { id: number; period: string; property_name: string | null; billable_units: number; properties: number; monthly_amount: string; price_list: string }[]
    booking_css: string | null
    booking_urls: { name: string; url: string }[]
  }
  price_lists: PriceListOption[]
  types: Record<string, string>
}
interface PriceListOption { version: string; name: string; is_current: boolean }
interface ClientProperty {
  id: string; name: string; type: string; city: string | null; units: number
  own_price_list: string | null; own_billing_cycle: string | null; price_list: string; billing_cycle: string; monthly: string; per_unit: string | null
}

/** Ficha de un cliente de Kaku: datos, tarifa, cobros y acciones. */
export default function PlatformClient({ client: c, price_lists, types }: Props) {
  const { flash } = usePage<Shared>().props
  const plan = useForm({ price_list: c.price_list, billing_cycle: c.billing_cycle })
  const [confirmSuspend, setConfirmSuspend] = useState(false)
  const [busy, setBusy] = useState<number | 'status' | null>(null)

  const setStatus = (status: 'active' | 'suspended') => {
    setBusy('status')
    router.put(`/plataforma/clientes/${c.id}/estado`, { status }, { preserveScroll: true, onFinish: () => { setBusy(null); setConfirmSuspend(false) } })
  }
  const retry = (ch: Charge) => {
    setBusy(ch.id)
    router.post(`/plataforma/cobros/${ch.id}/reintentar`, {}, { preserveScroll: true, onFinish: () => setBusy(null) })
  }

  return (
    <Layout title={c.name} actions={<Link href="/plataforma" className="btn ghost">← {t('Clientes')}</Link>}>
      <section className="settings wide">
        {flash.credentials && (
          <div className="panel-form">
            <h3>{t('Acceso del propietario')}</h3>
            <p>{t('Envíaselo por un canal seguro. La contraseña no se volverá a mostrar; podrá cambiarla en «Mi perfil».')}</p>
            <dl className="facts">
              <dt>{t('Subdominio')}</dt><dd>{flash.credentials.slug}</dd>
              <dt>{t('Email')}</dt><dd>{flash.credentials.email}</dd>
              <dt>{t('Contraseña inicial')}</dt><dd><span className="secret">{flash.credentials.password}</span></dd>
            </dl>
          </div>
        )}

        <div className="cards">
          <div className="card">
            <header>
              <h3>{t('Cuenta')}</h3>
              <span className={`tag ${tone(c.status)}`}>{CLIENT_STATUS[c.status] ?? c.status}</span>
            </header>
            <dl className="facts">
              <dt>{t('Subdominio')}</dt><dd>{c.slug}</dd>
              <dt>{t('Alta')}</dt><dd>{c.created_at ?? '—'}</dd>
              <dt>{t('Celda')}</dt><dd>{c.cell_id}</dd>
              {c.usage && <><dt>{t('Uso actual')}</dt><dd>{t(':units unidades en :properties alojamientos', { units: c.usage.units, properties: c.usage.properties })}</dd></>}
              {c.quote && <><dt>{t('Le toca pagar')}</dt><dd>{t(':amount al mes, sin IVA', { amount: eur(c.quote.monthly) })}</dd></>}
            </dl>
            {c.status === 'suspended' ? (
              <div className="row gap">
                <button className="btn primary" disabled={busy === 'status'} onClick={() => setStatus('active')}>{t('Reactivar cuenta')}</button>
              </div>
            ) : c.status === 'active' && (
              confirmSuspend ? (
                <div className="row gap wrap">
                  <span className="small">{t('Nadie de la cuenta podrá entrar y dejará de facturarse. Sus datos se conservan.')}</span>
                  <button className="btn danger" disabled={busy === 'status'} onClick={() => setStatus('suspended')}>{t('Sí, suspender')}</button>
                  <button className="btn ghost" onClick={() => setConfirmSuspend(false)}>{t('Cancelar')}</button>
                </div>
              ) : (
                <div className="row gap"><button className="btn ghost" onClick={() => setConfirmSuspend(true)}>{t('Suspender cuenta')}</button></div>
              )
            )}
          </div>

          <div className="card">
            <header>
              <h3>{t('Facturación')}</h3>
              <span className={`tag ${tone(c.billing_status)}`}>{BILLING_STATUS[c.billing_status] ?? c.billing_status}</span>
            </header>
            {c.standing.state !== 'ok' && (
              <p className="banner danger-banner">
                {c.standing.state === 'blocked'
                  ? t('Reservas bloqueadas por impago desde el :date.', { date: c.standing.blocks_at ?? '' })
                  : t('Impago desde el :since: en periodo de gracia hasta el :date.', { since: c.standing.since ?? '', date: c.standing.blocks_at ?? '' })}
              </p>
            )}
            <dl className="facts">
              <dt>{t('Facturar a')}</dt><dd>{c.customer.name ?? '—'}{c.customer.tax_id && <> · {c.customer.tax_id}</>}</dd>
              {c.customer.address && <><dt>{t('Dirección')}</dt><dd>{c.customer.address}</dd></>}
              <dt>{t('Email')}</dt><dd>{c.billing_email ?? '—'}</dd>
              <dt>{t('Método de pago')}</dt><dd>{c.payment_method ?? <span className="muted">{t('No lo ha añadido aún')}</span>}</dd>
            </dl>
          </div>

          <form className="card" onSubmit={e => { e.preventDefault(); plan.put(`/plataforma/clientes/${c.id}/tarifa`, { preserveScroll: true }) }}>
            <header><h3>{t('Tarifa por defecto')}</h3></header>
            <p className="small muted">{t('La de los alojamientos que no tienen tarifa propia.')}</p>
            <label><Req>{t('Tarifa')}</Req>
              <select value={plan.data.price_list} onChange={e => plan.setData('price_list', e.target.value)}>
                {price_lists.map(p => <option key={p.version} value={p.version}>{p.version} · {p.name}{p.is_current ? ` (${t('vigente')})` : ''}</option>)}
              </select>
            </label>
            <label><Req>{t('Pago')}</Req>
              <select value={plan.data.billing_cycle} onChange={e => plan.setData('billing_cycle', e.target.value)}>
                {Object.entries(CYCLE).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
              </select>
            </label>
            <p className="small muted">{t('El cambio se aplica desde la próxima foto mensual; los cobros ya hechos no cambian.')}</p>
            <div className="row gap"><button className="btn primary" disabled={plan.processing || !plan.isDirty}>{t('Guardar')}</button></div>
          </form>
        </div>

        <Properties c={c} price_lists={price_lists} types={types} />

        <h3>{t('Cobros')}</h3>
        {c.charges.length === 0 ? <p className="muted">{t('Aún no se le ha cobrado ningún mes.')}</p> : (
          <table className="data">
            <thead><tr><th>{t('Mes')}</th><th>{t('Alojamiento')}</th><th>{t('Factura')}</th><th className="num">{t('Base')}</th><th className="num">{t('Total')}</th><th>{t('Estado')}</th><th /></tr></thead>
            <tbody>
              {c.charges.map(ch => (
                <tr key={ch.id} className={ch.status === 'void' ? 'dim-row' : ''}>
                  <td>{fmtPeriod(ch.period)}</td>
                  <td>{ch.property_name ?? <span className="muted">{t('Todos')}</span>}</td>
                  <td>{ch.platform_invoice_id ? <Link href={`/facturas/${ch.platform_invoice_id}`}>{ch.invoice_number}</Link> : <span className="muted">{t('Sin emitir')}</span>}</td>
                  <td className="num">{eur(ch.net)}</td>
                  <td className="num">{eur(ch.total)}</td>
                  <td>
                    <span className={`tag ${tone(ch.status)}`}>{CHARGE_STATUS[ch.status] ?? ch.status}</span>
                    {ch.paid_at && <small className="muted"> {ch.paid_at}</small>}
                    {(ch.failure_message || ch.invoice_error) && ch.status !== 'paid' && <><br /><small className="err">{ch.invoice_error ?? ch.failure_message}</small></>}
                  </td>
                  <td className="num">
                    {['pending', 'failed'].includes(ch.status) && <button className="btn ghost sm" disabled={busy === ch.id} onClick={() => retry(ch)}>{t('Reintentar')}</button>}
                    {ch.hosted_invoice_url && <a className="btn ghost sm" href={ch.hosted_invoice_url} target="_blank" rel="noreferrer">Stripe</a>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}

        <h3>{t('Uso mes a mes')}</h3>
        {c.snapshots.length === 0 ? <p className="muted">{t('Aún no hay fotos de uso: se toman a principio de cada mes.')}</p> : (
          <table className="data">
            <thead><tr><th>{t('Mes')}</th><th>{t('Alojamiento')}</th><th className="num">{t('Unidades')}</th><th>{t('Tarifa')}</th><th className="num">{t('Al mes')}</th></tr></thead>
            <tbody>
              {c.snapshots.map(s => (
                <tr key={s.id}><td>{fmtPeriod(s.period)}</td><td>{s.property_name ?? <span className="muted">{t('Todos (:n)', { n: s.properties })}</span>}</td><td className="num">{s.billable_units}</td><td>{s.price_list}</td><td className="num">{eur(s.monthly_amount)}</td></tr>
              ))}
            </tbody>
          </table>
        )}

        <BookingCss c={c} />
      </section>
    </Layout>
  )
}

/**
 * Alojamientos del cliente: cada uno con su tarifa y su factura mensual. Aquí
 * se dan de alta y se les asigna la tarifa (vacía = la por defecto del cliente).
 */
function Properties({ c, price_lists, types }: { c: Props['client']; price_lists: PriceListOption[]; types: Record<string, string> }) {
  const [adding, setAdding] = useState(false)
  const f = useForm({ name: '', type: 'hotel', city: '', legal_entity_id: c.entities[0]?.id ?? '', entity_name: '', entity_tax_id: '', price_list: '', billing_cycle: '' })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    f.post(`/plataforma/clientes/${c.id}/alojamientos`, { preserveScroll: true, onSuccess: () => { f.reset(); setAdding(false) } })
  }
  const listName = (v: string) => price_lists.find(p => p.version === v)?.name ?? v

  return (
    <>
      <div className="row gap between">
        <h3>{t('Alojamientos')}</h3>
        {c.in_this_cell && !adding && <button className="btn primary sm" onClick={() => setAdding(true)}>{t('+ Dar de alta alojamiento')}</button>}
      </div>
      {!c.in_this_cell && <p className="muted">{t('Este cliente vive en otra celda: gestiona sus alojamientos desde allí.')}</p>}

      {adding && (
        <form className="card" onSubmit={submit}>
          <header><h3>{t('Nuevo alojamiento')}</h3></header>
          <div className="row gap wrap">
            <label className="grow"><Req>{t('Nombre')}</Req><input autoFocus value={f.data.name} onChange={e => f.setData('name', e.target.value)} />{f.errors.name && <span className="err">{f.errors.name}</span>}</label>
            <label><Req>{t('Tipo')}</Req><select value={f.data.type} onChange={e => f.setData('type', e.target.value)}>{Object.entries(types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></label>
            <label>{t('Localidad')}<input value={f.data.city} onChange={e => f.setData('city', e.target.value)} /></label>
          </div>
          <div className="row gap wrap">
            <label className="grow">{t('Sociedad que factura')}
              <select value={f.data.legal_entity_id} onChange={e => f.setData('legal_entity_id', e.target.value)}>
                {c.entities.map(en => <option key={en.id} value={en.id}>{en.name}{en.tax_id ? ` · ${en.tax_id}` : ''}</option>)}
                <option value="">{t('Nueva sociedad…')}</option>
              </select>
              {f.errors.legal_entity_id && <span className="err">{f.errors.legal_entity_id}</span>}
            </label>
            {!f.data.legal_entity_id && (
              <>
                <label className="grow"><Req>{t('Nombre de la sociedad')}</Req><input value={f.data.entity_name} onChange={e => f.setData('entity_name', e.target.value)} />{f.errors.entity_name && <span className="err">{f.errors.entity_name}</span>}</label>
                <label>{t('NIF')}<input value={f.data.entity_tax_id} onChange={e => f.setData('entity_tax_id', e.target.value)} /></label>
              </>
            )}
          </div>
          <div className="row gap wrap">
            <label className="grow">{t('Tarifa')}
              <select value={f.data.price_list} onChange={e => f.setData('price_list', e.target.value)}>
                <option value="">{t('La por defecto del cliente (:name)', { name: listName(c.price_list) })}</option>
                {price_lists.map(p => <option key={p.version} value={p.version}>{p.version} · {p.name}{p.is_current ? ` (${t('vigente')})` : ''}</option>)}
              </select>
              {f.errors.price_list && <span className="err">{f.errors.price_list}</span>}
            </label>
            <label>{t('Pago')}
              <select value={f.data.billing_cycle} onChange={e => f.setData('billing_cycle', e.target.value)}>
                <option value="">{t('Como el cliente (:cycle)', { cycle: CYCLE[c.billing_cycle] ?? c.billing_cycle })}</option>
                {Object.entries(CYCLE).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
              </select>
            </label>
          </div>
          <p className="small muted">{t('Se le factura aparte, con su propia factura mensual. El cliente añade después sus habitaciones o apartamentos en Configuración.')}</p>
          <div className="row gap">
            <button className="btn primary" disabled={f.processing || !f.data.name.trim()}>{t('Dar de alta')}</button>
            <button type="button" className="btn ghost" onClick={() => setAdding(false)}>{t('Cancelar')}</button>
          </div>
        </form>
      )}

      {c.properties.length === 0 ? (c.in_this_cell && <p className="muted">{t('Aún no tiene alojamientos.')}</p>) : (
        <div className="table-scroll"><table className="data platform-props">
          <thead><tr><th>{t('Alojamiento')}</th><th className="num">{t('Unidades')}</th><th>{t('Tarifa')}</th><th>{t('Pago')}</th><th className="num">{t('Al mes')}</th></tr></thead>
          <tbody>
            {c.properties.map(p => <PropertyRow key={p.id} c={c} p={p} price_lists={price_lists} types={types} />)}
          </tbody>
        </table></div>
      )}
    </>
  )
}

function PropertyRow({ c, p, price_lists, types }: { c: Props['client']; p: ClientProperty; price_lists: PriceListOption[]; types: Record<string, string> }) {
  const [busy, setBusy] = useState(false)
  const save = (data: { price_list: string | null; billing_cycle: string | null }) => {
    setBusy(true)
    router.put(`/plataforma/clientes/${c.id}/alojamientos/${p.id}/tarifa`, data, { preserveScroll: true, onFinish: () => setBusy(false) })
  }
  const own = p.own_price_list ?? ''
  const ownCycle = p.own_billing_cycle ?? ''
  return (
    <tr>
      <td>{p.name}<br /><small className="muted">{types[p.type] ?? p.type}{p.city ? ` · ${p.city}` : ''}</small></td>
      <td className="num">{p.units}</td>
      <td>
        <select disabled={busy} value={own} aria-label={t('Tarifa de :name', { name: p.name })} onChange={e => save({ price_list: e.target.value || null, billing_cycle: ownCycle || null })}>
          <option value="">{t('Por defecto (:version)', { version: c.price_list })}</option>
          {price_lists.map(l => <option key={l.version} value={l.version} title={l.name}>{l.version}</option>)}
        </select>
      </td>
      <td>
        <select disabled={busy} value={ownCycle} aria-label={t('Pago de :name', { name: p.name })} onChange={e => save({ price_list: own || null, billing_cycle: e.target.value || null })}>
          <option value="">{t('Como el cliente')}</option>
          {Object.entries(CYCLE).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
        </select>
      </td>
      <td className="num">{eur(p.monthly)}{p.per_unit && <><br /><small className="muted">{t(':price/unidad', { price: eur(p.per_unit) })}</small></>}</td>
    </tr>
  )
}

/** CSS propio del motor de reservas del cliente: se añade a sus páginas públicas de reserva. */
function BookingCss({ c }: { c: Props['client'] }) {
  const f = useForm({ booking_css: c.booking_css ?? '' })
  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/plataforma/clientes/${c.id}/css`, { preserveScroll: true }) }}>
      <header><h3>{t('Estilo del motor de reservas')}</h3></header>
      <p className="small muted">{t('CSS que se añade a las páginas de reserva de este cliente, para adaptarlas a su web (colores, tipografía, logo…). La página usa las variables --brand, --bg, --ink y la clase .booking-page.')}</p>
      <textarea className="code" rows={10} spellCheck={false} value={f.data.booking_css} onChange={e => f.setData('booking_css', e.target.value)}
        placeholder={':root { --brand: #0f4c81; }\n.booking-page h1 { font-family: Georgia, serif; }'} aria-label={t('CSS propio')} />
      {f.errors.booking_css && <span className="err">{f.errors.booking_css}</span>}
      <div className="row gap wrap">
        <button className="btn primary" disabled={f.processing || !f.isDirty}>{t('Guardar')}</button>
        {c.booking_urls.map(u => <a key={u.url} className="btn ghost sm" href={u.url} target="_blank" rel="noreferrer">{u.name} ↗</a>)}
      </div>
    </form>
  )
}
