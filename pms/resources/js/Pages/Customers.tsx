import { router, useForm } from '@inertiajs/react'
import { useCallback, useEffect, useState } from 'react'
import Layout from '../components/Layout'
import ReservationDialog from '../components/ReservationDialog'
import { useCan } from '../components/useCan'
import { CHANNELS, STATUS_LABEL, customerDocument, eur, fmtDay, fromIso, getJson, type Channel, type ClubLevel, type CustomerSummary, type Status } from '../lib'
import { lazy, t, tn } from '../i18n'
import Req from '../components/Req'
import { confirmThen } from '../components/confirm'

interface Stats { stays: number; nights: number; spent: string; last_stay: string | null; next_stay: string | null }
type Row = CustomerSummary & Stats
interface Detail extends Row {
  preferences: string | null; notes: string | null; blocked_at: string | null; created_at: string
  club: ClubInfo | null
  reservations: { id: string; code: string; arrival: string; departure: string; status: Status; channel: Channel; property: string | null; unit: string | null; total: string }[]
}
interface ClubInfo {
  level: ClubLevel | null; locked: boolean; since: string | null; benefits: string | null; period_months: number | null
  stats: { stays: number; nights: number; spent: string }
  next: (ClubLevel & { missing: { stays: number; nights: number; spent: string }; match: 'any' | 'all' }) | null
  levels: ClubLevel[]
}
interface Props {
  levels: ClubLevel[]
  filters: { q: string; filter: 'vip' | 'blocked' | 'repeat' | null; level: string | null }
  customers: Row[]
  pagination: { current: number; last: number; total: number }
  open: string | null
}

const FILTERS = lazy({ repeat: 'Repiten', vip: 'VIP', blocked: 'Lista negra' } as Record<'vip' | 'blocked' | 'repeat', string>)

/** Clientes: buscador, cifras de cada uno y su ficha con historial, preferencias, notas y marcas. */
export const ClubTag = ({ l }: { l?: ClubLevel | null }) => (l ? <span className="club-tag" style={{ background: l.color }} title={t('Nivel del club de clientes')}>★ {l.name}</span> : null)

export default function Customers({ filters, customers, pagination, open, levels }: Props) {
  const [q, setQ] = useState(filters.q)
  const [openId, setOpenId] = useState<string | null>(open)
  const go = (over: Partial<Props['filters']> & { page?: number }) => {
    const next = { q, filter: filters.filter, level: filters.level, ...over }
    router.get('/customers', Object.fromEntries(Object.entries(next).filter(([, v]) => v)), { preserveState: true, replace: true })
  }

  return (
    <Layout title={t('Clientes')}>
      <section className="settings wide">
        <form className="row gap wrap" onSubmit={e => { e.preventDefault(); go({ q, page: undefined }) }}>
          <input className="search" placeholder={t('Nombre, email o teléfono')} value={q} onChange={e => setQ(e.target.value)} aria-label={t('Buscar cliente')} />
          <button className="btn ghost">{t('Buscar')}</button>
          <div className="seg" role="group" aria-label={t('Filtrar')}>
            <button type="button" className={`btn ghost sm ${!filters.filter ? 'on' : ''}`} onClick={() => go({ filter: null })}>{t('Todos')}</button>
            {(Object.keys(FILTERS) as (keyof typeof FILTERS)[]).map(k => (
              <button key={k} type="button" className={`btn ghost sm ${filters.filter === k ? 'on' : ''}`} onClick={() => go({ filter: k })}>{FILTERS[k]}</button>
            ))}
          </div>
          {levels.length > 0 && (
            <select value={filters.level ?? ''} onChange={e => go({ level: e.target.value || null, page: undefined })} aria-label={t('Nivel del club')} style={{ width: 'auto' }}>
              <option value="">{t('Club: todos los niveles')}</option>
              {levels.map(l => <option key={l.id} value={l.id}>★ {l.name}</option>)}
            </select>
          )}
        </form>
        <p className="small muted">{tn(pagination.total, ':n cliente', ':n clientes')} · {t('Cada reserva se enlaza sola a su cliente por email o teléfono. Si ves dos fichas de la misma persona, únelas desde la ficha.')}</p>

        {customers.length === 0 ? <p className="muted">{t('No hay clientes con ese criterio.')}</p> : (
          <table className="data customers-table">
            <thead><tr><th>{t('Cliente')}</th><th className="num">{t('Estancias')}</th><th className="num">{t('Noches')}</th><th className="num">{t('Gasto')}</th><th>{t('Última estancia')}</th><th>{t('Próxima')}</th></tr></thead>
            <tbody>
              {customers.map(c => (
                <tr key={c.id} className={`clickable ${c.blocked ? 'blocked-row' : ''}`} onClick={() => setOpenId(c.id)}>
                  <td>
                    <button type="button" className="link-btn strong" onClick={() => setOpenId(c.id)}>{c.name}</button>
                    {c.vip && <span className="vip-tag">VIP</span>}<ClubTag l={c.loyalty} />{c.blocked && <span className="blocked-tag">{t('Lista negra')}</span>}
                    <br /><small className="muted">{[customerDocument(c), c.email, c.phone].filter(Boolean).join(' · ') || '—'}</small>
                  </td>
                  <td className="num">{c.stays}</td>
                  <td className="num">{c.nights}</td>
                  <td className="num">{eur(c.spent)}</td>
                  <td>{c.last_stay ? fmtDay(fromIso(c.last_stay)) : '—'}</td>
                  <td>{c.next_stay ? fmtDay(fromIso(c.next_stay)) : '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        {pagination.last > 1 && (
          <div className="row gap">
            <button className="btn ghost sm" disabled={pagination.current <= 1} onClick={() => go({ page: pagination.current - 1 })}>{t('Anterior')}</button>
            <span className="small muted">{t('Página :n de :total', { n: pagination.current, total: pagination.last })}</span>
            <button className="btn ghost sm" disabled={pagination.current >= pagination.last} onClick={() => go({ page: pagination.current + 1 })}>{t('Siguiente')}</button>
          </div>
        )}
      </section>
      {openId && <CustomerDialog id={openId} onClose={() => setOpenId(null)} onOpen={setOpenId} />}
    </Layout>
  )
}

function CustomerDialog({ id, onClose, onOpen }: { id: string; onClose: () => void; onOpen: (id: string) => void }) {
  const can = useCan()
  const [c, setC] = useState<Detail | null>(null)
  const [failed, setFailed] = useState(false)
  const [editing, setEditing] = useState(false)
  const [reservation, setReservation] = useState<string | null>(null)
  const load = useCallback(() => { getJson<Detail>(`/customers/${id}`).then(setC).catch(() => setFailed(true)) }, [id])
  useEffect(() => { setC(null); setEditing(false); load() }, [load])
  useEffect(() => {
    const k = (e: KeyboardEvent) => e.key === 'Escape' && !reservation && onClose()
    addEventListener('keydown', k)
    return () => removeEventListener('keydown', k)
  }, [onClose, reservation])

  return (
    <div className="overlay center" onPointerDown={e => e.target === e.currentTarget && onClose()}>
      <div className="modal res-modal" role="dialog" aria-modal="true" aria-label={c ? t('Cliente :name', { name: c.name }) : t('Cliente')}>
        {!c ? (
          <div className="dr-body">
            <p className="muted">{failed ? t('No se pudo cargar la ficha.') : t('Cargando…')}</p>
            <button className="btn ghost" onClick={onClose}>{t('Cerrar')}</button>
          </div>
        ) : (
          <>
            <header className="dr-head">
              <div>
                {c.vip && <span className="vip-tag">VIP</span>}<ClubTag l={c.loyalty} />{c.blocked && <span className="blocked-tag">{t('Lista negra')}</span>}
                <h2>{c.name}</h2>
                <p className="muted">{[customerDocument(c), c.email, c.phone, c.country].filter(Boolean).join(' · ') || t('Sin datos de contacto')}</p>
              </div>
              <button className="btn ghost icon" aria-label={t('Cerrar')} onClick={onClose}>✕</button>
            </header>
            <div className="dr-body">
              {c.blocked && <p className="customer-alert"><b>{t('Lista negra')}</b>{c.blocked_reason ? `: ${c.blocked_reason}` : ''}{c.blocked_at ? ` · ${t('desde el :date', { date: new Date(c.blocked_at).toLocaleDateString() })}` : ''}</p>}
              <div className="kpis-mini">
                <div><b>{c.stays}</b><small>{t('Estancias')}</small></div>
                <div><b>{c.nights}</b><small>{t('Noches')}</small></div>
                <div><b>{eur(c.spent)}</b><small>{t('Gasto')}</small></div>
                <div><b>{c.stays ? eur(parseFloat(c.spent) / c.stays) : '—'}</b><small>{t('Por estancia')}</small></div>
              </div>

              {c.club && <ClubBox c={c} club={c.club} canEdit={can('reservations.manage')} onSaved={load} />}
              {editing ? <CustomerForm c={c} onDone={() => { setEditing(false); load() }} /> : (
                <dl className="kv">
                  <dt>{t('Preferencias')}</dt><dd className="note">{c.preferences || '—'}</dd>
                  <dt>{t('Notas internas')}</dt><dd className="note">{c.notes || '—'}</dd>
                  <dt>{t('Idioma')}</dt><dd>{c.locale === 'en' ? 'English' : c.locale === 'es' ? 'Español' : '—'}</dd>
                  <dt>{t('Cliente desde')}</dt><dd>{new Date(c.created_at).toLocaleDateString()}</dd>
                </dl>
              )}
              {!editing && can('reservations.manage') && <button className="btn ghost sm" onClick={() => setEditing(true)}>{t('Editar ficha')}</button>}

              <h3>{t('Estancias')}</h3>
              {c.reservations.length === 0 ? <p className="muted small">{t('Sin reservas en tus alojamientos.')}</p> : (
                <table className="data compact">
                  <tbody>
                    {c.reservations.map(r => (
                      <tr key={r.id} className="clickable" onClick={() => setReservation(r.id)}>
                        <td><b>{fmtDay(fromIso(r.arrival))}</b> → {fmtDay(fromIso(r.departure))}<br /><small className="muted">{r.code} · {r.property} · {r.unit}</small></td>
                        <td><span className="chip" style={{ background: CHANNELS[r.channel].color }}>{CHANNELS[r.channel].label}</span> <span className={`chip st-${r.status}`}>{STATUS_LABEL[r.status]}</span></td>
                        <td className="num">{eur(r.total)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}

              {can('reservations.manage') && <MergeBox c={c} onMerged={() => { load(); router.reload({ only: ['customers', 'pagination'] }) }} onOpen={onOpen} />}
            </div>
          </>
        )}
      </div>
      {reservation && <ReservationDialog id={reservation} onClose={() => { setReservation(null); load() }} />}
    </div>
  )
}

/** Club de fidelización en la ficha: nivel, lo que lleva, lo que le falta y nivel a mano. */
function ClubBox({ c, club, canEdit, onSaved }: { c: Detail; club: ClubInfo; canEdit: boolean; onSaved: () => void }) {
  const mode = !club.locked ? 'auto' : club.level ? 'level' : 'out'
  const set = (v: string) => {
    const data = v === 'auto' ? { mode: 'auto' } : v === 'out' ? { mode: 'out' } : { mode: 'level', level_id: v }
    router.put(`/customers/${c.id}/club`, data, { preserveScroll: true, preserveState: true, onSuccess: () => { onSaved(); router.reload({ only: ['customers'] }) } })
  }
  const m = club.next?.missing
  const missing = m ? [
    m.stays > 0 ? tn(m.stays, ':n estancia', ':n estancias') : null,
    m.nights > 0 ? tn(m.nights, ':n noche', ':n noches') : null,
    Number(m.spent) > 0 ? eur(m.spent) : null,
  ].filter(Boolean).join(club.next!.match === 'all' ? ' + ' : t(' o ')) : ''
  return (
    <div className="club-box">
      <div className="row gap wrap">
        {club.level ? <span className="club-badge" style={{ background: club.level.color }}>★ {club.level.name}</span> : <span className="tag">{club.locked ? t('Fuera del club') : t('Aún no es socio')}</span>}
        {club.level && club.since && <small className="muted">{t('desde el :date', { date: new Date(club.since).toLocaleDateString() })}</small>}
        {club.locked && <small className="muted">{t('(fijado a mano)')}</small>}
        {canEdit && (
          <select className="grow-0" value={mode === 'level' ? club.level!.id : mode} onChange={e => set(e.target.value)} aria-label={t('Nivel del club')} style={{ width: 'auto', marginLeft: 'auto' }}>
            <option value="auto">{t('Nivel automático')}</option>
            {club.levels.map(l => <option key={l.id} value={l.id}>{t('Fijar en :level', { level: l.name })}</option>)}
            <option value="out">{t('Sacar del club')}</option>
          </select>
        )}
      </div>
      <small className="muted">
        {club.period_months ? tn(club.period_months / 12, 'En el último año:', 'En los últimos :n años:') : t('Desde siempre:')}{' '}
        {tn(club.stats.stays, ':n estancia', ':n estancias')} · {tn(club.stats.nights, ':n noche', ':n noches')} · {eur(club.stats.spent)}
        {club.level && Number(club.level.discount_percent) > 0 ? ` · ${t('−:p % al reservar en la web', { p: +club.level.discount_percent })}` : ''}
      </small>
      {club.benefits && <small>{t('Ventajas:')} {club.benefits}</small>}
      {club.next && missing && !club.locked && <small>{t('Para :level le falta :missing.', { level: club.next.name, missing })}</small>}
    </div>
  )
}

function CustomerForm({ c, onDone }: { c: Detail; onDone: () => void }) {
  const f = useForm({
    name: c.name, email: c.email ?? '', phone: c.phone ?? '', locale: c.locale ?? '', country: c.country ?? '',
    preferences: c.preferences ?? '', notes: c.notes ?? '', vip: c.vip, blocked: c.blocked, blocked_reason: c.blocked_reason ?? '',
  })
  return (
    <form className="panel-form customer-form" onSubmit={e => { e.preventDefault(); f.put(`/customers/${c.id}`, { preserveScroll: true, preserveState: true, onSuccess: onDone }) }}>
      <label className="span2"><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} maxLength={160} />{f.errors.name && <span className="err">{f.errors.name}</span>}</label>
      <label>{t('Email')}<input type="email" value={f.data.email} onChange={e => f.setData('email', e.target.value)} />{f.errors.email && <span className="err">{f.errors.email}</span>}</label>
      <label>{t('Teléfono')}<input type="tel" value={f.data.phone} onChange={e => f.setData('phone', e.target.value)} /></label>
      <label>{t('Idioma')}
        <select value={f.data.locale} onChange={e => f.setData('locale', e.target.value)}>
          <option value="">—</option><option value="es">Español</option><option value="en">English</option>
        </select>
      </label>
      <label>{t('País (código ISO, p. ej. ES)')}<input value={f.data.country} onChange={e => f.setData('country', e.target.value.toUpperCase().slice(0, 2))} maxLength={2} />{f.errors.country && <span className="err">{f.errors.country}</span>}</label>
      <label className="span2">{t('Preferencias (las ve recepción al abrir sus reservas)')}<textarea rows={2} value={f.data.preferences} onChange={e => f.setData('preferences', e.target.value)} placeholder={t('Almohada firme, planta alta, alergias…')} /></label>
      <label className="span2">{t('Notas internas (el huésped no las ve)')}<textarea rows={2} value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></label>
      <div className="span2 checks">
        <label className="check"><input type="checkbox" checked={f.data.vip} onChange={e => f.setData('vip', e.target.checked)} /> {t('Cliente VIP')}</label>
        <label className="check"><input type="checkbox" checked={f.data.blocked} onChange={e => f.setData('blocked', e.target.checked)} /> {t('Lista negra (no podrá reservar en la web)')}</label>
      </div>
      {f.data.blocked && (
        <label className="span2"><Req>{t('Motivo')}</Req><input value={f.data.blocked_reason} onChange={e => f.setData('blocked_reason', e.target.value)} maxLength={200} />{f.errors.blocked_reason && <span className="err">{f.errors.blocked_reason}</span>}</label>
      )}
      <div className="row gap span2">
        <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}

/** Unir una ficha duplicada en esta: se busca la otra y sus reservas pasan aquí. */
function MergeBox({ c, onMerged, onOpen }: { c: Detail; onMerged: () => void; onOpen: (id: string) => void }) {
  const [open, setOpen] = useState(false)
  const [q, setQ] = useState('')
  const [found, setFound] = useState<(CustomerSummary & { stays: number })[]>([])
  useEffect(() => {
    if (q.trim().length < 2) { setFound([]); return }
    const timer = setTimeout(() => getJson<(CustomerSummary & { stays: number })[]>(`/customers/search?${new URLSearchParams({ q })}`).then(r => setFound(r.filter(x => x.id !== c.id))).catch(() => setFound([])), 200)
    return () => clearTimeout(timer)
  }, [q, c.id])
  if (!open) return <button className="link-btn small" onClick={() => setOpen(true)}>{t('¿Ficha duplicada? Unir otra ficha a esta')}</button>
  return (
    <div className="merge-box">
      <label>{t('Busca la ficha duplicada')}<input value={q} onChange={e => setQ(e.target.value)} placeholder={t('Nombre, email o teléfono')} autoFocus /></label>
      {found.map(x => (
        <div key={x.id} className="row between merge-row">
          <span><button type="button" className="link-btn inline" onClick={() => onOpen(x.id)}>{x.name}</button> <small className="muted">{[customerDocument(x), x.email, x.phone].filter(Boolean).join(' · ')} · {tn(x.stays, ':n estancia', ':n estancias')}</small></span>
          <button className="btn sm danger" onClick={() => confirmThen(t('¿Unir :other en :name? Sus reservas pasan a esta ficha y la otra desaparece.', { other: x.name, name: c.name }), { title: t('Unir fichas de cliente'), confirm: t('Unir'), danger: true },
            () => router.post(`/customers/${c.id}/merge`, { other_id: x.id }, { preserveScroll: true, preserveState: true, onSuccess: () => { setOpen(false); setQ(''); onMerged() } }))}>{t('Unir aquí')}</button>
        </div>
      ))}
    </div>
  )
}
