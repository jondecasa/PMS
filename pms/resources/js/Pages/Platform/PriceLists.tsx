import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../../components/Layout'
import { eur } from '../../lib'
import { t, tn } from '../../i18n'
import Req from '../../components/Req'

interface PriceListRow {
  version: string; name: string; base_fee: string; floor_per_unit: string
  tiers: { up_to: number | null; price: string }[]
  linear: { first: string; last: string; until_unit: number } | null
  annual_discount: string; vat_rate: string; is_current: boolean; clients: number; created_at: string | null
  examples: { units: number; monthly: string; per_unit: string | null }[]
}

const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)
const pct = (fraction: string) => `${Math.round(parseFloat(fraction) * 1000) / 10} %`

/** Cómo se lee la escala de una tarifa, en una línea. */
function scale(p: PriceListRow) {
  if (p.linear) return t('De :first la 1.ª unidad a :last la :until.ª, y desde ahí :last', { first: eur(p.linear.first), last: eur(p.linear.last), until: p.linear.until_unit })
  return p.tiers.map((tr, i) => {
    const from = i === 0 ? 1 : (p.tiers[i - 1].up_to ?? 0) + 1
    return tr.up_to === null ? t('desde la :from.ª: :price', { from, price: eur(tr.price) }) : t(':from–:to: :price', { from, to: tr.up_to, price: eur(tr.price) })
  }).join(' · ')
}

/** Tarifas de la suscripción: se crean, se hace vigente una y se borran las que nadie usa. */
export default function PlatformPriceLists({ price_lists }: { price_lists: PriceListRow[] }) {
  const current = price_lists.find(p => p.is_current)
  const [creating, setCreating] = useState(false)
  const [busy, setBusy] = useState<string | null>(null)
  const f = useForm({
    version: '', name: '',
    base_fee: current?.base_fee ?? '0', floor_per_unit: current?.floor_per_unit ?? '0',
    mode: current?.linear ? 'linear' : 'tiers',
    linear: { first: current?.linear?.first ?? '10.00', last: current?.linear?.last ?? '4.00', until_unit: String(current?.linear?.until_unit ?? 60) },
    tiers: current && !current.linear ? current.tiers.map(tr => ({ up_to: tr.up_to === null ? '' : String(tr.up_to), price: tr.price })) : [{ up_to: '10', price: '6.00' }, { up_to: '', price: '4.00' }],
    annual_discount: current ? String(Math.round(parseFloat(current.annual_discount) * 1000) / 10) : '15',
    vat_rate: current?.vat_rate ?? '21.00',
  })
  const errors = f.errors as Record<string, string | undefined>

  const act = (version: string, fn: () => void) => { setBusy(version); fn() }
  const makeCurrent = (v: string) => act(v, () => router.put(`/platform/price-lists/${encodeURIComponent(v)}/current`, {}, { preserveScroll: true, onFinish: () => setBusy(null) }))
  const remove = (v: string) => act(v, () => router.delete(`/platform/price-lists/${encodeURIComponent(v)}`, { preserveScroll: true, onFinish: () => setBusy(null) }))

  const setTier = (i: number, key: 'up_to' | 'price', value: string) => f.setData('tiers', f.data.tiers.map((tr, j) => (j === i ? { ...tr, [key]: value } : tr)))
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    f.transform(d => ({ ...d, tiers: d.tiers.map(tr => ({ up_to: tr.up_to === '' ? null : tr.up_to, price: tr.price })) }))
    f.post('/platform/price-lists', { preserveScroll: true, onSuccess: () => { setCreating(false); f.reset('version', 'name') } })
  }

  return (
    <Layout title={t('Tarifas')} actions={<Link href="/platform" className="btn ghost">← {t('Clientes')}</Link>}>
      <section className="settings wide">
        <p className="muted">{t('Los clientes nuevos contratan con la tarifa vigente y cada cliente conserva la suya aunque cambie la vigente. Una tarifa no se edita: para cambiar precios, crea otra y hazla vigente.')}</p>
        <div className="row gap">
          <span className="grow" />
          <button className="btn primary" onClick={() => setCreating(v => !v)}>{creating ? t('Cancelar') : t('Nueva tarifa')}</button>
        </div>

        {creating && (
          <form className="panel-form" onSubmit={submit}>
            <h3>{t('Nueva tarifa')}</h3>
            <div className="grid2">
              <label><Req>{t('Versión')}</Req><input value={f.data.version} onChange={e => f.setData('version', e.target.value)} placeholder="2027-03" autoFocus /><Err m={errors.version} /></label>
              <label><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('Tarifa marzo 2027')} /><Err m={errors.name} /></label>
              <label>{t('Fijo al mes por cuenta (€)')}<input inputMode="decimal" value={f.data.base_fee} onChange={e => f.setData('base_fee', e.target.value)} /><Err m={errors.base_fee} /></label>
              <label>{t('Precio mínimo por unidad (€)')}<input inputMode="decimal" value={f.data.floor_per_unit} onChange={e => f.setData('floor_per_unit', e.target.value)} /><Err m={errors.floor_per_unit} /></label>
              <label className="span2">{t('Precio por unidad')}
                <select value={f.data.mode} onChange={e => f.setData('mode', e.target.value)}>
                  <option value="linear">{t('Escalado: baja poco a poco unidad a unidad')}</option>
                  <option value="tiers">{t('Por tramos')}</option>
                </select>
              </label>
              {f.data.mode === 'linear' ? (
                <>
                  <label><Req>{t('La 1.ª unidad (€)')}</Req><input inputMode="decimal" value={f.data.linear.first} onChange={e => f.setData('linear', { ...f.data.linear, first: e.target.value })} /><Err m={errors['linear.first']} /></label>
                  <label><Req>{t('Baja hasta (€)')}</Req><input inputMode="decimal" value={f.data.linear.last} onChange={e => f.setData('linear', { ...f.data.linear, last: e.target.value })} /><Err m={errors['linear.last']} /></label>
                  <label><Req>{t('En la unidad número')}</Req><input inputMode="numeric" value={f.data.linear.until_unit} onChange={e => f.setData('linear', { ...f.data.linear, until_unit: e.target.value })} /><Err m={errors['linear.until_unit']} /></label>
                </>
              ) : (
                <div className="span2">
                  {f.data.tiers.map((tr, i) => (
                    <div key={i} className="tier-row">
                      <label>{i === f.data.tiers.length - 1 ? t('El resto de unidades') : t('Hasta la unidad')}
                        <input inputMode="numeric" value={i === f.data.tiers.length - 1 ? '' : tr.up_to} disabled={i === f.data.tiers.length - 1} onChange={e => setTier(i, 'up_to', e.target.value)} placeholder={i === f.data.tiers.length - 1 ? '∞' : ''} />
                      </label>
                      <label><Req>{t('Precio por unidad (€)')}</Req><input inputMode="decimal" value={tr.price} onChange={e => setTier(i, 'price', e.target.value)} /></label>
                      <button type="button" className="btn ghost sm" disabled={f.data.tiers.length <= 1} onClick={() => f.setData('tiers', f.data.tiers.filter((_, j) => j !== i))} aria-label={t('Quitar tramo')}>✕</button>
                    </div>
                  ))}
                  <button type="button" className="btn ghost sm" onClick={() => f.setData('tiers', [...f.data.tiers.slice(0, -1), { up_to: '', price: f.data.tiers[f.data.tiers.length - 1]?.price ?? '' }, ...f.data.tiers.slice(-1)])}>+ {t('Añadir tramo')}</button>
                </div>
              )}
              <label><Req>{t('Descuento por pago anual (%)')}</Req><input inputMode="decimal" value={f.data.annual_discount} onChange={e => f.setData('annual_discount', e.target.value)} /><Err m={errors.annual_discount} /></label>
              <label><Req>{t('IVA (%)')}</Req><input inputMode="decimal" value={f.data.vat_rate} onChange={e => f.setData('vat_rate', e.target.value)} /><Err m={errors.vat_rate} /></label>
            </div>
            <Err m={errors.scale} />
            <p className="small muted">{t('Se crea sin ser vigente: revisa los ejemplos de precio y hazla vigente cuando quieras.')}</p>
            <div className="row gap"><button className="btn primary" disabled={f.processing}>{t('Crear tarifa')}</button></div>
          </form>
        )}

        <div className="cards">
          {price_lists.map(p => (
            <div key={p.version} className="card">
              <header>
                <div><h3>{p.name}</h3><small className="muted">{p.version}{p.created_at ? ` · ${p.created_at}` : ''}</small></div>
                {p.is_current ? <span className="tag good">{t('Vigente')}</span> : null}
              </header>
              <dl className="facts">
                <dt>{t('Fijo')}</dt><dd>{t(':amount al mes', { amount: eur(p.base_fee) })}</dd>
                <dt>{t('Por unidad')}</dt><dd>{scale(p)}</dd>
                <dt>{t('Mínimo')}</dt><dd>{t(':amount por unidad', { amount: eur(p.floor_per_unit) })}</dd>
                <dt>{t('Pago anual')}</dt><dd>{t(':pct de descuento', { pct: pct(p.annual_discount) })}</dd>
                <dt>{t('Clientes')}</dt><dd>{p.clients ? tn(p.clients, ':n la tiene', ':n la tienen') : t('Ninguno')}</dd>
              </dl>
              <div className="examples">
                {p.examples.map(x => <span key={x.units}>{t(':n uds.', { n: x.units })} <b>{eur(x.monthly)}</b></span>)}
              </div>
              {!p.is_current && (
                <div className="row gap">
                  <button className="btn ghost sm" disabled={busy === p.version} onClick={() => makeCurrent(p.version)}>{t('Hacer vigente')}</button>
                  {p.clients === 0 && <button className="btn ghost sm" disabled={busy === p.version} onClick={() => remove(p.version)}>{t('Borrar')}</button>}
                </div>
              )}
            </div>
          ))}
        </div>
      </section>
    </Layout>
  )
}
