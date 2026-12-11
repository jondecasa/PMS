import { useEffect, useId, useMemo, useState } from 'react'
import { t } from '../i18n'

type Municipality = { code: string; name: string; province: string; key: string }

/** Lista del INE (public/data/ine-municipios.json): se descarga una vez y se busca en el navegador. */
let cache: Promise<Municipality[]> | null = null
const normalize = (s: string) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9ñ ]+/g, ' ').trim()

export function loadMunicipalities(): Promise<Municipality[]> {
  cache ??= fetch('/data/ine-municipios.json?v=2025')
    .then(r => r.json())
    .then((d: { provinces: Record<string, string>; municipalities: [string, string][] }) =>
      d.municipalities.map(([code, name]) => ({ code, name, province: d.provinces[code.slice(0, 2)] ?? '', key: normalize(name) })))
    .catch(e => { cache = null; throw e })
  return cache
}

/**
 * Buscador de municipios del INE para el domicilio en España: se escribe el
 * nombre (o el código) y se elige de la lista. Guarda el código de 5 cifras
 * que pide SES.Hospedajes. Con el código postal del huésped, primero los de
 * su provincia (las dos primeras cifras del código postal son la provincia).
 */
export default function MunicipalityPicker({ code, onChange, postalCode = '' }: { code: string; onChange: (code: string) => void; postalCode?: string }) {
  const [all, setAll] = useState<Municipality[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [query, setQuery] = useState<string | null>(null) // null = muestra el elegido
  const [active, setActive] = useState(0)
  const listId = useId()

  useEffect(() => { loadMunicipalities().then(setAll).catch(() => setFailed(true)) }, [])

  const selected = all?.find(m => m.code === code)
  const province = /^\d{2}/.test(postalCode) ? postalCode.slice(0, 2) : ''

  const results = useMemo(() => {
    if (!all || query === null) return []
    const q = normalize(query)
    if (q.length < 2) return []
    if (/^\d+$/.test(q)) return all.filter(m => m.code.startsWith(q)).slice(0, 12)
    const score = (m: Municipality) => {
      const at = m.key.indexOf(q)
      if (at < 0) return -1
      // Primero los que empiezan por lo escrito, luego los que lo tienen al principio de una palabra.
      const rank = at === 0 ? 0 : m.key[at - 1] === ' ' ? 1 : 2
      return rank * 2 + (province && m.code.startsWith(province) ? 0 : 1)
    }
    return all.map(m => [score(m), m] as const).filter(([s]) => s >= 0)
      .sort((a, b) => a[0] - b[0] || a[1].name.length - b[1].name.length || a[1].name.localeCompare(b[1].name))
      .slice(0, 12).map(([, m]) => m)
  }, [all, query, province])

  const pick = (m: Municipality) => { onChange(m.code); setQuery(null); setActive(0) }
  const label = selected ? `${selected.name} (${selected.province}) · ${selected.code}` : code

  if (failed) {
    // Sin la lista (sin conexión): se escribe el código a mano.
    return <input value={code} maxLength={5} inputMode="numeric" placeholder="28079" onChange={e => onChange(e.target.value.replace(/\D/g, '').slice(0, 5))} />
  }

  return (
    <div className="holder-field">
      <input
        value={query ?? label}
        placeholder={all ? t('Busca el municipio: Madrid, Sant Cugat…') : t('Cargando municipios…')}
        autoComplete="off" role="combobox" aria-expanded={results.length > 0} aria-controls={listId} aria-autocomplete="list"
        onFocus={e => { if (query === null && !selected) setQuery(e.target.value) }}
        onChange={e => { setQuery(e.target.value); setActive(0); if (code) onChange('') }}
        onBlur={() => setTimeout(() => setQuery(null), 150)}
        onKeyDown={e => {
          if (!results.length) return
          if (e.key === 'ArrowDown') { e.preventDefault(); setActive(i => Math.min(i + 1, results.length - 1)) }
          if (e.key === 'ArrowUp') { e.preventDefault(); setActive(i => Math.max(i - 1, 0)) }
          if (e.key === 'Enter') { e.preventDefault(); pick(results[active]) }
          if (e.key === 'Escape') setQuery(null)
        }}
      />
      {results.length > 0 && (
        <ul className="customer-results" id={listId} role="listbox">
          {results.map((m, i) => (
            <li key={m.code} role="option" aria-selected={i === active}>
              <button type="button" className={i === active ? 'on' : ''} onMouseDown={e => e.preventDefault()} onClick={() => pick(m)}>
                <span><b>{m.name}</b></span>
                <small className="muted">{m.province} · {m.code}</small>
              </button>
            </li>
          ))}
        </ul>
      )}
      {query !== null && all && normalize(query).length >= 2 && !results.length && <small className="err">{t('Ningún municipio con ese nombre.')}</small>}
    </div>
  )
}
