import { Head, Link, router } from '@inertiajs/react'
import { useState } from 'react'
import { eur, fmtDay, fromIso } from '../lib'
import { useCan } from '../components/useCan'
import { intlLocale, lazy, t } from '../i18n'
import Req from '../components/Req'

interface Line { id?: string; description: string; quantity: string; unit_price: string; amount: string; vat_rate: string; not_subject?: boolean; remaining?: string }
interface Rec { id?: string; kind: string; sequence: number; hash: string; previous_hash: string | null; generated_at: string; status: string; aeat_csv: string | null; aeat_response?: string | null; corrects_record_id?: string | null; flags?: string | null; xml: string }
interface TbaiRec { id: string; corrects_record_id: string | null; kind: string; sequence: number; tbai_id: string; territory: string; status: string; response_code: string | null; response: string | null; xml: string }
interface Tbai { id: string; territory: string; qr_url: string; qr_svg: string; records: TbaiRec[]; mode: string; zuzendu: boolean }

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
    not_subject_total?: string
    breakdown: { rate: string; base: string; vat: string }[]
    records: Rec[]
    rectifications?: { id: string; number: string; total: string; issue_date: string }[]
  }
  qr_svg: string
  qr_url: string
  mode: string
  /** TicketBAI (sociedades del País Vasco): sustituye al QR de Verifactu. */
  tbai: Tbai | null
}

const STATUS = lazy({ issued: 'Vigente', rectified: 'Rectificada', voided: 'Anulada' })
const AEAT = lazy({ pending: 'Pendiente de envío', sent: 'Enviado', accepted: 'Aceptado', rejected: 'Rechazado' } as Record<string, string>)
const HACIENDA = lazy({ araba: 'Hacienda Foral de Álava', bizkaia: 'Hacienda Foral de Bizkaia', gipuzkoa: 'Hacienda Foral de Gipuzkoa' } as Record<string, string>)

/** Factura imprimible con QR tributario: VERI*FACTU o, en el País Vasco, TicketBAI con su identificador. */
export default function InvoiceView({ invoice: i, qr_svg, qr_url, mode, tbai, readonly = false, back_url = '/invoices' }: Props & { readonly?: boolean; back_url?: string }) {
  const [action, setAction] = useState<'rectify' | 'void' | null>(null)
  const [reason, setReason] = useState('')
  // Rectificativa parcial: importe a devolver por línea (vacío = nada).
  const [partial, setPartial] = useState(false)
  const [refund, setRefund] = useState<Record<string, string>>({})
  const refundable = i.lines.filter(l => l.id && Number(l.remaining ?? 0) > 0)
  const refundTotal = refundable.reduce((s, l) => s + (Number(refund[l.id!] || 0) || 0), 0)
  const refundOk = !partial || (refundTotal > 0 && refundable.every(l => Number(refund[l.id!] || 0) <= Number(l.remaining) + 0.001))
  const [busy, setBusy] = useState(false)
  const can = useCan()
  const alta = i.records.find(r => r.kind === 'alta')
  const lastRecord = i.records[i.records.length - 1]
  const canResubmit = !readonly && !tbai && mode !== 'simulated' && can('invoices.correct') && lastRecord?.status === 'rejected'
  const lastTbai = tbai?.records[tbai.records.length - 1]
  const tbaiRejected = !readonly && !!tbai && can('invoices.correct') && lastTbai?.status === 'rejected'
  const tbaiAction = (action: 'resend' | 'correct') => {
    setBusy(true)
    router.post(`/invoices/${i.id}/ticketbai/${action}`, {}, { preserveScroll: true, onFinish: () => setBusy(false) })
  }
  const TBAI_KIND: Record<string, string> = { alta: t('Alta'), anulacion: t('Anulación'), subsanacion: t('Subsanación') }
  const resubmit = () => {
    setBusy(true)
    router.post(`/invoices/${i.id}/resubmit`, {}, { preserveScroll: true, onFinish: () => setBusy(false) })
  }

  const submit = () => {
    setBusy(true)
    const data = action === 'rectify' && partial ? { reason, lines: Object.fromEntries(Object.entries(refund).filter(([, v]) => Number(v) > 0)) } : { reason }
    router.post(`/invoices/${i.id}/${action === 'rectify' ? 'rectify' : 'void'}`, data, { onFinish: () => { setBusy(false); setAction(null) } })
  }

  return (
    <div className="invoice-page">
      <Head title={t('Factura :number', { number: i.number })} />
      <nav className="invoice-tools no-print">
        <Link href={back_url} className="btn ghost">← {readonly ? t('Suscripción') : t('Facturas')}</Link>
        <span className="grow" />
        {!readonly && can('invoices.correct') && i.status === 'issued' && i.type.startsWith('F') && (
          <>
            <button className="btn ghost" onClick={() => setAction('rectify')}>{t('Rectificar')}</button>
            <button className="btn ghost" onClick={() => setAction('void')}>{t('Anular')}</button>
          </>
        )}
        <button className="btn primary" onClick={() => window.print()}>{t('Imprimir')}</button>
      </nav>

      {action && (
        <div className="panel-form no-print">
          <h3>{action === 'rectify' ? t('Emitir rectificativa') : t('Anular la factura')}</h3>
          {action === 'rectify' && (
            <div className="row gap" role="radiogroup">
              <label className="check"><input type="radio" checked={!partial} onChange={() => setPartial(false)} /> {t('Total: todo lo que queda')}</label>
              <label className="check"><input type="radio" checked={partial} onChange={() => setPartial(true)} /> {t('Parcial: solo unos importes')}</label>
            </div>
          )}
          <p className="small muted">
            {action === 'rectify'
              ? partial
                ? t('Se devuelve solo lo que indiques en cada línea (un descuento posterior, un consumo mal cobrado...). La factura original sigue vigente por el resto y lo que cubre sigue facturado.')
                : t('Se emite una factura rectificativa por todo lo que queda de la factura, en negativo. La reserva podrá volver a facturarse (por ejemplo, como factura completa).')
              : tbai
                ? t('Solo para facturas emitidas por error (duplicadas, a quien no correspondía). Se genera un fichero TicketBAI de anulación para la hacienda foral. Para devolver importes, usa la rectificativa.')
                : t('Solo para facturas emitidas por error (duplicadas, a quien no correspondía). Se genera un registro de anulación para la AEAT. Para devolver importes, usa la rectificativa.')}
          </p>
          {action === 'rectify' && partial && (
            <table className="data">
              <thead><tr><th>{t('Concepto')}</th><th className="num">{t('Queda')}</th><th className="num">{t('A devolver')}</th></tr></thead>
              <tbody>
                {refundable.map(l => (
                  <tr key={l.id}>
                    <td>{l.description}</td>
                    <td className="num">{eur(l.remaining!)}</td>
                    <td className="num">
                      <input type="number" min="0" step="0.01" max={l.remaining} value={refund[l.id!] ?? ''} aria-label={t('Importe a devolver de :line', { line: l.description })}
                        aria-invalid={Number(refund[l.id!] || 0) > Number(l.remaining) + 0.001}
                        onChange={e => setRefund({ ...refund, [l.id!]: e.target.value })} />
                    </td>
                  </tr>
                ))}
              </tbody>
              <tfoot><tr><td colSpan={2}>{t('Total a devolver')}</td><td className="num"><b>{eur(refundTotal)}</b></td></tr></tfoot>
            </table>
          )}
          <label><Req>{t('Motivo')}</Req><input value={reason} onChange={e => setReason(e.target.value)} autoFocus /></label>
          <div className="row gap">
            <button className={`btn ${action === 'void' ? 'danger' : 'primary'}`} disabled={busy || reason.trim().length < 5 || (action === 'rectify' && !refundOk)} onClick={submit}>
              {action === 'rectify' ? t('Emitir rectificativa') : t('Anular')}
            </button>
            <button className="btn ghost" onClick={() => setAction(null)}>{t('Cancelar')}</button>
          </div>
        </div>
      )}

      <article className="invoice-sheet">
        {i.status !== 'issued' && <div className={`stamp ${i.status}`}>{STATUS[i.status]}</div>}
        <header className="inv-head">
          <div>
            <h1>{i.entity.name}</h1>
            <p>{t('NIF')} {i.entity.tax_id}</p>
            {i.entity.address && <p>{i.entity.address}{i.entity.postal_code ? `, ${i.entity.postal_code}` : ''}{i.entity.city ? ` ${i.entity.city}` : ''}</p>}
            <p className="muted">{t('Establecimiento:')} {i.property.name}{i.property.city ? `, ${i.property.city}` : ''}</p>
          </div>
          <div className="inv-meta">
            <b>{i.type_label}</b>
            <span className="inv-number">{i.number}</span>
            <span>{t('Fecha:')} {fmtDay(fromIso(i.issue_date))} {i.issue_date.slice(0, 4)}</span>
            {i.reservation && <span>{t('Reserva')} {i.reservation.code}</span>}
          </div>
        </header>

        {i.rectified && (
          <p className="inv-note">{t('Rectifica la factura')} <Link href={`/invoices/${i.rectified.id}`}>{i.rectified.number}</Link>{t('. Motivo:')} {i.rectification_reason}</p>
        )}
        {!readonly && (i.rectifications?.length ?? 0) > 0 && (
          <p className="inv-note no-print">{t('Rectificada por:')} {i.rectifications!.map((r, k) => <span key={r.id}>{k > 0 ? ', ' : ''}<Link href={`/invoices/${r.id}`}>{r.number}</Link> ({eur(r.total)})</span>)}</p>
        )}

        <section className="inv-customer">
          <small>{t('Cliente')}</small>
          {i.customer_name ? (
            <>
              <b>{i.customer_name}</b>
              <span>{i.customer_country && i.customer_country !== 'ES' ? `${i.customer_country} · ` : ''}{t('NIF')} {i.customer_tax_id}</span>
              {i.customer_address && <span>{i.customer_address}</span>}
            </>
          ) : (
            <span>{t('Factura simplificada')}{i.reservation ? ` · ${i.reservation.holder_name}` : ''}</span>
          )}
        </section>

        <table className="inv-lines">
          <thead><tr><th>{t('Concepto')}</th><th className="num">{t('Cant.')}</th><th className="num">{t('Precio')}</th><th className="num">{t('IVA')}</th><th className="num">{t('Importe')}</th></tr></thead>
          <tbody>
            {i.lines.map((l, k) => (
              <tr key={k}>
                <td>{l.description}</td>
                <td className="num">{parseFloat(l.quantity).toLocaleString(intlLocale())}</td>
                <td className="num">{eur(l.unit_price)}</td>
                <td className="num">{l.not_subject ? t('No sujeto') : `${parseFloat(l.vat_rate)} %`}</td>
                <td className="num">{eur(l.amount)}</td>
              </tr>
            ))}
          </tbody>
        </table>

        <div className="inv-bottom">
          {tbai ? (
            <div className="inv-qr tbai">
              <div className="qr" dangerouslySetInnerHTML={{ __html: tbai.qr_svg }} />
              <code className="tbai-id">{tbai.id}</code>
              <b>TicketBAI</b>
              <small>{t('Factura verificable en la :hacienda', { hacienda: HACIENDA[tbai.territory] ?? '' })}</small>
            </div>
          ) : (
            <div className="inv-qr">
              <div className="qr" dangerouslySetInnerHTML={{ __html: qr_svg }} />
              <b>VERI*FACTU</b>
              <small>{t('Factura verificable en la sede electrónica de la AEAT')}</small>
            </div>
          )}
          <table className="inv-totals">
            <tbody>
              {i.breakdown.map(b => (
                <tr key={b.rate}><td>{t('Base imponible al')} {parseFloat(b.rate)} %</td><td className="num">{eur(b.base)}</td></tr>
              ))}
              {i.breakdown.map(b => (
                <tr key={`v${b.rate}`}><td>{t('IVA')} {parseFloat(b.rate)} %</td><td className="num">{eur(b.vat)}</td></tr>
              ))}
              {parseFloat(i.not_subject_total ?? '0') !== 0 && <tr><td>{t('No sujeto a IVA (tasa turística)')}</td><td className="num">{eur(i.not_subject_total!)}</td></tr>}
              <tr className="tot"><td>{t('Total (IVA incluido)')}</td><td className="num">{eur(i.total)}</td></tr>
            </tbody>
          </table>
        </div>
        <p className="inv-desc">{i.description}</p>
        {i.void_reason && <p className="inv-note">{t('Anulada:')} {i.void_reason}</p>}
      </article>

      {!readonly && tbai && <section className="inv-records no-print">
        <h2>{t('Ficheros TicketBAI')}</h2>
        {tbai.mode === 'simulated' && <p className="banner warn-banner">{t('Modo simulado: los ficheros se firman pero no se envían a la hacienda foral.')}</p>}
        {tbai.records.map(r => (
          <details key={r.sequence} className="record" open={r.status === 'rejected'}>
            <summary>
              <b>#{r.sequence} · {TBAI_KIND[r.kind] ?? r.kind}</b> · {AEAT[r.status] ?? r.status}{r.response_code ? ` · ${r.response_code}` : ''}
              {r.corrects_record_id && <> · {t('subsana el #:n', { n: tbai.records.find(o => o.id === r.corrects_record_id)?.sequence ?? '?' })}</>}
              {tbai.records.some(o => o.corrects_record_id === r.id && o.status === 'accepted') && <> · {t('subsanado')}</>}
            </summary>
            <dl className="kv">
              <dt>{t('Identificador')}</dt><dd><code>{r.tbai_id}</code></dd>
              <dt>{t('Hacienda')}</dt><dd>{HACIENDA[r.territory] ?? r.territory}</dd>
              {r.response && <><dt>{t('Respuesta')}</dt><dd className={r.status === 'rejected' ? 'err' : ''}>{r.response}</dd></>}
            </dl>
            <pre className="xml">{r.xml}</pre>
          </details>
        ))}
        {tbaiRejected && lastTbai && (
          <div className="panel-form">
            <p className="small">
              {t('La hacienda foral ha rechazado el último fichero. Si el motivo era el certificado, un servicio caído o un dato de la sociedad (corrígelo antes en Configuración), reenvíalo tal cual.')}
              {tbai.zuzendu && lastTbai.kind !== 'anulacion' && <> {t('Si el fallo estaba en el contenido del fichero, subsánalo: se genera de nuevo con la misma huella y se envía al servicio de subsanación (Zuzendu).')}</>}
              {' '}{t('Si lo erróneo son los datos de la factura (cliente, importes), emite una rectificativa.')}
            </p>
            <div className="row gap">
              <button className="btn primary" disabled={busy} onClick={() => tbaiAction('resend')}>{t('Reenviar')}</button>
              {tbai.zuzendu && lastTbai.kind !== 'anulacion' && <button className="btn ghost" disabled={busy} onClick={() => tbaiAction('correct')}>{t('Subsanar')}</button>}
            </div>
          </div>
        )}
        <p className="small muted">{t('QR:')} <a href={tbai.qr_url}>{tbai.qr_url}</a></p>
      </section>}

      {!readonly && !tbai && <section className="inv-records no-print">
        <h2>{t('Registros Verifactu')}</h2>
        {mode === 'simulated' && <p className="banner warn-banner">{t('Modo simulado: los registros no se envían a la AEAT. El envío real requiere el certificado electrónico de la sociedad.')}</p>}
        {mode === 'aeat_test' && <p className="banner">{t('Entorno de pruebas de la AEAT: los registros se envían, pero no tienen efectos fiscales.')}</p>}
        {i.records.map(r => (
          <details key={r.sequence} className="record" open={r.status === 'rejected'}>
            <summary>
              <b>#{r.sequence} · {r.kind === 'alta' ? t('Alta') : t('Anulación')}</b> · {AEAT[r.status] ?? r.status}{r.aeat_csv ? t(' · CSV :aeat_csv', { aeat_csv: r.aeat_csv }) : ''}
              {r.corrects_record_id && <> · {t('corrige el #:n', { n: i.records.find(o => o.id === r.corrects_record_id)?.sequence ?? '?' })}</>}
              {i.records.some(o => o.corrects_record_id && o.corrects_record_id === r.id) && <> · {t('corregido')}</>}
            </summary>
            <dl className="kv">
              {r.flags && <><dt>{t('Indicadores')}</dt><dd><code>{r.flags}</code></dd></>}
              <dt>{t('Huella')}</dt><dd><code>{r.hash}</code></dd>
              <dt>{t('Anterior')}</dt><dd><code>{r.previous_hash ?? t('— primer registro de la sociedad')}</code></dd>
              <dt>{t('Generado')}</dt><dd>{r.generated_at}</dd>
              {r.aeat_response && <><dt>{t('Respuesta de la AEAT')}</dt><dd className={r.status === 'rejected' ? 'err' : undefined}>{r.aeat_response}</dd></>}
            </dl>
            <pre className="xml">{r.xml}</pre>
          </details>
        ))}
        {canResubmit && (
          <div className="panel-form">
            <p className="small">{t('La AEAT ha rechazado el último registro. Corrige lo que indica (por ejemplo, la razón social o el NIF de la sociedad en Configuración) y genera un registro nuevo que lo sustituye: el rechazado se conserva en la cadena.')}</p>
            <button className="btn primary" disabled={busy} onClick={resubmit}>{t('Corregir y reenviar')}</button>
          </div>
        )}
        {alta && <p className="small muted">{t('QR:')} <a href={qr_url}>{qr_url}</a></p>}
      </section>}
    </div>
  )
}
