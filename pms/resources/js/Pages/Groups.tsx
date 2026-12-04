import { Link } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import NewGroup from '../components/NewGroup'
import { useCan } from '../components/useCan'
import { eur, fmtDay, fromIso } from '../lib'
import { t } from '../i18n'

interface Row {
  id: string; code: string; name: string; contact: string; property: string | null
  arrival: string; departure: string; rooms: number; total: string; paid: string; pending: string
}

/** Grupos: los que están por llegar o en casa (o los pasados) y el alta de uno nuevo. */
export default function Groups({ groups, past }: { groups: Row[]; past: boolean }) {
  const can = useCan()
  const [adding, setAdding] = useState(false)

  return (
    <Layout title={t('Grupos')}>
      <section className="settings wide">
        <div className="row between wrap gap">
          <div className="seg" role="group">
            <Link href="/grupos" className={`btn ghost sm ${!past ? 'on' : ''}`}>{t('Próximos y en casa')}</Link>
            <Link href="/grupos?pasados=1" className={`btn ghost sm ${past ? 'on' : ''}`}>{t('Pasados')}</Link>
          </div>
          {can('reservations.manage') && <button className="btn primary" onClick={() => setAdding(true)}>{t('Nuevo grupo')}</button>}
        </div>

        {groups.length === 0 ? (
          <p className="muted">{past ? t('No hay grupos pasados.') : t('No hay grupos próximos. Crea uno para reservar varias habitaciones a la vez con un solo contacto que paga.')}</p>
        ) : (
          <table className="data">
            <thead><tr><th>{t('Grupo')}</th><th>{t('Fechas')}</th><th className="num">{t('Habitaciones')}</th><th className="num">{t('Total')}</th><th className="num">{t('Pendiente')}</th></tr></thead>
            <tbody>
              {groups.map(g => (
                <tr key={g.id}>
                  <td><Link href={`/grupos/${g.id}`}><b>{g.name}</b></Link><br /><small className="muted">{g.code} · {g.contact}{g.property ? ` · ${g.property}` : ''}</small></td>
                  <td>{fmtDay(fromIso(g.arrival))} → {fmtDay(fromIso(g.departure))}</td>
                  <td className="num">{g.rooms}</td>
                  <td className="num">{eur(g.total)}</td>
                  <td className={`num ${parseFloat(g.pending) > 0 ? 'err' : 'muted'}`}>{eur(Math.max(0, parseFloat(g.pending)))}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
      {adding && <NewGroup onClose={() => setAdding(false)} />}
    </Layout>
  )
}
