import { Head, Link, useForm, usePage } from '@inertiajs/react'
import { t } from '../../i18n'
import LangSwitch from '../../components/LangSwitch'
import { BRAND, Logo } from '../../brand'
import Req from '../../components/Req'
import type { Shared } from '../../lib'

/** Invitación al equipo: la persona elige su contraseña y entra por primera vez. */
export default function Invitation({ tenant, invitee, token }: { tenant: { name: string; slug: string }; invitee: { name: string; email: string } | null; token: string }) {
  const form = useForm({ password: '', password_confirmation: '' })
  const flash = usePage<Shared>().props.flash

  return (
    <div className="auth">
      <Head title={t('Invitación · :name', { name: tenant.name })} />
      <LangSwitch className="lang-corner" />
      {invitee ? (
        <form className="auth-card" onSubmit={e => { e.preventDefault(); form.post(`/invitation/${token}`, { onFinish: () => form.reset() }) }}>
          <div className="auth-brand"><Logo className="logo big" /><b>{BRAND}</b></div>
          <h1>{tenant.name}</h1>
          <p>{t('Hola, :name. Elige tu contraseña para entrar.', { name: invitee.name.split(' ')[0] })}</p>
          <label>{t('Email')}<input type="email" value={invitee.email} readOnly autoComplete="username" /></label>
          <label><Req>{t('Contraseña')}</Req>
            <input type="password" value={form.data.password} onChange={e => form.setData('password', e.target.value)} autoComplete="new-password" placeholder={t('Mínimo 10 caracteres')} autoFocus />
          </label>
          <label><Req>{t('Repite la contraseña')}</Req>
            <input type="password" value={form.data.password_confirmation} onChange={e => form.setData('password_confirmation', e.target.value)} autoComplete="new-password" />
          </label>
          {(form.errors.password || flash?.error) && <p className="err" role="alert">{form.errors.password ?? flash?.error}</p>}
          <button className="btn primary block" disabled={form.processing || form.data.password.length < 10 || form.data.password !== form.data.password_confirmation}>{t('Guardar y entrar')}</button>
        </form>
      ) : (
        <div className="auth-card">
          <div className="auth-brand"><Logo className="logo big" /><b>{BRAND}</b></div>
          <h1>{tenant.name}</h1>
          <p role="alert">{t('El enlace ya no vale: ha caducado o ya se ha usado. Pide que te reenvíen la invitación.')}</p>
          <Link href="/login" className="btn ghost block">{t('Ir a entrar')}</Link>
        </div>
      )}
    </div>
  )
}
