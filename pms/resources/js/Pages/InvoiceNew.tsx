import { Link, router, usePage } from '@inertiajs/react'
import { useMemo, useState } from 'react'
import Layout from '../components/Layout'
import Req from '../components/Req'
import { eur } from '../lib'
import { t } from '../i18n'

interface Product { id: string; name: string; price: string; category: string }
interface Prop { id: string; name: string; cash_open: boolean; products: Product[] }
interface Props {
  properties: Prop[]
  selected: string | null
  categories: Record<string, { label: string; vat: number }>
  limit: number
}
type Item = { description: string; quantity: string; unit_price: string; category: string }

const blank = (): Item => ({ description: '', quantity: '1', unit_price: '', category: 'restauracion' })

/** Venta sin reserva (TPV): bar, tienda o un servicio suelto, con su factura Verifactu/TicketBAI. */
export default function InvoiceNew({ properties, selected, categories, limit }: Props) {
  const errors = usePage().props.errors as Record<string, string>
  const [propertyId, setPropertyId] = useState(selected && properties.some(p => p.id === selected) ? selected : properties[0]?.id ?? '')
  const [items, setItems] = useState<Item[]>([blank()])
  const [type, setType] = useState<'F2' | 'F1'>('F2')
  const [customer, setCustomer] = useState({ customer_name: '', customer_tax_id: '', customer_address: '', customer_country: 'ES' })
  const [method, setMethod] = useState<'' | 'cash' | 'card' | 'transfer' | 'other'>('')
  const [busy, setBusy] = useState(false)
  const prop = properties.find(p => p.id === propertyId)

  const lineTotal = (it: Item) => Math.round((Number(it.quantity) || 0) * (Number(it.unit_price) || 0) * 100) / 100
  const total = useMemo(() => items.reduce((s, it) => s + lineTotal(it), 0), [items])
  const valid = items.length > 0 && items.every(it => it.description.trim() && Number(it.quantity) > 0 && it.unit_price !== '' && Number(it.unit_price) >= 0) && total > 0
    && (type === 'F2' ? total <= limit : customer.customer_name.trim() && customer.customer_tax_id.trim())

  const set = (k: number, patch: Partial<Item>) => setItems(items.map((it, j) => j === k ? { ...it, ...patch } : it))
  const addProduct = (p: Product) => {
    const k = items.findIndex(it => it.description === p.name && it.unit_price === p.price)
    if (k >= 0) return set(k, { quantity: String((Number(items[k].quantity) || 0) + 1) })
    const item = { description: p.name, quantity: '1', unit_price: p.price, category: p.category in categories ? p.category : 'otros' }
    setItems(items.length === 1 && !items[0].description && !items[0].unit_price ? [item] : [...items, item])
  }

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setBusy(true)
    router.post('/invoices', {
      property_id: propertyId, type, lines: items, payment_method: method === 'cash' && !prop?.cash_open ? null : method || null,
      ...(type === 'F1' ? customer : {}),
    }, { onFinish: () => setBusy(false) })
  }

  if (properties.length === 0) {
    return <Layout title={t('Nueva factura')}><section className="settings"><p className="muted">{t('Ningún alojamiento tuyo tiene sociedad fiscal asignada.')}</p></section></Layout>
  }

  return (
    <Layout title={t('Nueva factura')}>
      <form className="settings wide stack" onSubmit={submit}>
        <p><Link href="/invoices" className="btn ghost">← {t('Facturas')}</Link></p>
        <p className="small muted">{t('Venta sin reserva: bar, tienda o un servicio suelto. Para lo consumido por un huésped, cárgalo en su reserva y factúralo desde la ficha.')}</p>

        {properties.length > 1 && (
          <label><Req>{t('Alojamiento')}</Req>
            <select value={propertyId} onChange={e => { setPropertyId(e.target.value); if (method === 'cash') setMethod('') }}>
              {properties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          </label>
        )}

        {prop && prop.products.length > 0 && (
          <div className="stack">
            <small className="muted">{t('Productos del catálogo')}</small>
            <div className="row gap wrap">
              {prop.products.map(p => <button key={p.id} type="button" className="btn ghost sm" onClick={() => addProduct(p)}>{p.name} · {eur(p.price)}</button>)}
            </div>
          </div>
        )}

        <table className="data">
          <thead><tr><th>{t('Concepto')}</th><th>{t('Categoría (IVA)')}</th><th className="num">{t('Cant.')}</th><th className="num">{t('Precio (IVA incl.)')}</th><th className="num">{t('Importe')}</th><th /></tr></thead>
          <tbody>
            {items.map((it, k) => (
              <tr key={k}>
                <td style={{ minWidth: 220 }}><input style={{ width: '100%' }} value={it.description} maxLength={200} aria-label={t('Concepto')} required onChange={e => set(k, { description: e.target.value })} /></td>
                <td>
                  <select style={{ minWidth: 170 }} value={it.category} aria-label={t('Categoría')} onChange={e => set(k, { category: e.target.value })}>
                    {Object.entries(categories).map(([key, c]) => <option key={key} value={key}>{c.label} ({c.vat} %)</option>)}
                  </select>
                </td>
                <td className="num"><input type="number" min="0.01" step="0.01" value={it.quantity} aria-label={t('Cantidad')} required onChange={e => set(k, { quantity: e.target.value })} /></td>
                <td className="num"><input type="number" min="0" step="0.01" value={it.unit_price} aria-label={t('Precio')} required onChange={e => set(k, { unit_price: e.target.value })} /></td>
                <td className="num">{eur(lineTotal(it))}</td>
                <td>{items.length > 1 && <button type="button" className="btn ghost sm" aria-label={t('Quitar línea')} onClick={() => setItems(items.filter((_, j) => j !== k))}>×</button>}</td>
              </tr>
            ))}
          </tbody>
          <tfoot><tr><td colSpan={4}><button type="button" className="btn ghost sm" onClick={() => setItems([...items, blank()])}>+ {t('Añadir línea')}</button></td><td className="num"><b>{eur(total)}</b></td><td /></tr></tfoot>
        </table>
        {Object.keys(errors).filter(k => k.startsWith('lines')).slice(0, 1).map(k => <p key={k} className="err">{errors[k]}</p>)}

        <div className="row gap" role="radiogroup" aria-label={t('Tipo de factura')}>
          <label className="check"><input type="radio" checked={type === 'F2'} onChange={() => setType('F2')} /> {t('Simplificada (sin datos del cliente)')}</label>
          <label className="check"><input type="radio" checked={type === 'F1'} onChange={() => setType('F1')} /> {t('Completa (con NIF del cliente)')}</label>
        </div>
        {type === 'F2' && total > limit && <p className="err">{t('La factura simplificada no puede superar 3.000 €: emite una factura completa.')}</p>}
        {type === 'F1' && (
          <div className="grid2">
            <label><Req>{t('Nombre o razón social')}</Req><input value={customer.customer_name} maxLength={160} onChange={e => setCustomer({ ...customer, customer_name: e.target.value })} />{errors.customer_name && <small className="err">{errors.customer_name}</small>}</label>
            <label><Req>{t('NIF')}</Req><input value={customer.customer_tax_id} maxLength={20} onChange={e => setCustomer({ ...customer, customer_tax_id: e.target.value.toUpperCase() })} />{errors.customer_tax_id && <small className="err">{errors.customer_tax_id}</small>}</label>
            <label>{t('Dirección')}<input value={customer.customer_address} maxLength={200} onChange={e => setCustomer({ ...customer, customer_address: e.target.value })} /></label>
            <label>{t('País (código ISO)')}<input value={customer.customer_country} maxLength={2} onChange={e => setCustomer({ ...customer, customer_country: e.target.value.toUpperCase() })} /></label>
          </div>
        )}

        <fieldset className="stack">
          <legend>{t('Cobro')}</legend>
          <div className="seg" role="radiogroup">
            {([['', t('Sin apuntar')], ['cash', t('Efectivo')], ['card', t('Tarjeta (datáfono)')], ['transfer', t('Transferencia')], ['other', t('Otro')]] as const).map(([k, label]) => (
              <button type="button" key={k} role="radio" aria-checked={method === k} disabled={k === 'cash' && !prop?.cash_open}
                className={`btn ghost ${method === k ? 'on' : ''}`} onClick={() => setMethod(k)}>{label}</button>
            ))}
          </div>
          <p className="small muted">
            {method === ''
              ? t('El cobro no se apunta: la factura queda emitida sin más.')
              : prop?.cash_open
                ? t('Se apunta en tu caja abierta en este alojamiento y en el informe de caja.')
                : t('No tienes la caja abierta aquí: el cobro va al informe de caja, pero no a ningún turno.')}
            {!prop?.cash_open && <> {t('Para cobrar en efectivo, abre tu caja en este alojamiento.')}</>}
          </p>
          {errors.payment_method && <small className="err">{errors.payment_method}</small>}
        </fieldset>

        <div className="row gap">
          <button className="btn primary" disabled={busy || !valid}>{t('Emitir factura de :total', { total: eur(total) })}</button>
          <Link href="/invoices" className="btn ghost">{t('Cancelar')}</Link>
        </div>
      </form>
    </Layout>
  )
}
