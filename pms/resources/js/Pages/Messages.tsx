import { Link, router, useForm, usePage } from '@inertiajs/react'
import { useEffect, useRef, useState } from 'react'
import Layout from '../components/Layout'
import { CHANNELS, GUEST_EMAIL_KINDS, STATUS_LABEL, fmtRange, fromIso, type Channel, type GuestEmailKind, type Shared, type Status } from '../lib'
import { intlLocale, lazy, t } from '../i18n'

type Via = 'whatsapp' | 'ota' | 'email'
interface Conversation {
  reservation_id: string; code: string; holder: string; property: string; arrival: string; departure: string; status: Status; ota: Channel
  channels: Via[]; unread: number; last_at: string; preview: { direction: 'in' | 'out'; text: string; channel: Via } | null
}
interface Msg {
  id: string; channel: Via; direction: 'in' | 'out'; body: string; subject: string | null; status: string; error: string | null
  user: string | null; kind: GuestEmailKind | null; at: string
}
interface ChannelState { ready: boolean; configured: boolean; to: string | null; note: string | null }
interface Current {
  reservation: { id: string; code: string; holder_name: string; holder_email: string | null; holder_phone: string | null; status: Status; channel: Channel; adults: number; children: number; arrival: string; departure: string; property: string }
  thread: Msg[]
  channels: Record<Via, ChannelState>
  wa_templates: GuestEmailKind[]
}
interface Props { conversations: Conversation[]; current: Current | null; filters: { sin_leer: boolean; q: string } }

const VIA = lazy<Record<Via, string>>({ whatsapp: 'WhatsApp', ota: 'Canal', email: 'Email' })
const viaLabel = (v: Via, ota?: Channel) => (v === 'ota' && ota ? CHANNELS[ota]?.label ?? VIA.ota : VIA[v])
const opts = { preserveState: true, preserveScroll: true }

const when = (iso: string) => {
  const d = new Date(iso)
  const today = new Date().toDateString() === d.toDateString()
  return d.toLocaleString(intlLocale(), today ? { hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
}

/** Mensajes: conversaciones con los huéspedes por WhatsApp, la OTA (Airbnb, Booking…) y email. */
export default function Messages({ conversations, current, filters }: Props) {
  const [q, setQ] = useState(filters.q)
  const go = (params: Record<string, string | boolean | undefined>) =>
    router.get('/mensajes', Object.fromEntries(Object.entries({ q: filters.q || undefined, sin_leer: filters.sin_leer || undefined, r: current?.reservation.id, ...params }).filter(([, v]) => v !== undefined && v !== '' && (v as unknown) !== false)), opts)

  // Lo nuevo llega solo: se recarga cada 30 segundos.
  useEffect(() => {
    const id = setInterval(() => document.visibilityState === 'visible' && router.reload({ only: ['conversations', 'current', 'messages_unread'] }), 30000)
    return () => clearInterval(id)
  }, [])

  return (
    <Layout title={t('Mensajes')}>
      <div className={`msg-layout ${current ? 'has-thread' : ''}`}>
        <aside className="msg-list card">
          <form className="row gap" onSubmit={e => { e.preventDefault(); go({ q, r: undefined }) }}>
            <input type="search" value={q} onChange={e => setQ(e.target.value)} placeholder={t('Buscar por huésped o código')} aria-label={t('Buscar')} />
          </form>
          <label className="check small"><input type="checkbox" checked={filters.sin_leer} onChange={e => go({ sin_leer: e.target.checked })} />{t('Solo sin leer')}</label>
          {conversations.length === 0 ? (
            <p className="muted small">{filters.sin_leer || filters.q ? t('Ninguna conversación con ese filtro.') : t('Todavía no hay mensajes. Aquí aparecen los WhatsApp, los mensajes de Airbnb o Booking.com y los emails de los huéspedes.')}</p>
          ) : (
            <ul>
              {conversations.map(c => (
                <li key={c.reservation_id}>
                  <button type="button" className={`msg-conv ${current?.reservation.id === c.reservation_id ? 'on' : ''} ${c.unread ? 'unread' : ''}`} onClick={() => go({ r: c.reservation_id })}>
                    <span className="msg-conv-top">
                      <b>{c.holder}</b>
                      <small className="muted">{when(c.last_at)}</small>
                    </span>
                    <span className="msg-conv-meta">
                      {c.channels.map(v => <span key={v} className={`via via-${v}`}>{viaLabel(v, c.ota)}</span>)}
                      <small className="muted">{c.code} · {fmtRange(fromIso(c.arrival), fromIso(c.departure))}</small>
                    </span>
                    {c.preview && <span className="msg-preview">{c.preview.direction === 'out' && <span className="muted">{t('Tú:')} </span>}{c.preview.text}</span>}
                    {c.unread > 0 && <span className="msg-unread">{c.unread}</span>}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </aside>
        {current ? <Thread key={current.reservation.id} c={current} back={() => go({ r: undefined })} /> : (
          <section className="msg-thread card msg-empty"><p className="muted">{t('Elige una conversación.')}</p></section>
        )}
      </div>
    </Layout>
  )
}

function Thread({ c, back }: { c: Current; back: () => void }) {
  const r = c.reservation
  const { flash } = usePage<Shared>().props
  const end = useRef<HTMLDivElement>(null)
  // Se contesta por donde escribió el huésped la última vez, si se puede.
  const lastIn = [...c.thread].reverse().find(m => m.direction === 'in')?.channel
  // La OTA solo en reservas que vienen de un canal conectado.
  const order = (['ota', 'whatsapp', 'email'] as Via[]).filter(v => v !== 'ota' || c.channels.ota.configured)
  const initial = lastIn && c.channels[lastIn].ready ? lastIn : order.find(v => c.channels[v].ready) ?? 'email'
  const f = useForm({ channel: initial as Via, text: '', subject: '' })
  const via = c.channels[f.data.channel]

  useEffect(() => { end.current?.scrollIntoView({ block: 'end' }) }, [c.thread.length])
  useEffect(() => { if (flash.success) f.reset('text', 'subject') }, [flash.id]) // eslint-disable-line react-hooks/exhaustive-deps

  const send = () => f.post(`/mensajes/${r.id}`, { ...opts, onSuccess: () => f.reset('text', 'subject') })

  return (
    <section className="msg-thread card">
      <header className="msg-head">
        <button type="button" className="btn ghost sm msg-back" onClick={back}>← {t('Mensajes')}</button>
        <div>
          <h3>{r.holder_name}</h3>
          <small className="muted">
            {r.code} · {r.property} · {fmtRange(fromIso(r.arrival), fromIso(r.departure))} · {CHANNELS[r.channel]?.label ?? r.channel} · {STATUS_LABEL[r.status]}
          </small>
        </div>
        <span className="row gap">
          <Link className="btn ghost sm" href={`/planning?reserva=${r.id}`}>{t('Abrir la reserva')}</Link>
          <button type="button" className="btn ghost sm" onClick={() => router.post(`/mensajes/${r.id}/no-leido`)}>{t('Marcar como no leído')}</button>
        </span>
      </header>

      <div className="msg-bubbles">
        {c.thread.length === 0 && <p className="muted small">{t('Aún no hay mensajes con este huésped.')}</p>}
        {c.thread.map(m => (
          <div key={m.channel + m.id} className={`bubble ${m.direction} ${m.status === 'failed' || m.status === 'skipped' ? 'bad' : ''}`}>
            {m.subject && <b className="bubble-subject">{m.subject}</b>}
            <p>{m.body || (m.kind ? t('Plantilla: :name', { name: GUEST_EMAIL_KINDS[m.kind] }) : '—')}</p>
            <small>
              <span className={`via via-${m.channel}`}>{viaLabel(m.channel, r.channel)}</span>
              {' '}{when(m.at)}{m.user ? ` · ${m.user}` : ''}
              {m.direction === 'out' && m.status === 'read' && ` · ${t('Leído')}`}
              {m.direction === 'out' && m.status === 'delivered' && ` · ${t('Entregado')}`}
            </small>
            {m.error && <small className="err">{m.error}</small>}
          </div>
        ))}
        <div ref={end} />
      </div>

      <form className="msg-compose" onSubmit={e => { e.preventDefault(); send() }}>
        <div className="seg" role="radiogroup" aria-label={t('Enviar por')}>
          {order.map(v => (
            <button key={v} type="button" role="radio" aria-checked={f.data.channel === v} className={`btn ghost sm ${f.data.channel === v ? 'on' : ''}`}
              onClick={() => f.setData('channel', v)} title={c.channels[v].note ?? c.channels[v].to ?? ''}>
              {viaLabel(v, r.channel)}{!c.channels[v].ready && ' ·'}
            </button>
          ))}
        </div>
        {via.to && via.ready && <small className="muted">{t('Para: :to', { to: f.data.channel === 'ota' ? viaLabel('ota', r.channel) : via.to })}</small>}
        {via.note && <p className="small channel-notice">{via.note}</p>}
        {f.data.channel === 'whatsapp' && via.configured && !via.ready && c.wa_templates.length > 0 && r.holder_phone && (
          <div className="row gap wrap">
            <small className="muted">{t('Enviar una plantilla:')}</small>
            {c.wa_templates.map(k => (
              <button key={k} type="button" className="btn ghost sm" onClick={() => router.post(`/reservas/${r.id}/whatsapp`, { kind: k }, opts)}>{GUEST_EMAIL_KINDS[k]}</button>
            ))}
          </div>
        )}
        {via.ready && (
          <>
            {f.data.channel === 'email' && (
              <input value={f.data.subject} onChange={e => f.setData('subject', e.target.value)} placeholder={t('Asunto (opcional): Tu reserva :code', { code: r.code })} aria-label={t('Asunto')} />
            )}
            <textarea rows={3} value={f.data.text} onChange={e => f.setData('text', e.target.value)} placeholder={t('Escribe un mensaje…')} aria-label={t('Mensaje')}
              onKeyDown={e => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && f.data.text.trim()) { e.preventDefault(); send() } }} />
            {f.errors.text && <span className="err">{f.errors.text}</span>}
            <div className="row gap">
              <button className="btn primary" disabled={f.processing || !f.data.text.trim()}>{t('Enviar por :via', { via: viaLabel(f.data.channel, r.channel) })}</button>
              <small className="muted">{t('Ctrl + Intro para enviar')}</small>
            </div>
          </>
        )}
      </form>
    </section>
  )
}
