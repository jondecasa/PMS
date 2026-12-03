import { Head, Link, router } from '@inertiajs/react'
import { useState } from 'react'
import { eur, fmtDay, fromIso } from '../lib'
import { useCan } from '../components/useCan'

interface Line { description: string; quantity: string; unit_price: string; amount: string; vat_rate: string }
interface Rec { kind: string; sequence: number; hash: string; previous_hash: string | null; generated_at: string; status: string; aeat_csv: string | null; xml: string }

interface Props {
  invoice: {
    id: string; number: string; type: string; type_label: string; description: string; issue_date: string
    customer_name: string | null; customer_tax_id: string | null; customer_address: string | null; customer_country: string | null
    base_total: string; vat_total: string; total: string; status: 'issued' | 'rectified' | 'voided'
    void_reason: string | null; rectification_reason: string | null
    entity: { name: string; tax_id: string; address: string | null; postal_code: string | null; city: string | null; province: string | null }
    property: { name: string; address: string | null; city: string | null }
    rectified: { id: string; number: string } | null
    reservation: { code: string; holder_name: string } | null
    lines: Line[]
    breakdown: { rate: string; base: string; vat: string }[]
    records: Rec[]
  }
  qr_svg: string
  qr_url: string
  mode: string
}

const STATUS = { issued: 'Vigente', rectified: 'Rectificada', voided: 'Anulada' }
const AEAT = { pending: 'Pendiente de envío', sent: 'Enviado', accepted: 'Aceptado', rejected: 'Rechazado' } as Record<string, string>

/** Factura imprimible con QR tributario y leyenda VERI*FACTU. */
export default function InvoiceView({ invoice: i, qr_svg, qr_url, mode, readonly = false, back_url = '/facturas' }: Props & { readonly?: boolean; back_url?: string }) {
  const [action, setAction] = useState<'rectify' | 'void' | null>(null)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const alta = i.records.find(r => r.kind === 'alta')
  const can = useCan()

  const submit = () => {
    setBusy(true)
    router.post(`/facturas/${i.id}/${action === 'rectify' ? 'rectificar' : 'anular'}`, { reason }, { onFinish: () => { setBusy(false); setAction(null) } })
  }

  return (
    <div className="invoice-page">
      <Head title={`Factura ${i.number}`} />
      <nav className="invoice-tools no-print">
        <Link href={back_url} className="btn ghost">← {readonly ? 'Suscripción' : 'Facturas'}</Link>
        <span className="grow" />
        {!readonly && can('invoices.correct') && i.status === 'issued' && i.type.startsWith('F') && (
          <>
            <button className="btn ghost" onClick={() => setAction('rectify')}>Rectificar</button>
            <button className="btn ghost" onClick={() => setAction('void')}>Anular</button>
          </>
        )}
        <button className="btn primary" onClick={() => window.print()}>Imprimir</button>
      </nav>

      {action && (
        <div className="panel-form no-print">
          <h3>{action === 'rectify' ? 'Emitir rectificativa (abono total)' : 'Anular la factura'}</h3>
          <p className="small muted">
            {action === 'rectify'
              ? 'Se emite una factura rectificativa por el importe total en negativo. La reserva podrá volver a facturarse (por ejemplo, como factura completa).'
              : 'Solo para facturas emitidas por error (duplicadas, a quien no correspondía). Se genera un registro de anulación para la AEAT. Para devolver importes, usa la rectificativa.'}
          </p>
          <label>Motivo<input value={reason} onChange={e => setReason(e.target.value)} autoFocus /></label>
          <div className="row gap">
            <button className={`btn ${action === 'void' ? 'danger' : 'primary'}`} disabled={busy || reason.trim().length < 5} onClick={submit}>
              {action === 'rectify' ? 'Emitir rectificativa' : 'Anular'}
            </button>
            <button className="btn ghost" onClick={() => setAction(null)}>Cancelar</button>
          </div>
        </div>
      )}

      <article className="invoice-sheet">
        {i.status !== 'issued' && <div className={`stamp ${i.status}`}>{STATUS[i.status]}</div>}
        <header className="inv-head">
          <div>
            <h1>{i.entity.name}</h1>
            <p>NIF {i.entity.tax_id}</p>
            {i.entity.address && <p>{i.entity.address}{i.entity.postal_code ? `, ${i.entity.postal_code}` : ''}{i.entity.city ? ` ${i.entity.city}` : ''}</p>}
            <p className="muted">Establecimiento: {i.property.name}{i.property.city ? `, ${i.property.city}` : ''}</p>
          </div>
          <div className="inv-meta">
            <b>{i.type_label}</b>
            <span className="inv-number">{i.number}</span>
            <span>Fecha: {fmtDay(fromIso(i.issue_date))} {i.issue_date.slice(0, 4)}</span>
            {i.reservation && <span>Reserva {i.reservation.code}</span>}
          </div>
        </header>

        {i.rectified && (
          <p className="inv-note">Rectifica la factura <Link href={`/facturas/${i.rectified.id}`}>{i.rectified.number}</Link>. Motivo: {i.rectification_reason}</p>
        )}

        <section className="inv-customer">
          <small>Cliente</small>
          {i.customer_name ? (
            <>
              <b>{i.customer_name}</b>
              <span>{i.customer_country && i.customer_country !== 'ES' ? `${i.customer_country} · ` : ''}NIF {i.customer_tax_id}</span>
              {i.customer_address && <span>{i.customer_address}</span>}
            </>
          ) : (
            <span>Factura simplificada{i.reservation ? ` · ${i.reservation.holder_name}` : ''}</span>
          )}
        </section>

        <table className="inv-lines">
          <thead><tr><th>Concepto</th><th className="num">Cant.</th><th className="num">Precio</th><th className="num">IVA</th><th className="num">Importe</th></tr></thead>
          <tbody>
            {i.lines.map((l, k) => (
              <tr key={k}>
                <td>{l.description}</td>
                <td className="num">{parseFloat(l.quantity).toLocaleString('es-ES')}</td>
                <td className="num">{eur(l.unit_price)}</td>
                <td className="num">{parseFloat(l.vat_rate)} %</td>
                <td className="num">{eur(l.amount)}</td>
              </tr>
            ))}
          </tbody>
        </table>

        <div className="inv-bottom">
          <div className="inv-qr">
            <div className="qr" dangerouslySetInnerHTML={{ __html: qr_svg }} />
            <b>VERI*FACTU</b>
            <small>Factura verificable en la sede electrónica de la AEAT</small>
          </div>
          <table className="inv-totals">
            <tbody>
              {i.breakdown.map(b => (
                <tr key={b.rate}><td>Base imponible al {parseFloat(b.rate)} %</td><td className="num">{eur(b.base)}</td></tr>
              ))}
              {i.breakdown.map(b => (
                <tr key={`v${b.rate}`}><td>IVA {parseFloat(b.rate)} %</td><td className="num">{eur(b.vat)}</td></tr>
              ))}
              <tr className="tot"><td>Total (IVA incluido)</td><td className="num">{eur(i.total)}</td></tr>
            </tbody>
          </table>
        </div>
        <p className="inv-desc">{i.description}</p>
        {i.void_reason && <p className="inv-note">Anulada: {i.void_reason}</p>}
      </article>

      {!readonly && <section className="inv-records no-print">
        <h2>Registros Verifactu</h2>
        {mode === 'simulated' && <p className="banner warn-banner">Modo simulado: los registros no se envían a la AEAT. El envío real requiere el certificado electrónico de la sociedad.</p>}
        {i.records.map(r => (
          <details key={r.sequence} className="record">
            <summary>
              <b>#{r.sequence} · {r.kind === 'alta' ? 'Alta' : 'Anulación'}</b> · {AEAT[r.status] ?? r.status}{r.aeat_csv ? ` · CSV ${r.aeat_csv}` : ''}
            </summary>
            <dl className="kv">
              <dt>Huella</dt><dd><code>{r.hash}</code></dd>
              <dt>Anterior</dt><dd><code>{r.previous_hash ?? '— primer registro de la sociedad'}</code></dd>
              <dt>Generado</dt><dd>{r.generated_at}</dd>
            </dl>
            <pre className="xml">{r.xml}</pre>
          </details>
        ))}
        {alta && <p className="small muted">QR: <a href={qr_url}>{qr_url}</a></p>}
      </section>}
    </div>
  )
}
