import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import Layout from '../components/Layout'
import { intlLocale, t } from '../i18n'
import Req from '../components/Req'

interface Props {
  profile: { name: string; email: string; role: string; locale: string }
  locales: Record<string, string>
  two_factor: TwoFactorState
}

interface TwoFactorState {
  enabled: boolean; required: boolean; confirmed_at: string | null; recovery_left: number
  setup: { secret: string; qr: string } | null
  recovery_codes: string[] | null
}

const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)

/** Perfil propio: nombre, idioma de la aplicación, contraseña y doble factor. */
export default function Profile({ profile, locales, two_factor }: Props) {
  const f = useForm({ name: profile.name, locale: profile.locale })
  const pw = useForm({ current_password: '', password: '', password_confirmation: '' })

  const save = (e: React.FormEvent) => {
    e.preventDefault()
    const changedLocale = f.data.locale !== profile.locale
    // Con otro idioma se recarga entera: los textos se resuelven al pintar.
    f.put('/perfil', { preserveScroll: true, onSuccess: () => { if (changedLocale) window.location.reload() } })
  }
  const savePassword = (e: React.FormEvent) => {
    e.preventDefault()
    pw.put('/perfil/contrasena', { preserveScroll: true, onSuccess: () => pw.reset() })
  }

  return (
    <Layout title={t('Mi perfil')}>
      <section className="settings narrow">
        <form className="panel-form" onSubmit={save}>
          <h3>{t('Datos')}</h3>
          <div className="grid2">
            <label><Req>{t('Nombre')}</Req><input value={f.data.name} onChange={e => f.setData('name', e.target.value)} /><Err m={f.errors.name} /></label>
            <label><Req>{t('Idioma')}</Req>
              <select value={f.data.locale} onChange={e => f.setData('locale', e.target.value)}>
                {Object.entries(locales).map(([k, label]) => <option key={k} value={k} lang={k}>{label}</option>)}
              </select>
              <Err m={f.errors.locale} />
            </label>
            <label>{t('Email')}<input value={profile.email} disabled /></label>
            <label>{t('Rol')}<input value={profile.role} disabled /></label>
          </div>
          <p className="small muted">{t('El idioma se aplica en toda la aplicación y se recuerda en cualquier dispositivo. El email y el rol los cambia el administrador de la cuenta.')}</p>
          <div className="row gap">
            <button className="btn primary" disabled={f.processing || !f.isDirty}>{t('Guardar')}</button>
          </div>
        </form>

        <form className="panel-form" onSubmit={savePassword}>
          <h3>{t('Cambiar contraseña')}</h3>
          <div className="grid2">
            <label className="span2"><Req>{t('Contraseña actual')}</Req>
              <input type="password" autoComplete="current-password" value={pw.data.current_password} onChange={e => pw.setData('current_password', e.target.value)} />
              <Err m={pw.errors.current_password} />
            </label>
            <label><Req>{t('Nueva contraseña')}</Req>
              <input type="password" autoComplete="new-password" value={pw.data.password} onChange={e => pw.setData('password', e.target.value)} placeholder={t('Mínimo 10 caracteres')} />
              <Err m={pw.errors.password} />
            </label>
            <label><Req>{t('Repite la nueva contraseña')}</Req>
              <input type="password" autoComplete="new-password" value={pw.data.password_confirmation} onChange={e => pw.setData('password_confirmation', e.target.value)} />
            </label>
          </div>
          <div className="row gap">
            <button className="btn primary" disabled={pw.processing || !pw.data.current_password || !pw.data.password}>{t('Cambiar contraseña')}</button>
          </div>
        </form>

        <TwoFactorSection s={two_factor} />
      </section>
    </Layout>
  )
}

/** Doble factor: activar con una app (QR o clave), códigos de recuperación y desactivar. */
function TwoFactorSection({ s }: { s: TwoFactorState }) {
  const pw = useForm({ current_password: '' })
  const code = useForm({ code: '' })
  const [action, setAction] = useState<'start' | 'codes' | 'disable' | null>(null)
  const opts = { preserveScroll: true, onSuccess: () => { pw.reset(); setAction(null) } }
  const withPassword = (e: React.FormEvent) => {
    e.preventDefault()
    if (action === 'start') pw.post('/perfil/doble-factor', opts)
    if (action === 'codes') pw.post('/perfil/doble-factor/codigos', opts)
    if (action === 'disable') pw.delete('/perfil/doble-factor', opts)
  }
  const confirmCode = (e: React.FormEvent) => {
    e.preventDefault()
    code.post('/perfil/doble-factor/confirmar', { preserveScroll: true, onSuccess: () => code.reset() })
  }
  const since = s.confirmed_at ? new Date(s.confirmed_at).toLocaleDateString(intlLocale(), { day: 'numeric', month: 'long', year: 'numeric' }) : ''

  return (
    <div className="panel-form">
      <h3>{t('Doble factor')}</h3>
      <p className="small muted">{t('Al entrar, además de la contraseña, se pide un código de 6 cifras de una app de autenticación del móvil (Google Authenticator, Microsoft Authenticator, 1Password…). Aunque alguien sepa tu contraseña, no podrá entrar sin tu móvil.')}</p>

      {s.recovery_codes && (
        <div className="banner warn-banner">
          <b>{t('Guarda estos códigos de recuperación en un sitio seguro.')}</b>
          <p className="small">{t('Si pierdes el móvil, cada uno te deja entrar una vez. No se vuelven a mostrar.')}</p>
          <div className="recovery-codes">{s.recovery_codes.map(c => <code key={c}>{c}</code>)}</div>
          <button type="button" className="btn ghost sm" onClick={() => navigator.clipboard?.writeText(s.recovery_codes!.join('\n'))}>{t('Copiar')}</button>
        </div>
      )}

      {s.enabled && (
        <p><span className="tag">{t('Activado')}</span> {t('desde el :date · quedan :n códigos de recuperación', { date: since, n: s.recovery_left })}</p>
      )}
      {!s.enabled && !s.setup && (
        <p>{s.required ? <span className="tag warn">{t('Tu administrador lo exige')}</span> : <span className="muted">{t('Desactivado')}</span>}</p>
      )}

      {s.setup && (
        <form className="tfa-setup" onSubmit={confirmCode}>
          <div className="tfa-qr" dangerouslySetInnerHTML={{ __html: s.setup.qr }} />
          <div className="grid1">
            <p className="small">{t('1. Escanea el código con la app. Si no puedes, añade la cuenta a mano con esta clave:')}</p>
            <code className="tfa-secret">{s.setup.secret}</code>
            <label><Req>{t('2. Escribe el código de 6 cifras que te da la app')}</Req>
              <input inputMode="numeric" autoComplete="one-time-code" maxLength={7} className="tfa-code" value={code.data.code} onChange={e => code.setData('code', e.target.value)} autoFocus />
              <Err m={code.errors.code} />
            </label>
            <div className="row gap">
              <button className="btn primary" disabled={code.processing || code.data.code.length < 6}>{t('Activar')}</button>
              <button type="button" className="btn ghost" onClick={() => router.delete('/perfil/doble-factor', { preserveScroll: true })}>{t('Cancelar')}</button>
            </div>
          </div>
        </form>
      )}

      {!s.setup && !action && (
        <div className="row gap">
          {!s.enabled && <button className="btn primary" onClick={() => setAction('start')}>{t('Activar el doble factor')}</button>}
          {s.enabled && <button className="btn ghost" onClick={() => setAction('codes')}>{t('Generar códigos de recuperación nuevos')}</button>}
          {s.enabled && !s.required && <button className="btn ghost" onClick={() => setAction('disable')}>{t('Desactivar')}</button>}
        </div>
      )}
      {action && (
        <form className="row gap wrap" onSubmit={withPassword}>
          <label><Req>{t('Confirma con tu contraseña')}</Req>
            <input type="password" autoComplete="current-password" value={pw.data.current_password} onChange={e => pw.setData('current_password', e.target.value)} autoFocus />
            <Err m={pw.errors.current_password} />
          </label>
          <button className="btn primary" disabled={pw.processing || !pw.data.current_password}>
            {action === 'start' ? t('Continuar') : action === 'codes' ? t('Generar') : t('Desactivar')}
          </button>
          <button type="button" className="btn ghost" onClick={() => { pw.reset(); setAction(null) }}>{t('Cancelar')}</button>
        </form>
      )}
    </div>
  )
}
