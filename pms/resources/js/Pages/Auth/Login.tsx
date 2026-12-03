import { Head, useForm } from '@inertiajs/react'
import { t } from '../../i18n'
import LangSwitch from '../../components/LangSwitch'

/** Inicio de sesión en el subdominio del alojamiento. */
export default function Login({ tenant, demo }: { tenant: { name: string; slug: string }; demo: boolean }) {
  const form = useForm({ email: '', password: '', remember: false })

  return (
    <div className="auth">
      <Head title={t('Entrar · :name', { name: tenant.name })} />
      <LangSwitch className="lang-corner" />
      <form className="auth-card" onSubmit={e => { e.preventDefault(); form.post('/login', { onFinish: () => form.reset('password') }) }}>
        <span className="logo big" aria-hidden>
          <svg viewBox="0 0 32 32"><rect width="32" height="32" rx="9" fill="currentColor" /><path d="M8 22V12l8-5 8 5v10h-5v-6h-6v6z" fill="#fff" /></svg>
        </span>
        <h1>{tenant.name}</h1>
        <p className="muted">{t('Recepción')}</p>
        <label>{t('Email')}
          <input type="email" value={form.data.email} onChange={e => form.setData('email', e.target.value)} autoComplete="username" autoFocus />
        </label>
        <label>{t('Contraseña')}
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
