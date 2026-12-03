import Layout from '../components/Layout'

/** Usuario sin ningún permiso útil para su rol. */
export default function NoAccess() {
  return (
    <Layout title="Sin acceso">
      <p className="muted">Tu usuario no tiene acceso a ninguna sección. Pide al propietario que revise tu rol en Configuración → Equipo.</p>
    </Layout>
  )
}
