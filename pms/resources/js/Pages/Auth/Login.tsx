import { Head, useForm } from '@inertiajs/react'
import { t } from '../../i18n'
import LangSwitch from '../../components/LangSwitch'
import { BRAND, Logo } from '../../brand'
import Req from '../../components/Req'

/** Inicio de sesión en el subdominio del alojamiento. */
export default function Login({ tenant, demo }: { tenant: { name: string; slug: string }; demo: boolean }) {
  const form = useForm({ email: '', password: '', remember: false })

  return (
    <div className="auth">
      <Head title={t('Entrar · :name', { name: tenant.name })} />
      <LangSwitch className="lang-corner" />
      <form className="auth-card" onSubmit={e => { e.preventDefault(); form.post('/login', { onFinish: () => form.reset('password') }) }}>
        <div className="auth-brand"><Logo className="logo big" /><b>{BRAND}</b></div>
        <h1>{tenant.name}</h1>
        <p className="muted">{t('Recepción')}</p>
        <label><Req>{t('Email')}</Req>
          <input type="email" value={form.data.email} onChange={e => form.setData('email', e.target.value)} autoComplete="username" autoFocus />
        </label>
        <label><Req>{t('Contraseña')}</Req>
          <input type="password" value={form.data.password} onChange={e => form.setData('password', e.target.value)} autoComplete="current-password" />
        </label>
        {form.errors.email && <p className="err" role="alert">{form.errors.email}</p>}
        <label className="check">
          <input type="checkbox" checked={form.data.remember} onChange={e => form.setData('remember', e.target.checked)} /> {t('Recordarme en este equipo')}
        </label>
        <button className="btn primary block" disabled={form.processing}>{t('Entrar')}</button>
        {demo && <p className="muted small">{t('Demo:')} recepcion@{tenant.slug}.test / password</p>}
      </form>
    </div>
  )
}
