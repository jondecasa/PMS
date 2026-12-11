import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { GUEST_EMAIL_KINDS, type GuestEmailKind } from '../lib'
import { lazy, t } from '../i18n'
import Req from './Req'
import { confirmThen } from './confirm'

interface KindData { kind: Exclude<GuestEmailKind, 'survey'>; enabled: boolean; name: string; params: string[]; offset_days: number; send_hour: number; include_channels: boolean }
interface PropertyWa {
  id: string; name: string
  account: { phone_number_id: string; display_phone: string | null; active: boolean } | null
  kinds: KindData[]
}
export interface WhatsAppSettingsData { placeholders: string[]; webhook_url: string; webhook_ready: boolean; properties: PropertyWa[] }

const opts = { preserveScroll: true, preserveState: true }
const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)

/** Cuándo sale cada tipo (el horario es el del email del mismo tipo). */
const when = (k: KindData) => k.kind === 'confirmation'
  ? t('Al crear la reserva.')
  : k.kind === 'review'
    ? t(':n días después de la salida, a partir de las :h:00 (como el email).', { n: k.offset_days, h: k.send_hour })
    : t('Hasta :n días antes de la llegada, a partir de las :h:00 (como el email).', { n: k.offset_days, h: k.send_hour })

const EXAMPLE = lazy<Record<Exclude<GuestEmailKind, 'survey'>, string>>({
  confirmation: 'Hola {{1}}, tu reserva {{2}} está confirmada. ¡Te esperamos!',
  reminder: 'Hola {{1}}, te esperamos el {{2}}. Haz el check-in online aquí: {{3}}',
  arrival: 'Hola {{1}}, todo listo para tu llegada. Dirección: {{2}}',
  review: 'Hola {{1}}, gracias por alojarte con nosotros. ¿Nos dejas tu opinión? {{2}}',
})

/** Pestaña «WhatsApp» de Configuración: número de WhatsApp Business y plantillas de cada alojamiento. */
export default function WhatsAppSettings({ data }: { data: WhatsAppSettingsData }) {
  const [propId, setPropId] = useState(data.properties[0]?.id ?? '')
  const p = data.properties.find(x => x.id === propId) ?? data.properties[0]
  if (!p) return <section className="settings"><p className="muted">{t('Primero da de alta un alojamiento.')}</p></section>

  return (
    <section className="settings">
      <p className="muted">{t('Mensajes de WhatsApp al huésped con la API oficial de WhatsApp Business (Meta): confirmación, recordatorio con el check-in online, instrucciones de llegada y petición de reseña, con el mismo horario que los emails. Las respuestas del huésped aparecen en su reserva. Sin conectar nada, desde la reserva se puede abrir WhatsApp con el texto del email ya escrito.')}</p>
      {data.properties.length > 1 && (
        <div className="seg tabs" role="tablist">
          {data.properties.map(x => <button key={x.id} role="tab" aria-selected={x.id === p.id} className={`btn ghost ${x.id === p.id ? 'on' : ''}`} onClick={() => setPropId(x.id)}>{x.name}</button>)}
        </div>
      )}
      <Account key={`a-${p.id}`} p={p} webhookUrl={data.webhook_url} webhookReady={data.webhook_ready} />
      {p.account && p.kinds.map(k => <TemplateCard key={`${p.id}-${k.kind}`} p={p} k={k} placeholders={data.placeholders} />)}
    </section>
  )
}

function Account({ p, webhookUrl, webhookReady }: { p: PropertyWa; webhookUrl: string; webhookReady: boolean }) {
  const f = useForm({ phone_number_id: p.account?.phone_number_id ?? '', access_token: '', active: p.account?.active ?? true })
  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/whatsapp/${p.id}`, { ...opts, onSuccess: () => f.setData('access_token', '') }) }}>
      <header>
        <h3>{t('Número de WhatsApp Business')}</h3>
        {p.account && <span className={`tag ${p.account.active ? '' : 'warn'}`}>{p.account.active ? (p.account.display_phone ?? t('Conectado')) : t('En pausa')}</span>}
      </header>
      <p className="small muted">{t('En Meta for Developers, en tu app de WhatsApp → «Configuración de la API», copia el identificador del número de teléfono y crea un token de acceso permanente (usuario del sistema con permiso whatsapp_business_messaging).')}</p>
      <div className="grid2">
        <label><Req>{t('Identificador del número')}</Req>
          <input inputMode="numeric" value={f.data.phone_number_id} onChange={e => f.setData('phone_number_id', e.target.value.trim())} placeholder="106540352242922" />
          <Err m={f.errors.phone_number_id} />
        </label>
        <label><Req when={!p.account}>{t('Token de acceso')}</Req>
          <input type="password" autoComplete="off" value={f.data.access_token} onChange={e => f.setData('access_token', e.target.value)}
            placeholder={p.account ? t('Guardado (escribe otro para cambiarlo)') : 'EAAG…'} />
          <Err m={f.errors.access_token} />
        </label>
      </div>
      {p.account && (
        <label className="check"><input type="checkbox" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} /> {t('Activo (si no, no sale ningún WhatsApp de este alojamiento)')}</label>
      )}
      <div className="row gap wrap">
        <button className="btn primary" disabled={f.processing || !f.data.phone_number_id || (!p.account && !f.data.access_token)}>{p.account ? t('Guardar') : t('Conectar')}</button>
        {p.account && (
          <button type="button" className="btn ghost" onClick={() => confirmThen(t('¿Desconectar WhatsApp de :name? Dejarán de salir los mensajes automáticos.', { name: p.name }), { title: t('Desconectar WhatsApp'), confirm: t('Desconectar'), danger: true }, () => router.delete(`/configuracion/whatsapp/${p.id}`, opts))}>
            {t('Desconectar')}
          </button>
        )}
      </div>
      <details className="small">
        <summary>{t('Webhook (estados de entrega y respuestas del huésped)')}</summary>
        <p>{t('En la app de Meta, en WhatsApp → Configuración → Webhook, pon esta URL y suscríbete al campo «messages»:')}</p>
        <code className="tfa-secret">{webhookUrl}</code>
        {!webhookReady && <p className="err">{t('Falta configurar en el servidor WHATSAPP_APP_SECRET y WHATSAPP_VERIFY_TOKEN: sin ellos no se reciben estados ni respuestas.')}</p>}
      </details>
    </form>
  )
}

function TemplateCard({ p, k, placeholders }: { p: PropertyWa; k: KindData; placeholders: string[] }) {
  const f = useForm({ enabled: k.enabled, name: k.name, params: k.params })
  const [add, setAdd] = useState('')
  const errs = f.errors as Record<string, string | undefined>
  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/whatsapp/${p.id}/${k.kind}`, opts) }}>
      <header>
        <h3>{GUEST_EMAIL_KINDS[k.kind]}</h3>
        <label className="check"><input type="checkbox" checked={f.data.enabled} onChange={e => f.setData('enabled', e.target.checked)} /> {t('Enviar automáticamente')}</label>
      </header>
      <p className="small muted">{when(k)}{k.kind !== 'review' && !k.include_channels ? ' ' + t('Solo reservas directas.') : ''}</p>
      <div className="grid2">
        <label>{t('Nombre de la plantilla en Meta')}
          <input value={f.data.name} onChange={e => f.setData('name', e.target.value.trim())} placeholder={`kaku_${k.kind}`} />
          <Err m={f.errors.name} />
        </label>
        <div>
          <span className="small muted wa-label">{t('Datos de la plantilla, en orden')}</span>
          <div className="row gap wrap">
            {f.data.params.map((x, i) => (
              <span key={i} className="tag">{`{{${i + 1}}} = {${x}}`}{' '}
                <button type="button" className="link-btn inline" aria-label={t('Quitar')} onClick={() => f.setData('params', f.data.params.filter((_, j) => j !== i))}>×</button>
              </span>
            ))}
            <select value={add} aria-label={t('Añadir dato')} onChange={e => { if (e.target.value) f.setData('params', [...f.data.params, e.target.value]); setAdd('') }}>
              <option value="">{t('+ Añadir dato')}</option>
              {placeholders.map(x => <option key={x} value={x}>{`{${x}}`}</option>)}
            </select>
          </div>
          {Object.entries(errs).filter(([key]) => key.startsWith('params')).map(([key, m]) => <Err key={key} m={m} />)}
        </div>
      </div>
      <p className="small muted">{t('Ejemplo de plantilla para Meta:')} <i>{EXAMPLE[k.kind]}</i></p>
      <div className="row gap">
        <button className="btn primary" disabled={f.processing || !f.isDirty}>{t('Guardar')}</button>
      </div>
    </form>
  )
}
