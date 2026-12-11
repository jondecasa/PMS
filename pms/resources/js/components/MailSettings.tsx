import { Link, router, useForm } from '@inertiajs/react'
import { useState, type ReactNode } from 'react'
import { intlLocale, lazy, t, tn } from '../i18n'
import Req from './Req'

type Enc = 'tls' | 'ssl' | 'none'
interface Account {
  email: string; from_name: string | null
  smtp_host: string; smtp_port: number; smtp_encryption: Enc; smtp_username: string | null; has_smtp_password: boolean
  imap_enabled: boolean; imap_host: string | null; imap_port: number; imap_encryption: Enc; imap_username: string | null; imap_folder: string; has_imap_password: boolean
  smtp_error: string | null; imap_error: string | null; smtp_checked_at: string | null; imap_checked_at: string | null
}
interface Message {
  id: string; from_email: string; from_name: string | null; subject: string | null; body: string; received_at: string; read: boolean
  reservation: { id: string; code: string; holder_name: string } | null
}
type AlertKind = 'new_reservation' | 'cancellation' | 'guest_reply' | 'online_checkin' | 'low_survey'
interface PropertyMail {
  id: string; name: string; account: Account | null; suggested_recipients: string
  alerts: { kind: AlertKind; enabled: boolean; recipients: string }[]
  unread: number; messages: Message[]
}
export interface MailData { encryptions: Enc[]; alert_kinds: Record<AlertKind, string>; properties: PropertyMail[] }

type Sub = 'cuenta' | 'plantillas' | 'alertas' | 'recibidos'

const opts = { preserveScroll: true, preserveState: true }
const when = (iso: string | null) => iso ? new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—'

/** Servidores de los proveedores más habituales (se pueden cambiar a mano). */
const PRESETS: Record<string, { label: string; smtp: [string, number, Enc]; imap: [string, number, Enc] }> = {
  gmail: { label: 'Gmail / Google Workspace', smtp: ['smtp.gmail.com', 587, 'tls'], imap: ['imap.gmail.com', 993, 'ssl'] },
  outlook: { label: 'Outlook / Microsoft 365', smtp: ['smtp.office365.com', 587, 'tls'], imap: ['outlook.office365.com', 993, 'ssl'] },
  ionos: { label: 'IONOS (1&1)', smtp: ['smtp.ionos.es', 587, 'tls'], imap: ['imap.ionos.es', 993, 'ssl'] },
  ovh: { label: 'OVHcloud', smtp: ['ssl0.ovh.net', 465, 'ssl'], imap: ['ssl0.ovh.net', 993, 'ssl'] },
  zoho: { label: 'Zoho Mail (UE)', smtp: ['smtp.zoho.eu', 465, 'ssl'], imap: ['imap.zoho.eu', 993, 'ssl'] },
}
const ENC_LABEL = lazy<Record<Enc, string>>({ tls: 'STARTTLS', ssl: 'SSL/TLS', none: 'Sin cifrar' })
const ALERT_HINT = lazy<Record<AlertKind, string>>({
  new_reservation: 'Cada reserva que entra: recepción, web o canales.',
  cancellation: 'Cuando se cancela una reserva, también desde un canal.',
  guest_reply: 'Cuando un huésped con reserva escribe al buzón (necesita la lectura del buzón).',
  online_checkin: 'Cuando el huésped completa el check-in online, con su hora de llegada.',
  low_survey: 'Cuando una encuesta de satisfacción sale con menos de un 3 de media.',
})

/**
 * Pestaña «Correo» de Configuración: la cuenta de correo de cada alojamiento,
 * las plantillas de los emails al huésped, las alertas al equipo y lo recibido.
 */
export default function MailSettings({ data, templates }: { data: MailData; templates: ReactNode }) {
  const [sub, setSub] = useState<Sub>('cuenta')
  const [propId, setPropId] = useState(data.properties[0]?.id ?? '')
  const p = data.properties.find(x => x.id === propId) ?? data.properties[0]
  const unread = data.properties.reduce((s, x) => s + x.unread, 0)
  const SUBS: [Sub, string][] = [['cuenta', t('Cuenta de correo')], ['plantillas', t('Plantillas')], ['alertas', t('Alertas')], ['recibidos', t('Recibidos')]]

  return (
    <section className="settings">
      <div className="seg tabs" role="tablist" aria-label={t('Correo')}>
        {SUBS.map(([k, l]) => (
          <button key={k} role="tab" aria-selected={sub === k} className={`btn ghost ${sub === k ? 'on' : ''}`} onClick={() => setSub(k)}>
            {l}{k === 'recibidos' && unread > 0 && <span className="tag good"> {unread}</span>}
          </button>
        ))}
      </div>
      {sub === 'plantillas' ? templates : !p ? <p className="muted">{t('Primero da de alta un alojamiento.')}</p> : (
        <>
          {data.properties.length > 1 && (
            <div className="seg tabs" role="tablist">
              {data.properties.map(x => (
                <button key={x.id} role="tab" aria-selected={x.id === p.id} className={`btn ghost sm ${x.id === p.id ? 'on' : ''}`} onClick={() => setPropId(x.id)}>
                  {x.name}{x.account ? ' ●' : ''}
                </button>
              ))}
            </div>
          )}
          {sub === 'cuenta' && <AccountCard key={p.id} p={p} encryptions={data.encryptions} />}
          {sub === 'alertas' && <Alerts key={p.id} p={p} labels={data.alert_kinds} />}
          {sub === 'recibidos' && <Received key={p.id} p={p} />}
        </>
      )}
    </section>
  )
}

function AccountCard({ p, encryptions }: { p: PropertyMail; encryptions: Enc[] }) {
  const a = p.account
  const [preset, setPreset] = useState('')
  const [sure, setSure] = useState(false)
  const f = useForm({
    email: a?.email ?? '', from_name: a?.from_name ?? p.name,
    smtp_host: a?.smtp_host ?? '', smtp_port: a?.smtp_port ?? 587, smtp_encryption: a?.smtp_encryption ?? 'tls' as Enc, smtp_username: a?.smtp_username ?? '', smtp_password: '',
    imap_enabled: a?.imap_enabled ?? false, imap_host: a?.imap_host ?? '', imap_port: a?.imap_port ?? 993, imap_encryption: a?.imap_encryption ?? 'ssl' as Enc,
    imap_username: a?.imap_username ?? '', imap_password: '', imap_same_password: !a?.has_imap_password, imap_folder: a?.imap_folder ?? 'INBOX',
    test: false,
  })
  const applyPreset = (k: string) => {
    setPreset(k)
    const x = PRESETS[k]
    if (!x) return
    f.setData(d => ({ ...d, smtp_host: x.smtp[0], smtp_port: x.smtp[1], smtp_encryption: x.smtp[2], imap_host: x.imap[0], imap_port: x.imap[1], imap_encryption: x.imap[2] }))
  }
  const save = (test: boolean) => {
    f.transform(d => ({ ...d, test }))
    f.put(`/configuracion/correo/${p.id}`, { ...opts, onSuccess: () => f.setData(d => ({ ...d, smtp_password: '', imap_password: '' })) })
  }
  const err = (k: keyof typeof f.data) => f.errors[k] && <span className="err">{f.errors[k]}</span>
  const enc = (k: 'smtp_encryption' | 'imap_encryption') => (
    <select value={f.data[k]} onChange={e => f.setData(k, e.target.value as Enc)}>{encryptions.map(x => <option key={x} value={x}>{ENC_LABEL[x]}</option>)}</select>
  )

  return (
    <form className="card" onSubmit={e => { e.preventDefault(); save(false) }}>
      <header>
        <div>
          <h3>{t('Cuenta de correo de :name', { name: p.name })}</h3>
          <small className="muted">{t('Los emails a los huéspedes (confirmación, check-in, pagos, encuestas…) y las alertas salen desde esta dirección. Si no hay cuenta, salen desde el correo de Kaku con «responder a» del alojamiento.')}</small>
        </div>
      </header>
      {a && (
        <div className="mail-status">
          {a.smtp_error ? <span className="tag bad">{t('Envío con error')}</span> : a.smtp_checked_at ? <span className="tag good">{t('Envío comprobado')}</span> : <span className="tag warn">{t('Envío sin comprobar')}</span>}
          {a.imap_enabled && (a.imap_error ? <span className="tag bad">{t('Buzón con error')}</span> : a.imap_checked_at ? <span className="tag good">{t('Buzón leído :when', { when: when(a.imap_checked_at) })}</span> : <span className="tag warn">{t('Buzón sin comprobar')}</span>)}
          {a.smtp_error && <span className="err">{a.smtp_error}</span>}
          {a.imap_error && <span className="err">{a.imap_error}</span>}
        </div>
      )}

      <div className="mail-grid">
        <label>{t('Proveedor')}
          <select value={preset} onChange={e => applyPreset(e.target.value)}>
            <option value="">{t('Otro (a mano)')}</option>
            {Object.entries(PRESETS).map(([k, x]) => <option key={k} value={k}>{x.label}</option>)}
          </select>
        </label>
        <label><Req>{t('Dirección de email')}</Req><input type="email" value={f.data.email} onChange={e => f.setData('email', e.target.value.trim())} placeholder="reservas@tualojamiento.com" />{err('email')}</label>
        <label>{t('Nombre del remitente')}<input value={f.data.from_name} onChange={e => f.setData('from_name', e.target.value)} />{err('from_name')}</label>
      </div>
      {preset === 'gmail' && <p className="small muted">{t('Con verificación en dos pasos, usa una «contraseña de aplicación» de Google, no la tuya.')}</p>}

      <h4>{t('Servidor de salida (SMTP)')}</h4>
      <div className="mail-grid">
        <label><Req>{t('Servidor')}</Req><input value={f.data.smtp_host} onChange={e => f.setData('smtp_host', e.target.value.trim())} placeholder="smtp.tudominio.com" />{err('smtp_host')}</label>
        <label><Req>{t('Puerto')}</Req><input type="number" value={f.data.smtp_port} onChange={e => f.setData('smtp_port', +e.target.value)} />{err('smtp_port')}</label>
        <label><Req>{t('Cifrado')}</Req>{enc('smtp_encryption')}</label>
        <label>{t('Usuario')}<input value={f.data.smtp_username} onChange={e => f.setData('smtp_username', e.target.value.trim())} placeholder={f.data.email || t('el email')} autoComplete="off" />{err('smtp_username')}</label>
        <label><Req when={!a?.has_smtp_password}>{t('Contraseña')}</Req><input type="password" value={f.data.smtp_password} onChange={e => f.setData('smtp_password', e.target.value)} placeholder={a?.has_smtp_password ? t('•••••• (sin cambios)') : ''} autoComplete="new-password" />{err('smtp_password')}</label>
      </div>

      <h4>{t('Servidor de entrada (IMAP)')}</h4>
      <label className="check"><input type="checkbox" checked={f.data.imap_enabled} onChange={e => f.setData('imap_enabled', e.target.checked)} />{t('Leer el buzón: los emails de los huéspedes aparecen en su reserva y pueden avisar al equipo')}</label>
      {f.data.imap_enabled && (
        <>
          <div className="mail-grid">
            <label><Req>{t('Servidor')}</Req><input value={f.data.imap_host} onChange={e => f.setData('imap_host', e.target.value.trim())} placeholder="imap.tudominio.com" />{err('imap_host')}</label>
            <label><Req>{t('Puerto')}</Req><input type="number" value={f.data.imap_port} onChange={e => f.setData('imap_port', +e.target.value)} />{err('imap_port')}</label>
            <label><Req>{t('Cifrado')}</Req>{enc('imap_encryption')}</label>
            <label>{t('Carpeta')}<input value={f.data.imap_folder} onChange={e => f.setData('imap_folder', e.target.value)} />{err('imap_folder')}</label>
            <label>{t('Usuario')}<input value={f.data.imap_username} onChange={e => f.setData('imap_username', e.target.value.trim())} placeholder={f.data.email || t('el email')} autoComplete="off" /></label>
          </div>
          <label className="check"><input type="checkbox" checked={f.data.imap_same_password} onChange={e => f.setData('imap_same_password', e.target.checked)} />{t('Misma contraseña que el servidor de salida')}</label>
          {!f.data.imap_same_password && (
            <label>{t('Contraseña del buzón')}<input type="password" value={f.data.imap_password} onChange={e => f.setData('imap_password', e.target.value)} placeholder={a?.has_imap_password ? t('•••••• (sin cambios)') : ''} autoComplete="new-password" style={{ maxWidth: 320 }} /></label>
          )}
        </>
      )}
      <p className="small muted">{t('Las contraseñas se guardan cifradas y nunca se muestran. Los emails del buzón se leen sin marcarlos como leídos.')}</p>

      <div className="row gap wrap">
        <button className="btn primary" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost" disabled={f.processing} onClick={() => save(true)}>{t('Guardar y enviar prueba')}</button>
        {a?.imap_enabled && <button type="button" className="btn ghost" disabled={f.processing} onClick={() => router.post(`/configuracion/correo/${p.id}/probar-buzon`, {}, opts)}>{t('Leer el buzón ahora')}</button>}
        {a && (sure
          ? <><button type="button" className="btn danger" onClick={() => router.delete(`/configuracion/correo/${p.id}`, opts)}>{t('Sí, quitar la cuenta')}</button><button type="button" className="btn ghost" onClick={() => setSure(false)}>{t('No')}</button></>
          : <button type="button" className="btn ghost" onClick={() => setSure(true)}>{t('Quitar la cuenta')}</button>)}
      </div>
    </form>
  )
}

function Alerts({ p, labels }: { p: PropertyMail; labels: Record<AlertKind, string> }) {
  return (
    <div className="card">
      <header><div><h3>{t('Alertas por email')}</h3><small className="muted">{t('Avisos al equipo cuando pasa algo. Varios destinatarios, separados por comas.')}</small></div></header>
      {p.alerts.map(a => <AlertRow key={a.kind} p={p} a={a} label={labels[a.kind]} />)}
    </div>
  )
}

function AlertRow({ p, a, label }: { p: PropertyMail; a: PropertyMail['alerts'][number]; label: string }) {
  const f = useForm({ enabled: a.enabled, recipients: a.recipients || p.suggested_recipients })
  const toggle = (enabled: boolean) => { f.setData('enabled', enabled); f.transform(d => ({ ...d, enabled })); f.put(`/configuracion/correo/${p.id}/alertas/${a.kind}`, opts) }
  return (
    <form className="alert-row" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/correo/${p.id}/alertas/${a.kind}`, opts) }}>
      <label className="check"><input type="checkbox" checked={f.data.enabled} onChange={e => toggle(e.target.checked)} /><span><b>{label}</b><small className="muted">{ALERT_HINT[a.kind]}</small></span></label>
      <div>
        <input value={f.data.recipients} onChange={e => f.setData('recipients', e.target.value)} placeholder="recepcion@…, gerencia@…" aria-label={t('Destinatarios de :alert', { alert: label })} />
        {f.errors.recipients && <span className="err">{f.errors.recipients}</span>}
      </div>
      <span>{f.isDirty && <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>}</span>
    </form>
  )
}

function Received({ p }: { p: PropertyMail }) {
  const markRead = (m: Message) => !m.read && router.put(`/configuracion/correo/mensajes/${m.id}/leido`, { read: true }, opts)
  return (
    <div className="card">
      <header>
        <div>
          <h3>{t('Emails recibidos')}</h3>
          <small className="muted">{p.account?.imap_enabled ? t('Los últimos 30 del buzón. Cada uno se enlaza a la reserva del huésped que escribe.') : t('Activa la lectura del buzón en «Cuenta de correo» para ver aquí lo que escriben los huéspedes.')}</small>
        </div>
        {p.unread > 0 && <span className="tag good">{tn(p.unread, ':n sin leer', ':n sin leer')}</span>}
      </header>
      {p.messages.length === 0 ? <p className="muted">{t('Todavía no ha llegado ningún email.')}</p> : (
        <ul className="mail-list">
          {p.messages.map(m => (
            <li key={m.id} className={m.read ? '' : 'unread'}>
              <details onToggle={e => (e.currentTarget as HTMLDetailsElement).open && markRead(m)}>
                <summary>
                  <b>{m.from_name || m.from_email}</b>
                  <span>{m.subject || t('(sin asunto)')}{m.reservation && <small className="muted"> · {m.reservation.code}</small>}</span>
                  <small className="muted nowrap">{when(m.received_at)}</small>
                </summary>
                <p className="mail-body">{m.body || '—'}</p>
                <small className="muted">{m.from_email}</small>
                {m.reservation && <> · <Link href={`/planning?reserva=${m.reservation.id}`}>{t('Abrir la reserva de :holder', { holder: m.reservation.holder_name })}</Link></>}
              </details>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
