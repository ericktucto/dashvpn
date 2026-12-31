<script setup lang="ts">
import { Button } from '@/components/ui/button'
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog'
import { QrCodeIcon } from 'lucide-vue-next';
import { getConfigPeer, type Peer } from '../services/fetch';
import QRCode from 'qrcode'
import { ref } from 'vue';
import { toastError } from '@/lib/errors';

defineProps<{
    peer: Peer
}>()

defineEmits<{
    confirm: []
}>()

const dataUrl = ref('')

function handleClick(slug: string) {
    dataUrl.value = ''
    getConfigPeer(slug).then(async (res) => {
        dataUrl.value = await QRCode.toDataURL(res.data)
    }).catch(toastError)
}

</script>

<template>
    <Dialog>
        <form>
            <DialogTrigger as-child>
                <Button variant="outline" @click="handleClick(peer.slug)">
                    <QrCodeIcon />
                </Button>
            </DialogTrigger>
            <DialogContent class="sm:max-w-[425px]">
                <DialogHeader>
                    <DialogTitle>{{ peer.name }}</DialogTitle>
                </DialogHeader>
                <div class="grid justify-center">
                    <img v-if="dataUrl" :src="dataUrl" />
                </div>
            </DialogContent>
        </form>
    </Dialog>
</template>
