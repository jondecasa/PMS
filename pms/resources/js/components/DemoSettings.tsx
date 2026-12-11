import { router } from '@inertiajs/react'
import { useState } from 'react'
import { t } from '../i18n'
import { confirmDialog } from './confirm'

type Space = 'apartments' | 'hotel'

/**
 * Configuración → Demo (solo en las cuentas de demostración): rehace un espacio
 * demo con las fechas de hoy. Si es otro espacio, se abre su pantalla de acceso.
 */
export default function DemoSettings() {
  const [busy, setBusy] = useState<Space | null>(null)
  const spaces: { key: Space; title: string; text: string }[] = [
    { key: 'apartments', title: t('Demo apartamentos'), text: t('Grupo El Olivar: una casa rural y unos apartamentos, con dos sociedades fiscales.') },
    { key: 'hotel', title: t('Demo hotel'), text: t('Hotel Mirador: 6 plantas con 12 habitaciones cada una (de la 101 a la 612).') },
  ]

  const run = async (s: Space) => {
    const ok = await confirmDialog(
      t('Se borrarán todas las reservas, huéspedes, cargos, cobros y facturas de esa demostración y se crearán de nuevo con las fechas de hoy. La configuración (alojamientos, unidades, equipo) se mantiene. Si es otra cuenta, se abrirá su pantalla de acceso.'),
      { title: t('Regenerar la demostración'), confirm: t('Regenerar'), danger: true },
    )
    if (!ok) return
    router.post(`/settings/demo/${s}`, {}, { onStart: () => setBusy(s), onFinish: () => setBusy(null) })
  }

  return (
    <section className="settings">
      <p className="muted">{t('Regenera una demostración con las fechas de hoy: reservas alrededor de hoy, llegadas, salidas, facturas, caja y limpieza. Cada demostración es una cuenta con sus propios usuarios (contraseña: password).')}</p>
      <div className="demo-spaces">
        {spaces.map(s => (
          <article key={s.key} className="card">
            <h2>{s.title}</h2>
            <p className="muted small">{s.text}</p>
            <button className="btn primary" disabled={busy !== null} onClick={() => run(s.key)}>
              {busy === s.key ? t('Regenerando…') : t('↻ :demo con fechas de hoy', { demo: s.title })}
            </button>
          </article>
        ))}
      </div>
    </section>
  )
}
