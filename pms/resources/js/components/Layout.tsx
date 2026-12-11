import { Head, Link, router, usePage } from '@inertiajs/react'
import { createContext, useContext, useEffect, useRef, useState, type ReactNode } from 'react'
import type { Permission, PropertyRef, Shared, Unit, UnitType } from '../lib'
import { fmtDay, fromIso } from '../lib'
import ReservationDialog from './ReservationDialog'
import NewReservation, { type Prefill } from './NewReservation'
import CheckinWizard from './CheckinWizard'
import { LOCALES, getLocale, lazy, t } from '../i18n'
import { BRAND, Logo } from '../brand'
import { confirmDialog } from './confirm'

interface Ui {
  openReservation: (id: string) => void
  startCheckin: (id: string) => void
  newReservation: (p: Prefill, units: Unit[], types: UnitType[], properties: PropertyRef[]) => void
}
const UiCtx = createContext<Ui | null>(null)
export const useUi = () => useContext(UiCtx)!

// Cada entrada se muestra solo si el rol tiene el permiso (el servidor lo vuelve a comprobar).
// Con varios permisos basta uno; `alt` es el destino para quien solo tiene el segundo.
const NAV: { href: string; label: string; hint: string; match: string; perm: Permission | Permission[]; alt?: string }[] = lazy([
  { href: '/today', label: 'Hoy', hint: 'Llegadas, salidas y limpieza', match: '/today', perm: 'frontdesk.view' },
  { href: '/planning', label: 'Planning', hint: 'Calendario de ocupación', match: '/planning', perm: 'frontdesk.view' },
  { href: '/groups', label: 'Grupos', hint: 'Varias habitaciones, un pagador', match: '/groups', perm: 'frontdesk.view' },
  { href: '/messages', label: 'Mensajes', hint: 'WhatsApp, Airbnb, Booking y email', match: '/messages', perm: 'frontdesk.view' },
  { href: '/customers', label: 'Clientes', hint: 'Fichas, historial y lista negra', match: '/customers', perm: 'frontdesk.view' },
  { href: '/cash', label: 'Caja', hint: 'Apertura, cierre y descuadre', match: '/cash', perm: 'folio.manage' },
  { href: '/housekeeping', label: 'Limpieza', hint: 'Estado de las unidades', match: '/housekeeping', perm: 'housekeeping' },
  { href: '/invoices', label: 'Facturas', hint: 'Verifactu y TicketBAI', match: '/invoices', perm: 'invoices.view' },
  { href: '/reports', label: 'Informes', hint: 'Ocupación, ingresos y caja', match: '/reports', perm: 'reports.view' },
  // Los precios están dentro de Configuración: recepción (sin acceso al resto) entra directamente a ellos.
  { href: '/settings', label: 'Configuración', hint: 'Precios, alojamientos y equipo', match: '/settings', perm: ['settings', 'rates.manage'], alt: '/settings/prices' },
])

interface Toast { id: number; text: string; tone: 'ok' | 'error'; undo?: Shared['flash']['undo'] }

export default function Layout({ title, actions, children }: { title: string; actions?: ReactNode; children: ReactNode }) {
  const page = usePage<Shared>()
  const { tenant, auth, flash } = page.props
  const [drawer, setDrawer] = useState<string | null>(null)
  const [checkin, setCheckin] = useState<string | null>(null)
  const [creating, setCreating] = useState<{ prefill: Prefill; units: Unit[]; types: UnitType[]; properties: PropertyRef[] } | null>(null)
  const [toasts, setToasts] = useState<Toast[]>([])
  const [regenerating, setRegenerating] = useState(false)
  const seq = useRef(0)

  // Avisos del servidor (flash) -> toasts.
  useEffect(() => {
    const push = (t: Omit<Toast, 'id'>) => {
      const id = ++seq.current
      setToasts(ts => [...ts.slice(-2), { ...t, id }])
      setTimeout(() => setToasts(ts => ts.filter(x => x.id !== id)), t.undo ? 7000 : 4000)
    }
    if (flash.success) push({ text: flash.success, tone: 'ok', undo: flash.undo })
    if (flash.error) push({ text: flash.error, tone: 'error' })
    if (flash.opened) { setCreating(null); setDrawer(flash.opened) }
  }, [flash])

  // Enlaces de los avisos por email: «…?reservation=<id>» abre esa reserva (y «?reserva=», el de los emails antiguos).
  useEffect(() => {
    const id = new URLSearchParams(window.location.search).get('reservation') ?? new URLSearchParams(window.location.search).get('reserva')
    if (id && /^[0-9a-f-]{36}$/i.test(id)) setDrawer(id)
  }, [])

  const ui: Ui = {
    openReservation: id => setDrawer(id),
    startCheckin: id => { setDrawer(null); setCheckin(id) },
    newReservation: (prefill, units, types, properties) => setCreating({ prefill, units, types, properties }),
  }

  const undo = (t: Toast) => {
    if (!t.undo) return
    const { id, ...data } = t.undo
    router.patch(`/reservations/${id}/move`, { ...data, undo: true }, { preserveScroll: true, preserveState: true })
    setToasts(ts => ts.filter(x => x.id !== t.id))
  }

  return (
    <UiCtx.Provider value={ui}>
      <Head title={title} />
      <div className="shell">
        <aside className="side">
          <div className="brand">
            <Logo />
            <div>
              <strong>{BRAND}</strong>
              <small>{tenant?.name}</small>
            </div>
          </div>
          {page.props.user_properties.length > 1 && (
            <label className="prop-select">
              <span>{t('Alojamiento')}</span>
              <select
                value={page.props.selected_property ?? 'all'}
                onChange={e => router.post('/property', { property: e.target.value }, { preserveScroll: true })}
              >
                <option value="all">{t('Todos (:n)', { n: page.props.user_properties.length })}</option>
                {page.props.user_properties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select>
            </label>
          )}
          {page.props.user_properties.length === 1 && <p className="prop-single">{page.props.user_properties[0].name}</p>}
          <nav>
            {NAV.filter(n => [n.perm].flat().some(p => auth.permissions.includes(p))).map(n => {
              const on = page.url.startsWith(n.match)
              const href = n.alt && !auth.permissions.includes([n.perm].flat()[0]) ? n.alt : n.href
              return (
                <Link key={n.href} href={href} className={on ? 'on' : ''} aria-current={on ? 'page' : undefined}>
                  <span>{n.label}{n.href === '/messages' && page.props.messages_unread > 0 && <b className="nav-badge" aria-label={t(':n sin leer', { n: page.props.messages_unread })}>{page.props.messages_unread}</b>}</span>
                  <small>{n.hint}</small>
                </Link>
              )
            })}
            {auth.is_platform && (
              <Link href="/platform" className={page.url.startsWith('/platform') ? 'on' : ''} aria-current={page.url.startsWith('/platform') ? 'page' : undefined}>
                <span>{t('Plataforma')}</span>
                <small>{t('Clientes, cobros y tarifas')}</small>
              </Link>
            )}
          </nav>
          <div className="side-foot">
            {(page.props.demo || page.props.demo_users?.length > 1) && (
              <div className="demo-box">
                <b>{t('Cuenta de demostración')}</b>
                {page.props.demo && (
                  <button className="btn sm ghost" disabled={regenerating} onClick={async () => {
                    if (!(await confirmDialog(t('Se borrarán todas las reservas, huéspedes, cargos, cobros y facturas de esta cuenta y se crearán de nuevo con las fechas de hoy. La configuración (alojamientos, unidades, equipo) se mantiene. ¿Regenerar?'), { title: t('Regenerar la demostración'), confirm: t('Regenerar'), danger: true }))) return
                    router.post('/settings/demo/regenerate', {}, { onStart: () => setRegenerating(true), onFinish: () => setRegenerating(false) })
                  }}>{regenerating ? t('Regenerando…') : t('↻ Regenerar con fechas de hoy')}</button>
                )}
                {page.props.demo_users?.length > 1 && (
                  <label className="demo-user">{t('Ver la aplicación como')}
                    <select value={auth.user?.id ?? ''} onChange={e => router.post('/demo/user', { user_id: +e.target.value })}>
                      {page.props.demo_users.map(u => <option key={u.id} value={u.id}>{u.name} · {u.role}</option>)}
                    </select>
                  </label>
                )}
              </div>
            )}
            <Link href="/profile" className={`profile-link ${page.url.startsWith('/profile') ? 'on' : ''}`}>
              <b>{auth.user?.name}</b>
              <small>{t('Mi perfil')} · {LOCALES[getLocale()]}</small>
            </Link>
            <button className="btn sm ghost" onClick={() => router.post('/logout')}>{t('Cerrar sesión')}</button>
          </div>
        </aside>

        <main className="main">
          {page.props.billing_alert && (() => {
            const b = page.props.billing_alert
            const date = fmtDay(fromIso(b.blocks_at))
            return (
              <p className="banner danger-banner billing-banner" role="alert">
                <b>{b.blocked ? t('Reservas bloqueadas por impago.') : t('No hemos podido cobrar la suscripción.')}</b>{' '}
                {b.blocked
                  ? t('No se pueden crear reservas nuevas ni mover las existentes, y la venta en Booking, Airbnb y demás canales está cerrada hasta que se pague. Las llegadas, salidas, cobros y facturas siguen funcionando.')
                  : t('Si no se paga antes del :date, se bloquearán las reservas nuevas y los cambios de las existentes, y se cerrará la venta en los canales.', { date })}{' '}
                {b.can_fix
                  ? <Link href="/settings?tab=subscription">{t('Revisa el método de pago')}</Link>
                  : t('Avisa al propietario de la cuenta.')}
              </p>
            )
          })()}
          <header className="top">
            <h1>{title}</h1>
            {actions}
          </header>
          {children}
        </main>
      </div>

      {drawer && <ReservationDialog id={drawer} onClose={() => setDrawer(null)} />}
      {creating && <NewReservation {...creating} onClose={() => setCreating(null)} />}
      {checkin && <CheckinWizard id={checkin} onClose={() => setCheckin(null)} />}

      <div className="toasts" role="status" aria-live="polite">
        {toasts.map(ty => (
          <div key={ty.id} className={`toast ${ty.tone}`}>
            <span>{ty.text}</span>
            {ty.undo && <button onClick={() => undo(ty)}>{t('Deshacer')}</button>}
          </div>
        ))}
      </div>
    </UiCtx.Provider>
  )
}
