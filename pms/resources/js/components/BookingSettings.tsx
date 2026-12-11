import { router, useForm } from '@inertiajs/react'
import { useRef, useState } from 'react'
import { fmtDay, fromIso } from '../lib'
import { t } from '../i18n'
import Req from './Req'
import { confirmThen } from './confirm'

export interface BookingDesignData {
  primary: string; accent: string; background: string; font: string; layout: string
  title: string | null; subtitle: string | null; phone: string | null; email: string | null; website: string | null
  logo: string | null; hero: string | null; show_badges: boolean
}
interface Promo { id: string; code: string; percent: string; stay_from: string | null; stay_to: string | null; min_nights: number | null; active: boolean; uses: number }
interface PropertyBooking {
  id: string; name: string; enabled: boolean; slug: string; url: string; deposit_percent: number; terms: string | null; payable: boolean
  design: BookingDesignData; promos: Promo[]
}
export interface BookingSettingsData { hold_minutes: number; fonts: Record<string, string>; layouts: Record<string, string>; properties: PropertyBooking[] }

const opts = { preserveScroll: true, preserveState: true }
const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)

/** Pestaña «Motor de reservas» de Configuración: la página pública de reservas de cada alojamiento. */
export default function BookingSettings({ data }: { data: BookingSettingsData }) {
  const [propId, setPropId] = useState(data.properties[0]?.id ?? '')
  const p = data.properties.find(x => x.id === propId) ?? data.properties[0]
  if (!p) return <section className="settings"><p className="muted">{t('Primero da de alta un alojamiento.')}</p></section>

  return (
    <section className="settings">
      <p className="muted">{t('Página de reservas para la web de cada alojamiento, sin comisiones. El huésped elige fechas, habitación y tarifa y paga con tarjeta; la reserva entra sola en el planning y le llega un email con los datos. Mientras paga, la unidad queda guardada :n minutos.', { n: data.hold_minutes })}</p>
      {data.properties.length > 1 && (
        <div className="seg tabs" role="tablist">
          {data.properties.map(x => <button key={x.id} role="tab" aria-selected={x.id === p.id} className={`btn ghost ${x.id === p.id ? 'on' : ''}`} onClick={() => setPropId(x.id)}>{x.name}{x.enabled ? ' ●' : ''}</button>)}
        </div>
      )}
      <Form key={p.id} p={p} />
      <Design key={`d-${p.id}`} p={p} fonts={data.fonts} layouts={data.layouts} />
      <Promos key={`p-${p.id}`} p={p} />
      <p className="small muted">{t('Las tarifas que se venden (y su cancelación gratuita), los m² y los servicios de cada tipología se configuran en las pestañas «Tarifas» y «Alojamientos». Las fotos son las de las unidades.')}</p>
    </section>
  )
}

function Form({ p }: { p: PropertyBooking }) {
  const f = useForm({ enabled: p.enabled, slug: p.slug, deposit_percent: String(p.deposit_percent), terms: p.terms ?? '' })
  const [copied, setCopied] = useState('')
  const base = p.url.slice(0, p.url.length - p.slug.length)
  const url = base + f.data.slug
  const snippet = `<a href="${url}" style="display:inline-block;padding:12px 22px;border-radius:8px;background:${p.design.accent};color:#fff;text-decoration:none;font-weight:600">${t('Reservar')}</a>`
  const form = `<form action="${url}" method="get" style="display:flex;flex-wrap:wrap;gap:8px;align-items:end;font-family:sans-serif">
  <label>${t('Llegada')}<br><input type="date" name="arrival" required></label>
  <label>${t('Salida')}<br><input type="date" name="departure" required></label>
  <label>${t('Adultos')}<br><input type="number" name="adults" value="2" min="1" max="10" style="width:60px"></label>
  <button style="padding:10px 18px;border:0;border-radius:6px;background:${p.design.accent};color:#fff;font-weight:600">${t('Ver disponibilidad')}</button>
</form>`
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
        <label style={{ flex: 2, minWidth: 280 }}><Req>{t('Dirección de la página')}</Req>
          <span className="input-prefix"><small className="muted">{base}</small>
            <input value={f.data.slug} onChange={e => f.setData('slug', e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, '-'))} aria-label={t('Final de la dirección')} />
          </span>
          {f.errors.slug && <span className="err">{f.errors.slug}</span>}
        </label>
        <label style={{ flex: 1, minWidth: 180 }}><Req>{t('% que se paga al reservar')}</Req>
          <input type="number" min={1} max={100} value={f.data.deposit_percent} onChange={e => f.setData('deposit_percent', e.target.value)} />
          <small className="muted">{t('El resto se cobra en el alojamiento. Las tarifas no reembolsables se pagan enteras.')}</small>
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
            <button type="button" className="btn ghost sm" onClick={() => copy(form, 'form')}>{copied === 'form' ? t('¡Copiado!') : t('Copiar buscador para la web (HTML)')}</button>
          </div>
        </div>
      )}
    </form>
  )
}

/** Aspecto de la página: colores, letra, disposición, logo, portada, textos y contacto. */
function Design({ p, fonts, layouts }: { p: PropertyBooking; fonts: Record<string, string>; layouts: Record<string, string> }) {
  const d = p.design
  const f = useForm({
    primary: d.primary, accent: d.accent, background: d.background, font: d.font, layout: d.layout,
    title: d.title ?? '', subtitle: d.subtitle ?? '', phone: d.phone ?? '', email: d.email ?? '', website: d.website ?? '', show_badges: d.show_badges,
  })
  const color = (k: 'primary' | 'accent' | 'background', label: string, help: string) => (
    <label className="color-field">{label}
      <span className="row gap"><input type="color" value={f.data[k]} onChange={e => f.setData(k, e.target.value)} /><input value={f.data[k]} maxLength={7} className="narrow" onChange={e => f.setData(k, e.target.value)} aria-label={label} /></span>
      <small className="muted">{help}</small><Err m={f.errors[k]} />
    </label>
  )

  return (
    <form className="card" onSubmit={e => { e.preventDefault(); f.put(`/configuracion/motor-reservas/${p.id}/diseno`, opts) }}>
      <header><div><h3>{t('Aspecto de la página')}</h3><small className="muted">{t('Para que la página de reservas parezca parte de tu web.')}</small></div></header>
      <div className="design-grid">
        <div>
          <div className="row gap wrap">
            <ImageField p={p} kind="logo" label={t('Logo')} help={t('PNG con fondo transparente, hasta 600 px.')} />
            <ImageField p={p} kind="hero" label={t('Imagen de portada')} help={t('Foto horizontal del alojamiento, la fachada o las vistas.')} />
          </div>
          <div className="row gap wrap">
            {color('primary', t('Color principal'), t('Títulos, cabecera y enlaces'))}
            {color('accent', t('Color de los botones'), t('Reservar y seleccionar'))}
            {color('background', t('Fondo'), t('Detrás de las tarjetas'))}
          </div>
          <div className="row gap wrap">
            <label className="grow"><Req>{t('Tipo de letra')}</Req><select value={f.data.font} onChange={e => f.setData('font', e.target.value)}>{Object.entries(fonts).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
            <label className="grow"><Req>{t('Resultados')}</Req><select value={f.data.layout} onChange={e => f.setData('layout', e.target.value)}>{Object.entries(layouts).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
          </div>
          <label>{t('Titular de la portada')}<input value={f.data.title} maxLength={120} onChange={e => f.setData('title', e.target.value)} placeholder={p.name} /><Err m={f.errors.title} /></label>
          <label>{t('Subtítulo')}<input value={f.data.subtitle} maxLength={200} onChange={e => f.setData('subtitle', e.target.value)} placeholder={t('p. ej. Bienestar, relax y enoturismo en la Ribera del Duero')} /><Err m={f.errors.subtitle} /></label>
          <div className="row gap wrap">
            <label className="grow">{t('Teléfono')}<input type="tel" value={f.data.phone} onChange={e => f.setData('phone', e.target.value)} /><Err m={f.errors.phone} /></label>
            <label className="grow">{t('Email')}<input type="email" value={f.data.email} onChange={e => f.setData('email', e.target.value)} /><Err m={f.errors.email} /></label>
          </div>
          <label>{t('Tu web')}<input type="url" value={f.data.website} onChange={e => f.setData('website', e.target.value)} placeholder="https://" /><Err m={f.errors.website} /></label>
          <label className="check"><input type="checkbox" checked={f.data.show_badges} onChange={e => f.setData('show_badges', e.target.checked)} /> {t('Mostrar el sello de pago seguro')}</label>
        </div>
        <Preview p={p} d={{ ...d, ...f.data }} />
      </div>
      <div className="row gap"><button className="btn primary sm" disabled={f.processing || !f.isDirty}>{t('Guardar aspecto')}</button></div>
    </form>
  )
}

/** Miniatura de la página con los colores elegidos (antes de guardar). */
function Preview({ p, d }: { p: PropertyBooking; d: BookingDesignData & { title: string; subtitle: string } }) {
  return (
    <div className={`bk-preview font-${d.font}`} style={{ '--bk-primary': d.primary, '--bk-accent': d.accent, '--bk-bg': d.background } as React.CSSProperties} aria-hidden>
      <div className="bk-preview-hero" style={d.hero ? { backgroundImage: `linear-gradient(rgba(0,0,0,.35),rgba(0,0,0,.35)),url(${d.hero})` } : undefined}>
        {d.logo ? <img src={d.logo} alt="" /> : <b>{p.name}</b>}
        <span>{d.title || p.name}</span>
        <i>{d.subtitle}</i>
        <div className="bk-preview-search"><em /><em /><em /><strong /></div>
      </div>
      <div className="bk-preview-body">
        {[0, 1].map(i => (
          <div key={i} className="bk-preview-card"><em className="ph" /><div><b /><small /></div><strong /></div>
        ))}
      </div>
    </div>
  )
}

function ImageField({ p, kind, label, help }: { p: PropertyBooking; kind: 'logo' | 'hero'; label: string; help: string }) {
  const input = useRef<HTMLInputElement>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const src = p.design[kind]
  const upload = (file: File) => {
    setBusy(true)
    setError(null)
    router.post(`/configuracion/motor-reservas/${p.id}/imagen/${kind}`, { image: file }, { ...opts, forceFormData: true, onError: e => setError(e.image ?? Object.values(e)[0] ?? null), onFinish: () => setBusy(false) })
  }
  return (
    <div className={`image-field img-${kind}`}>
      <span className="label">{label}</span>
      <div className="image-box">{src ? <img src={src} alt={label} /> : <small className="muted">{t('Sin imagen')}</small>}</div>
      <span className="row gap">
        <button type="button" className="btn ghost sm" disabled={busy} onClick={() => input.current?.click()}>{busy ? t('Subiendo…') : src ? t('Cambiar') : t('Subir')}</button>
        {src && <button type="button" className="btn ghost sm" onClick={() => router.delete(`/configuracion/motor-reservas/${p.id}/imagen/${kind}`, opts)}>{t('Quitar')}</button>}
      </span>
      <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" hidden onChange={e => { const file = e.target.files?.[0]; if (file) upload(file); e.target.value = '' }} />
      <small className="muted">{help}</small>
      {error && <span className="err">{error}</span>}
    </div>
  )
}

/** Códigos promocionales: % de descuento sobre la estancia. */
function Promos({ p }: { p: PropertyBooking }) {
  const [editing, setEditing] = useState<Promo | 'new' | null>(null)
  const range = (x: Promo) => x.stay_from || x.stay_to ? `${x.stay_from ? fmtDay(fromIso(x.stay_from)) : '…'} → ${x.stay_to ? fmtDay(fromIso(x.stay_to)) : '…'}` : t('Cualquier fecha')
  return (
    <div className="card">
      <header>
        <div><h3>{t('Códigos promocionales')}</h3><small className="muted">{t('El huésped lo escribe en el buscador y ve los precios con el descuento. Se aplica a la estancia, no a los extras.')}</small></div>
        <button className="btn ghost sm" onClick={() => setEditing('new')}>{t('Nuevo código')}</button>
      </header>
      {editing && <PromoForm key={editing === 'new' ? 'new' : editing.id} p={p} promo={editing === 'new' ? null : editing} onDone={() => setEditing(null)} />}
      {p.promos.length === 0 ? <p className="muted small">{t('Sin códigos. Si creas uno, el buscador muestra el campo «Código promocional».')}</p> : (
        <table className="data">
          <thead><tr><th>{t('Código')}</th><th className="num">{t('Descuento')}</th><th>{t('Estancias')}</th><th className="num">{t('Usos')}</th><th /></tr></thead>
          <tbody>
            {p.promos.map(x => (
              <tr key={x.id} className={x.active ? '' : 'dim-row'}>
                <td><b className="mono">{x.code}</b>{!x.active && <> <span className="tag warn">{t('Desactivado')}</span></>}</td>
                <td className="num">−{+x.percent} %</td>
                <td className="small">{range(x)}{x.min_nights ? ` · ${t('mín. :n noches', { n: x.min_nights })}` : ''}</td>
                <td className="num">{x.uses}</td>
                <td className="num nowrap">
                  <button className="btn ghost sm" onClick={() => setEditing(x)}>{t('Editar')}</button>
                  <button className="btn ghost sm" onClick={() => confirmThen(t('¿Borrar el código :code?', { code: x.code }), { title: t('Borrar código promocional'), confirm: t('Borrar'), danger: true }, () => router.delete(`/configuracion/motor-reservas/promociones/${x.id}`, opts))}>{t('Borrar')}</button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

function PromoForm({ p, promo, onDone }: { p: PropertyBooking; promo: Promo | null; onDone: () => void }) {
  const f = useForm({
    code: promo?.code ?? '', percent: promo ? String(+promo.percent) : '10', stay_from: promo?.stay_from ?? '', stay_to: promo?.stay_to ?? '',
    min_nights: promo?.min_nights != null ? String(promo.min_nights) : '', active: promo?.active ?? true,
  })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const o = { ...opts, onSuccess: onDone }
    promo ? f.put(`/configuracion/motor-reservas/promociones/${promo.id}`, o) : f.post(`/configuracion/motor-reservas/${p.id}/promociones`, o)
  }
  return (
    <form className="panel-form inline" onSubmit={submit}>
      <div className="row gap wrap">
        <label className="grow"><Req>{t('Código')}</Req><input value={f.data.code} maxLength={30} className="mono" onChange={e => f.setData('code', e.target.value.toUpperCase().replace(/[^A-Z0-9_-]/g, ''))} placeholder="PROMONOVIEMBRE" autoFocus /><Err m={f.errors.code} /></label>
        <label><Req>{t('Descuento (%)')}</Req><input inputMode="decimal" value={f.data.percent} className="narrow" onChange={e => f.setData('percent', e.target.value)} /><Err m={f.errors.percent} /></label>
        <label>{t('Estancias desde')}<input type="date" value={f.data.stay_from} onChange={e => f.setData('stay_from', e.target.value)} /><Err m={f.errors.stay_from} /></label>
        <label>{t('hasta')}<input type="date" value={f.data.stay_to} min={f.data.stay_from || undefined} onChange={e => f.setData('stay_to', e.target.value)} /><Err m={f.errors.stay_to} /></label>
        <label>{t('Noches mínimas')}<input type="number" min={1} max={60} value={f.data.min_nights} className="narrow" onChange={e => f.setData('min_nights', e.target.value)} /><Err m={f.errors.min_nights} /></label>
      </div>
      <label className="check"><input type="checkbox" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} /> {t('Activo')}</label>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing || !f.data.code}>{t('Guardar')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}
