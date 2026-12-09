import { Link, router } from '@inertiajs/react'
import { useState } from 'react'
import Layout, { useUi } from '../components/Layout'
import { CHANNELS, STATUS_LABEL, type Channel, type Status } from '../lib'
import { intlLocale, t } from '../i18n'

interface Row {
  id: number; at: string; user: string | null; event: string; type: string; what: string
  subject: string | null; subject_type: string | null; subject_id: string | null
  changes: Record<string, [unknown, unknown]> | null; context: Record<string, unknown> | null
  ip: string | null; device: string | null
}
interface Filters { user?: number; category?: string; from?: string; to?: string; q?: string }
interface Props {
  filters: Filters; rows: Row[]; next: string | null; prev: string | null
  users: { id: number; name: string }[]; categories: Record<string, string>
  fields: Record<string, string>; names: Record<string, Record<string, string>>
}

const when = (iso: string) => new Date(iso).toLocaleString(intlLocale(), { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' })

/** Registro de actividad: quién hizo qué y cuándo (accesos, reservas, cobros, facturas, equipo y configuración). */
export default function Activity({ filters, rows, next, prev, users, categories, fields, names }: Props) {
  const ui = useUi()
  const [f, setF] = useState<Filters>(filters)
  const go = (over: Filters = {}) => router.get('/configuracion/actividad', { ...f, ...over } as Record<string, string>, { preserveScroll: true, replace: true })

  const fmt = (field: string, v: unknown): string => {
    if (v === null || v === undefined || v === '') return '—'
    if (v === '***') return t('(oculto)')
    if (v === '…') return t('(cambiado)')
    if (typeof v === 'boolean') return v ? t('Sí') : t('No')
    if (field === 'status') return STATUS_LABEL[v as Status] ?? String(v)
    if (field === 'channel') return CHANNELS[v as Channel]?.label ?? String(v)
    if (names[field]?.[String(v)]) return names[field][String(v)]
    return String(v)
  }
  const extra = (r: Row) => {
    const c = r.context
    if (!c) return null
    if (r.event === 'auth.login_failed' && c.email) return t('con :email', { email: String(c.email) })
    if (r.event === 'auth.recovery_code_used') return t('le quedan :n', { n: String(c.left) })
    return Object.entries(c).filter(([k]) => k !== 'api' && k !== 'device').map(([k, v]) => `${fields[k] ?? k}: ${fmt(k, v)}`).join(' · ') || null
  }

  return (
    <Layout title={t('Registro de actividad')} actions={<Link className="btn ghost" href="/configuracion?tab=equipo">{t('Equipo')}</Link>}>
      <section className="settings wide">
        <p className="muted">{t('Quién hizo qué y cuándo: entradas y salidas, reservas, cobros, facturas, caja, clientes, equipo y configuración. Se guarda un año.')}</p>
        <form className="row gap wrap report-range" onSubmit={e => { e.preventDefault(); go() }}>
          <label>{t('Usuario')}
            <select value={f.user ?? ''} onChange={e => setF({ ...f, user: e.target.value ? Number(e.target.value) : undefined })}>
              <option value="">{t('Todos')}</option>
              {users.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
            </select>
          </label>
          <label>{t('Qué')}
            <select value={f.category ?? ''} onChange={e => setF({ ...f, category: e.target.value || undefined })}>
              <option value="">{t('Todo')}</option>
              {Object.entries(categories).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </select>
          </label>
          <label>{t('Desde')}<input type="date" value={f.from ?? ''} onChange={e => setF({ ...f, from: e.target.value || undefined })} /></label>
          <label>{t('Hasta')}<input type="date" value={f.to ?? ''} onChange={e => setF({ ...f, to: e.target.value || undefined })} /></label>
          <label>{t('Buscar')}<input value={f.q ?? ''} placeholder={t('Reserva, factura, persona…')} onChange={e => setF({ ...f, q: e.target.value || undefined })} /></label>
          <button className="btn primary sm">{t('Ver')}</button>
          {Object.keys(filters).length > 0 && <button type="button" className="btn ghost sm" onClick={() => { setF({}); router.get('/configuracion/actividad') }}>{t('Quitar filtros')}</button>}
        </form>

        {rows.length === 0 ? <p className="muted">{t('No hay actividad con estos filtros.')}</p> : (
          <div className="table-scroll">
            <table className="data activity">
              <thead><tr><th>{t('Cuándo')}</th><th>{t('Quién')}</th><th>{t('Qué')}</th><th>{t('Detalle')}</th><th>{t('Desde')}</th></tr></thead>
              <tbody>
                {rows.map(r => (
                  <tr key={r.id} className={r.event.endsWith('_failed') ? 'dim-row' : ''}>
                    <td className="nowrap">{when(r.at)}</td>
                    <td>{r.user ?? <span className="muted">{r.event.startsWith('auth.') ? '—' : t('Huésped o sistema')}</span>}</td>
                    <td>
                      {r.what}
                      {r.subject && <><br />{r.subject_type === 'reservation' && r.subject_id
                        ? <a href="#" onClick={e => { e.preventDefault(); ui.openReservation(r.subject_id!) }}><b>{r.subject}</b></a>
                        : r.subject_type === 'invoice' && r.subject_id ? <a href={`/facturas/${r.subject_id}`}><b>{r.subject}</b></a>
                          : <b>{r.subject}</b>}</>}
                    </td>
                    <td>
                      {r.changes && (
                        <div className="changes">
                          {Object.entries(r.changes).map(([k, [a, b]]) => (
                            <span key={k}>{fields[k] ?? k}: <s>{fmt(k, a)}</s> → {fmt(k, b)}</span>
                          ))}
                        </div>
                      )}
                      {extra(r) && <small className="muted">{extra(r)}</small>}
                    </td>
                    <td className="nowrap"><small className="muted">{r.ip}{r.device ? <><br />{r.device}</> : null}</small></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <div className="row gap">
          {prev && <Link className="btn ghost sm" href={prev} preserveScroll>{t('← Más recientes')}</Link>}
          {next && <Link className="btn ghost sm" href={next} preserveScroll>{t('Más antiguas →')}</Link>}
        </div>
      </section>
    </Layout>
  )
}
