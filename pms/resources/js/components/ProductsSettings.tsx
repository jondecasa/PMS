import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { CHARGE_CATEGORIES, eur, type ChargeCategory, type Product } from '../lib'
import { t } from '../i18n'
import Req from './Req'
import { confirmThen } from './confirm'

export interface ProductsData {
  pricing: Record<Product['pricing'], string>
  meals: Record<NonNullable<Product['meal']>, string>
  properties: { id: string; name: string; products: Product[] }[]
}

const opts = { preserveScroll: true, preserveState: true }

/**
 * Pestaña «Productos» de Configuración: el catálogo de extras de cada
 * alojamiento. Son los botones de cargo rápido de la ficha y, los marcados
 * «En la web», los extras que el huésped puede añadir al reservar.
 */
export default function ProductsSettings({ data }: { data: ProductsData }) {
  const [propId, setPropId] = useState(data.properties[0]?.id ?? '')
  const [editing, setEditing] = useState<string | null>(null)
  const p = data.properties.find(x => x.id === propId) ?? data.properties[0]
  if (!p) return <section className="settings"><p className="muted">{t('Primero da de alta un alojamiento.')}</p></section>

  return (
    <section className="settings">
      <p className="muted">{t('Desayuno, parking, cuna, late check-out… Cada producto es un botón de cargo rápido en la ficha de la reserva. Los marcados «En la web» se ofrecen al reservar en el motor de reservas y se suman al pago. Cambiar o borrar un producto no toca lo ya cargado ni facturado.')}</p>
      {data.properties.length > 1 && (
        <div className="seg tabs" role="tablist">
          {data.properties.map(x => <button key={x.id} role="tab" aria-selected={x.id === p.id} className={`btn ghost ${x.id === p.id ? 'on' : ''}`} onClick={() => { setPropId(x.id); setEditing(null) }}>{x.name} <small className="muted">{x.products.length}</small></button>)}
        </div>
      )}
      <div className="card">
        <header className="row between"><h3>{p.name}</h3>{editing !== 'new' && <button className="btn primary sm" onClick={() => setEditing('new')}>{t('Añadir producto')}</button>}</header>
        {editing === 'new' && <ProductForm key={`new-${p.id}`} propertyId={p.id} pricing={data.pricing} meals={data.meals} onDone={() => setEditing(null)} />}
        {p.products.length === 0 && editing !== 'new'
          ? <p className="muted small">{t('Sin productos todavía. En la ficha solo se podrán añadir cargos a mano.')}</p>
          : p.products.length > 0 && (
            <table className="data products-table">
              <thead><tr><th className="ord" /><th>{t('Producto')}</th><th>{t('Categoría')}</th><th className="num">{t('Precio (IVA incl.)')}</th><th>{t('Dónde')}</th><th /></tr></thead>
              <tbody>
                {p.products.map((x, i) => editing === x.id ? (
                  <tr key={x.id}><td colSpan={6}><ProductForm product={x} propertyId={p.id} pricing={data.pricing} meals={data.meals} onDone={() => setEditing(null)} /></td></tr>
                ) : (
                  <tr key={x.id} className={x.active ? '' : 'voided'}>
                    <td className="ord">
                      <button className="icon-btn" disabled={i === 0} aria-label={t('Subir :name', { name: x.name })} onClick={() => router.patch(`/configuracion/productos/${x.id}/orden`, { direction: 'up' }, opts)}>▲</button>
                      <button className="icon-btn" disabled={i === p.products.length - 1} aria-label={t('Bajar :name', { name: x.name })} onClick={() => router.patch(`/configuracion/productos/${x.id}/orden`, { direction: 'down' }, opts)}>▼</button>
                    </td>
                    <td><div className="prod-cell">{x.image && <img src={x.image} alt="" className="prod-thumb" />}<span><b>{x.name}</b>{x.description && <><br /><small className="muted">{x.description}</small></>}</span></div></td>
                    <td>{CHARGE_CATEGORIES[x.category].label} <span className="muted small">· {t('IVA :rate %', { rate: x.vat_rate })}</span></td>
                    <td className="num"><b>{eur(x.price)}</b><br /><small className="muted">{data.pricing[x.pricing]}</small></td>
                    <td>
                      {!x.active ? <span className="muted small">{t('Desactivado')}</span> : (
                        <><span className="ok-tag">{t('Ficha')}</span>{x.online && <> <span className="ok-tag">{t('En la web')}</span></>}{x.online && x.upsell && <> <span className="ok-tag hot">{t('Destacado')}</span></>}</>
                      )}
                    </td>
                    <td className="num nowrap">
                      <button className="btn sm ghost" onClick={() => setEditing(x.id)}>{t('Editar')}</button>
                      <button className="btn sm ghost" onClick={() => confirmThen(t('¿Borrar :name? Los cargos ya hechos no cambian.', { name: x.name }), { title: t('Borrar producto'), confirm: t('Borrar'), danger: true }, () => router.delete(`/configuracion/productos/${x.id}`, opts))}>{t('Borrar')}</button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
      </div>
    </section>
  )
}

function ProductForm({ product: x, propertyId, pricing, meals, onDone }: { product?: Product; propertyId: string; pricing: ProductsData['pricing']; meals: ProductsData['meals']; onDone: () => void }) {
  const f = useForm({
    name: x?.name ?? '', description: x?.description ?? '', category: x?.category ?? ('restauracion' as ChargeCategory),
    price: x?.price ?? '', pricing: x?.pricing ?? ('unit' as Product['pricing']), active: x?.active ?? true, online: x?.online ?? false,
    meal: (x?.meal ?? '') as Product['meal'] | '',
    upsell: x?.upsell ?? false, max_quantity: x?.max_quantity ?? 1,
  })
  const photo = useForm<{ image: File | null }>({ image: null })
  const upload = (file: File | undefined) => {
    if (!file || !x) return
    photo.setData('image', file)
    photo.transform(() => ({ image: file }))
    photo.post(`/configuracion/productos/${x.id}/foto`, { ...opts, forceFormData: true })
  }
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    f.transform(d => ({ ...d, price: String(d.price).replace(',', '.'), meal: d.meal || null }))
    if (x) f.put(`/configuracion/productos/${x.id}`, { ...opts, onSuccess: onDone })
    else f.post(`/configuracion/productos/${propertyId}`, { ...opts, onSuccess: onDone })
  }
  return (
    <form className="panel-form product-form" onSubmit={submit}>
      <label className="span2"><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} placeholder={t('p. ej. Desayuno buffet')} maxLength={80} autoFocus />{f.errors.name && <span className="err">{f.errors.name}</span>}</label>
      <label className="span2">{t('Descripción (se ve en la web)')}<input value={f.data.description} onChange={e => f.setData('description', e.target.value)} maxLength={300} placeholder={t('Opcional')} /></label>
      <label><Req>{t('Categoría')}</Req>
        <select value={f.data.category} onChange={e => f.setData('category', e.target.value as ChargeCategory)}>
          {Object.entries(CHARGE_CATEGORIES).map(([k, v]) => <option key={k} value={k}>{v.label} ({t('IVA :rate %', { rate: v.vat })})</option>)}
        </select>
      </label>
      <label><Req>{t('Precio (IVA incl.)')}</Req><input inputMode="decimal" value={f.data.price} onChange={e => f.setData('price', e.target.value)} placeholder="0,00" />{f.errors.price && <span className="err">{f.errors.price}</span>}</label>
      <label><Req>{t('Se cobra')}</Req>
        <select value={f.data.pricing} onChange={e => f.setData('pricing', e.target.value as Product['pricing'])}>
          {Object.entries(pricing).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </select>
      </label>
      <label>{t('Es una comida')}
        <select value={f.data.meal ?? ''} onChange={e => f.setData('meal', e.target.value as Product['meal'] | '')} title={t('Cuenta en el informe de régimen (Informes → Régimen).')}>
          <option value="">{t('No')}</option>
          {Object.entries(meals).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </select>
      </label>
      <div className="checks">
        <label className="check"><input type="checkbox" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} /> {t('Activo')}</label>
        <label className="check"><input type="checkbox" checked={f.data.online} onChange={e => f.setData('online', e.target.checked)} /> {t('Ofrecer al reservar en la web')}</label>
        {f.data.online && (
          <label className="check" title={t('Al elegir habitación en la web sale una ventana con los productos destacados para añadirlos de un clic.')}>
            <input type="checkbox" checked={f.data.upsell} onChange={e => f.setData('upsell', e.target.checked)} /> {t('Destacarlo en la ventana de «Completa tu estancia»')}
          </label>
        )}
      </div>
      {f.data.online && f.data.pricing === 'unit' && (
        <label>{t('Unidades que puede pedir el huésped')}
          <input type="number" min={1} max={20} value={f.data.max_quantity} onChange={e => f.setData('max_quantity', Math.min(20, Math.max(1, +e.target.value || 1)))} />
          <small className="muted">{t('Por ejemplo, hasta 2 botellas de cava o 1 cuna.')}</small>
        </label>
      )}
      {f.data.online && (
        <div className="prod-photo">
          {x?.image ? <img src={x.image} alt="" className="prod-thumb lg" /> : <span className="prod-thumb lg empty" aria-hidden>📷</span>}
          {x ? (
            <span className="row gap wrap">
              <label className="btn ghost sm">{photo.processing ? t('Subiendo…') : x.image ? t('Cambiar foto') : t('Subir foto')}<input type="file" accept="image/jpeg,image/png,image/webp" hidden onChange={e => upload(e.target.files?.[0])} /></label>
              {x.image && <button type="button" className="btn ghost sm" onClick={() => router.delete(`/configuracion/productos/${x.id}/foto`, opts)}>{t('Quitar foto')}</button>}
              {photo.errors.image && <span className="err">{photo.errors.image}</span>}
            </span>
          ) : <small className="muted">{t('Guarda el producto para poder subir su foto.')}</small>}
        </div>
      )}
      <div className="row gap span2">
        <button className="btn primary sm" disabled={f.processing}>{x ? t('Guardar') : t('Añadir')}</button>
        <button type="button" className="btn ghost sm" onClick={onDone}>{t('Cancelar')}</button>
      </div>
    </form>
  )
}
