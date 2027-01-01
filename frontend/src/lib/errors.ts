import type { AxiosErrorResponse } from "@/types/api"
import { isAxiosError } from "axios"
import { toast } from "vue-sonner"

// El backend ya no acepta la sesión. En el login un 401 es una contraseña mala.
export function isSessionExpired(error: unknown): boolean {
    return isAxiosError(error) && error.response?.status === 401 && error.config?.url !== '/api/login'
}

let last = { text: '', time: 0 }

// Avisa con el mensaje del backend, o con uno general si no llego ninguno.
export function toastError(error: unknown) {
    const message = isAxiosError<AxiosErrorResponse>(error) ? error.response?.data?.message : undefined
    const text = isSessionExpired(error)
        ? 'Tu sesión terminó. Vuelve a entrar.'
        : message || 'No se pudo completar la acción. Revisa la conexión con el servidor.'
    // Varias peticiones de una misma pantalla pueden fallar a la vez por lo mismo: basta un aviso.
    const now = Date.now()
    if (text === last.text && now - last.time < 500) return
    last = { text, time: now }
    toast.error(text)
}
