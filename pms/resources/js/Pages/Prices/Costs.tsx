import { Link, useForm } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../../components/Layout'
import PricesNav, { DeleteButton, Err, formOpts, num, type PricesCommon } from '../../components/PricesNav'
import { eur } from '../../lib'
import { t } from '../../i18n'
import Req from '../../components/Req'

interface Cost { id: string; unit_type_id: string | null; name: string; amount: string; vat_percent: string; per: string; gross: string }
interface Channel { code: string; label: string; percent: string; own_prices: boolean; commission_percent: string }

interface Props extends PricesCommon {
  costs: Cost[]
  per: Record<string, string>
  channels: Channel[]
  /** tarifa => temporada => tipología => precio por noche */
  prices: Record<string, Record<string, Record<string, string>>>
}

/** Coste de una estancia con IVA. */
export const costOfStay = (c: Pick<Cost, 'gross' | 'per'>, nights: number, guests: number) =>
  +c.gross * (c.per === 'night' ? nights : c.per === 'guest_night' ? nights * guests : 1)

/**
 * Costes: lo que le cuesta al alojamiento cada estancia (limpieza, lavandería,
 * amenities…), sin IVA y con su %; y el margen que deja cada tarifa después
 * de la comisión del canal y los costes.
 */
export default function Costs(props: Props) {
  const { properties, property, seasons, unit_types: types, costs, per, channels, prices } = props
  const [editing, setEditing] = useState<Cost | 'new' | null>(null)
  const typeName = (id: string | null) => (id ? types.find(ty => ty.id === id)?.name ?? '—' : t('Todas'))

  return (
    <Layout title={t('Costes')}>
      <PricesNav current="costes" properties={properties} propertyId={property.id} />

      <section className="card">
        <header>
          <div><h3>{t('Costes por estancia')}</h3><small className="muted">{t('Por ejemplo, la limpieza: 10 € + 10 % de IVA por estancia. Sirven para ver el margen de cada tarifa.')}</small></div>
          <button className="btn ghost sm" onClick={() => setEditing('new')}>{t('Nuevo coste')}</button>
        </header>
        {editing && <CostForm key={editing === 'new' ? 'new' : editing.id} propertyId={property.id} cost={editing === 'new' ? null : editing} types={types} per={per} onDone={() => setEditing(null)} />}
        {costs.length === 0 ? <p className="muted small">{t('Sin costes todavía.')}</p> : (
          <table className="data">
            <thead><tr><th>{t('Coste')}</th><th>{t('Tipología')}</th><th className="num">{t('Sin IVA')}</th><th className="num">{t('IVA')}</th><th className="num">{t('Total')}</th><th>{t('Se cobra')}</th><th /></tr></thead>
            <tbody>
              {costs.map(c => (
                <tr key={c.id}>
                  <td><b>{c.name}</b></td>
                  <td>{typeName(c.unit_type_id)}</td>
                  <td className="num">{eur(c.amount)}</td>
                  <td className="num">{+c.vat_percent} %</td>
                  <td className="num"><b>{eur(c.gross)}</b></td>
                  <td>{per[c.per] ?? c.per}</td>
                  <td className="num">
                    <button className="btn ghost sm" onClick={() => setEditing(c)}>{t('Editar')}</button>
                    <DeleteButton url={`/configuracion/precios/costes/${c.id}`} label={t('Borrar :name', { name: c.name })} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>

      <Margin types={types} seasons={seasons} costs={costs} channels={channels} prices={prices} propertyId={property.id} />
    </Layout>
  )
}

function CostForm({ propertyId, cost, types, per, onDone }: { propertyId: string; cost: Cost | null; types: PricesCommon['unit_types']; per: Record<string, string>; onDone: () => void }) {
  const f = useForm({
    property_id: propertyId, name: cost?.name ?? '', unit_type_id: cost?.unit_type_id ?? '',
    amount: cost ? String(+cost.amount) : '', vat_percent: cost ? String(+cost.vat_percent) : '10', per: cost?.per ?? 'stay',
  })
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const o = { ...formOpts, onSuccess: onDone }
    if (cost) {
      f.transform(({ property_id: _, ...d }) => d)
      f.put(`/configuracion/precios/costes/${cost.id}`, o)
    } else {
      f.post('/configuracion/precios/costes', o)
    }
  }
  const gross = (+f.data.amount || 0) * (1 + (+f.data.vat_percent || 0) / 100)
  return (
    <form className="panel-form inline" onSubmit={submit}>
      <div className="grid2">
        <label><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('Limpieza, lavandería, amenities…')} autoFocus /><Err m={f.errors.name} /></label>
        <label>{t('Tipología')}
          <select value={f.data.unit_type_id} onChange={e => f.setData('unit_type_id', e.target.value)}>
            <option value="">{t('Todas')}</option>
            {types.map(ty => <option key={ty.id} value={ty.id}>{ty.name}</option>)}
          </select>
        </label>
        <label><Req>{t('Importe sin IVA (€)')}</Req><input inputMode="decimal" value={f.data.amount} onChange={e => f.setData('amount', num(e.target.value))} /><Err m={f.errors.amount} /></label>
        <label><Req>{t('IVA (%)')}</Req><input inputMode="decimal" value={f.data.vat_percent} onChange={e => f.setData('vat_percent', num(e.target.value))} /><Err m={f.errors.vat_percent} /></label>
        <label><Req>{t('Se cobra')}</Req>
          <select value={f.data.per} onChange={e => f.setData('per', e.target.value)}>
            {Object.entries(per).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </select>
        </label>
        <p className="muted">{t('Con IVA: :total', { total: eur(gross) })}</p>
      </div>
      <div className="row gap">
        <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}

/** Margen de una estancia en cada tarifa: lo que se cobra, menos la comisión del canal y los costes. */
function Margin({ types, seasons, costs, channels, prices, propertyId }: Pick<Props, 'seasons' | 'costs' | 'channels' | 'prices'> & { types: PricesCommon['unit_types']; propertyId: string }) {
  const [typeId, setTypeId] = useState(types[0]?.id ?? '')
  const [seasonId, setSeasonId] = useState(seasons[0]?.id ?? '')
  const [nights, setNights] = useState(3)
  const type = types.find(ty => ty.id === typeId)
  if (!type) return null
  const guests = type.included_guests

  const basePrice = +(prices.base?.[seasonId]?.[typeId] ?? type.base_rate)
  const rows = [
    { code: 'base', label: t('Base (directa)'), nightly: basePrice, commission: 0 },
    ...channels.map(c => {
      const ownPrice = c.own_prices ? prices[c.code]?.[seasonId]?.[typeId] : undefined
      return { code: c.code, label: c.label, nightly: ownPrice != null ? +ownPrice : basePrice * (1 + +c.percent / 100), commission: +c.commission_percent }
    }),
  ]
  const myCosts = costs.filter(c => !c.unit_type_id || c.unit_type_id === typeId)
  const totalCosts = myCosts.reduce((sum, c) => sum + costOfStay(c, nights, guests), 0)

  return (
    <section className="card">
      <header>
        <div><h3>{t('Margen por tarifa')}</h3><small className="muted">{t('Estancia de ejemplo con las personas incluidas, sin fin de semana ni plan de tarifa. Comisiones en Tarifas.')}</small></div>
      </header>
      <div className="row gap wrap">
        <label>{t('Tipología')}
          <select value={typeId} onChange={e => setTypeId(e.target.value)}>{types.map(ty => <option key={ty.id} value={ty.id}>{ty.name}</option>)}</select>
        </label>
        <label>{t('Temporada')}
          <select value={seasonId} onChange={e => setSeasonId(e.target.value)}>
            <option value="">{t('Sin temporada')}</option>
            {seasons.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </label>
        <label>{t('Noches')}<input type="number" min={1} max={60} value={nights} onChange={e => setNights(Math.max(1, Math.min(60, +e.target.value || 1)))} style={{ maxWidth: 90 }} /></label>
      </div>
      <table className="data margin-table">
        <thead><tr><th>{t('Tarifa')}</th><th className="num">{t('Por noche')}</th><th className="num">{t('Estancia')}</th><th className="num">{t('Comisión')}</th><th className="num">{t('Costes')}</th><th className="num">{t('Margen')}</th></tr></thead>
        <tbody>
          {rows.map(r => {
            const stay = r.nightly * nights
            const commission = stay * r.commission / 100
            const margin = stay - commission - totalCosts
            return (
              <tr key={r.code}>
                <td>{r.label}{r.commission > 0 && <small className="muted"> · {r.commission} %</small>}</td>
                <td className="num">{eur(r.nightly)}</td>
                <td className="num">{eur(stay)}</td>
                <td className="num">{commission ? `−${eur(commission)}` : '—'}</td>
                <td className="num">{totalCosts ? `−${eur(totalCosts)}` : '—'}</td>
                <td className={`num ${margin < 0 ? 'bad' : ''}`}><b>{eur(margin)}</b> <small className="muted">{stay ? `${Math.round(margin / stay * 100)} %` : ''}</small></td>
              </tr>
            )
          })}
        </tbody>
      </table>
      {myCosts.length === 0 && <p className="muted small">{t('Añade costes arriba para ver el margen real.')} <Link href={`/configuracion/precios/tarifas?property=${propertyId}`}>{t('Comisiones de los canales')}</Link></p>}
    </section>
  )
}
