import { Head, Link } from '@inertiajs/react'
import PricingCalculator, { type PriceListData } from '../components/PricingCalculator'
import { eur } from '../lib'
import { t } from '../i18n'
import { BRAND, Logo } from '../brand'

/** Página pública de precios: la misma tarifa que se cobra, con calculadora. */
export default function Pricing({ price_list: pl, examples }: { price_list: PriceListData; examples: { units: number; monthly: string; per_unit: string }[] }) {
  const tierLabel = (i: number) => {
    const from = i === 0 ? 1 : (pl.tiers[i - 1].up_to ?? 0) + 1
    const to = pl.tiers[i].up_to
    return to === null ? t('Desde la :from.ª unidad', { from }) : from === to ? t('La :from.ª unidad', { from }) : t('De la :from.ª a la :to.ª unidad', { from, to })
  }
  // Escalado habitación a habitación: muchas filas. Se muestran algunas habitaciones de muestra.
  const ramp = pl.tiers.length > 8
  const lastFrom = (pl.tiers[pl.tiers.length - 2]?.up_to ?? 0) + 1
  const priceAt = (k: number) => pl.tiers.find(t => t.up_to === null || k <= t.up_to)!.price
  const rows = ramp
    ? [1, 2, 10, 20, 30, 40, 50].filter(k => k < lastFrom).map(k => ({ label: t('La :k.ª habitación', { k: k }), price: priceAt(k) }))
      .concat([{ label: t('Desde la :lastFrom.ª', { lastFrom: lastFrom }), price: pl.tiers[pl.tiers.length - 1].price }])
    : pl.tiers.map((tier, i) => ({ label: tierLabel(i), price: tier.price }))

  return (
    <div className="pricing-page">
      <Head title={t('Precios')} />
      <header className="pricing-hero">
        <div className="auth-brand on-dark"><Logo className="logo big" /><b>{BRAND}</b></div>
        <h1>{t('Pagas por lo que tienes: cuanto más grande, más barata cada habitación')}</h1>
        <p>
          {eur(pl.base_fee)} {t('al mes de cuota fija más un precio por habitación o apartamento que baja con cada habitación que añades. Nunca menos de')} {eur(pl.floor_per_unit)} {t('por unidad. Todo incluido: planning, check-in online, facturación Verifactu o TicketBAI y SES.Hospedajes.')}
        </p>
      </header>

      <main className="pricing-body">
        <section>
          <h2>{t('Calcula tu cuota')}</h2>
          <PricingCalculator pl={pl} initial={20} />
        </section>

        <section className="grid2">
          <div>
            <h2>{ramp ? t('Precio de cada habitación') : t('Tramos por unidad')}</h2>
            <table className="folio tiers-table">
              <tbody>
                <tr><td>{t('Cuota fija por cuenta')}</td><td className="num">{eur(pl.base_fee)}{t('/mes')}</td></tr>
                {rows.map(r => <tr key={r.label}><td>{r.label}</td><td className="num">{eur(r.price)}{t('/mes')}</td></tr>)}
              </tbody>
            </table>
            <p className="small muted">
              {ramp
                ? t('Cada habitación cuesta un poco menos que la anterior, de :p0 la primera a :p1 desde la :lastFrom.ª. ', { p0: eur(pl.tiers[0].price), p1: eur(pl.floor_per_unit), lastFrom: lastFrom })
                : t('Cada unidad paga el precio de su tramo. ')}
              {t('Crecer nunca te sube el precio de las que ya tienes. Precios sin IVA. Pago anual:')} {Math.round(parseFloat(pl.annual_discount) * 100)} {t('% de descuento.')}
            </p>
          </div>
          <div>
            <h2>{t('Ejemplos')}</h2>
            <table className="data">
              <thead><tr><th className="num">{t('Unidades')}</th><th className="num">{t('Al mes')}</th><th className="num">{t('Por unidad')}</th></tr></thead>
              <tbody>
                {examples.map(e => <tr key={e.units}><td className="num">{e.units}</td><td className="num">{eur(e.monthly)}</td><td className="num">{eur(e.per_unit)}</td></tr>)}
              </tbody>
            </table>
          </div>
        </section>

        <p><Link href="/" className="btn primary">{t('Entrar en mi recepción')}</Link></p>
      </main>
    </div>
  )
}
