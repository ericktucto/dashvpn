import { toast } from "vue-sonner"
import { putPeer, type Peer, type PutPeer } from "../services/fetch"
import { toastError } from "@/lib/errors"

export async function handleUpdate(peer: Peer, newData: PutPeer) {
    const validIp = /^\d+\.\d+\.\d+\.\d+$/.test(newData.address)
    if (!validIp) {
        toast.error('La IP no es válida')
        return null
    }
    try {
        const response = await putPeer(peer.slug, newData)
        toast.info('Peer actualizado')
        return response.data.data
    } catch (error) {
        toastError(error)
        return null
    }
}
