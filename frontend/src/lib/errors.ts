import type { AxiosErrorResponse } from "@/types/api"
import { isAxiosError } from "axios"
import { toast } from "vue-sonner"

// Avisa con el mensaje del backend, o con uno general si no llego ninguno.
export function toastError(error: unknown) {
    const message = isAxiosError<AxiosErrorResponse>(error) ? error.response?.data?.message : undefined
    const text = message || 'No se pudo completar la acción. Revisa la conexión con el servidor.'
    // Con el texto como id, varias peticiones que fallan por lo mismo dejan un solo aviso.
    toast.error(text, { id: text })
}
