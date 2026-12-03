import { Head, router } from '@inertiajs/react'
import { useState } from 'react'
import { eur, fmtDay, fromIso } from '../lib'

interface Props {
  token: string
  payment: { kind: 'charge' | 'preauth'; amount: string; description: string; status: string; failure: string | null; provider: 'stripe' | 'redsys' }
  property: string
  first_name: string
  stay: { arrival: string; departure: string }
  redsys_form: { action: string; fields: Record<string, string> } | null
  simulated?: boolean
}

/**
 * Pago con tarjeta del huésped. Los datos de la tarjeta se introducen en la
 * página segura de Stripe o del banco (Redsys), nunca en el PMS.
 */
export default function GuestPay({ token, payment: p, property, first_name, stay, redsys_form, simulated }: Props) {
  const [busy, setBusy] = useState(false)
  const preauth = p.kind === 'preauth'
  const done = p.status === 'paid' || p.status === 'authorized'

  return (
    <div className="guest-page">
      <Head title={`Pago · ${property}`} />
      <div className="guest-shell">
        <header className="flow-hero">
          <small>{property}</small>
          <b>Hola, {first_name}</b>
          <span>{fmtDay(fromIso(stay.arrival))} → {fmtDay(fromIso(stay.departure))}</span>
        </header>

        <main className="pad">
          {done ? (
            <div className="done-box">
              <div className="big-ok" aria-hidden><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg></div>
              <h1>{preauth ? 'Fianza registrada' : '¡Pago recibido!'}</h1>
              <p>{preauth ? `Hemos retenido ${eur(p.amount)} en tu tarjeta. No es un cobro: se libera al terminar la estancia.` : `Hemos recibido ${eur(p.amount)}. ¡Gracias!`}</p>
            </div>
          ) : p.status === 'expired' ? (
            <p className="banner warn-banner">Este enlace ha caducado. Pide uno nuevo al alojamiento.</p>
          ) : p.status !== 'pending' ? (
            <>
              <p className="banner danger-banner">El pago no se ha completado{p.failure ? `: ${p.failure}` : '.'}</p>
              <p className="small muted">Puedes pedir al alojamiento un enlace nuevo.</p>
            </>
          ) : (
            <>
              <h1>{preauth ? 'Fianza' : 'Pago'} de {eur(p.amount)}</h1>
              <p>{p.description}</p>
              {preauth && <p className="small muted">Es una retención en tu tarjeta, no un cobro. Se libera al terminar la estancia si todo está en orden.</p>}

              {simulated ? (
                <div className="sim-card">
                  <p className="small"><b>Pasarela simulada</b> (desarrollo): con Stripe real aquí se abriría su página segura.</p>
                  <div className="row gap">
                    <button className="btn primary grow" disabled={busy} onClick={() => { setBusy(true); router.post(`/pago/${token}/simulado`, { result: 'ok' }) }}>Pagar con Visa ···4242</button>
                    <button className="btn ghost" disabled={busy} onClick={() => { setBusy(true); router.post(`/pago/${token}/simulado`, { result: 'ko' }) }}>Rechazar</button>
                  </div>
                </div>
              ) : redsys_form ? (
                // El formulario firmado va directo al banco: el PMS nunca ve la tarjeta.
                <form method="post" action={redsys_form.action} onSubmit={() => setBusy(true)}>
                  {Object.entries(redsys_form.fields).map(([k, v]) => <input key={k} type="hidden" name={k} value={v} />)}
                  <button className="btn primary block" disabled={busy}>{busy ? 'Abriendo el pago seguro…' : `Pagar ${eur(p.amount)} con tarjeta`}</button>
                </form>
              ) : (
                <button className="btn primary block" disabled={busy} onClick={() => { setBusy(true); router.post(`/pago/${token}/iniciar`, {}, { onFinish: () => setBusy(false) }) }}>
                  {busy ? 'Abriendo el pago seguro…' : `Pagar ${eur(p.amount)} con tarjeta`}
                </button>
              )}
              <p className="small muted">Pago seguro con verificación 3D Secure en la página de {p.provider === 'redsys' ? 'tu banco (Redsys)' : 'Stripe'}. El alojamiento nunca ve los datos de tu tarjeta.</p>
            </>
          )}
        </main>
      </div>
    </div>
  )
}
