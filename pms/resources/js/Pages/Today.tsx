import { router, usePage } from '@inertiajs/react'
import Layout, { useUi } from '../components/Layout'
import { useCan } from '../components/useCan'
import { CHANNELS, HK_LABEL, STATUS_LABEL, eur, fmtDay, fromIso, nightsOf, type Reservation, type Shared } from '../lib'
import { t } from '../i18n'

interface HkUnit { id: string; name: string; type: string; property: string; housekeeping_status: 'clean' | 'dirty' | 'inspect' }

interface Props {
  today: string
  stats: { units: number; occupied: number; arrivals_done: number; departures_done: number; ses_pending: number; balance_in_house: string }
  arrivals: Reservation[]
  departures: Reservation[]
  in_house: Reservation[]
  units: HkUnit[]
}

const NEXT_HK = { dirty: 'inspect', inspect: 'clean', clean: 'dirty' } as const

export default function TodayPage(props: Props) {
  const { user_properties: properties, selected_property } = usePage<Shared>().props
  const scope = selected_property
    ? properties.find(p => p.id === selected_property)?.name
    : properties.length > 1 ? t('Todos los alojamientos (:length)', { length: properties.length }) : properties[0]?.name
  return (
    <Layout title={t('Hoy')} actions={<p className="muted">{fmtDay(fromIso(props.today))} · {scope}</p>}>
      <Today {...props} joint={!selected_property && properties.length > 1} />
    </Layout>
  )
}

function Today({ stats, arrivals, departures, in_house, units, joint }: Props & { joint: boolean }) {
  const ui = useUi()
  const can = useCan()
  const balance = (r: Reservation) => parseFloat(r.total) + parseFloat(r.extras ?? '0') - parseFloat(r.paid)
  const kpis = [
    { label: t('Ocupación esta noche'), value: `${stats.units ? Math.round((stats.occupied / stats.units) * 100) : 0} %`, sub: t(':occupied de :units unidades', { occupied: stats.occupied, units: stats.units }) },
    { label: t('Llegadas pendientes'), value: `${arrivals.length}`, sub: t(':n ya en casa', { n: stats.arrivals_done }) },
    { label: t('Salidas pendientes'), value: `${departures.length}`, sub: t(':n hechas', { n: stats.departures_done }) },
    { label: t('Partes SES pendientes'), value: `${stats.ses_pending}`, sub: stats.ses_pending ? t('Plazo de 24 h') : t('Todo enviado'), warn: stats.ses_pending > 0 },
    { label: t('Pendiente de cobro'), value: eur(stats.balance_in_house), sub: t('Huéspedes en casa') },
  ]

  const List = ({ title, items, empty, action, onAction }: {
    title: string; items: Reservation[]; empty: string; action?: string; onAction?: (r: Reservation) => void
  }) => (
    <div className="list">
      <h2>{title} <span className="count">{items.length}</span></h2>
      {items.length === 0 && <p className="muted empty">{empty}</p>}
      <ul>
        {items.map(r => (
          <li key={r.id}>
            <button className="li-main" onClick={() => ui.openReservation(r.id)}>
              <i style={{ background: CHANNELS[r.channel].color }} aria-hidden />
              <span>
                <b>{r.holder_name}</b>
                <small>
                  {joint && r.property && <span className="prop-tag">{r.property.name}</span>}
                  {r.unit?.name} · {t(':nights n · :n pax', { nights: nightsOf(r), n: r.adults + r.children })}
                  {r.status === 'confirmed' && r.online_checkin_at ? (r.eta ? t(' · pre-check-in hecho, llega :eta', { eta: r.eta }) : t(' · pre-check-in hecho')) : ''}
                  {r.status !== 'confirmed' ? ` · ${STATUS_LABEL[r.status]}` : ''}
                  {balance(r) > 0 ? t(' · debe :p0', { p0: eur(balance(r)) }) : ''}
                </small>
              </span>
            </button>
            {action && onAction && <button className="btn sm primary" onClick={() => onAction(r)}>{action}</button>}
          </li>
        ))}
      </ul>
    </div>
  )

  // Limpieza agrupada por alojamiento (en la vista de uno solo, un único grupo).
  const groups = units.reduce<Record<string, HkUnit[]>>((acc, u) => ((acc[u.property] ??= []).push(u), acc), {})

  return (
    <section className="today">
      <div className="kpis">
        {kpis.map(k => (
          <div key={k.label} className={`kpi ${k.warn ? 'warn' : ''}`}>
            <small>{k.label}</small>
            <b>{k.value}</b>
            <span>{k.sub}</span>
          </div>
        ))}
      </div>

      <div className="cols">
        <List title={t('Llegadas de hoy')} empty={t('No quedan llegadas pendientes')} items={arrivals} action={can('reservations.manage') ? t('Check-in') : undefined} onAction={r => ui.startCheckin(r.id)} />
        <List title={t('Salidas de hoy')} empty={t('No quedan salidas pendientes')} items={departures} action={t('Ver ficha')} onAction={r => ui.openReservation(r.id)} />
        <List title={t('En casa')} empty={t('Nadie alojado')} items={in_house} />
      </div>

      <div className="hk">
        <h2>{t('Limpieza')}</h2>
        {Object.entries(groups).map(([property, list]) => (
          <div key={property} className="hk-group">
            {joint && <h3>{property}</h3>}
            <div className="hk-grid">
              {list.map(u => (
                <button
                  key={u.id}
                  className={`hk-tile ${u.housekeeping_status}`}
                  title={t('Pulsa para cambiar el estado')}
                  disabled={!can('housekeeping')}
                  onClick={() => router.patch(`/units/${u.id}/housekeeping`, { status: NEXT_HK[u.housekeeping_status] }, { preserveScroll: true, preserveState: true })}
                >
                  <b>{u.name}</b>
                  <small>{HK_LABEL[u.housekeeping_status]} · {u.type}</small>
                </button>
              ))}
            </div>
          </div>
        ))}
        <p className="muted small">{t('Pulsa una unidad para pasarla a «por revisar» o «limpia». Tras un check-out pasa sola a «por limpiar».')}</p>
      </div>
    </section>
  )
}
