import { Link, router } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import { useCan } from '../components/useCan'
import { eur, fmtDay, fromIso } from '../lib'
import { lazy, t, tn } from '../i18n'

interface Row {
  id: string; number: string; type: string; issue_date: string; customer_name: string | null; description: string
  total: string; status: 'issued' | 'rectified' | 'voided'; entity: string; property: string; aeat: string | null
}
interface ChainInfo { name: string; tax_id: string; system: 'verifactu' | 'ticketbai'; territory: string | null; records: number; pending: number; rejected: number; errors: string[] }

const TYPE = lazy({ F1: 'Completa', F2: 'Simplificada', R4: 'Rectificativa', R5: 'Rectificativa' } as Record<string, string>)
const STATUS = lazy({ issued: 'Vigente', rectified: 'Rectificada', voided: 'Anulada' })
const AEAT = lazy({ pending: 'Pendiente', sent: 'Enviado', accepted: 'Aceptado', rejected: 'Rechazado' } as Record<string, string>)
const TERRITORY = lazy({ araba: 'Araba', bizkaia: 'Bizkaia', gipuzkoa: 'Gipuzkoa' } as Record<string, string>)

export default function Invoices({ invoices, chains, q, mode, tbai_mode }: { invoices: Row[]; chains: ChainInfo[]; q: string; mode: string; tbai_mode: string }) {
  const verifactu = chains.length === 0 || chains.some(c => c.system === 'verifactu')
  const tbai = chains.some(c => c.system === 'ticketbai')
  const [search, setSearch] = useState(q)
  const can = useCan()
  const go = (e: React.FormEvent) => { e.preventDefault(); router.get('/invoices', search ? { q: search } : {}, { preserveState: true, replace: true }) }

  return (
    <Layout title={t('Facturas')}>
      <section className="settings wide">
        {verifactu && mode === 'simulated' && <p className="banner warn-banner">{t('Verifactu en modo simulado: los registros se generan y encadenan de verdad, pero no se envían a la AEAT.')}</p>}
        {tbai && tbai_mode === 'simulated' && <p className="banner warn-banner">{t('TicketBAI en modo simulado: los ficheros se firman y encadenan de verdad, pero no se envían a la hacienda foral.')}</p>}
        {tbai && tbai_mode === 'pruebas' && <p className="banner warn-banner">{t('TicketBAI en modo pruebas: los ficheros van a los entornos de pruebas de las diputaciones.')}</p>}

        <div className="chains">
          {chains.map(c => (
            <div key={c.tax_id} className={`kpi ${c.errors.length ? 'warn' : ''}`}>
              <small>{c.name} · {c.tax_id} · {c.system === 'ticketbai' ? `TicketBAI ${TERRITORY[c.territory ?? ''] ?? ''}` : 'Verifactu'}</small>
              <b>{c.errors.length ? t('Cadena con errores') : t('Cadena íntegra')}</b>
              <span>{c.records} {c.system === 'ticketbai' ? t('ficheros') : t('registros')}{c.pending ? t(' · :pending sin aceptar', { pending: c.pending }) : ''}</span>
              {c.rejected > 0 && <span className="err">{tn(c.rejected, ':n rechazado: revísalo en la factura.', ':n rechazados: revísalos en sus facturas.')}</span>}
              {c.errors.map(er => <span key={er} className="err">{er}</span>)}
            </div>
          ))}
        </div>

        <form className="row gap" onSubmit={go}>
          <input className="search" placeholder={t('Número, cliente o concepto')} value={search} onChange={e => setSearch(e.target.value)} aria-label={t('Buscar factura')} />
          <button className="btn ghost">{t('Buscar')}</button>
          <span className="grow" />
          {can('invoices.issue') && <Link href="/invoices/new" className="btn primary">{t('Nueva factura (venta sin reserva)')}</Link>}
        </form>

        {invoices.length === 0 ? (
          <p className="muted">{t('No hay facturas. Se emiten desde la ficha de una reserva («Facturar») o, para ventas sin reserva, con «Nueva factura».')}</p>
        ) : (
          <table className="data">
            <thead><tr><th>{t('Número')}</th><th>{t('Fecha')}</th><th>{t('Tipo')}</th><th>{t('Cliente / concepto')}</th><th>{t('Sociedad')}</th><th className="num">{t('Total')}</th><th>{t('Estado')}</th><th>{t('Envío')}</th></tr></thead>
            <tbody>
              {invoices.map(i => (
                <tr key={i.id} className={i.status !== 'issued' ? 'dim-row' : ''}>
                  <td><Link href={`/invoices/${i.id}`}><b>{i.number}</b></Link></td>
                  <td>{fmtDay(fromIso(i.issue_date))}</td>
                  <td>{TYPE[i.type] ?? i.type}</td>
                  <td>{i.customer_name ?? <span className="muted">{i.description}</span>}</td>
                  <td>{i.entity}<br /><small className="muted">{i.property}</small></td>
                  <td className="num">{eur(i.total)}</td>
                  <td>{STATUS[i.status]}</td>
                  <td>{i.aeat ? AEAT[i.aeat] : '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </Layout>
  )
}
