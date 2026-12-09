import { Link, useForm } from '@inertiajs/react'
import Layout from '../../components/Layout'
import PricesNav, { Err, formOpts, num, type PricesCommon } from '../../components/PricesNav'
import { eur } from '../../lib'
import { t, tn } from '../../i18n'

interface Channel { code: string; label: string; configured: boolean; percent: string; own_prices: boolean; commission_percent: string }
interface Cell { price: string | null; extra_adult: string | null; extra_child: string | null }

interface Props extends PricesCommon {
  tariff: string
  channels: Channel[]
  /** tarifa => temporada => tipología => precios */
  prices: Record<string, Record<string, Record<string, Cell>>>
}

type Row = { price_season_id: string; unit_type_id: string; price: string; extra_adult: string; extra_child: string }
const str = (v: string | null | undefined) => (v == null ? '' : String(+v))
const fmt = (n: number) => (Math.round(n * 100) / 100).toString()

/**
 * Tarifas: precio por noche de cada tipología en cada temporada. La base es la
 * de recepción y reservas directas; cada canal va enlazado a la base con un %
 * (para no repetirlo todo) o con precios propios, y lleva su comisión.
 */
export default function Tariffs(props: Props) {
  const { properties, property, seasons, unit_types: types, tariff, channels, prices } = props
  const channel = channels.find(c => c.code === tariff)
  const isBase = tariff === 'base'
  const base = prices.base ?? {}
  const own = prices[tariff] ?? {}

  const f = useForm({
    property_id: property.id,
    tariff,
    percent: str(channel?.percent) || '0',
    own_prices: channel?.own_prices ?? false,
    commission_percent: str(channel?.commission_percent) || '0',
    prices: seasons.flatMap(s => types.map<Row>(ty => {
      const c = (isBase ? base : own)[s.id]?.[ty.id]
      return { price_season_id: s.id, unit_type_id: ty.id, price: str(c?.price), extra_adult: str(c?.extra_adult), extra_child: str(c?.extra_child) }
    })),
  })
  const idx = (sid: string, tid: string) => f.data.prices.findIndex(r => r.price_season_id === sid && r.unit_type_id === tid)
  const set = (i: number, k: 'price' | 'extra_adult' | 'extra_child', v: string) => f.setData('prices', f.data.prices.map((r, j) => (j === i ? { ...r, [k]: num(v) } : r)))

  // Lo que cobra la base en una temporada: su precio o, sin él, el de la tipología.
  const baseOf = (sid: string, tid: string) => {
    const ty = types.find(x => x.id === tid)!
    const c = base[sid]?.[tid]
    return { price: +(c?.price ?? ty.base_rate), adult: +(c?.extra_adult ?? ty.extra_adult), child: +(c?.extra_child ?? ty.extra_child) }
  }
  const factor = 1 + (+f.data.percent || 0) / 100
  const editable = isBase || f.data.own_prices
  const submit = (e: React.FormEvent) => { e.preventDefault(); f.put('/configuracion/precios/tarifas', formOpts) }
  const href = (code: string) => `/configuracion/precios/tarifas?property=${property.id}&tariff=${code}`

  return (
    <Layout title={t('Tarifas')}>
      <PricesNav current="tarifas" properties={properties} propertyId={property.id} />

      <nav className="seg tariff-tabs" aria-label={t('Tarifa')}>
        <Link href={href('base')} className={`btn ghost sm ${isBase ? 'on' : ''}`}>{t('Base')}</Link>
        {channels.map(c => (
          <Link key={c.code} href={href(c.code)} className={`btn ghost sm ${tariff === c.code ? 'on' : ''}`}>
            {c.label}{c.configured && <small className="muted"> · {c.own_prices ? t('propia') : `${+c.percent >= 0 ? '+' : ''}${+c.percent} %`}</small>}
          </Link>
        ))}
      </nav>

      <form className="card" onSubmit={submit}>
        <header>
          <div>
            <h3>{isBase ? t('Tarifa base') : channel?.label}</h3>
            <small className="muted">{isBase
              ? t('La de recepción y reservas directas, y de la que parten los canales. Viernes y sábado llevan un :p % más (en Planes y restricciones).', { p: +property.weekend_percent })
              : t('Lo que se cobra en este canal. Las reservas que llegan de él y los precios que se le envían usan esta tarifa.')}</small>
          </div>
          <button className="btn primary sm" disabled={f.processing || !f.isDirty}>{t('Guardar')}</button>
        </header>

        {!isBase && (
          <div className="row gap wrap tariff-link">
            <label className="check"><input type="radio" checked={!f.data.own_prices} onChange={() => f.setData('own_prices', false)} /><span>{t('Enlazada a la base')}</span></label>
            <label className="check"><input type="radio" checked={f.data.own_prices} onChange={() => f.setData('own_prices', true)} /><span>{t('Precios propios')}</span></label>
            <label>{f.data.own_prices ? t('Recargo donde no haya precio propio (%)') : t('Recargo sobre la base (%)')}
              <input inputMode="decimal" value={f.data.percent} onChange={e => f.setData('percent', num(e.target.value))} style={{ maxWidth: 110 }} /><Err m={f.errors.percent} />
            </label>
            <label>{t('Comisión del canal (%)')}
              <input inputMode="decimal" value={f.data.commission_percent} onChange={e => f.setData('commission_percent', num(e.target.value))} style={{ maxWidth: 110 }} /><Err m={f.errors.commission_percent} />
            </label>
          </div>
        )}

        {seasons.length === 0 ? (
          <p className="muted">{t('Todavía no hay temporadas: se cobra el precio base de cada tipología todo el año.')} <Link href={`/configuracion/precios?property=${property.id}`}>{t('Crear temporadas')}</Link></p>
        ) : types.length === 0 ? (
          <p className="muted">{t('Este alojamiento no tiene unidades.')}</p>
        ) : (
          <div className="table-scroll">
            <table className="data tariff-grid">
              <thead>
                <tr>
                  <th>{t('Tipología')}</th>
                  <th><span className="muted">{t('Sin temporada')}</span></th>
                  {seasons.map(s => <th key={s.id}><i className="dot" style={{ background: s.color }} /> {s.name}</th>)}
                </tr>
              </thead>
              <tbody>
                {types.map(ty => (
                  <tr key={ty.id}>
                    <th>
                      <b>{ty.name}</b>
                      <small className="muted">{tn(ty.included_guests, ':n persona incluida', ':n personas incluidas')}{ty.capacity > ty.included_guests ? ` · ${t('hasta :n', { n: ty.capacity })}` : ''}</small>
                    </th>
                    <td className="muted small" title={t('Precio base de la tipología (en Alojamientos)')}>
                      {eur(+ty.base_rate * (isBase ? 1 : factor))}
                    </td>
                    {seasons.map(s => {
                      const b = baseOf(s.id, ty.id)
                      const i = idx(s.id, ty.id)
                      const r = f.data.prices[i]
                      const extras = ty.capacity > ty.included_guests
                      if (!editable) {
                        return (
                          <td key={s.id} className="linked">
                            <b>{eur(b.price * factor)}</b>
                            {extras && <small className="muted">{t('+ad :a · +niño :c', { a: eur(b.adult * factor), c: eur(b.child * factor) })}</small>}
                          </td>
                        )
                      }
                      const hint = isBase ? { price: +ty.base_rate, adult: +ty.extra_adult, child: +ty.extra_child } : { price: b.price * factor, adult: b.adult * factor, child: b.child * factor }
                      return (
                        <td key={s.id} className="tariff-cell">
                          <input inputMode="decimal" value={r.price} onChange={e => set(i, 'price', e.target.value)} placeholder={fmt(hint.price)} aria-label={t(':type en :season: precio por noche', { type: ty.name, season: s.name })} />
                          {extras && (
                            <div className="extras">
                              <input inputMode="decimal" value={r.extra_adult} onChange={e => set(i, 'extra_adult', e.target.value)} placeholder={`+${fmt(hint.adult)}`} title={t('Adulto adicional por noche')} aria-label={t(':type en :season: adulto adicional', { type: ty.name, season: s.name })} />
                              <input inputMode="decimal" value={r.extra_child} onChange={e => set(i, 'extra_child', e.target.value)} placeholder={`+${fmt(hint.child)}`} title={t('Niño adicional por noche')} aria-label={t(':type en :season: niño adicional', { type: ty.name, season: s.name })} />
                            </div>
                          )}
                          <Err m={(f.errors as Record<string, string>)[`prices.${i}.price`]} />
                        </td>
                      )
                    })}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <small className="muted">{editable
          ? t('Precio por noche para las personas incluidas; debajo, el suplemento por adulto y por niño adicional. Vacío: el que aparece en gris.')
          : t('Calculado: la base más el recargo. Elige «Precios propios» para ponerlos a mano en alguna temporada.')}</small>
      </form>
    </Layout>
  )
}
