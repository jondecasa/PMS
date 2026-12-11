import { Link, useForm } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../../components/Layout'
import { eur } from '../../lib'
import { t, tn } from '../../i18n'
import { BILLING_STATUS, CHARGE_STATUS, CLIENT_STATUS, CYCLE, fmtPeriod, tone } from './labels'
import Req from '../../components/Req'

interface Client {
  id: string; slug: string; name: string; status: string; price_list: string | null; billing_cycle: string
  billing_status: string; payment_method: string | null; created_at: string | null
  units: number | null; monthly: string | null; last_period: string | null
  last_charge: { period: string; status: string; total: string } | null
  failed_charges: number
}
interface Props {
  summary: {
    clients: number; suspended: number; units: number; mrr: string; past_due: number; no_method: number
    failed_charges: number; pending_charges: number; last_period: string | null
  }
  clients: Client[]
  current_price_list: string
}

const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)

/** Plataforma: resumen del negocio y lista de clientes. */
export default function PlatformIndex({ summary: s, clients, current_price_list }: Props) {
  const [creating, setCreating] = useState(false)
  const [filter, setFilter] = useState<'all' | 'attention' | 'suspended'>('all')
  const f = useForm({ name: '', slug: '', owner_name: '', owner_email: '' })

  const attention = (c: Client) => c.status === 'active' && (c.billing_status !== 'active' || c.failed_charges > 0)
  const shown = clients.filter(c => filter === 'all' ? true : filter === 'suspended' ? c.status === 'suspended' : attention(c))

  return (
    <Layout title={t('Plataforma')} actions={<Link href="/plataforma/tarifas" className="btn ghost">{t('Tarifas')}</Link>}>
      <section className="settings wide">
        <div className="kpis">
          <div className="kpi"><small>{t('Ingreso mensual recurrente')}</small><b>{eur(s.mrr)}</b><span>{t('Sin IVA · última foto: :period', { period: fmtPeriod(s.last_period) })}</span></div>
          <div className="kpi"><small>{t('Clientes activos')}</small><b>{s.clients}</b><span>{s.suspended ? tn(s.suspended, ':n suspendido', ':n suspendidos') : t('Ninguno suspendido')}</span></div>
          <div className="kpi"><small>{t('Unidades facturadas')}</small><b>{s.units}</b><span>{s.units && s.clients ? t(':n por cliente de media', { n: Math.round(s.units / s.clients) }) : '—'}</span></div>
          <div className={`kpi ${s.failed_charges || s.past_due ? 'warn' : ''}`}>
            <small>{t('Cobros')}</small>
            <b>{s.failed_charges ? tn(s.failed_charges, ':n fallido', ':n fallidos') : t('Al día')}</b>
            <span>{[s.pending_charges ? tn(s.pending_charges, ':n pendiente', ':n pendientes') : null, s.no_method ? tn(s.no_method, ':n sin método de pago', ':n sin método de pago') : null].filter(Boolean).join(' · ') || t('Sin pendientes')}</span>
          </div>
        </div>

        <div className="row gap wrap">
          <div className="seg" role="tablist">
            {([['all', t('Todos')], ['attention', t('Requieren atención')], ['suspended', t('Suspendidos')]] as const).map(([k, label]) => (
              <button key={k} role="tab" aria-selected={filter === k} className={`btn ghost ${filter === k ? 'on' : ''}`} onClick={() => setFilter(k)}>{label}</button>
            ))}
          </div>
          <span className="grow" />
          <button className="btn primary" onClick={() => setCreating(v => !v)}>{creating ? t('Cancelar') : t('Nuevo cliente')}</button>
        </div>

        {creating && (
          <form className="panel-form" onSubmit={e => { e.preventDefault(); f.post('/plataforma/clientes') }}>
            <h3>{t('Nuevo cliente')}</h3>
            <div className="grid2">
              <label><Req>{t('Nombre comercial')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} autoFocus /><Err m={f.errors.name} /></label>
              <label>{t('Subdominio')}<input value={f.data.slug} onChange={e => f.setData('slug', e.target.value.toLowerCase())} placeholder={t('Se saca del nombre si lo dejas vacío')} /><Err m={f.errors.slug} /></label>
              <label><Req>{t('Nombre del propietario')}</Req><input value={f.data.owner_name} onChange={e => f.setData('owner_name', e.target.value)} /><Err m={f.errors.owner_name} /></label>
              <label><Req>{t('Email del propietario')}</Req><input type="email" value={f.data.owner_email} onChange={e => f.setData('owner_email', e.target.value)} /><Err m={f.errors.owner_email} /></label>
            </div>
            <p className="small muted">{t('Contrata con la tarifa vigente (:version). Se crea su cuenta con un usuario propietario y una contraseña inicial que verás una sola vez.', { version: current_price_list })}</p>
            <div className="row gap"><button className="btn primary" disabled={f.processing}>{t('Dar de alta')}</button></div>
          </form>
        )}

        {shown.length === 0 ? (
          <p className="muted">{filter === 'all' ? t('Aún no hay clientes.') : t('Ningún cliente en esta lista.')}</p>
        ) : (
          <table className="data">
            <thead>
              <tr>
                <th>{t('Cliente')}</th><th>{t('Cuenta')}</th><th>{t('Tarifa')}</th><th className="num">{t('Unidades')}</th>
                <th className="num">{t('Al mes')}</th><th>{t('Pago')}</th><th>{t('Último cobro')}</th>
              </tr>
            </thead>
            <tbody>
              {shown.map(c => (
                <tr key={c.id} className={c.status === 'suspended' ? 'dim-row' : ''}>
                  <td><Link href={`/plataforma/clientes/${c.id}`}><b>{c.name}</b></Link><br /><small className="muted">{c.slug}</small></td>
                  <td><span className={`tag ${tone(c.status)}`}>{CLIENT_STATUS[c.status] ?? c.status}</span></td>
                  <td>{c.price_list}<br /><small className="muted">{CYCLE[c.billing_cycle] ?? c.billing_cycle}</small></td>
                  <td className="num">{c.units ?? '—'}</td>
                  <td className="num">{c.monthly ? eur(c.monthly) : '—'}</td>
                  <td><span className={`tag ${tone(c.billing_status)}`}>{BILLING_STATUS[c.billing_status] ?? c.billing_status}</span>{c.payment_method && <><br /><small className="muted">{c.payment_method}</small></>}</td>
                  <td>
                    {c.last_charge ? <>{fmtPeriod(c.last_charge.period)} · {eur(c.last_charge.total)}<br /><small className={c.last_charge.status === 'failed' ? 'err' : 'muted'}>{CHARGE_STATUS[c.last_charge.status] ?? c.last_charge.status}</small></> : <span className="muted">—</span>}
                    {c.failed_charges > 1 && <><br /><small className="err">{tn(c.failed_charges, ':n fallido', ':n fallidos')}</small></>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </Layout>
  )
}
