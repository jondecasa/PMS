import { Head, Link } from '@inertiajs/react'
import PricingCalculator, { type PriceListData } from '../components/PricingCalculator'
import { eur } from '../lib'

/** Página pública de precios: la misma tarifa que se cobra, con calculadora. */
export default function Pricing({ price_list: pl, examples }: { price_list: PriceListData; examples: { units: number; monthly: string; per_unit: string }[] }) {
  const tierLabel = (i: number) => {
    const from = i === 0 ? 1 : (pl.tiers[i - 1].up_to ?? 0) + 1
    const to = pl.tiers[i].up_to
    return to === null ? `Desde la ${from}` : from === to ? `La ${from}.ª` : `De la ${from} a la ${to}`
  }
  // Escalado habitación a habitación: muchas filas. Se muestran algunas habitaciones de muestra.
  const ramp = pl.tiers.length > 8
  const lastFrom = (pl.tiers[pl.tiers.length - 2]?.up_to ?? 0) + 1
  const priceAt = (k: number) => pl.tiers.find(t => t.up_to === null || k <= t.up_to)!.price
  const rows = ramp
    ? [1, 2, 10, 20, 30, 40, 50].filter(k => k < lastFrom).map(k => ({ label: `La ${k}.ª habitación`, price: priceAt(k) }))
      .concat([{ label: `Desde la ${lastFrom}.ª`, price: pl.tiers[pl.tiers.length - 1].price }])
    : pl.tiers.map((t, i) => ({ label: `${tierLabel(i)} unidad`, price: t.price }))

  return (
    <div className="pricing-page">
      <Head title="Precios" />
      <header className="pricing-hero">
        <h1>Pagas por lo que tienes: cuanto más grande, más barata cada habitación</h1>
        <p>
          {eur(pl.base_fee)} al mes de cuota fija más un precio por habitación o apartamento que baja con cada habitación que añades.
          Nunca menos de {eur(pl.floor_per_unit)} por unidad. Todo incluido: planning, check-in online, facturación Verifactu y SES.Hospedajes.
        </p>
      </header>

      <main className="pricing-body">
        <section>
          <h2>Calcula tu cuota</h2>
          <PricingCalculator pl={pl} initial={20} />
        </section>

        <section className="grid2">
          <div>
            <h2>{ramp ? 'Precio de cada habitación' : 'Tramos por unidad'}</h2>
            <table className="folio tiers-table">
              <tbody>
                <tr><td>Cuota fija por cuenta</td><td className="num">{eur(pl.base_fee)}/mes</td></tr>
                {rows.map(r => <tr key={r.label}><td>{r.label}</td><td className="num">{eur(r.price)}/mes</td></tr>)}
              </tbody>
            </table>
            <p className="small muted">
              {ramp
                ? `Cada habitación cuesta un poco menos que la anterior, de ${eur(pl.tiers[0].price)} la primera a ${eur(pl.floor_per_unit)} desde la ${lastFrom}.ª. `
                : 'Cada unidad paga el precio de su tramo. '}
              Crecer nunca te sube el precio de las que ya tienes. Precios sin IVA. Pago anual: {Math.round(parseFloat(pl.annual_discount) * 100)} % de descuento.
            </p>
          </div>
          <div>
            <h2>Ejemplos</h2>
            <table className="data">
              <thead><tr><th className="num">Unidades</th><th className="num">Al mes</th><th className="num">Por unidad</th></tr></thead>
              <tbody>
                {examples.map(e => <tr key={e.units}><td className="num">{e.units}</td><td className="num">{eur(e.monthly)}</td><td className="num">{eur(e.per_unit)}</td></tr>)}
              </tbody>
            </table>
          </div>
        </section>

        <p><Link href="/" className="btn primary">Entrar en mi recepción</Link></p>
      </main>
    </div>
  )
}
