import { useForm } from '@inertiajs/react'
import { useRef, useState } from 'react'
import { GUEST_EMAIL_KINDS, postJson, type GuestEmailKind } from '../lib'
import { lazy, t } from '../i18n'
import Req from './Req'

type Locale = 'es' | 'en'
interface Text { subject: string; body: string }
interface KindData {
  kind: GuestEmailKind; enabled: boolean; offset_days: number; send_hour: number; include_channels: boolean
  templates: Record<Locale, Text & { custom: boolean }>
  defaults: Record<Locale, Text>
}
interface PropertyEmails { id: string; name: string; review_url: string | null; reply_to: string | null; kinds: KindData[] }
export interface GuestEmailsData { placeholders: string[]; mailer: string; properties: PropertyEmails[] }

const LOCALES: Record<Locale, string> = { es: 'Español', en: 'English' }
const opts = { preserveScroll: true, preserveState: true }

/** Cuándo sale cada tipo, para la cabecera de su tarjeta. */
const WHEN = lazy<Record<GuestEmailKind, string>>({
  confirmation: 'Al crear la reserva.',
  reminder: 'Unos días antes de la llegada, con el enlace del check-in online. No se envía si ya lo hizo.',
  arrival: 'Antes de la llegada: dirección, horarios, llaves, aparcamiento, wifi…',
  review: 'Después de la salida, con el enlace para dejar una opinión.',
  survey: 'Después de la salida, con el enlace a la encuesta de satisfacción (las preguntas, en la pestaña Encuestas).',
})

const PLACEHOLDER_HELP = lazy<Record<string, string>>({
  nombre: 'nombre de pila', titular: 'nombre completo', codigo: 'código de reserva', alojamiento: 'nombre del alojamiento',
  unidad: 'tipología', llegada: 'fecha de llegada', salida: 'fecha de salida', noches: 'noches', personas: 'personas',
  total: 'importe total', pendiente: 'importe pendiente', direccion: 'dirección', enlace_checkin: 'enlace del check-in online',
  enlace_resena: 'enlace para dejar reseña',
})

/** Pestaña «Emails» de Configuración: emails automáticos al huésped de cada alojamiento. */
export default function GuestEmailsSettings({ data }: { data: GuestEmailsData }) {
  const [propId, setPropId] = useState(data.properties[0]?.id ?? '')
  const p = data.properties.find(x => x.id === propId) ?? data.properties[0]
  if (!p) return <section className="settings"><p className="muted">{t('Primero da de alta un alojamiento.')}</p></section>

  return (
    <section className="settings">
      <p className="muted">{t('Emails que recibe el huésped sin que nadie tenga que acordarse. Cada uno se envía una sola vez por reserva, en el idioma de la reserva. Desde la ficha de la reserva también se pueden enviar a mano.')}</p>
      {data.mailer === 'log' && <p className="channel-notice">{t('El servidor de correo no está configurado (MAIL_MAILER=log): los emails se guardan en el registro del servidor y no llegan a nadie.')}</p>}
      {data.properties.length > 1 && (
        <div className="seg tabs" role="tablist">
          {data.properties.map(x => <button key={x.id} role="tab" aria-selected={x.id === p.id} className={`btn ghost ${x.id === p.id ? 'on' : ''}`} onClick={() => setPropId(x.id)}>{x.name}</button>)}
        </div>
      )}
      <Common key={`c-${p.id}`} p={p} />
      {p.kinds.map(k => <KindCard key={`${p.id}-${k.kind}`} p={p} k={k} placeholders={data.placeholders} />)}
    </section>
  )
}

function Common({ p }: { p: PropertyEmails }) {
  const f = useForm({ review_url: p.review_url ?? '', reply_to: p.reply_to ?? '' })
  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/emails/${p.id}`, opts) }}>
      <header><h3>{t('Datos comunes')}</h3></header>
      <div className="row gap wrap">
        <label style={{ flex: 2, minWidth: 260 }}>{t('Enlace para dejar reseña')}
          <input type="url" value={f.data.review_url} onChange={e => f.setData('review_url', e.target.value)} placeholder="https://g.page/r/…/review" />
          {f.errors.review_url && <span className="err">{f.errors.review_url}</span>}
        </label>
        <label style={{ flex: 1, minWidth: 220 }}>{t('Las respuestas llegan a')}
          <input type="email" value={f.data.reply_to} onChange={e => f.setData('reply_to', e.target.value)} placeholder="reservas@…" />
          {f.errors.reply_to && <span className="err">{f.errors.reply_to}</span>}
        </label>
      </div>
      <div><button className="btn primary sm" disabled={f.processing || !f.isDirty}>{t('Guardar')}</button></div>
    </form>
  )
}

function KindCard({ p, k, placeholders }: { p: PropertyEmails; k: KindData; placeholders: string[] }) {
  const [open, setOpen] = useState(false)
  const [lang, setLang] = useState<Locale>('es')
  const [preview, setPreview] = useState<{ subject: string; body: string; holder: string; code: string } | null>(null)
  const [previewError, setPreviewError] = useState('')
  const body = useRef<HTMLTextAreaElement>(null)
  const f = useForm({
    enabled: k.enabled,
    offset_days: k.offset_days,
    send_hour: k.send_hour,
    include_channels: k.include_channels,
    templates: { es: { subject: k.templates.es.subject, body: k.templates.es.body }, en: { subject: k.templates.en.subject, body: k.templates.en.body } },
  })
  const errors = f.errors as Record<string, string | undefined>
  const tpl = f.data.templates[lang]
  const setTpl = (patch: Partial<Text>) => f.setData('templates', { ...f.data.templates, [lang]: { ...tpl, ...patch } })
  const isDefault = tpl.subject === k.defaults[lang].subject && tpl.body === k.defaults[lang].body
  const scheduled = k.kind !== 'confirmation'

  const insert = (name: string) => {
    const el = body.current
    const token = `{${name}}`
    if (!el) return setTpl({ body: tpl.body + token })
    const [a, b] = [el.selectionStart, el.selectionEnd]
    setTpl({ body: tpl.body.slice(0, a) + token + tpl.body.slice(b) })
    requestAnimationFrame(() => { el.focus(); el.setSelectionRange(a + token.length, a + token.length) })
  }

  const showPreview = () => {
    setPreviewError('')
    postJson<{ subject: string; body: string; holder: string; code: string }>(`/configuracion/emails/${p.id}/${k.kind}/vista-previa`, { locale: lang, ...tpl })
      .then(setPreview)
      .catch((e: Error & { errors?: Record<string, string[]> }) => setPreviewError(Object.values(e.errors ?? {})[0]?.[0] ?? e.message))
  }

  const when = k.kind === 'confirmation' ? t('Al crear la reserva')
    : k.kind === 'review' || k.kind === 'survey' ? t(':n día(s) después de la salida, a partir de las :h:00', { n: f.data.offset_days, h: f.data.send_hour })
      : t(':n día(s) antes de la llegada, a partir de las :h:00', { n: f.data.offset_days, h: f.data.send_hour })

  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/emails/${p.id}/${k.kind}`, { ...opts, onSuccess: () => f.setDefaults() }) }}>
      <header>
        <div>
          <h3>{GUEST_EMAIL_KINDS[k.kind]} {k.enabled ? <span className="tag good">{t('Activado')}</span> : <span className="tag">{t('Desactivado')}</span>}</h3>
          <small className="muted">{WHEN[k.kind]}{k.enabled ? ` ${when}.` : ''}</small>
        </div>
        <button type="button" className="btn ghost sm" onClick={() => setOpen(o => !o)} aria-expanded={open}>{open ? t('Cerrar') : t('Configurar')}</button>
      </header>

      {open && <>
        <label className="check"><input type="checkbox" checked={f.data.enabled} onChange={e => f.setData('enabled', e.target.checked)} />{t('Enviar automáticamente')}</label>
        {errors.enabled && <span className="err">{errors.enabled}</span>}
        <div className="row gap wrap">
          {scheduled && <>
            <label><Req>{k.kind === 'review' || k.kind === 'survey' ? t('Días después de la salida') : t('Días antes de la llegada')}</Req>
              <input type="number" min={0} max={30} value={f.data.offset_days} onChange={e => f.setData('offset_days', Math.max(0, Math.min(30, +e.target.value || 0)))} style={{ maxWidth: 100 }} />
            </label>
            <label><Req>{t('A partir de las')}</Req>
              <select value={f.data.send_hour} onChange={e => f.setData('send_hour', +e.target.value)}>
                {Array.from({ length: 24 }, (_, h) => <option key={h} value={h}>{String(h).padStart(2, '0')}:00</option>)}
              </select>
            </label>
          </>}
          <label className="check" style={{ alignSelf: 'end' }}>
            <input type="checkbox" checked={f.data.include_channels} onChange={e => f.setData('include_channels', e.target.checked)} />
            {t('También a reservas de Booking, Airbnb…')}
          </label>
        </div>
        {k.kind === 'confirmation' && <small className="muted">{t('Booking, Airbnb y Expedia ya envían su propia confirmación: por eso, por defecto, solo se envía a las reservas directas.')}</small>}

        <div className="seg tabs" role="tablist">
          {(Object.keys(LOCALES) as Locale[]).map(l => (
            <button type="button" key={l} role="tab" aria-selected={lang === l} className={`btn ghost sm ${lang === l ? 'on' : ''}`} onClick={() => { setLang(l); setPreview(null) }}>{LOCALES[l]}</button>
          ))}
        </div>
        <label><Req>{t('Asunto')}</Req>
          <input value={tpl.subject} onChange={e => setTpl({ subject: e.target.value })} />
          {errors[`templates.${lang}.subject`] && <span className="err">{errors[`templates.${lang}.subject`]}</span>}
        </label>
        <label><Req>{t('Texto')}</Req>
          <textarea ref={body} rows={14} value={tpl.body} onChange={e => setTpl({ body: e.target.value })} className="email-body" />
          {errors[`templates.${lang}.body`] && <span className="err">{errors[`templates.${lang}.body`]}</span>}
        </label>
        <div className="placeholders" aria-label={t('Marcadores')}>
          <small className="muted">{t('Pulsa para insertar:')}</small>
          {placeholders.map(ph => <button type="button" key={ph} className="chip-btn" title={PLACEHOLDER_HELP[ph]} onClick={() => insert(ph)}>{`{${ph}}`}</button>)}
        </div>

        <div className="row gap wrap">
          <button className="btn primary sm" disabled={f.processing || !f.isDirty}>{t('Guardar')}</button>
          <button type="button" className="btn ghost sm" onClick={showPreview}>{t('Vista previa')}</button>
          {!isDefault && <button type="button" className="btn ghost sm" onClick={() => setTpl({ ...k.defaults[lang] })}>{t('Volver al texto por defecto')}</button>}
        </div>
        {previewError && <p className="err">{previewError}</p>}
        {preview && (
          <div className="email-preview">
            <small className="muted">{t('Con la reserva :code (:holder)', { code: preview.code, holder: preview.holder })}</small>
            <b>{preview.subject}</b>
            <pre>{preview.body}</pre>
          </div>
        )}
      </>}
    </form>
  )
}
