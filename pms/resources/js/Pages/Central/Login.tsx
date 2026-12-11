import { Head, useForm } from '@inertiajs/react'
import { t } from '../../i18n'
import LangSwitch from '../../components/LangSwitch'
import { BRAND, Logo } from '../../brand'
import Req from '../../components/Req'

/** Entrada común: elegir el alojamiento y saltar a su subdominio (y a su celda). */
export default function CentralLogin({ domain, demo }: { domain: string; demo: boolean }) {
  const form = useForm({ slug: '' })

  return (
    <div className="auth">
      <Head title={t('Entrar')} />
      <LangSwitch className="lang-corner" />
      <form className="auth-card" onSubmit={e => { e.preventDefault(); form.post('/sign-in') }}>
        <div className="auth-brand"><Logo className="logo big" /><b>{BRAND}</b></div>
        <h1>{t('Entra en tu recepción')}</h1>
        <p className="muted">{t('Escribe el identificador de tu alojamiento.')}</p>
        <label><Req>{t('Alojamiento')}</Req>
          <span className="slug-input">
            <input value={form.data.slug} onChange={e => form.setData('slug', e.target.value.toLowerCase())} placeholder="olivar" autoFocus autoCapitalize="none" spellCheck={false} />
            <span className="muted">.{domain}</span>
          </span>
        </label>
        {form.errors.slug && <p className="err" role="alert">{form.errors.slug}</p>}
        <button className="btn primary block" disabled={form.processing || !form.data.slug}>{t('Continuar')}</button>
        {demo && <p className="muted small">{t('Demo:')} <code>olivar</code> {t('o')} <code>hostal-mar</code></p>}
      </form>
    </div>
  )
}
