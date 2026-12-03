import Layout from '../components/Layout'
import { t } from '../i18n'

/** Usuario sin ningún permiso útil para su rol. */
export default function NoAccess() {
  return (
    <Layout title={t('Sin acceso')}>
      <p className="muted">{t('Tu usuario no tiene acceso a ninguna sección. Pide al propietario que revise tu rol en Configuración → Equipo.')}</p>
    </Layout>
  )
}
