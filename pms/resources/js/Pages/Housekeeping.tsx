import { router, usePage } from '@inertiajs/react'
import Layout from '../components/Layout'
import { HK_LABEL, fmtDay, fromIso, type Shared } from '../lib'

interface U {
  id: string; name: string; type: string; property: string
  housekeeping_status: 'clean' | 'dirty' | 'inspect'
  departure_today: boolean; arrival_today: boolean; occupied: boolean
}

const NEXT = { dirty: 'inspect', inspect: 'clean', clean: 'dirty' } as const
const ORDER = { dirty: 0, inspect: 1, clean: 2 }

/**
 * Tablero de limpieza. Prioriza lo que hay que preparar hoy (salidas y
 * llegadas). No muestra nombres ni datos de huéspedes.
 */
export default function Housekeeping({ today, units }: { today: string; units: U[] }) {
  const { user_properties, selected_property } = usePage<Shared>().props
  const joint = !selected_property && user_properties.length > 1
  const pending = units.filter(u => u.housekeeping_status !== 'clean')
  const priority = (u: U) => (u.arrival_today && u.housekeeping_status !== 'clean' ? 0 : 1) * 10 + ORDER[u.housekeeping_status]
  const groups = [...units].sort((a, b) => priority(a) - priority(b))
    .reduce<Record<string, U[]>>((acc, u) => ((acc[u.property] ??= []).push(u), acc), {})

  return (
    <Layout title="Limpieza" actions={<p className="muted">{fmtDay(fromIso(today))} · {pending.length} por preparar</p>}>
      <section className="hk board">
        {Object.entries(groups).map(([property, list]) => (
          <div key={property} className="hk-group">
            {joint && <h3>{property}</h3>}
            <div className="hk-grid big">
              {list.map(u => (
                <button
                  key={u.id}
                  className={`hk-tile ${u.housekeeping_status}`}
                  onClick={() => router.patch(`/unidades/${u.id}/limpieza`, { status: NEXT[u.housekeeping_status] }, { preserveScroll: true, preserveState: true })}
                  aria-label={`${u.name}: ${HK_LABEL[u.housekeeping_status]}. Pulsa para pasar a ${HK_LABEL[NEXT[u.housekeeping_status]]}`}
                >
                  <b>{u.name}</b>
                  <small>{HK_LABEL[u.housekeeping_status]} · {u.type}</small>
                  <span className="hk-flags">
                    {u.departure_today && <i className="flag out">Sale hoy</i>}
                    {u.arrival_today && <i className="flag in">Llega hoy</i>}
                    {u.occupied && !u.departure_today && <i className="flag occ">Ocupada</i>}
                  </span>
                </button>
              ))}
            </div>
          </div>
        ))}
        <p className="muted small">Pulsa una unidad para cambiarla: por limpiar → por revisar → limpia. Primero, las que reciben huéspedes hoy.</p>
      </section>
    </Layout>
  )
}
