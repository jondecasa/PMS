import { Head, useForm } from '@inertiajs/react'

/** Entrada común: elegir el alojamiento y saltar a su subdominio (y a su celda). */
export default function CentralLogin({ domain, demo }: { domain: string; demo: boolean }) {
  const form = useForm({ slug: '' })

  return (
    <div className="auth">
      <Head title="Entrar" />
      <form className="auth-card" onSubmit={e => { e.preventDefault(); form.post('/') }}>
        <span className="logo big" aria-hidden>
          <svg viewBox="0 0 32 32"><rect width="32" height="32" rx="9" fill="currentColor" /><path d="M8 22V12l8-5 8 5v10h-5v-6h-6v6z" fill="#fff" /></svg>
        </span>
        <h1>Entra en tu recepción</h1>
        <p className="muted">Escribe el identificador de tu alojamiento.</p>
        <label>Alojamiento
          <span className="slug-input">
            <input value={form.data.slug} onChange={e => form.setData('slug', e.target.value.toLowerCase())} placeholder="olivar" autoFocus autoCapitalize="none" spellCheck={false} />
            <span className="muted">.{domain}</span>
          </span>
        </label>
        {form.errors.slug && <p className="err" role="alert">{form.errors.slug}</p>}
        <button className="btn primary block" disabled={form.processing || !form.data.slug}>Continuar</button>
        {demo && <p className="muted small">Demo: <code>olivar</code> o <code>hostal-mar</code></p>}
      </form>
    </div>
  )
}
