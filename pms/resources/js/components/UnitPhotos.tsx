import { router } from '@inertiajs/react'
import { useEffect, useRef, useState } from 'react'
import { t, tn } from '../i18n'
import { confirmThen } from './confirm'

export interface Photo { id: string; url: string; thumb: string; width: number; height: number }

const MAX = 20
const opts = { preserveScroll: true, preserveState: true }

/** Fotos de una unidad en configuración: subir varias, ordenar (la primera es la portada) y borrar. */
export function UnitPhotosPanel({ unitId, unitName, photos }: { unitId: string; unitName: string; photos: Photo[] }) {
  const input = useRef<HTMLInputElement>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const left = MAX - photos.length

  const upload = (files: FileList | null) => {
    if (!files?.length) return
    if (files.length > left) { setError(tn(left, 'Solo cabe :n foto más.', 'Solo caben :n fotos más.')); return }
    setError(null)
    router.post(`/configuracion/unidades/${unitId}/fotos`, { photos: Array.from(files) }, {
      ...opts, forceFormData: true,
      onStart: () => setBusy(true),
      onFinish: () => { setBusy(false); if (input.current) input.current.value = '' },
      onError: e => setError(Object.values(e)[0] ?? t('No se han podido subir las fotos.')),
    })
  }

  return (
    <div className="photos-panel">
      {photos.length === 0 && <p className="muted small">{t('Sin fotos. La primera que subas será la portada.')}</p>}
      {photos.length > 0 && (
        <ol className="photos-grid">
          {photos.map((p, i) => (
            <li key={p.id}>
              <a href={p.url} target="_blank" rel="noreferrer"><img src={p.thumb} alt={t(':name, foto :n', { name: unitName, n: i + 1 })} loading="lazy" /></a>
              {i === 0 && <span className="photo-cover">{t('Portada')}</span>}
              <div className="photo-tools">
                <button type="button" className="icon-btn" disabled={i === 0} aria-label={t('Mover la foto :n antes', { n: i + 1 })} onClick={() => router.patch(`/configuracion/fotos/${p.id}/orden`, { direction: 'up' }, opts)}>◀</button>
                <button type="button" className="icon-btn" disabled={i === photos.length - 1} aria-label={t('Mover la foto :n después', { n: i + 1 })} onClick={() => router.patch(`/configuracion/fotos/${p.id}/orden`, { direction: 'down' }, opts)}>▶</button>
                <button type="button" className="icon-btn" aria-label={t('Borrar la foto :n', { n: i + 1 })} onClick={() => confirmThen(t('¿Borrar esta foto?'), { title: t('Borrar foto'), confirm: t('Borrar'), danger: true }, () => router.delete(`/configuracion/fotos/${p.id}`, opts))}>✕</button>
              </div>
            </li>
          ))}
        </ol>
      )}
      <div className="row gap">
        <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" multiple hidden onChange={e => upload(e.target.files)} />
        <button type="button" className="btn sm" disabled={busy || left <= 0} onClick={() => input.current?.click()}>
          {busy ? t('Subiendo…') : t('Añadir fotos')}
        </button>
        <small className="muted">{t('JPG, PNG o WebP, hasta 15 MB cada una. :n de :max.', { n: photos.length, max: MAX })}</small>
      </div>
      {error && <p className="err small">{error}</p>}
    </div>
  )
}

/** Portada de una tipología en el motor de reservas; al pulsarla, galería a pantalla completa. */
export function PhotoCover({ photos, name }: { photos: Photo[]; name: string }) {
  const [open, setOpen] = useState<number | null>(null)
  if (photos.length === 0) return null
  return (
    <>
      <button type="button" className="offer-cover" onClick={() => setOpen(0)} aria-label={t('Ver las fotos de :name', { name })}>
        <img src={photos[0].thumb} alt={name} loading="lazy" />
        {photos.length > 1 && <span>{tn(photos.length, ':n foto', ':n fotos')}</span>}
      </button>
      {open !== null && <Gallery photos={photos} name={name} start={open} onClose={() => setOpen(null)} />}
    </>
  )
}

function Gallery({ photos, name, start, onClose }: { photos: Photo[]; name: string; start: number; onClose: () => void }) {
  const [i, setI] = useState(start)
  const go = (d: number) => setI(n => (n + d + photos.length) % photos.length)
  useEffect(() => {
    const key = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose()
      else if (e.key === 'ArrowRight') go(1)
      else if (e.key === 'ArrowLeft') go(-1)
    }
    window.addEventListener('keydown', key)
    return () => window.removeEventListener('keydown', key)
  })
  const p = photos[i]
  return (
    <div className="overlay center gallery" role="dialog" aria-modal="true" aria-label={t('Fotos de :name', { name })} onClick={onClose}>
      <figure onClick={e => e.stopPropagation()}>
        <img src={p.url} alt={t(':name, foto :n', { name, n: i + 1 })} width={p.width} height={p.height} />
        <figcaption>{name} · {i + 1} / {photos.length}</figcaption>
        {photos.length > 1 && <>
          <button type="button" className="gallery-nav prev" aria-label={t('Foto anterior')} onClick={() => go(-1)}>‹</button>
          <button type="button" className="gallery-nav next" aria-label={t('Foto siguiente')} onClick={() => go(1)}>›</button>
        </>}
        <button type="button" className="gallery-close" aria-label={t('Cerrar')} onClick={onClose} autoFocus>✕</button>
      </figure>
    </div>
  )
}
