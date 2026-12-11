import { Link, router, usePage } from '@inertiajs/react'
import Layout from '../components/Layout'
import { HK_LABEL, fmtDay, fromIso, type Shared } from '../lib'
import { t } from '../i18n'

type HK = 'clean' | 'dirty' | 'inspect'
interface Change { at: string; user: string | null; source: 'manual' | 'checkout' | 'auto' }
interface U {
  id: string; name: string; type: string; property: string
  housekeeping_status: HK
  departure_today: boolean; arrival_today: boolean; occupied: boolean
  last_change: Change | null
}
interface LogRow { id: string; at: string; unit: string | null; from: HK; to: HK; source: 'manual' | 'checkout' | 'auto'; user: string | null }

const NEXT = { dirty: 'inspect', inspect: 'clean', clean: 'dirty' } as const
const ORDER = { dirty: 0, inspect: 1, clean: 2 }

/** Hora local del alojamiento tal y como la manda el servidor (ISO con su desfase). */
const hhmm = (iso: string) => iso.slice(11, 16)
const who = (c: { user: string | null; source: string }) => c.source === 'auto' ? t('revisión nocturna') : c.source === 'checkout' ? (c.user ? t('salida (:user)', { user: c.user }) : t('salida')) : (c.user ?? t('usuario borrado'))

function when(iso: string, today: string) {
  const d = iso.slice(0, 10)
  return d === today ? t('hoy :time', { time: hhmm(iso) }) : `${fmtDay(fromIso(d))} ${hhmm(iso)}`
}

/**
 * Tablero de limpieza. Prioriza lo que hay que preparar hoy (salidas y
 * llegadas). No muestra nombres ni datos de huéspedes. Cada cambio queda
 * registrado: quién, día y hora.
 */
export default function Housekeeping({ today, day, units, log }: { today: string; day: string; units: U[]; log: LogRow[] }) {
  const { user_properties, selected_property } = usePage<Shared>().props
  const joint = !selected_property && user_properties.length > 1
  const pending = units.filter(u => u.housekeeping_status !== 'clean')
  const priority = (u: U) => (u.arrival_today && u.housekeeping_status !== 'clean' ? 0 : 1) * 10 + ORDER[u.housekeeping_status]
  const groups = [...units].sort((a, b) => priority(a) - priority(b))
    .reduce<Record<string, U[]>>((acc, u) => ((acc[u.property] ??= []).push(u), acc), {})
  const goDay = (fecha: string) => router.get('/housekeeping', fecha && fecha !== today ? { date: fecha } : {}, { preserveScroll: true, preserveState: true, only: ['log', 'day'] })

  return (
    <Layout title={t('Limpieza')} actions={<div className="row gap"><p className="muted">{fmtDay(fromIso(today))} · {pending.length} {t('por preparar')}</p><Link href="/housekeeping/report" className="btn primary">{t('Parte del día')}</Link></div>}>
      <section className="hk board">
        {Object.entries(groups).map(([property, list]) => (
          <div key={property} className="hk-group">
            {joint && <h3>{property}</h3>}
            <div className="hk-grid big">
              {list.map(u => (
                <button
                  key={u.id}
                  className={`hk-tile ${u.housekeeping_status}`}
                  onClick={() => router.patch(`/units/${u.id}/housekeeping`, { status: NEXT[u.housekeeping_status] }, { preserveScroll: true, preserveState: true })}
                  aria-label={t(':name: :status. Pulsa para pasar a :next', { name: u.name, status: HK_LABEL[u.housekeeping_status], next: HK_LABEL[NEXT[u.housekeeping_status]] })}
                >
                  <b>{u.name}</b>
                  <small>{HK_LABEL[u.housekeeping_status]} · {u.type}</small>
                  {u.last_change && <small className="hk-who">{who(u.last_change)} · {when(u.last_change.at, today)}</small>}
                  <span className="hk-flags">
                    {u.departure_today && <i className="flag out">{t('Sale hoy')}</i>}
                    {u.arrival_today && <i className="flag in">{t('Llega hoy')}</i>}
                    {u.occupied && !u.departure_today && <i className="flag occ">{t('Ocupada')}</i>}
                  </span>
                </button>
              ))}
            </div>
          </div>
        ))}
        <p className="muted small">{t('Pulsa una unidad para cambiarla: por limpiar → por revisar → limpia. Primero, las que reciben huéspedes hoy.')}</p>
      </section>

      <section className="card hk-log">
        <div className="hk-log-head">
          <h2>{t('Registro de limpieza')}</h2>
          <span className="spacer" />
          <button className="btn ghost small" onClick={() => goDay(shift(day, -1))} aria-label={t('Día anterior')}>‹</button>
          <input type="date" value={day} max={today} onChange={e => e.target.value && goDay(e.target.value)} aria-label={t('Día del registro')} />
          <button className="btn ghost small" onClick={() => goDay(shift(day, 1))} disabled={day >= today} aria-label={t('Día siguiente')}>›</button>
          {day !== today && <button className="btn ghost small" onClick={() => goDay(today)}>{t('Hoy')}</button>}
        </div>
        {log.length === 0 ? (
          <p className="muted">{day === today ? t('Sin cambios de limpieza hoy.') : t('Sin cambios de limpieza el :day.', { day: fmtDay(fromIso(day)) })}</p>
        ) : (
          <table className="data">
            <thead><tr><th>{t('Hora')}</th><th>{t('Unidad')}</th><th>{t('Cambio')}</th><th>{t('Quién')}</th></tr></thead>
            <tbody>
              {log.map(l => (
                <tr key={l.id}>
                  <td>{hhmm(l.at)}</td>
                  <td><b>{l.unit ?? '—'}</b></td>
                  <td><i className={`dot ${l.from}`} /> {HK_LABEL[l.from]} → <i className={`dot ${l.to}`} /> {HK_LABEL[l.to]}</td>
                  <td>{l.source === 'auto' ? t('Revisión nocturna (4:00)') : l.source === 'checkout' ? <>{t('Salida del huésped')}{l.user && <span className="muted"> · {l.user}</span>}</> : (l.user ?? <span className="muted">{t('usuario borrado')}</span>)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </Layout>
  )
}

function shift(iso: string, days: number) {
  const d = new Date(`${iso}T12:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}
