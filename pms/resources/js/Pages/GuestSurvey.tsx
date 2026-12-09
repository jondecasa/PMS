import { Head, router } from '@inertiajs/react'
import { useState } from 'react'
import { fmtDay, fromIso } from '../lib'
import { t } from '../i18n'
import LangSwitch from '../components/LangSwitch'

interface Props {
  token: string
  property: string
  first_name: string
  arrival: string
  departure: string
  answered: boolean
  max_score: number
  questions: { id: string; text: string }[]
  review_url: string | null
  errors: Record<string, string>
}

/** Encuesta de satisfacción desde el móvil del huésped: puntuaciones de 0 a 5 y un comentario. */
export default function GuestSurvey({ token, property, first_name, arrival, departure, answered, max_score, questions, review_url, errors }: Props) {
  const [scores, setScores] = useState<Record<string, number>>({})
  const [comment, setComment] = useState('')
  const [sending, setSending] = useState(false)
  const missing = questions.filter(q => scores[q.id] === undefined).length
  const steps = Array.from({ length: max_score + 1 }, (_, i) => i)

  const send = () => {
    setSending(true)
    router.post(`/encuesta/${token}`, { scores, comment }, { preserveScroll: true, onFinish: () => setSending(false) })
  }

  return (
    <div className="guest-page">
      {/* El « ·» final evita el sufijo de la marca (ver app.tsx). */}
      <Head title={t('Encuesta · :property', { property }) + ' ·'} />
      <div className="guest-shell">
        <LangSwitch className="lang-corner" />
        <header className="flow-hero">
          <small>{property}</small>
          <b>{t('Hola,')} {first_name}</b>
          <span>{fmtDay(fromIso(arrival))} → {fmtDay(fromIso(departure))}</span>
        </header>

        <main className="pad">
          {answered ? (
            <div className="done-box">
              <div className="big-ok" aria-hidden><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24" /><path d="M15 27l7 7 15-16" /></svg></div>
              <h1>{t('¡Gracias por tu opinión!')}</h1>
              <p>{t('Nos ayuda mucho a mejorar. Esperamos volver a verte pronto.')}</p>
              {review_url && (
                <>
                  <p className="muted small">{t('¿Te animas a contarlo también en nuestra página de reseñas? Es un minuto.')}</p>
                  <a className="btn primary block" href={review_url} target="_blank" rel="noopener noreferrer">{t('Dejar una reseña')}</a>
                </>
              )}
            </div>
          ) : (
            <>
              <h1>{t('¿Qué tal tu estancia?')}</h1>
              <p className="small muted">{t('Puntúa de 0 (muy mal) a :max (excelente).', { max: max_score })}</p>
              <div className="survey-list">
                {questions.map(q => (
                  <fieldset key={q.id} className="survey-q">
                    <legend>{q.text}</legend>
                    <div className="score-row" role="radiogroup" aria-label={q.text}>
                      {steps.map(n => (
                        <button key={n} type="button" role="radio" aria-checked={scores[q.id] === n} aria-label={String(n)}
                          className={`score s${n} ${scores[q.id] === n ? 'on' : ''}`} onClick={() => setScores(s => ({ ...s, [q.id]: n }))}>{n}</button>
                      ))}
                    </div>
                  </fieldset>
                ))}
              </div>
              <label>{t('¿Algo que quieras contarnos? (opcional)')}
                <textarea rows={4} maxLength={2000} value={comment} onChange={e => setComment(e.target.value)} />
              </label>
              {errors.scores && <p className="err">{errors.scores}</p>}
              <button className="btn primary block" disabled={missing > 0 || sending} onClick={send}>
                {sending ? t('Enviando…') : missing > 0 ? t('Faltan :n por puntuar', { n: missing }) : t('Enviar')}
              </button>
            </>
          )}
        </main>
      </div>
    </div>
  )
}
