import { useForm } from '@inertiajs/react'
import { useState } from 'react'
import { eur } from '../lib'
import { intlLocale, t } from '../i18n'
import Req from './Req'

interface Rules { max_nights: number | null; exempt_under: number; long_from: number | null; long_percent: number; low_months: number[]; low_percent: number; concept: string }
interface Region extends Rules { label: string }
interface Tax extends Rules { enabled: boolean; region: string; rate: string }
export interface TouristTaxData {
  regions: Record<string, Region>
  properties: { id: string; name: string; province: string | null; tax: Tax }[]
}

type Form = { enabled: boolean; region: string; rate: string; max_nights: string; exempt_under: number; long_from: string; long_percent: number; low_months: number[]; low_percent: number; concept: string }

const opts = { preserveScroll: true }
const monthName = (m: number) => new Date(2000, m - 1, 1).toLocaleDateString(intlLocale(), { month: 'short' })

/** Tasa turística de cada alojamiento: comunidad (con sus reglas), importe por persona y noche y reducciones. */
export default function TouristTaxSettings({ data }: { data: TouristTaxData }) {
  return (
    <section className="settings wide">
      <p className="muted">{t('La tasa se calcula sola en cada reserva: en el check-in (con la edad de los huéspedes), al facturar y en la salida. Va en la factura como concepto no sujeto a IVA y sale en Informes → Tasa turística para la liquidación.')}</p>
      {data.properties.map(p => <PropertyTax key={p.id} p={p} regions={data.regions} />)}
    </section>
  )
}

function PropertyTax({ p, regions }: { p: TouristTaxData['properties'][number]; regions: Record<string, Region> }) {
  const [open, setOpen] = useState(false)
  const f = useForm<Form>({ ...p.tax, rate: String(p.tax.rate), max_nights: p.tax.max_nights == null ? '' : String(p.tax.max_nights), long_from: p.tax.long_from == null ? '' : String(p.tax.long_from) })
  const d = f.data
  const pick = (k: string) => {
    const r = regions[k]
    f.setData({ ...d, region: k, max_nights: r.max_nights == null ? '' : String(r.max_nights), exempt_under: r.exempt_under, long_from: r.long_from == null ? '' : String(r.long_from), long_percent: r.long_percent, low_months: r.low_months, low_percent: r.low_percent, concept: r.concept })
  }
  const toggleMonth = (m: number) => f.setData('low_months', d.low_months.includes(m) ? d.low_months.filter(x => x !== m) : [...d.low_months, m].sort((a, b) => a - b))
  const save = (e: React.FormEvent) => {
    e.preventDefault()
    f.transform(x => ({ ...x, rate: x.rate.replace(',', '.'), max_nights: x.max_nights === '' ? null : Number(x.max_nights), long_from: x.long_from === '' ? null : Number(x.long_from) }) as unknown as Form)
    f.put(`/configuracion/tasa-turistica/${p.id}`, { ...opts, onSuccess: () => setOpen(false) })
  }
  // Ejemplo: 2 adultos, 4 noches, sin reducciones.
  const example = 2 * Math.min(4, d.max_nights === '' ? 4 : Number(d.max_nights)) * (parseFloat(d.rate.replace(',', '.')) || 0)

  return (
    <div className="card">
      <header>
        <div>
          <h3>{p.name}</h3>
          <small className="muted">
            {p.tax.enabled
              ? t(':region · :rate por persona y noche', { region: regions[p.tax.region]?.label ?? p.tax.region, rate: eur(p.tax.rate) })
              : t('No cobra tasa turística')}
          </small>
        </div>
        {!open && <button className="btn ghost sm" onClick={() => setOpen(true)}>{t('Configurar')}</button>}
      </header>
      {open && (
        <form className="panel-form" onSubmit={save}>
          <label className="check"><input type="checkbox" checked={d.enabled} onChange={e => f.setData('enabled', e.target.checked)} />{t('Cobrar tasa turística en este alojamiento')}</label>
          <div className="row gap wrap">
            <label><Req>{t('Comunidad')}</Req>
              <select value={d.region} onChange={e => pick(e.target.value)}>
                {Object.entries(regions).map(([k, r]) => <option key={k} value={k}>{r.label}</option>)}
              </select>
            </label>
            <label><Req>{t('Importe por persona y noche')}</Req><input inputMode="decimal" className="narrow" value={d.rate} onChange={e => f.setData('rate', e.target.value)} />{f.errors.rate && <span className="err">{f.errors.rate}</span>}</label>
            <label>{t('Máximo de noches')}<input inputMode="numeric" className="narrow" value={d.max_nights} placeholder={t('sin tope')} onChange={e => f.setData('max_nights', e.target.value.replace(/\D/g, ''))} /></label>
            <label><Req>{t('Exentos menores de')}</Req><input inputMode="numeric" className="narrow" value={d.exempt_under} onChange={e => f.setData('exempt_under', Number(e.target.value.replace(/\D/g, '')) || 0)} /></label>
          </div>
          <p className="small muted">{t('El importe depende de la categoría del establecimiento y del municipio, y cambia con los años: confírmalo con tu gestoría. Al elegir la comunidad se cargan sus reglas, que puedes ajustar.')}</p>
          <div className="row gap wrap">
            <label>{t('Reducción desde la noche')}<input inputMode="numeric" className="narrow" value={d.long_from} placeholder="—" onChange={e => f.setData('long_from', e.target.value.replace(/\D/g, ''))} /></label>
            <label><Req>{t('Reducción por estancia larga (%)')}</Req><input inputMode="numeric" className="narrow" value={d.long_percent} onChange={e => f.setData('long_percent', Number(e.target.value.replace(/\D/g, '')) || 0)} /></label>
            <label><Req>{t('Reducción en temporada baja (%)')}</Req><input inputMode="numeric" className="narrow" value={d.low_percent} onChange={e => f.setData('low_percent', Number(e.target.value.replace(/\D/g, '')) || 0)} /></label>
          </div>
          <div>
            <small className="muted">{t('Meses de temporada baja')}</small>
            <div className="seg wrap">
              {Array.from({ length: 12 }, (_, i) => i + 1).map(m => (
                <button type="button" key={m} className={`btn ghost sm ${d.low_months.includes(m) ? 'on' : ''}`} onClick={() => toggleMonth(m)}>{monthName(m)}</button>
              ))}
            </div>
          </div>
          <label><Req>{t('Concepto en la factura')}</Req><input value={d.concept} maxLength={100} onChange={e => f.setData('concept', e.target.value)} />{f.errors.concept && <span className="err">{f.errors.concept}</span>}</label>
          {d.enabled && <p className="small">{t('Ejemplo: 2 adultos, 4 noches → :amount', { amount: eur(example) })}</p>}
          <div className="row gap">
            <button className="btn primary sm" disabled={f.processing}>{t('Guardar')}</button>
            <button type="button" className="btn ghost sm" onClick={() => { f.reset(); setOpen(false) }}>{t('Cancelar')}</button>
          </div>
        </form>
      )}
    </div>
  )
}
