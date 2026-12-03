import { usePage } from '@inertiajs/react'
import type { Permission, Shared } from '../lib'

/**
 * Permisos del rol del usuario, para mostrar u ocultar acciones.
 * Solo es comodidad visual: el servidor vuelve a comprobar cada permiso.
 */
export function useCan() {
  const perms = usePage<Shared>().props.auth.permissions ?? []
  return (p: Permission) => perms.includes(p)
}
