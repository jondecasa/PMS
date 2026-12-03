import { Link, router } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import { eur, fmtDay, fromIso } from '../lib'
import { lazy, t } from '../i18n'

interface Row {
  id: string; number: string; type: string; issue_date: string; customer_name: string | null; description: string
  total: string; status: 'issued' | 'rectified' | 'voided'; entity: string; property: string; aeat: string | null
}
interface ChainInfo { name: string; tax_id: string; records: number; pending: number; errors: string[] }

const TYPE = lazy({ F1: 'Completa', F2: 'Simplificada', R4: 'Rectificativa', R5: 'Rectificativa' } as Record<string, string>)
const STATUS = lazy({ issued: 'Vigente', rectified: 'Rectificada', voided: 'Anulada' })
const AEAT = lazy({ pending: 'Pendiente', sent: 'Enviado', accepted: 'Aceptado', rejected: 'Rechazado' } as Record<string, string>)

export default function Invoices({ invoices, chains, q, mode }: { invoices: Row[]; chains: ChainInfo[]; q: string; mode: string }) {
  const [search, setSearch] = useState(q)
  const go = (e: React.FormEvent) => { e.preventDefault(); router.get('/facturas', search ? { q: search } : {}, { preserveState: true, replace: true }) }

  return (
    <Layout title={t('Facturas')}>
      <section className="settings wide">
        {mode === 'simulated' && <p className="banner warn-banner">{t('Verifactu en modo simulado: los registros se generan y encadenan de verdad, pero no se envían a la AEAT.')}</p>}

        <div className="chains">
          {chains.map(c => (
            <div key={c.tax_id} className={`kpi ${c.errors.length ? 'warn' : ''}`}>
              <small>{c.name} · {c.tax_id}</small>
              <b>{c.errors.length ? t('Cadena con errores') : t('Cadena íntegra')}</b>
              <span>{c.records} {t('registros')}{c.pending ? t(' · :pending sin aceptar', { pending: c.pending }) : ''}</span>
              {c.errors.map(er => <span key={er} className="err">{er}</span>)}
            </div>
          ))}
        </div>

        <form className="row gap" onSubmit={go}>
          <input className="search" placeholder={t('Número, cliente o concepto')} value={search} onChange={e => setSearch(e.target.value)} aria-label={t('Buscar factura')} />
          <button className="btn ghost">{t('Buscar')}</button>
        </form>

        {invoices.length === 0 ? (
          <p className="muted">{t('No hay facturas. Se emiten desde la ficha de una reserva («Facturar»).')}</p>
        ) : (
          <table className="data">
            <thead><tr><th>{t('Número')}</th><th>{t('Fecha')}</th><th>{t('Tipo')}</th><th>{t('Cliente / concepto')}</th><th>{t('Sociedad')}</th><th className="num">{t('Total')}</th><th>{t('Estado')}</th><th>AEAT</th></tr></thead>
            <tbody>
              {invoices.map(i => (
                <tr key={i.id} className={i.status !== 'issued' ? 'dim-row' : ''}>
                  <td><Link href={`/facturas/${i.id}`}><b>{i.number}</b></Link></td>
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
