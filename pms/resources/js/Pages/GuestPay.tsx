import { Head, router } from '@inertiajs/react'
import { useState } from 'react'
import { eur, fmtDay, fromIso } from '../lib'
import { intlLocale, t } from '../i18n'
import LangSwitch from '../components/LangSwitch'

interface Props {
  token: string
  payment: { kind: 'charge' | 'preauth'; amount: string; description: string; status: string; failure: string | null; provider: 'stripe' | 'redsys'; save_card: boolean }
  merchant: string | null
  property: string
  first_name: string
  stay: { arrival: string; departure: string }
  redsys_form: { action: string; fields: Record<string, string> } | null
  simulated?: boolean
  booking: { code: string; status: string; hold_expires_at: string | null; email: string | null; room: string | null; total: string; path: string; club?: { level: string; name: string } | null } | null
}

/**
 * Pago con tarjeta del huésped. Los datos de la tarjeta se introducen en la
 * página segura de Stripe o del banco (Redsys), nunca en el PMS.
 */
export default function GuestPay({ token, payment: p, property, merchant, first_name, stay, redsys_form, simulated, booking }: Props) {
  const [busy, setBusy] = useState(false)
  const preauth = p.kind === 'preauth'
  const done = p.status === 'paid' || p.status === 'authorized'
  const holdUntil = booking?.hold_expires_at ? new Date(booking.hold_expires_at) : null
  const canRetry = booking?.status === 'pending' && !!holdUntil && holdUntil > new Date()

  return (
    <div className="guest-page">
      <Head title={t('Pago · :property', { property }) + ' ·'} />
      <div className="guest-shell">
        <LangSwitch className="lang-corner" />
        <header className="flow-hero">
          <small>{property}</small>
          <b>{t('Hola,')} {first_name}</b>
          <span>{fmtDay(fromIso(stay.arrival))} → {fmtDay(fromIso(stay.departure))}{booking?.room ? ` · ${booking.room}` : ''}</span>
        </header>

        <main className="pad">
          {done ? (
            <div className="done-box">
              <div className="big-ok" aria-hidden><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg></div>
              {booking ? (
                <>
                  <h1>{t('¡Reserva confirmada!')}</h1>
                  <p>{t('Localizador')} <b>{booking.code}</b></p>
                  <p>{t('Hemos recibido :p0. Te hemos enviado los datos de la reserva a :email.', { p0: eur(p.amount), email: booking.email ?? '' })}</p>
                  {parseFloat(p.amount) < parseFloat(booking.total) && <p className="small muted">{t('El resto (:p0) se paga en el alojamiento.', { p0: eur(parseFloat(booking.total) - parseFloat(p.amount)) })}</p>}
                </>
              ) : (
                <>
                  <h1>{preauth ? t('Fianza registrada') : t('¡Pago recibido!')}</h1>
                  <p>{preauth ? t('Hemos retenido :p0 en tu tarjeta. No es un cobro: se libera al terminar la estancia.', { p0: eur(p.amount) }) : t('Hemos recibido :p0. ¡Gracias!', { p0: eur(p.amount) })}</p>
                </>
              )}
            </div>
          ) : p.status === 'expired' ? (
            booking ? (
              <>
                <p className="banner warn-banner">{t('El plazo para pagar ha terminado y la reserva se ha cancelado.')}</p>
                <a className="btn primary block" href={booking.path}>{t('Volver a buscar')}</a>
              </>
            ) : <p className="banner warn-banner">{t('Este enlace ha caducado. Pide uno nuevo al alojamiento.')}</p>
          ) : p.status !== 'pending' ? (
            <>
              <p className="banner danger-banner">{t('El pago no se ha completado')}{p.failure ? `: ${p.failure}` : '.'}</p>
              {canRetry ? (
                <button className="btn primary block" disabled={busy} onClick={() => { setBusy(true); router.post(`/pay/${token}/retry`, {}, { onFinish: () => setBusy(false) }) }}>{t('Volver a intentarlo')}</button>
              ) : booking ? (
                <a className="btn primary block" href={booking.path}>{t('Volver a buscar')}</a>
              ) : (
                <p className="small muted">{t('Puedes pedir al alojamiento un enlace nuevo.')}</p>
              )}
            </>
          ) : (
            <>
              {booking && holdUntil && (
                <p className="banner">{t('Reserva :code: guardamos tu habitación hasta las :time. Si no se completa el pago, se cancela sola.', { code: booking.code, time: holdUntil.toLocaleTimeString(intlLocale(), { hour: '2-digit', minute: '2-digit' }) })}</p>
              )}
              {booking?.club && <p className="banner bk-promo-banner">★ {t(':club: como socio de nivel :level, el descuento de tu nivel ya está aplicado.', { club: booking.club.name, level: booking.club.level })}</p>}
              <h1>{preauth ? t('Fianza') : t('Pago')} {t('de')} {eur(p.amount)}</h1>
              <p>{p.description}</p>
              {preauth && <p className="small muted">{t('Es una retención en tu tarjeta, no un cobro. Se libera al terminar la estancia si todo está en orden.')}</p>}
              {p.save_card && (
                <p className="small banner">{t('Al pagar, autorizas a :merchant a guardar tu tarjeta (lo hace la pasarela de pago, no el alojamiento) para cobrarte los cargos pendientes de esta estancia, como consumos o daños. Te avisaremos por email de cada cargo.', { merchant: merchant ?? property })}</p>
              )}

              {simulated ? (
                <div className="sim-card">
                  <p className="small"><b>{t('Pasarela simulada')}</b> {t('(desarrollo): con Stripe real aquí se abriría su página segura.')}</p>
                  <div className="row gap">
                    <button className="btn primary grow" disabled={busy} onClick={() => { setBusy(true); router.post(`/pay/${token}/simulated`, { result: 'ok' }) }}>{t('Pagar con Visa ···4242')}</button>
                    <button className="btn ghost" disabled={busy} onClick={() => { setBusy(true); router.post(`/pay/${token}/simulated`, { result: 'ko' }) }}>{t('Rechazar')}</button>
                  </div>
                </div>
              ) : redsys_form ? (
                // El formulario firmado va directo al banco: el PMS nunca ve la tarjeta.
                <form method="post" action={redsys_form.action} onSubmit={() => setBusy(true)}>
                  {Object.entries(redsys_form.fields).map(([k, v]) => <input key={k} type="hidden" name={k} value={v} />)}
                  <button className="btn primary block" disabled={busy}>{busy ? t('Abriendo el pago seguro…') : t('Pagar :p0 con tarjeta', { p0: eur(p.amount) })}</button>
                </form>
              ) : (
                <button className="btn primary block" disabled={busy} onClick={() => { setBusy(true); router.post(`/pay/${token}/start`, {}, { onFinish: () => setBusy(false) }) }}>
                  {busy ? t('Abriendo el pago seguro…') : t('Pagar :p0 con tarjeta', { p0: eur(p.amount) })}
                </button>
              )}
              <p className="small muted">{t('Pago seguro con verificación 3D Secure en la página de')} {p.provider === 'redsys' ? t('tu banco (Redsys)') : t('Stripe')}{t('. El alojamiento nunca ve los datos de tu tarjeta.')}</p>
            </>
          )}
        </main>
      </div>
    </div>
  )
}
