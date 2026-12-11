import { Head, Link, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { t } from '../../i18n'
import LangSwitch from '../../components/LangSwitch'
import { BRAND, Logo } from '../../brand'
import Req from '../../components/Req'

/** Segundo paso al entrar: el código de 6 cifras de la app o uno de recuperación. */
export default function TwoFactor({ tenant, trust_days }: { tenant: { name: string; slug: string }; trust_days: number }) {
  const form = useForm({ code: '', trust: false })
  const [recovery, setRecovery] = useState(false)

  return (
    <div className="auth">
      <Head title={t('Código de acceso · :name', { name: tenant.name })} />
      <LangSwitch className="lang-corner" />
      <form className="auth-card" onSubmit={e => { e.preventDefault(); form.post('/login/codigo', { onFinish: () => form.reset('code') }) }}>
        <div className="auth-brand"><Logo className="logo big" /><b>{BRAND}</b></div>
        <h1>{tenant.name}</h1>
        <p className="muted">{recovery
          ? t('Escribe uno de tus códigos de recuperación. Cada código vale una sola vez.')
          : t('Abre tu app de autenticación y escribe el código de 6 cifras.')}</p>
        <label><Req>{recovery ? t('Código de recuperación') : t('Código')}</Req>
          <input
            value={form.data.code} onChange={e => form.setData('code', e.target.value)} autoFocus
            {...(recovery ? { autoComplete: 'off', placeholder: 'XXXXX-XXXXX' } : { inputMode: 'numeric' as const, autoComplete: 'one-time-code', maxLength: 7, placeholder: '123456' })}
          />
        </label>
        {form.errors.code && <p className="err" role="alert">{form.errors.code}</p>}
        <label className="check">
          <input type="checkbox" checked={form.data.trust} onChange={e => form.setData('trust', e.target.checked)} /> {t('No volver a pedirlo en este equipo durante :n días', { n: trust_days })}
        </label>
        <button className="btn primary block" disabled={form.processing || !form.data.code}>{t('Entrar')}</button>
        <button type="button" className="btn ghost sm" onClick={() => { setRecovery(!recovery); form.setData('code', '') }}>
          {recovery ? t('Usar el código de la app') : t('¿Sin el móvil? Usa un código de recuperación')}
        </button>
        <Link href="/login" className="small muted">{t('Volver a entrar con otra cuenta')}</Link>
      </form>
    </div>
  )
}
