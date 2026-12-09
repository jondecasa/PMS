import { Link, router, useForm } from '@inertiajs/react'
import { Fragment, useEffect, useState } from 'react'
import { fmtDay, fromIso, getJson } from '../lib'
import { intlLocale, t, tn } from '../i18n'
import { useUi } from './Layout'

interface Question { id: string; text: string; text_en: string | null; active: boolean }
interface PropertySurvey { id: string; name: string; email_enabled: boolean; questions: Question[] }
export interface SurveysData { max_score: number; properties: PropertySurvey[] }

interface Results {
  sent: number; answered: number; average: number | null
  questions: { question: string; average: number; count: number }[]
  latest: { id: string; answered_at: string; score: number; comment: string | null; reservation_id: string; code: string | null; holder: string | null; unit: string | null; answers: { question: string; score: number }[] }[]
}

const opts = { preserveScroll: true, preserveState: true }
const num = (n: number) => n.toLocaleString(intlLocale(), { maximumFractionDigits: 1 })
/** Color de una nota de 0 a 5. */
const tone = (n: number) => (n >= 4 ? 'good' : n >= 2.5 ? 'warn' : 'bad')

/** Pestaña «Encuestas» de Configuración: preguntas de cada alojamiento y resultados. */
export default function SurveysSettings({ data }: { data: SurveysData }) {
  const [propId, setPropId] = useState(data.properties[0]?.id ?? '')
  const p = data.properties.find(x => x.id === propId) ?? data.properties[0]
  if (!p) return <section className="settings"><p className="muted">{t('Primero da de alta un alojamiento.')}</p></section>

  return (
    <section className="settings">
      <p className="muted">{t('Después de la salida, el huésped recibe un email con un enlace a una encuesta corta: puntúa cada pregunta de 0 a 5 y puede dejar un comentario. Aquí eliges las preguntas y ves los resultados.')}</p>
      {data.properties.length > 1 && (
        <div className="seg tabs" role="tablist">
          {data.properties.map(x => (
            <button key={x.id} role="tab" aria-selected={x.id === p.id} className={`btn ghost ${x.id === p.id ? 'on' : ''}`} onClick={() => setPropId(x.id)}>{x.name}</button>
          ))}
        </div>
      )}
      {!p.email_enabled && (
        <p className="channel-notice">{t('El email de la encuesta está desactivado en este alojamiento.')} <Link href="/configuracion?tab=emails">{t('Actívalo en Correo → Plantillas → Encuesta de satisfacción')}</Link></p>
      )}
      <ResultsCard key={`r-${p.id}`} p={p} />
      <Questions key={`q-${p.id}`} p={p} />
    </section>
  )
}

function ResultsCard({ p }: { p: PropertySurvey }) {
  const ui = useUi()
  const [days, setDays] = useState(90)
  const [res, setRes] = useState<Results | null>(null)
  const [open, setOpen] = useState<string | null>(null)
  useEffect(() => {
    let live = true
    getJson<Results>(`/configuracion/encuestas/${p.id}/resultados?days=${days}`).then(r => live && setRes(r)).catch(() => live && setRes(null))
    return () => { live = false }
  }, [p.id, days])

  return (
    <div className="card">
      <header>
        <div><h3>{t('Resultados')}</h3><small className="muted">{t('Encuestas enviadas en el periodo.')}</small></div>
        <div className="seg">
          {[30, 90, 365].map(d => <button key={d} className={`btn ghost sm ${days === d ? 'on' : ''}`} onClick={() => setDays(d)}>{d === 365 ? t('1 año') : t(':n días', { n: d })}</button>)}
        </div>
      </header>
      {!res ? <p className="muted">{t('Cargando…')}</p> : res.sent === 0 ? <p className="muted">{t('Aún no se ha enviado ninguna encuesta en este periodo.')}</p> : (
        <>
          <dl className="survey-kpis">
            <div><dt>{t('Nota media')}</dt><dd className={res.average !== null ? `tone-${tone(res.average)}` : ''}>{res.average !== null ? `${num(res.average)} / 5` : '—'}</dd></div>
            <div><dt>{t('Respuestas')}</dt><dd>{res.answered} <small className="muted">{t('de :n enviadas', { n: res.sent })}</small></dd></div>
            <div><dt>{t('Tasa de respuesta')}</dt><dd>{Math.round((res.answered / res.sent) * 100)} %</dd></div>
          </dl>
          {res.questions.length > 0 && (
            <div className="survey-bars">
              {res.questions.map(q => (
                <div key={q.question} className="survey-bar">
                  <span>{q.question}</span>
                  <span className="sbar"><i className={`tone-${tone(q.average)}`} style={{ width: `${(q.average / 5) * 100}%` }} /></span>
                  <b>{num(q.average)}</b>
                </div>
              ))}
            </div>
          )}
          {res.latest.length > 0 && (
            <table className="data">
              <thead><tr><th>{t('Fecha')}</th><th>{t('Huésped')}</th><th className="num">{t('Nota')}</th><th>{t('Comentario')}</th></tr></thead>
              <tbody>
                {res.latest.map(s => (
                  <Fragment key={s.id}>
                    <tr className="clickable" onClick={() => setOpen(open === s.id ? null : s.id)}>
                      <td className="nowrap">{fmtDay(fromIso(s.answered_at.slice(0, 10)))}</td>
                      <td>
                        <button type="button" className="link-btn" onClick={e => { e.stopPropagation(); ui.openReservation(s.reservation_id) }}>{s.holder}</button>
                        <small className="muted"> · {s.code}{s.unit ? ` · ${s.unit}` : ''}</small>
                      </td>
                      <td className="num"><span className={`tag ${tone(s.score)}`}>{num(s.score)}</span></td>
                      <td>{s.comment ? <span className="survey-comment">{s.comment}</span> : <small className="muted">—</small>}</td>
                    </tr>
                    {open === s.id && (
                      <tr className="sub"><td colSpan={4}>
                        <small>{s.answers.map(a => `${a.question}: ${a.score}`).join(' · ')}</small>
                      </td></tr>
                    )}
                  </Fragment>
                ))}
              </tbody>
            </table>
          )}
        </>
      )}
    </div>
  )
}

function Questions({ p }: { p: PropertySurvey }) {
  const add = useForm({ text: '', text_en: '' })
  const move = (i: number, d: -1 | 1) => {
    const ids = p.questions.map(q => q.id)
    ;[ids[i], ids[i + d]] = [ids[i + d], ids[i]]
    router.put(`/configuracion/encuestas/${p.id}/preguntas/orden`, { ids }, opts)
  }
  const active = p.questions.filter(q => q.active).length

  return (
    <div className="card">
      <header><div><h3>{t('Preguntas')}</h3><small className="muted">{tn(active, ':n pregunta activa. Cada una se puntúa de 0 a 5; al final, el huésped puede dejar un comentario.', ':n preguntas activas. Cada una se puntúa de 0 a 5; al final, el huésped puede dejar un comentario.')}</small></div></header>
      <ul className="survey-questions">
        {p.questions.map((q, i) => (
          <QuestionRow key={q.id} p={p} q={q} first={i === 0} last={i === p.questions.length - 1} onMove={d => move(i, d)} />
        ))}
      </ul>
      <form className="row gap wrap" onSubmit={e => { e.preventDefault(); add.post(`/configuracion/encuestas/${p.id}/preguntas`, { ...opts, onSuccess: () => add.reset() }) }}>
        <input value={add.data.text} onChange={e => add.setData('text', e.target.value)} placeholder={t('Nueva pregunta (p. ej. «Desayuno»)')} aria-label={t('Nueva pregunta')} maxLength={200} style={{ flex: 2, minWidth: 200 }} />
        <input value={add.data.text_en} onChange={e => add.setData('text_en', e.target.value)} placeholder={t('En inglés (opcional)')} aria-label={t('En inglés (opcional)')} maxLength={200} style={{ flex: 1, minWidth: 160 }} />
        <button className="btn primary" disabled={add.processing || !add.data.text.trim()}>{t('Añadir')}</button>
      </form>
      {add.errors.text && <span className="err">{add.errors.text}</span>}
    </div>
  )
}

function QuestionRow({ p, q, first, last, onMove }: { p: PropertySurvey; q: Question; first: boolean; last: boolean; onMove: (d: -1 | 1) => void }) {
  const f = useForm({ text: q.text, text_en: q.text_en ?? '' })
  const [sure, setSure] = useState(false)
  const url = `/configuracion/encuestas/${p.id}/preguntas/${q.id}`
  return (
    <li className={q.active ? '' : 'off'}>
      <form className="row gap wrap" onSubmit={e => { e.preventDefault(); f.put(url, opts) }}>
        <span className="reorder">
          <button type="button" className="btn ghost icon sm" disabled={first} aria-label={t('Subir')} onClick={() => onMove(-1)}>↑</button>
          <button type="button" className="btn ghost icon sm" disabled={last} aria-label={t('Bajar')} onClick={() => onMove(1)}>↓</button>
        </span>
        <input value={f.data.text} onChange={e => f.setData('text', e.target.value)} aria-label={t('Pregunta')} maxLength={200} style={{ flex: 2, minWidth: 180 }} />
        <input value={f.data.text_en} onChange={e => f.setData('text_en', e.target.value)} placeholder={t('En inglés (opcional)')} aria-label={t('En inglés (opcional)')} maxLength={200} style={{ flex: 1, minWidth: 140 }} />
        {f.isDirty && <button className="btn primary sm" disabled={f.processing || !f.data.text.trim()}>{t('Guardar')}</button>}
        <label className="check"><input type="checkbox" checked={q.active} onChange={e => router.put(url, { text: q.text, text_en: q.text_en, active: e.target.checked }, opts)} />{t('Activa')}</label>
        {sure
          ? <><button type="button" className="btn danger sm" onClick={() => router.delete(url, opts)}>{t('Sí, borrar')}</button><button type="button" className="btn ghost sm" onClick={() => setSure(false)}>{t('No')}</button></>
          : <button type="button" className="btn ghost sm" onClick={() => setSure(true)}>{t('Borrar')}</button>}
      </form>
      {f.errors.text && <span className="err">{f.errors.text}</span>}
    </li>
  )
}
