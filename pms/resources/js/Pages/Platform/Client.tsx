import { Link, router, useForm, usePage } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../../components/Layout'
import { eur, type Shared } from '../../lib'
import { t } from '../../i18n'
import { BILLING_STATUS, CHARGE_STATUS, CLIENT_STATUS, CYCLE, fmtPeriod, tone } from './labels'

interface Charge {
  id: number; period: string; net: string; vat: string; total: string; status: string
  invoice_number: string | null; platform_invoice_id: string | null; failure_message: string | null
  invoice_error: string | null; attempts: number; hosted_invoice_url: string | null; paid_at: string | null
}
interface Props {
  client: {
    id: string; slug: string; name: string; status: string; cell_id: string; price_list: string; billing_cycle: string
    billing_status: string; payment_method: string | null; billing_email: string | null; created_at: string | null
    customer: { name: string | null; tax_id: string | null; address: string | null; country: string | null }
    usage: { units: number; properties: number } | null
    quote: { monthly: string; net: string; cycle: string } | null
    charges: Charge[]
    snapshots: { period: string; billable_units: number; properties: number; monthly_amount: string; price_list: string }[]
    booking_css: string | null
    booking_urls: { name: string; url: string }[]
  }
  price_lists: { version: string; name: string; is_current: boolean }[]
}

/** Ficha de un cliente de Kaku: datos, tarifa, cobros y acciones. */
export default function PlatformClient({ client: c, price_lists }: Props) {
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
            <dl className="facts">
              <dt>{t('Facturar a')}</dt><dd>{c.customer.name ?? '—'}{c.customer.tax_id && <> · {c.customer.tax_id}</>}</dd>
              {c.customer.address && <><dt>{t('Dirección')}</dt><dd>{c.customer.address}</dd></>}
              <dt>{t('Email')}</dt><dd>{c.billing_email ?? '—'}</dd>
              <dt>{t('Método de pago')}</dt><dd>{c.payment_method ?? <span className="muted">{t('No lo ha añadido aún')}</span>}</dd>
            </dl>
          </div>

          <form className="card" onSubmit={e => { e.preventDefault(); plan.put(`/plataforma/clientes/${c.id}/tarifa`, { preserveScroll: true }) }}>
            <header><h3>{t('Tarifa')}</h3></header>
            <label>{t('Tarifa')}
              <select value={plan.data.price_list} onChange={e => plan.setData('price_list', e.target.value)}>
                {price_lists.map(p => <option key={p.version} value={p.version}>{p.version} · {p.name}{p.is_current ? ` (${t('vigente')})` : ''}</option>)}
              </select>
            </label>
            <label>{t('Pago')}
              <select value={plan.data.billing_cycle} onChange={e => plan.setData('billing_cycle', e.target.value)}>
                {Object.entries(CYCLE).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
              </select>
            </label>
            <p className="small muted">{t('El cambio se aplica desde la próxima foto mensual; los cobros ya hechos no cambian.')}</p>
            <div className="row gap"><button className="btn primary" disabled={plan.processing || !plan.isDirty}>{t('Guardar')}</button></div>
          </form>
        </div>

        <h3>{t('Cobros')}</h3>
        {c.charges.length === 0 ? <p className="muted">{t('Aún no se le ha cobrado ningún mes.')}</p> : (
          <table className="data">
            <thead><tr><th>{t('Mes')}</th><th>{t('Factura')}</th><th className="num">{t('Base')}</th><th className="num">{t('Total')}</th><th>{t('Estado')}</th><th /></tr></thead>
            <tbody>
              {c.charges.map(ch => (
                <tr key={ch.id} className={ch.status === 'void' ? 'dim-row' : ''}>
                  <td>{fmtPeriod(ch.period)}</td>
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
            <thead><tr><th>{t('Mes')}</th><th className="num">{t('Unidades')}</th><th className="num">{t('Alojamientos')}</th><th>{t('Tarifa')}</th><th className="num">{t('Al mes')}</th></tr></thead>
            <tbody>
              {c.snapshots.map(s => (
                <tr key={s.period}><td>{fmtPeriod(s.period)}</td><td className="num">{s.billable_units}</td><td className="num">{s.properties}</td><td>{s.price_list}</td><td className="num">{eur(s.monthly_amount)}</td></tr>
              ))}
            </tbody>
          </table>
        )}

        <BookingCss c={c} />
      </section>
    </Layout>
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
