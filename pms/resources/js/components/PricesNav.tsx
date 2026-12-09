import { Link, router } from '@inertiajs/react'
import { useState } from 'react'
import SettingsTabs from './SettingsTabs'
import { useCan } from './useCan'
import { lazy, t } from '../i18n'
import type { PropertyRef } from '../lib'

/** Datos que comparten las pestañas de Precios. */
export interface PriceSeasonRow { id: string; name: string; color: string; days: number }
export interface PriceType {
  id: string; name: string; capacity: number; base_rate: string; extra_adult: string; extra_child: string
  included_guests: number; units: number
}
export interface PricesCommon {
  properties: PropertyRef[]
  property: { id: string; name: string; weekend_percent: string }
  seasons: PriceSeasonRow[]
  unit_types: PriceType[]
}

const SUBTABS = lazy({ temporadas: 'Temporadas', tarifas: 'Tarifas', restricciones: 'Restricciones', costes: 'Costes', comparador: 'Comparador', calendario: 'Calendario' })
type SubTab = keyof typeof SUBTABS
const HREF: Record<SubTab, string> = {
  temporadas: '/configuracion/precios', tarifas: '/configuracion/precios/tarifas',
  restricciones: '/configuracion/precios/restricciones', costes: '/configuracion/precios/costes', comparador: '/configuracion/precios/comparador', calendario: '/configuracion/precios/calendario',
}

export const formOpts = { preserveScroll: true, preserveState: true }
export const num = (v: string) => v.replace(',', '.')
export const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)

/**
 * Cabecera de Precios: pestañas de Configuración (si se tiene acceso), las de
 * Precios (Temporadas, Tarifas, Costes, Calendario) y el alojamiento.
 */
export default function PricesNav({ current, properties, propertyId }: { current: SubTab; properties?: PropertyRef[]; propertyId?: string }) {
  const can = useCan()
  const withProperty = (href: string) => (propertyId && current !== 'calendario' ? `${href}?property=${propertyId}` : href)
  return (
    <>
      {can('settings') && <SettingsTabs current="precios" />}
      <div className="prices-nav">
        <nav className="seg" aria-label={t('Precios')}>
          {(Object.keys(SUBTABS) as SubTab[]).map(k => (
            <Link key={k} href={k === 'calendario' ? HREF[k] : withProperty(HREF[k])} className={`btn ghost sm ${current === k ? 'on' : ''}`} aria-current={current === k ? 'page' : undefined}>{SUBTABS[k]}</Link>
          ))}
        </nav>
        {properties && properties.length > 1 && (
          <label className="row gap">{t('Alojamiento')}
            <select value={propertyId} onChange={e => router.get(window.location.pathname, { property: e.target.value }, { preserveScroll: true })} style={{ width: 'auto' }}>
              {properties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          </label>
        )}
        <small className="muted">{t('Precio por tipología, tarifa y fecha (estándar ARI), el mismo que va a los canales.')}</small>
      </div>
    </>
  )
}

/** Borrar en dos pasos, sin diálogo del navegador. */
export function DeleteButton({ url, label }: { url: string; label: string }) {
  const [sure, setSure] = useState(false)
  return sure
    ? <><button type="button" className="btn danger sm" onClick={() => router.delete(url, { ...formOpts, onFinish: () => setSure(false) })}>{t('Sí, borrar')}</button><button type="button" className="btn ghost sm" onClick={() => setSure(false)}>{t('No')}</button></>
    : <button type="button" className="btn ghost sm" onClick={() => setSure(true)} aria-label={label}>{t('Borrar')}</button>
}
