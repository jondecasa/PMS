import { Head, Link } from '@inertiajs/react'
import type { ReactNode } from 'react'
import { BRAND } from '../../brand'
import { SiteFooter, SiteHeader } from '../../components/SiteChrome'
import { intlLocale, t } from '../../i18n'

interface Info { name: string | null; tax_id: string | null; address: string | null; email: string | null; registry: string | null; missing: string[] }
interface Props { page: 'notice' | 'privacy'; info: Info; updated_at: string; retention_months: number; cookies: string[]; session_minutes: number }

/**
 * Aviso legal (LSSI-CE, art. 10) y política de privacidad (RGPD, art. 13) de
 * la web de Kaku. Los datos del titular vienen del servidor (config/legal.php
 * o la sociedad emisora de la plataforma); si falta alguno, se avisa arriba.
 */
export default function Legal({ page, info, updated_at, retention_months, cookies, session_minutes }: Props) {
  const title = page === 'notice' ? t('Aviso legal') : t('Política de privacidad')
  const updated = new Intl.DateTimeFormat(intlLocale(), { dateStyle: 'long' }).format(new Date(updated_at + 'T12:00:00'))
  const pending = t('(pendiente)')
  const v = (x: string | null) => x || pending
  const fieldLabels: Record<string, string> = { name: t('razón social'), tax_id: t('NIF'), address: t('domicilio'), email: t('email de contacto') }

  return (
    <div className="lp">
      <Head title={title} />
      <SiteHeader />
      <main className="lp-wrap lp-legal">
        <nav className="lp-legal-tabs" aria-label={t('Textos legales')}>
          <Link href="/aviso-legal" className={page === 'notice' ? 'on' : ''} aria-current={page === 'notice' ? 'page' : undefined}>{t('Aviso legal')}</Link>
          <Link href="/privacidad" className={page === 'privacy' ? 'on' : ''} aria-current={page === 'privacy' ? 'page' : undefined}>{t('Política de privacidad')}</Link>
        </nav>
        <h1>{title}</h1>
        <p className="muted">{t('Última actualización: :date', { date: updated })}</p>

        {info.missing.length > 0 && (
          <p className="banner warn-banner" role="alert">
            {t('Faltan datos del titular: :fields. Complétalos en las variables LEGAL_* del entorno o en la sociedad de la cuenta de la plataforma antes de publicar la web.', { fields: info.missing.map(k => fieldLabels[k] ?? k).join(', ') })}
          </p>
        )}

        <Owner info={info} v={v} />
        {page === 'notice'
          ? <Notice info={info} v={v} />
          : <Privacy info={info} v={v} retention={retention_months} cookies={cookies} minutes={session_minutes} />}
      </main>
      <SiteFooter />
    </div>
  )
}

function Owner({ info, v }: { info: Info; v: (x: string | null) => string }) {
  return (
    <section>
      <h2>{t('Titular')}</h2>
      <dl className="lp-legal-owner">
        <div><dt>{t('Razón social')}</dt><dd>{v(info.name)}</dd></div>
        <div><dt>{t('NIF')}</dt><dd>{v(info.tax_id)}</dd></div>
        <div><dt>{t('Domicilio')}</dt><dd>{v(info.address)}</dd></div>
        <div><dt>{t('Email')}</dt><dd>{info.email ? <a href={`mailto:${info.email}`}>{info.email}</a> : v(null)}</dd></div>
        {info.registry && <div><dt>{t('Registro')}</dt><dd>{info.registry}</dd></div>}
      </dl>
    </section>
  )
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  return <section><h2>{title}</h2>{children}</section>
}

function Notice({ info, v }: { info: Info; v: (x: string | null) => string }) {
  return (
    <>
      <Section title={t('Objeto')}>
        <p>{t('Esta web informa sobre :brand, un software de gestión para alojamientos, y da acceso a la aplicación a sus clientes. Su titular es :name, con los datos que figuran arriba, en cumplimiento del artículo 10 de la Ley 34/2002, de servicios de la sociedad de la información y de comercio electrónico (LSSI-CE).', { brand: BRAND, name: v(info.name) })}</p>
      </Section>
      <Section title={t('Condiciones de uso')}>
        <p>{t('Al navegar por esta web aceptas usarla de forma lícita y conforme a este aviso. No está permitido usarla para dañar la web, sus sistemas o a terceros, ni intentar acceder a zonas o datos para los que no tienes permiso.')}</p>
        <p>{t('El acceso a la aplicación está reservado a los clientes y a las personas que ellos autorizan, y se rige por el contrato de servicio que cada cliente firma con el titular.')}</p>
      </Section>
      <Section title={t('Información y precios')}>
        <p>{t('La información de esta web es orientativa y puede cambiar sin previo aviso. Los precios se muestran sin IVA. La calculadora de comisiones da una estimación a partir de los datos que introduces y no es una oferta vinculante. Las condiciones de cada contratación son las del contrato de servicio.')}</p>
      </Section>
      <Section title={t('Propiedad intelectual e industrial')}>
        <p>{t('El software, los textos, el diseño, los logotipos y la marca :brand pertenecen al titular o se usan con licencia. No se pueden reproducir, distribuir ni transformar sin su autorización por escrito. Los nombres de terceros que se citan (como Booking.com, Airbnb, Expedia, Channex, Stripe o Redsys) son marcas de sus propietarios y solo se mencionan para describir integraciones.', { brand: BRAND })}</p>
      </Section>
      <Section title={t('Responsabilidad')}>
        <p>{t('El titular procura que la web funcione sin interrupciones ni errores, pero no puede garantizarlo en todo momento. No responde de los daños que se deriven de un uso indebido de la web, de interrupciones ajenas a su control ni del contenido de las webs de terceros a las que se enlace.')}</p>
      </Section>
      <Section title={t('Protección de datos')}>
        <p>{t('Los datos personales que nos facilitas a través de esta web se tratan según la')} <Link href="/privacidad">{t('política de privacidad')}</Link>.</p>
      </Section>
      <Section title={t('Legislación y jurisdicción')}>
        <p>{t('Este aviso se rige por la ley española. Para cualquier controversia, las partes se someten a los juzgados y tribunales del domicilio del titular, salvo que la ley establezca otro fuero, como el del domicilio del consumidor.')}</p>
      </Section>
    </>
  )
}

function Privacy({ info, v, retention, cookies, minutes }: { info: Info; v: (x: string | null) => string; retention: number; cookies: string[]; minutes: number }) {
  return (
    <>
      <Section title={t('Responsable del tratamiento')}>
        <p>{t('El responsable de los datos que recoge esta web es :name (NIF :tax_id). Puedes escribirnos sobre cualquier cuestión de privacidad a :email.', { name: v(info.name), tax_id: v(info.tax_id), email: v(info.email) })}</p>
      </Section>
      <Section title={t('Qué datos tratamos')}>
        <ul>
          <li>{t('Petición de demo: nombre, email, teléfono (opcional), nombre y tipo de alojamiento, número de unidades y el mensaje que nos escribas.')}</li>
          <li>{t('Datos técnicos de la conexión: dirección IP, navegador y páginas solicitadas, que el servidor registra por seguridad.')}</li>
        </ul>
        <p>{t('No pedimos datos especialmente protegidos ni datos de menores, y no tomamos decisiones automatizadas ni hacemos perfiles con tus datos.')}</p>
      </Section>
      <Section title={t('Para qué y con qué base legal')}>
        <ul>
          <li>{t('Contestar a tu petición de demo y enviarte la información sobre :brand que nos pidas. Base legal: tu consentimiento, que das al marcar la casilla del formulario (art. 6.1.a RGPD).', { brand: BRAND })}</li>
          <li>{t('Proteger la web frente a abusos y ataques. Base legal: nuestro interés legítimo en mantenerla segura (art. 6.1.f RGPD).')}</li>
        </ul>
        <p>{t('Si después contratas :brand, los datos necesarios para el contrato y la facturación se tratan para cumplirlo y para cumplir nuestras obligaciones legales (art. 6.1.b y 6.1.c RGPD).', { brand: BRAND })}</p>
      </Section>
      <Section title={t('Cuánto tiempo los guardamos')}>
        <p>{t('Los datos de una petición de demo se guardan mientras dure la conversación y, si no llegas a contratar, como mucho :n meses desde el último contacto. Los registros técnicos se guardan el tiempo imprescindible para la seguridad de la web. Después se borran o se anonimizan, salvo que una ley obligue a conservarlos.', { n: retention })}</p>
      </Section>
      <Section title={t('Quién más los ve')}>
        <p>{t('No vendemos ni cedemos tus datos a terceros, salvo obligación legal. Los tratan por cuenta nuestra, con contrato y solo para prestarnos su servicio, nuestros proveedores de alojamiento web y de correo electrónico. Si alguno estuviera fuera del Espacio Económico Europeo, se haría con las garantías que exige el RGPD, como las cláusulas contractuales tipo de la Comisión Europea.')}</p>
      </Section>
      <Section title={t('Tus derechos')}>
        <p>{t('Puedes pedirnos acceder a tus datos, rectificarlos o suprimirlos, oponerte a su tratamiento o limitarlo, y llevártelos (portabilidad). También puedes retirar tu consentimiento en cualquier momento, sin que afecte a lo tratado antes. Escríbenos a :email indicando qué derecho quieres ejercer.', { email: v(info.email) })}</p>
        <p>{t('Si crees que no hemos tratado bien tus datos, puedes reclamar ante la Agencia Española de Protección de Datos')} (<a href="https://www.aepd.es" target="_blank" rel="noreferrer">www.aepd.es</a>).</p>
      </Section>
      <Section title={t('Cookies')}>
        <p>{t('Esta web solo usa cookies técnicas, imprescindibles para que funcione: mantener la sesión, recordar el idioma que eliges y proteger los formularios. Están exentas de consentimiento (art. 22.2 LSSI-CE) y no usamos cookies de análisis ni de publicidad.')}</p>
        <table className="lp-legal-table">
          <thead><tr><th>{t('Cookie')}</th><th>{t('Para qué sirve')}</th><th>{t('Duración')}</th></tr></thead>
          <tbody>
            <tr><td><code>{cookies[0]}</code></td><td>{t('Sesión: mantiene tu navegación y el idioma elegido.')}</td><td>{t(':n minutos sin uso', { n: minutes })}</td></tr>
            <tr><td><code>{cookies[1]}</code></td><td>{t('Seguridad: protege los formularios frente a envíos falsificados (CSRF).')}</td><td>{t(':n minutos sin uso', { n: minutes })}</td></tr>
          </tbody>
        </table>
      </Section>
      <Section title={t('Datos de los huéspedes de nuestros clientes')}>
        <p>{t('Cuando un alojamiento usa :brand para gestionar sus reservas, el responsable de los datos de sus huéspedes es ese alojamiento, y :name actúa como encargado del tratamiento según el contrato que firman (art. 28 RGPD). Si eres huésped y quieres ejercer tus derechos, dirígete al alojamiento donde te hospedaste.', { brand: BRAND, name: v(info.name) })}</p>
      </Section>
      <Section title={t('Cambios en esta política')}>
        <p>{t('Si cambiamos esta política, publicaremos aquí la nueva versión con su fecha de actualización.')}</p>
      </Section>
    </>
  )
}
