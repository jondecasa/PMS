import { Head, router, usePage } from '@inertiajs/react'
import { Fragment, useState } from 'react'
import { eur, fmtDay, fromIso } from '../lib'
import { DocScanner, GuestFields, SignaturePad, applyMrz, emptyGuest, guestOk, sampleGuest, type GuestForm } from '../components/checkinParts'
import { t, tn } from '../i18n'
import LangSwitch from '../components/LangSwitch'
import Req from '../components/Req'

interface Props {
  token: string
  property: string
  reservation: { first_name: string; arrival: string; departure: string; unit: string; adults: number; completed: boolean; eta: string | null; balance: string }
  etas: string[]
  /** Extras que aún puede añadir (vacío si ya completó el check-in). */
  extras: { id: string; name: string; description: string | null; price: string; pricing: 'unit' | 'night' | 'person_night'; amount: string }[]
  can_pay: boolean
  errors: Record<string, string>
}

type Step = 'start' | 'guests' | 'sign' | 'extras' | 'summary' | 'done'

const PER: Record<string, string> = { unit: '', night: 'por noche', person_night: 'por persona y noche' }

/** Check-in online desde el móvil del huésped. No muestra datos guardados: solo permite enviarlos. */
export default function GuestCheckin({ token, property, reservation: r, etas, extras, can_pay, errors }: Props) {
  const steps: Step[] = ['start', 'guests', 'sign', ...(extras.length ? ['extras' as const] : []), 'summary']
  const [step, setStep] = useState<Step>(r.completed ? 'done' : 'start')
  const next = () => setStep(steps[steps.indexOf(step) + 1] ?? 'done')
  const [chosen, setChosen] = useState<string[]>([])
  const picked = extras.filter(x => chosen.includes(x.id))
  const pickedTotal = picked.reduce((s, x) => s + Number(x.amount), 0)
  const [paying, setPaying] = useState(false)
  const demo = usePage<{ demo_account?: boolean }>().props.demo_account
  const [eta, setEta] = useState(etas[2])
  const [guests, setGuests] = useState<GuestForm[]>(() => Array.from({ length: Math.max(1, r.adults) }, emptyGuest))
  const [current, setCurrent] = useState(0)
  // Huéspedes con el documento ya leído: el lector sigue a la vista con su aviso.
  const [scanned, setScanned] = useState<number[]>([])
  const [signed, setSigned] = useState(false)
  const [consent, setConsent] = useState(false)
  const [sending, setSending] = useState(false)

  const g = guests[current]
  const setGuest = (ng: GuestForm) => setGuests(gs => gs.map((x, i) => (i === current ? ng : x)))
  const guestErrors = Object.fromEntries(
    Object.entries(errors).filter(([k]) => k.startsWith(`guests.${current}.`)).map(([k, v]) => [k.split('.')[2], v]),
  )

  const nextGuest = () => (current < guests.length - 1 ? setCurrent(c => c + 1) : next())

  const send = () => {
    setSending(true)
    router.post(`/checkin/${token}`, { guests: guests as never, eta, signed, consent, extras: chosen }, {
      preserveScroll: true,
      onSuccess: () => setStep('done'),
      onError: errs => {
        const k = Object.keys(errs)[0] ?? ''
        if (k.startsWith('guests.')) { setCurrent(+k.split('.')[1] || 0); setStep('guests') } else if (k === 'signed') setStep('sign')
      },
      onFinish: () => setSending(false),
    })
  }

  return (
    <div className="guest-page">
      {/* El « ·» final evita el sufijo de la marca (ver app.tsx). */}
      <Head title={t('Check-in online · :property', { property }) + ' ·'} />
      <div className="guest-shell">
        <LangSwitch className="lang-corner" />
        <header className="flow-hero">
          <small>{property}</small>
          <b>{t('Hola,')} {r.first_name}</b>
          <span>{fmtDay(fromIso(r.arrival))} → {fmtDay(fromIso(r.departure))} · {r.unit}</span>
        </header>

        {step !== 'done' && (
          <div className="dots" aria-label={t('Paso :step de :total', { step: steps.indexOf(step) + 1, total: steps.length })}>
            {steps.map((s, i) => <i key={s} className={i <= steps.indexOf(step) ? 'on' : ''} />)}
          </div>
        )}

        <main className="pad">
          {step === 'start' && (
            <>
              <h1>{t('Agiliza tu llegada')}</h1>
              <p>{tn(guests.length, 'Completa ahora los datos de tu documento y al llegar solo tendrás que recoger la llave. Son 2 minutos.', 'Completa ahora los datos de los :n adultos y al llegar solo tendrás que recoger la llave. Son 2 minutos.')}</p>
              <label><Req>{t('¿A qué hora llegarás?')}</Req>
                <select value={eta} onChange={e => setEta(e.target.value)}>
                  {etas.map(x => <option key={x} value={x}>{x}</option>)}
                </select>
              </label>
              <button className="btn primary block" onClick={next}>{t('Empezar')}</button>
            </>
          )}

          {step === 'guests' && (
            <>
              <h1>{guests.length > 1 ? t('Huésped :p0 de :length', { p0: current + 1, length: guests.length }) : t('Tu documento')}</h1>
              {(!g.document_number || scanned.includes(current)) && <DocScanner key={current} onScan={m => { setScanned(s => [...s, current]); setGuest(applyMrz(g, m)) }}
                onSample={demo ? () => { const s = sampleGuest(current); if (current === 0) s.first_name = r.first_name; setGuest(s) } : undefined} />}
              <GuestFields g={g} onChange={setGuest} errors={guestErrors} arrival={r.arrival} first={guests[0]} contactRequired={current === 0} />
              <div className="row gap">
                {current > 0 && <button className="btn ghost" onClick={() => setCurrent(c => c - 1)}>{t('Anterior')}</button>}
                <button className="btn primary grow" disabled={!guestOk(g, r.arrival, current === 0)} onClick={nextGuest}>{t('Continuar')}</button>
              </div>
            </>
          )}

          {step === 'sign' && (
            <>
              <h1>{t('Firma')}</h1>
              <p className="small">{t('Firma como titular de la reserva, aceptando las normas del alojamiento.')}</p>
              <SignaturePad onChange={setSigned} />
              {errors.signed && <p className="err">{errors.signed}</p>}
              <button className="btn primary block" disabled={!signed} onClick={next}>{t('Continuar')}</button>
            </>
          )}

          {step === 'extras' && (
            <>
              <h1>{t('¿Quieres añadir algo?')}</h1>
              <p className="small muted">{t('Lo dejamos preparado para tu llegada. Es opcional.')}</p>
              <div className="extra-list">
                {extras.map(x => (
                  <label key={x.id} className={`extra-opt ${chosen.includes(x.id) ? 'on' : ''}`}>
                    <input type="checkbox" checked={chosen.includes(x.id)} onChange={e => setChosen(c => (e.target.checked ? [...c, x.id] : c.filter(id => id !== x.id)))} />
                    <span className="grow"><b>{x.name}</b>{x.description && <small className="muted">{x.description}</small>}</span>
                    <span className="num"><b>{eur(Number(x.amount))}</b>{x.pricing !== 'unit' && <small className="muted">{eur(Number(x.price))} {t(PER[x.pricing])}</small>}</span>
                  </label>
                ))}
              </div>
              <button className="btn primary block" onClick={next}>{chosen.length ? t('Añadir y continuar · :amount', { amount: eur(pickedTotal) }) : t('Continuar sin extras')}</button>
            </>
          )}

          {step === 'summary' && (
            <>
              <h1>{t('Resumen')}</h1>
              <dl className="kv">
                <dt>{t('Llegada')}</dt><dd>{fmtDay(fromIso(r.arrival))}, {eta}</dd>
                {guests.map((x, i) => (
                  <Fragment key={i}><dt>{t('Huésped')} {i + 1}</dt><dd>{x.first_name} {x.last_name} · {x.document_type} ···{x.document_number.slice(-3)}</dd></Fragment>
                ))}
                {picked.length > 0 && <><dt>{t('Extras')}</dt><dd>{picked.map(x => x.name).join(', ')} · {eur(pickedTotal)}</dd></>}
              </dl>
              <label className="check">
                <input type="checkbox" checked={consent} onChange={e => setConsent(e.target.checked)} />
                <span>{t('Acepto que')} {property} {t('registre estos datos para el parte de viajeros obligatorio (RD 933/2021). Se guardan cifrados y se conservan 3 años.')}</span>
              </label>
              {errors.consent && <p className="err">{errors.consent}</p>}
              {Object.keys(errors).length > 0 && !errors.consent && <p className="err">{t('Revisa los datos: hay algún campo incorrecto.')}</p>}
              <button className="btn primary block" disabled={!consent || sending} onClick={send}>{sending ? t('Enviando…') : t('Enviar')}</button>
              <button className="btn ghost block" onClick={() => setStep('guests')}>{t('Corregir datos')}</button>
            </>
          )}

          {step === 'done' && (
            <div className="done-box">
              <div className="big-ok" aria-hidden><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg></div>
              <h1>{t('¡Todo listo!')}</h1>
              <p>{r.eta || eta ? t('Te esperamos el :day a las :eta. Al llegar solo tendrás que recoger la llave.', { day: fmtDay(fromIso(r.arrival)), eta: r.eta ?? eta }) : t('Te esperamos el :day. Al llegar solo tendrás que recoger la llave.', { day: fmtDay(fromIso(r.arrival)) })}</p>
              {Number(r.balance) >= 0.5 && (
                <div className="pay-box">
                  <p>{t('Pendiente de pago:')} <b>{eur(Number(r.balance))}</b></p>
                  {can_pay ? (
                    <>
                      <button className="btn primary block" disabled={paying} onClick={() => { setPaying(true); router.post(`/checkin/${token}/pagar`, {}, { onFinish: () => setPaying(false) }) }}>
                        {paying ? t('Abriendo el pago…') : t('Pagar ahora · :amount', { amount: eur(Number(r.balance)) })}
                      </button>
                      <p className="small muted">{t('Pago seguro con tarjeta. Si lo prefieres, puedes pagar en recepción al llegar.')}</p>
                    </>
                  ) : <p className="small muted">{t('Lo pagarás en recepción al llegar.')}</p>}
                  {errors.pay && <p className="err">{errors.pay}</p>}
                </div>
              )}
              <p className="muted small">{t('Si necesitas cambiar algún dato, díselo a recepción al llegar.')}</p>
            </div>
          )}
        </main>
      </div>
    </div>
  )
}
