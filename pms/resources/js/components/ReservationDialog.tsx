import { Link, router } from '@inertiajs/react'
import { useCallback, useEffect, useState } from 'react'
import { CHANNELS, STATUS_LABEL, customerDocument, eur, fmtDay, fromIso, getJson, todayIso, type ReservationDetail, type Shared } from '../lib'
import { useUi } from './Layout'
import FolioSection from './FolioSection'
import InvoiceBox from './InvoiceBox'
import CardPayments from './CardPayments'
import SesReport from './SesReport'
import GuestEmailsBox from './GuestEmailsBox'
import WhatsAppBox from './WhatsAppBox'
import { NoShowButton, OtaBox } from './ChannelActions'
import { useCan } from './useCan'
import { t, tn } from '../i18n'

export default function ReservationDialog({ id, onClose }: { id: string; onClose: () => void }) {
  const ui = useUi()
  const can = useCan()
  const [r, setR] = useState<ReservationDetail | null>(null)
  const [failed, setFailed] = useState(false)
  const [busy, setBusy] = useState(false)
  const [confirmCancel, setConfirmCancel] = useState(false)
  const [paying, setPaying] = useState(false)
  const [link, setLink] = useState<string | null>(null)
  const [copied, setCopied] = useState(false)

  const load = useCallback(() => {
    getJson<ReservationDetail>(`/reservations/${id}`).then(setR).catch(() => setFailed(true))
  }, [id])
  useEffect(load, [load])

  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose])

  const [errors, setErrors] = useState<Record<string, string>>({})

  const act = (url: string, data: Record<string, unknown> = {}, close = false, onDone?: () => void) => {
    setBusy(true)
    setErrors({})
    router.post(url, data as Parameters<typeof router.post>[1], {
      preserveScroll: true,
      preserveState: true,
      onSuccess: page => {
        const l = (page.props as unknown as Shared).flash?.checkin_link
        if (l) { setLink(l); setCopied(false) }
        if (Object.keys((page.props as unknown as Shared).errors ?? {}).length) return
        onDone?.()
        close ? onClose() : load()
      },
      onError: errs => setErrors(errs),
      onFinish: () => setBusy(false),
    })
  }

  const balance = r ? parseFloat(r.balance) : 0
  const ch = r ? CHANNELS[r.channel] : null

  return (
    <div className="overlay center" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <div className="modal res-modal" role="dialog" aria-modal="true" aria-label={r ? t('Reserva :code', { code: r.code }) : t('Reserva')}>
        {!r ? (
          <div className="dr-body">
            <p className="muted">{failed ? t('No se pudo cargar la reserva.') : t('Cargando…')}</p>
            <button className="btn ghost" onClick={onClose}>{t('Cerrar')}</button>
          </div>
        ) : (
          <>
            <header className="dr-head">
              <div>
                <span className="chip" style={{ background: ch!.color }}>{ch!.label}</span>
                <span className={`chip st-${r.status}`}>{STATUS_LABEL[r.status]}</span>
                <h2>{r.holder_name}{r.customer?.vip && <span className="vip-tag" title={t('Cliente VIP')}>VIP</span>}{r.customer?.loyalty && <span className="club-tag" style={{ background: r.customer.loyalty.color }} title={t('Nivel del club de clientes')}>★ {r.customer.loyalty.name}</span>}{customerDocument(r.customer) && <span className="doc-tag" title={t('Documento registrado del titular')}>{customerDocument(r.customer)}</span>}</h2>
                <p className="muted">{r.code} · {r.property?.name} · {r.unit.name} ({r.unit.unit_type.name})</p>
              </div>
              <button className="btn ghost icon" aria-label={t('Cerrar')} onClick={onClose}>✕</button>
            </header>

            <div className="dr-body res-cols">
              <div className="res-main">
                <div className="stay">
                  <div><small>{t('Llegada')}</small><b>{fmtDay(fromIso(r.arrival))}</b></div>
                  <div className="nights">{tn(r.nights, ':n noche', ':n noches')}</div>
                  <div><small>{t('Salida')}</small><b>{fmtDay(fromIso(r.departure))}</b></div>
                </div>

                {r.group && (
                  <p className="group-line"><span className="group-tag">{t('Grupo')}</span> <b>{r.group.name}</b> · {tn(r.group.rooms, ':n habitación', ':n habitaciones')} · <Link href={`/groups/${r.group.id}`}>{t('Ver grupo')}</Link></p>
                )}
                {r.customer && <CustomerBox c={r.customer} />}

                <dl className="kv">
                  <dt>{t('Huéspedes')}</dt><dd>{r.adults} {t('adultos')}{r.children ? t(' · :children niños', { children: r.children }) : ''}</dd>
                  <dt>{t('Email')}</dt><dd>{r.holder_email ?? '—'}</dd>
                  <dt>{t('Teléfono')}</dt><dd>{r.holder_phone ?? '—'}</dd>
                  {r.notes && (<><dt>{t('Notas')}</dt><dd className="note">{r.notes}</dd></>)}
                  <dt>{t('Registrados')}</dt>
                  <dd>{r.guests.length ? r.guests.map(g => `${g.first_name} ${g.last_name} (${g.document_type}, ${g.nationality})`).join(' · ') : t('Se registran en el check-in')}</dd>
                  <dt>{t('Check-in online')}</dt>
                  <dd>
                    {r.online_checkin_at ? (r.eta ? t('Completado por el huésped · llega :eta', { eta: r.eta }) : t('Completado por el huésped'))
                      : r.checkin_link_sent_at ? t('Enlace enviado, pendiente de completar') : t('Sin enviar')}
                  </dd>
                  <SesReport r={r} canManage={can('reservations.manage')} onDone={load} />
                </dl>

                <OtaBox r={r} canManage={can('reservations.manage')} busy={busy} act={act} error={errors.channel} onChanged={load} />

                {can('reservations.manage') && r.status === 'confirmed' && !r.online_checkin_at && r.departure >= todayIso() && (
                  <div className="online-box">
                    <div className="row gap wrap">
                      <button className="btn sm ghost" disabled={busy || !r.holder_email} title={r.holder_email ? '' : t('La reserva no tiene email')} onClick={() => act(`/reservations/${r.id}/checkin-link`, { send: '1' })}>{t('Enviar enlace por email')}</button>
                      <button className="btn sm ghost" disabled={busy} onClick={() => act(`/reservations/${r.id}/checkin-link`)}>{t('Generar enlace para copiar')}</button>
                    </div>
                    {link && (
                      <div className="link-row">
                        <input readOnly value={link} aria-label={t('Enlace de check-in online')} onFocus={e => e.target.select()} />
                        <button className="btn sm primary" onClick={() => navigator.clipboard.writeText(link).then(() => setCopied(true)).catch(() => setCopied(false))}>{copied ? t('Copiado') : t('Copiar')}</button>
                      </div>
                    )}
                    <small className="muted">{t('El enlace caduca el día de salida. Generar uno nuevo anula el anterior.')}</small>
                  </div>
                )}

                <GuestEmailsBox r={r} onChanged={load} />
                <WhatsAppBox r={r} onChanged={load} />
              </div>

              {/* En pantallas anchas, la cuenta va en una segunda columna. */}
              <div className="res-side">
                <FolioSection r={{ ...r, folio_open: r.folio_open && can('folio.manage') }} busy={busy} act={act} errors={errors} />
                <CardPayments key={r.balance} r={r} onChanged={load} />
                <InvoiceBox r={{ ...r, can_invoice: r.can_invoice && can('invoices.issue') }} busy={busy} act={act} errors={errors} />
              </div>
            </div>

            <footer className="dr-foot">
              {can('reservations.manage') && r.status === 'confirmed' && (
                <button className="btn primary" disabled={r.arrival > todayIso()} title={r.arrival > todayIso() ? t('La llegada es otro día') : ''} onClick={() => ui.startCheckin(r.id)}>
                  {t('Hacer check-in')}
                </button>
              )}
              {can('reservations.manage') && r.status === 'checked_in' && (
                <button className="btn primary" disabled={busy} onClick={() => act(`/reservations/${r.id}/checkout`, {}, true)}>{t('Hacer check-out')}</button>
              )}
              {can('folio.manage') && ['confirmed', 'checked_in'].includes(r.status) && balance > 0 && (
                paying ? (
                  <span className="row gap" role="group" aria-label={t('Forma de pago')}>
                    {([['cash', t('Efectivo')], ['card', t('Datáfono')], ['transfer', t('Transferencia')]] as const).map(([m, l]) => (
                      <button key={m} className="btn primary" disabled={busy} onClick={() => act(`/reservations/${r.id}/payment`, { amount: r.balance, method: m }, false, () => setPaying(false))}>{l}</button>
                    ))}
                    <button className="btn ghost" onClick={() => setPaying(false)}>{t('No')}</button>
                  </span>
                ) : <button className="btn ghost" disabled={busy} onClick={() => setPaying(true)}>{t('Cobrar')} {eur(balance)}</button>
              )}
              {can('reservations.manage') && <NoShowButton r={r} busy={busy} act={act} />}
              {can('reservations.manage') && r.status === 'confirmed' && (confirmCancel ? (
                <span className="row gap">
                  <button className="btn danger" disabled={busy} onClick={() => act(`/reservations/${r.id}/cancel`, {}, true)}>{t('Confirmar cancelación')}</button>
                  <button className="btn ghost" onClick={() => setConfirmCancel(false)}>{t('No')}</button>
                </span>
              ) : (
                <button className="btn ghost" onClick={() => setConfirmCancel(true)}>{t('Cancelar reserva')}</button>
              ))}
            </footer>
          </>
        )}
      </div>
    </div>
  )
}

/** Lo que recepción debe saber del cliente al abrir su reserva: lista negra, preferencias, notas y si repite. */
function CustomerBox({ c }: { c: NonNullable<ReservationDetail['customer']> }) {
  const repeat = c.stays > 1
  if (!c.blocked && !c.preferences && !c.notes && !repeat) return null
  return (
    <section className={`customer-box ${c.blocked ? 'blocked' : ''}`}>
      {c.blocked && <p className="customer-alert"><b>{t('Lista negra')}</b>{c.blocked_reason ? `: ${c.blocked_reason}` : ''}</p>}
      {repeat && <p className="small muted">{tn(c.stays, ':n estancia', 'Cliente habitual · :n estancias')}</p>}
      {c.preferences && <p className="small"><b>{t('Preferencias')}:</b> {c.preferences}</p>}
      {c.notes && <p className="small"><b>{t('Notas internas')}:</b> {c.notes}</p>}
      <Link href={`/customers?c=${c.id}`} className="small">{t('Ver ficha de cliente')}</Link>
    </section>
  )
}
