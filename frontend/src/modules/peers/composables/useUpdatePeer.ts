import { toast } from "vue-sonner"
import { putPeer, type Peer, type PutPeer } from "../services/fetch"
import { toastError } from "@/lib/errors"

export async function handleUpdate(peer: Peer, newData: PutPeer) {
    const validIp = /^\d+\.\d+\.\d+\.\d+$/.test(newData.address)
    if (!validIp) {
        toast.error('Address invalid')
        return null
    }
    try {
        const response = await putPeer(peer.slug, newData)
        toast.info(response.data.message)
        return response.data.data
    } catch (error) {
        toastError(error)
        return null
    }
}
