import { Head, Link, usePage } from '@inertiajs/react'
import Layout from '../components/Layout'
import { BRAND } from '../brand'
import { t } from '../i18n'
import type { Shared } from '../lib'

/** Textos de cada error; los mismos que las páginas estáticas de resources/views/errors. */
function texts(status: number): { title: string; message: string; reload?: boolean } {
  switch (status) {
    case 403: return { title: t('No tienes acceso'), message: t('Tu usuario no tiene permiso para ver esto. Si crees que debería, pídeselo al propietario de la cuenta.') }
    case 404: return { title: t('No encontramos esta página'), message: t('Puede que el enlace esté mal escrito o que la página ya no exista.') }
    case 429: return { title: t('Demasiados intentos'), message: t('Espera un minuto y vuelve a intentarlo.') }
    case 500: return { title: t('Algo ha fallado'), message: t('Ha ocurrido un error inesperado. Ya lo tenemos registrado; vuelve a intentarlo en unos minutos.'), reload: true }
    default: return { title: t('No se ha podido completar la petición'), message: t('Revisa el enlace o vuelve a la página anterior.') }
  }
}

/**
 * Página de error dentro de la aplicación: con el menú lateral si hay sesión
 * abierta y, si no, en una tarjeta con la marca.
 */
export default function ErrorPage({ status }: { status: number }) {
  const props = usePage<Partial<Shared>>().props
  const x = texts(status)
  const body = (inApp: boolean) => (
    <div className="error-page">
      <svg className="error-mark" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#161816" /><path d="M11 8.5v15" stroke="#fff" strokeWidth="3.6" strokeLinecap="round" /><path d="M11.5 17 21.5 8.5" stroke="#c8694a" strokeWidth="3.6" strokeLinecap="round" /><path d="M15 15.5 21.5 23.5" stroke="#93b39d" strokeWidth="3.6" strokeLinecap="round" /></svg>
      <div className="error-code">{t('Error :code', { code: status })}</div>
      {!inApp && <h1>{x.title}</h1>}
      <p className="muted">{x.message}</p>
      <div className="error-actions">
        {x.reload
          ? <button type="button" className="btn ghost" onClick={() => location.reload()}>{t('Recargar')}</button>
          : <button type="button" className="btn ghost" onClick={() => history.back()}>{t('Volver')}</button>}
        <Link className="btn primary" href="/">{t('Ir al inicio')}</Link>
      </div>
    </div>
  )

  // Con sesión (y los datos del menú), dentro de la aplicación.
  if (props.auth?.user && props.user_properties) {
    return <Layout title={x.title}>{body(true)}</Layout>
  }
  return (
    <main className="error-shell">
      <Head title={x.title} />
      {body(false)}
      <footer className="muted small">{BRAND}</footer>
    </main>
  )
}
