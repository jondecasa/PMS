import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { eur } from '../lib'
import { t, tn } from '../i18n'
import Req from './Req'

export interface LoyaltyLevelRow {
  id: string; name: string; color: string; sort: number; min_stays: number; min_nights: number; min_spent: string
  match: 'any' | 'all'; discount_percent: string; benefits: string | null; members: number
}
export interface LoyaltyData {
  club: { enabled: boolean; name: string; period_months: number | null; show_in_booking: boolean; description: string | null; exists: boolean }
  levels: LoyaltyLevelRow[]
  locked: number
  periods: number[]
  match: Record<'any' | 'all', string>
}

const opts = { preserveScroll: true, preserveState: true }
const COLORS = ['#a7a9ac', '#c9a227', '#6b8fb3', '#2f2f2f', '#b5651d', '#7d5ba6', '#2e8b57']

/** Lo que pide un nivel, en una frase. */
export function levelRule(l: Pick<LoyaltyLevelRow, 'min_stays' | 'min_nights' | 'min_spent' | 'match'>): string {
  const parts = [
    l.min_stays > 0 ? tn(l.min_stays, ':n estancia', ':n estancias') : null,
    l.min_nights > 0 ? tn(l.min_nights, ':n noche', ':n noches') : null,
    Number(l.min_spent) > 0 ? t(':n de gasto', { n: eur(l.min_spent) }) : null,
  ].filter(Boolean) as string[]
  if (!parts.length) return t('Desde la primera estancia')
  if (parts.length === 1) return t('Desde :rule', { rule: parts[0] })
  return l.match === 'all' ? t('Desde :rules (todas)', { rules: parts.join(' + ') }) : t('Desde :rules (cualquiera)', { rules: parts.join(t(' o ')) })
}

/**
 * Configuración → Club de clientes: el propietario monta el club a su gusto
 * (nombre, periodo que cuenta, niveles con sus reglas y ventajas) y ve
 * cuántos clientes hay en cada nivel.
 */
export default function LoyaltySettings({ data }: { data: LoyaltyData }) {
  const { club, levels, locked, periods, match } = data
  const f = useForm({ enabled: club.enabled, name: club.name, period_months: club.period_months, show_in_booking: club.show_in_booking, description: club.description ?? '' })
  const [editing, setEditing] = useState<LoyaltyLevelRow | 'new' | null>(null)
  const members = levels.reduce((s, l) => s + l.members, 0)

  return (
    <>
      <form className="card" onSubmit={e => { e.preventDefault(); f.put('/configuracion/club', opts) }}>
        <header>
          <div>
            <h3>{t('Club de clientes')} {club.enabled ? <span className="tag good">{t('Activo')}</span> : <span className="tag">{t('Desactivado')}</span>}</h3>
            <small className="muted">{t('Premia a los que repiten: tú decides los niveles, qué hace falta para entrar en cada uno y qué ventajas tienen. Los clientes suben de nivel solos al terminar sus estancias.')}</small>
          </div>
        </header>
        <div className="grid2">
          <label className="check span2"><input type="checkbox" checked={f.data.enabled} onChange={e => f.setData('enabled', e.target.checked)} /> {t('Club activo')}</label>
          <label><Req>{t('Nombre del club')}</Req><input value={f.data.name} maxLength={80} onChange={e => f.setData('name', e.target.value)} placeholder={t('Club de amigos de El Olivar')} />{f.errors.name && <span className="err">{f.errors.name}</span>}</label>
          <label>{t('Qué estancias cuentan')}
            <select value={f.data.period_months ?? ''} onChange={e => f.setData('period_months', e.target.value ? Number(e.target.value) : null)}>
              <option value="">{t('Todas, desde siempre')}</option>
              {periods.map(m => <option key={m} value={m}>{tn(m / 12, 'Las del último año', 'Las de los últimos :n años')}</option>)}
            </select>
            <small className="muted">{t('Con un periodo, quien deja de venir baja de nivel.')}</small>
          </label>
          <label className="check span2"><input type="checkbox" checked={f.data.show_in_booking} onChange={e => f.setData('show_in_booking', e.target.checked)} /> {t('Anunciarlo en el motor de reservas (los socios tienen su descuento al reservar con su email)')}</label>
          <label className="span2">{t('Descripción para los clientes (opcional)')}<textarea rows={2} maxLength={1000} value={f.data.description} onChange={e => f.setData('description', e.target.value)} /></label>
        </div>
        <div className="row gap">
          <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
          {club.enabled && <button type="button" className="btn ghost sm" onClick={() => router.post('/configuracion/club/recalcular', {}, opts)}>{t('Recalcular niveles')}</button>}
        </div>
      </form>

      <section className="card">
        <header>
          <div>
            <h3>{t('Niveles')}</h3>
            <small className="muted">{t('De menor a mayor. Cada cliente queda en el nivel más alto cuyas reglas cumple; las que dejes a 0 no cuentan.')}</small>
          </div>
          <button className="btn ghost sm" onClick={() => setEditing('new')}>{t('Nuevo nivel')}</button>
        </header>
        {editing === 'new' && <LevelForm level={null} match={match} onDone={() => setEditing(null)} />}
        {levels.length === 0 && editing !== 'new' ? (
          <p className="muted small">{t('Sin niveles todavía. Por ejemplo: Plata desde la 2.ª estancia con un 5 %, y Oro desde 5 estancias o 1.500 € con un 10 % y salida tardía.')}</p>
        ) : (
          <ul className="club-levels">
            {levels.map((l, i) => editing !== 'new' && editing?.id === l.id ? <li key={l.id}><LevelForm level={l} match={match} onDone={() => setEditing(null)} /></li> : (
              <li key={l.id}>
                <span className="club-badge" style={{ background: l.color }}>{l.name}</span>
                <div className="grow">
                  <b>{levelRule(l)}</b>
                  <small className="muted">
                    {Number(l.discount_percent) > 0 ? t('−:p % al reservar en la web', { p: +l.discount_percent }) : t('Sin descuento')}
                    {l.benefits ? ` · ${l.benefits}` : ''}
                  </small>
                </div>
                <Link className="club-members" href={`/clientes?nivel=${l.id}`}>{tn(l.members, ':n cliente', ':n clientes')}</Link>
                <div className="row gap">
                  <button className="btn ghost sm icon" disabled={i === 0} aria-label={t('Subir')} onClick={() => router.patch(`/configuracion/club/niveles/${l.id}/orden`, { direction: 'up' }, opts)}>↑</button>
                  <button className="btn ghost sm icon" disabled={i === levels.length - 1} aria-label={t('Bajar')} onClick={() => router.patch(`/configuracion/club/niveles/${l.id}/orden`, { direction: 'down' }, opts)}>↓</button>
                  <button className="btn ghost sm" onClick={() => setEditing(l)}>{t('Editar')}</button>
                </div>
              </li>
            ))}
          </ul>
        )}
        {levels.length > 0 && (
          <small className="muted">
            {club.enabled ? tn(members, ':n cliente en el club', ':n clientes en el club') : t('El club está desactivado: no se asignan niveles ni descuentos.')}
            {locked > 0 ? ` · ${tn(locked, ':n con el nivel fijado a mano', ':n con el nivel fijado a mano')}` : ''}
          </small>
        )}
      </section>
    </>
  )
}

function LevelForm({ level, match, onDone }: { level: LoyaltyLevelRow | null; match: LoyaltyData['match']; onDone: () => void }) {
  const f = useForm({
    name: level?.name ?? '', color: level?.color ?? COLORS[1], min_stays: level?.min_stays ?? 0, min_nights: level?.min_nights ?? 0,
    min_spent: level ? String(+level.min_spent) : '0', match: level?.match ?? 'any', discount_percent: level ? String(+level.discount_percent) : '0', benefits: level?.benefits ?? '',
  })
  const [sure, setSure] = useState(false)
  const o = { ...opts, onSuccess: onDone }
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    level ? f.put(`/configuracion/club/niveles/${level.id}`, o) : f.post('/configuracion/club/niveles', o)
  }
  const rules = [f.data.min_stays > 0, f.data.min_nights > 0, Number(f.data.min_spent) > 0].filter(Boolean).length
  return (
    <form className="panel-form inline" onSubmit={submit}>
      <div className="grid2">
        <label><Req>{t('Nombre')}</Req><input autoFocus value={f.data.name} maxLength={60} onChange={e => f.setData('name', e.target.value)} placeholder={t('Oro')} />{f.errors.name && <span className="err">{f.errors.name}</span>}</label>
        <label><Req>{t('Color')}</Req>
          <span className="row gap">
            {COLORS.map(c => <button key={c} type="button" className={`club-swatch ${f.data.color === c ? 'on' : ''}`} style={{ background: c }} aria-label={c} onClick={() => f.setData('color', c)} />)}
            <input type="color" value={f.data.color} onChange={e => f.setData('color', e.target.value)} aria-label={t('Otro color')} />
          </span>
        </label>
        <fieldset className="span2 club-rules">
          <legend>{t('Para entrar')}</legend>
          <label><Req>{t('Estancias')}</Req><input type="number" min={0} value={f.data.min_stays} onChange={e => f.setData('min_stays', Math.max(0, +e.target.value || 0))} /></label>
          <label><Req>{t('Noches')}</Req><input type="number" min={0} value={f.data.min_nights} onChange={e => f.setData('min_nights', Math.max(0, +e.target.value || 0))} /></label>
          <label><Req>{t('Gasto (€)')}</Req><input inputMode="decimal" value={f.data.min_spent} onChange={e => f.setData('min_spent', e.target.value.replace(',', '.'))} />{f.errors.min_spent && <span className="err">{f.errors.min_spent}</span>}</label>
          {rules > 1 && (
            <label><Req>{t('Reglas')}</Req>
              <select value={f.data.match} onChange={e => f.setData('match', e.target.value as 'any' | 'all')}>
                {Object.entries(match).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
              </select>
            </label>
          )}
          <small className="muted">{rules ? levelRule(f.data) : t('Todo a 0: entra cualquier cliente desde su primera estancia.')}</small>
        </fieldset>
        <label><Req>{t('Descuento en el motor de reservas (%)')}</Req><input inputMode="decimal" value={f.data.discount_percent} onChange={e => f.setData('discount_percent', e.target.value.replace(',', '.'))} />{f.errors.discount_percent && <span className="err">{f.errors.discount_percent}</span>}</label>
        <label>{t('Otras ventajas (opcional)')}<input value={f.data.benefits} maxLength={1000} onChange={e => f.setData('benefits', e.target.value)} placeholder={t('Salida tardía, botella de bienvenida…')} /></label>
      </div>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
        {level && (sure
          ? <><button type="button" className="btn danger sm" onClick={() => router.delete(`/configuracion/club/niveles/${level.id}`, o)}>{t('Sí, borrar')}</button><button type="button" className="btn ghost sm" onClick={() => setSure(false)}>{t('No')}</button></>
          : <button type="button" className="btn ghost sm" onClick={() => setSure(true)}>{t('Borrar nivel')}</button>)}
      </div>
    </form>
  )
}
