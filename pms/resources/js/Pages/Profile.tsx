import { useForm } from '@inertiajs/react'
import Layout from '../components/Layout'
import { t } from '../i18n'

interface Props {
  profile: { name: string; email: string; role: string; locale: string }
  locales: Record<string, string>
}

const Err = ({ m }: { m?: string }) => (m ? <span className="err">{m}</span> : null)

/** Perfil propio: nombre, idioma de la aplicación y contraseña. */
export default function Profile({ profile, locales }: Props) {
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
            <label>{t('Nombre')}<input value={f.data.name} onChange={e => f.setData('name', e.target.value)} /><Err m={f.errors.name} /></label>
            <label>{t('Idioma')}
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
            <label className="span2">{t('Contraseña actual')}
              <input type="password" autoComplete="current-password" value={pw.data.current_password} onChange={e => pw.setData('current_password', e.target.value)} />
              <Err m={pw.errors.current_password} />
            </label>
            <label>{t('Nueva contraseña')}
              <input type="password" autoComplete="new-password" value={pw.data.password} onChange={e => pw.setData('password', e.target.value)} placeholder={t('Mínimo 10 caracteres')} />
              <Err m={pw.errors.password} />
            </label>
            <label>{t('Repite la nueva contraseña')}
              <input type="password" autoComplete="new-password" value={pw.data.password_confirmation} onChange={e => pw.setData('password_confirmation', e.target.value)} />
            </label>
          </div>
          <div className="row gap">
            <button className="btn primary" disabled={pw.processing || !pw.data.current_password || !pw.data.password}>{t('Cambiar contraseña')}</button>
          </div>
        </form>
      </section>
    </Layout>
  )
}
