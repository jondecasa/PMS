import { Link, router, usePage } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import { HK_LABEL, fmtDay, fromIso, type Shared } from '../lib'
import { lazy, t } from '../i18n'

type State = 'occupied' | 'reserved' | 'blocked' | 'free'
interface Done { user: string | null; at: string }
interface Row {
  id: string; name: string; type: string; property: string
  state: State; housekeeping_status: 'clean' | 'dirty' | 'inspect'; maintenance_reason: string | null
  pax: number | null
  arrival: { pax: number; eta: string | null } | null
  departure: { pax: number } | null
  idle_days: number; faucets_due: boolean
  planned_time: string | null; note: string | null
  tasks: Record<string, Done>
}

const STATE = lazy({ occupied: 'Ocupada', reserved: 'Reservada', blocked: 'Bloqueada', free: 'Libre' } as const)
const hhmm = (iso: string) => iso.slice(11, 16)

/**
 * Parte diario de gobernanta: una fila por unidad con su situación,
 * personas, entradas y salidas, hora prevista, tareas (quién y cuándo se
 * hizo cada una) y observaciones. Se imprime tal cual.
 */
export default function HousekeepingReport({ today, date, rows, tasks }: { today: string; date: string; rows: Row[]; tasks: Record<string, string> }) {
  const { user_properties, selected_property } = usePage<Shared>().props
  const joint = !selected_property && user_properties.length > 1
  const future = date > today
  const go = (fecha: string) => router.get('/housekeeping/report', fecha !== today ? { date: fecha } : {}, { preserveScroll: true })
  const groups = rows.reduce<Record<string, Row[]>>((acc, r) => ((acc[r.property] ??= []).push(r), acc), {})
  const count = (f: (r: Row) => boolean) => rows.filter(f).length
  const summary = [
    [t('Ocupadas'), count(r => r.state === 'occupied')],
    [t('Entradas'), count(r => !!r.arrival)],
    [t('Salidas'), count(r => !!r.departure)],
    [t('Bloqueadas'), count(r => r.state === 'blocked')],
    [t('Por limpiar'), count(r => r.housekeeping_status === 'dirty')],
    [t('Grifos pendientes'), count(r => r.faucets_due && !r.tasks.faucets)],
  ] as const

  return (
    <Layout
      title={t('Parte de gobernanta')}
      actions={
        <div className="row gap no-print hk-report-actions">
          <Link href="/housekeeping" className="btn ghost">{t('Tablero')}</Link>
          <button className="btn ghost small" onClick={() => go(shift(date, -1))} aria-label={t('Día anterior')}>‹</button>
          <input type="date" value={date} onChange={e => e.target.value && go(e.target.value)} aria-label={t('Día del parte')} />
          <button className="btn ghost small" onClick={() => go(shift(date, 1))} aria-label={t('Día siguiente')}>›</button>
          {date !== today && <button className="btn ghost small" onClick={() => go(today)}>{t('Hoy')}</button>}
          <button className="btn primary" onClick={() => window.print()}>{t('Imprimir')}</button>
        </div>
      }
    >
      <div className="hk-report">
        <header className="hk-report-head">
          <h2>{t('Parte de gobernanta')} · {fmtDay(fromIso(date))}{date === today ? ` (${t('hoy')})` : ''}</h2>
          <p className="hk-summary">{summary.map(([label, n]) => <span key={label}><b>{n}</b> {label}</span>)}</p>
          {future && <p className="muted small no-print">{t('Día futuro: se pueden preparar la hora prevista y las observaciones; las tareas se marcan el mismo día.')}</p>}
        </header>

        {Object.entries(groups).map(([property, list]) => (
          <section key={property} className="hk-report-group">
            {joint && <h3>{property}</h3>}
            <div className="table-scroll"><table className="data hk-sheet">
              <thead>
                <tr>
                  <th>{t('Hab.')}</th>
                  <th>{t('Situación')}</th>
                  <th className="num">{t('Pax')}</th>
                  <th>{t('Entrada')}</th>
                  <th>{t('Salida')}</th>
                  <th>{t('Hora prevista')}</th>
                  {Object.entries(tasks).map(([k, label]) => <th key={k} className="task">{label}</th>)}
                  <th>{t('Observaciones')}</th>
                </tr>
              </thead>
              <tbody>
                {list.map(r => <ReportRow key={`${r.id}-${date}`} r={r} date={date} tasks={tasks} future={future} />)}
              </tbody>
            </table></div>
          </section>
        ))}
        <p className="muted small no-print">{t('Marca cada tarea al hacerla: queda apuntado quién y a qué hora. «Grifos» sale en rojo cuando la unidad lleva los días configurados sin alquilarse (Configuración → editar alojamiento).')}</p>
      </div>
    </Layout>
  )
}

function ReportRow({ r, date, tasks, future }: { r: Row; date: string; tasks: Record<string, string>; future: boolean }) {
  const [time, setTime] = useState(r.planned_time ?? '')
  const [note, setNote] = useState(r.note ?? '')
  const save = (planned_time: string, text: string) => {
    if (planned_time === (r.planned_time ?? '') && text === (r.note ?? '')) return
    router.put(`/housekeeping/report/${r.id}/note`, { date, planned_time: planned_time || null, note: text || null }, { preserveScroll: true, preserveState: true })
  }
  const toggle = (task: string, done: boolean) =>
    router.put(`/housekeeping/report/${r.id}/task`, { date, task, done }, { preserveScroll: true, preserveState: true })

  return (
    <tr className={`st-${r.state}`}>
      <td><b>{r.name}</b><small className="muted block">{r.type}</small></td>
      <td>
        <span className={`hk-state ${r.state}`}>{STATE[r.state]}</span>
        <small className={`block hk-clean ${r.housekeeping_status}`}>{HK_LABEL[r.housekeeping_status]}</small>
        {r.maintenance_reason && <small className="muted block">{r.maintenance_reason}</small>}
      </td>
      <td className="num">{r.pax ?? '—'}</td>
      <td>{r.arrival ? <>{t(':n pax', { n: r.arrival.pax })}{r.arrival.eta && <small className="block">{r.arrival.eta}</small>}</> : '—'}</td>
      <td>{r.departure ? t(':n pax', { n: r.departure.pax }) : '—'}</td>
      <td>
        <input type="time" className="hk-time" value={time} onChange={e => setTime(e.target.value)} onBlur={() => save(time, note)} aria-label={t('Hora prevista de :name', { name: r.name })} />
      </td>
      {Object.entries(tasks).map(([k, label]) => {
        const done = r.tasks[k]
        const due = k === 'faucets' && r.faucets_due && !done
        return (
          <td key={k} className={`task ${due ? 'due' : ''}`}>
            <label className="hk-check" title={done ? t('Hecho por :user a las :time', { user: done.user ?? t('usuario borrado'), time: hhmm(done.at) }) : label}>
              <input type="checkbox" checked={!!done} disabled={future} onChange={e => toggle(k, e.target.checked)} aria-label={t(':task en :name', { task: label, name: r.name })} />
              {done && <small>{done.user ?? t('usuario borrado')} · {hhmm(done.at)}</small>}
              {due && <small className="due-text">{t('Pendiente · :n días', { n: r.idle_days })}</small>}
            </label>
          </td>
        )
      })}
      <td>
        <input className="hk-note" value={note} maxLength={500} onChange={e => setNote(e.target.value)} onBlur={() => save(time, note)} aria-label={t('Observaciones de :name', { name: r.name })} />
        <span className="print-only">{note}</span>
      </td>
    </tr>
  )
}

function shift(iso: string, days: number) {
  const d = new Date(`${iso}T12:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}
