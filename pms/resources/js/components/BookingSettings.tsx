import { useForm } from '@inertiajs/react'
import { useState } from 'react'
import { t } from '../i18n'

interface PropertyBooking { id: string; name: string; enabled: boolean; slug: string; url: string; deposit_percent: number; terms: string | null; payable: boolean }
export interface BookingSettingsData { hold_minutes: number; properties: PropertyBooking[] }

const opts = { preserveScroll: true, preserveState: true }

/** Pestaña «Motor de reservas» de Configuración: la página pública de reservas de cada alojamiento. */
export default function BookingSettings({ data }: { data: BookingSettingsData }) {
  const [propId, setPropId] = useState(data.properties[0]?.id ?? '')
  const p = data.properties.find(x => x.id === propId) ?? data.properties[0]
  if (!p) return <section className="settings"><p className="muted">{t('Primero da de alta un alojamiento.')}</p></section>

  return (
    <section className="settings">
      <p className="muted">{t('Página de reservas para la web de cada alojamiento, sin comisiones. El huésped elige fechas y habitación y paga con tarjeta; la reserva entra sola en el planning y le llega un email con los datos. Mientras paga, la unidad queda guardada :n minutos.', { n: data.hold_minutes })}</p>
      {data.properties.length > 1 && (
        <div className="seg tabs" role="tablist">
          {data.properties.map(x => <button key={x.id} role="tab" aria-selected={x.id === p.id} className={`btn ghost ${x.id === p.id ? 'on' : ''}`} onClick={() => setPropId(x.id)}>{x.name}{x.enabled ? ' ●' : ''}</button>)}
        </div>
      )}
      <Form key={p.id} p={p} />
    </section>
  )
}

function Form({ p }: { p: PropertyBooking }) {
  const f = useForm({ enabled: p.enabled, slug: p.slug, deposit_percent: String(p.deposit_percent), terms: p.terms ?? '' })
  const [copied, setCopied] = useState('')
  const base = p.url.slice(0, p.url.length - p.slug.length)
  const url = base + f.data.slug
  const snippet = `<a href="${url}" style="display:inline-block;padding:12px 22px;border-radius:8px;background:#3d5a48;color:#fff;text-decoration:none;font-weight:600">${t('Reservar')}</a>`
  const copy = (text: string, what: string) => { navigator.clipboard?.writeText(text); setCopied(what); setTimeout(() => setCopied(''), 2000) }

  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/motor-reservas/${p.id}`, opts) }}>
      <header><h3>{p.name}</h3></header>
      {!p.payable && <p className="channel-notice">{t('Este alojamiento aún no tiene cuenta de cobro activa. Configúrala en «Cobros a huéspedes» para poder activar las reservas online.')}</p>}
      <label className="check">
        <input type="checkbox" checked={f.data.enabled} disabled={!p.payable && !f.data.enabled} onChange={e => f.setData('enabled', e.target.checked)} />
        {t('Aceptar reservas online')}
      </label>
      {f.errors.enabled && <p className="err">{f.errors.enabled}</p>}

      <div className="row gap wrap">
        <label style={{ flex: 2, minWidth: 280 }}>{t('Dirección de la página')}
          <span className="input-prefix"><small className="muted">{base}</small>
            <input value={f.data.slug} onChange={e => f.setData('slug', e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, '-'))} aria-label={t('Final de la dirección')} />
          </span>
          {f.errors.slug && <span className="err">{f.errors.slug}</span>}
        </label>
        <label style={{ flex: 1, minWidth: 180 }}>{t('% que se paga al reservar')}
          <input type="number" min={1} max={100} value={f.data.deposit_percent} onChange={e => f.setData('deposit_percent', e.target.value)} />
          <small className="muted">{t('El resto se cobra en el alojamiento.')}</small>
          {f.errors.deposit_percent && <span className="err">{f.errors.deposit_percent}</span>}
        </label>
      </div>
      <label>{t('Condiciones de la reserva (cancelación, horarios…)')}
        <textarea rows={5} value={f.data.terms} onChange={e => f.setData('terms', e.target.value)} placeholder={t('p. ej. Cancelación gratuita hasta 7 días antes de la llegada. Entrada a partir de las 15:00.')} />
        <small className="muted">{t('Si las escribes, el huésped tiene que aceptarlas para reservar.')}</small>
        {f.errors.terms && <span className="err">{f.errors.terms}</span>}
      </label>
      <div className="row gap"><button className="btn primary sm" disabled={f.processing || !f.isDirty}>{t('Guardar')}</button></div>

      {p.enabled && !f.isDirty && (
        <div className="booking-share">
          <h4>{t('Para tu web')}</h4>
          <div className="row gap wrap">
            <a className="btn ghost sm" href={url} target="_blank" rel="noreferrer">{t('Abrir la página de reservas')} ↗</a>
            <button type="button" className="btn ghost sm" onClick={() => copy(url, 'url')}>{copied === 'url' ? t('¡Copiado!') : t('Copiar enlace')}</button>
            <button type="button" className="btn ghost sm" onClick={() => copy(snippet, 'html')}>{copied === 'html' ? t('¡Copiado!') : t('Copiar botón para la web (HTML)')}</button>
          </div>
        </div>
      )}
    </form>
  )
}
