<script setup lang="ts">
import { Button } from '@/components/ui/button'
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog'
import { LinkIcon } from 'lucide-vue-next';
import { getLink, type Peer } from '../services/fetch';
import { reactive } from 'vue';
import { toast } from 'vue-sonner';
import { toastError } from '@/lib/errors';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';

defineProps<{
    peer: Peer
}>()

defineEmits<{
    confirm: []
}>()

const data = reactive({
    url: '',
    otp: '',
})

async function handleLink(peer: Peer) {
    data.url = ''
    data.otp = ''
    try {
        const response = await getLink(peer.slug)
        data.url = response.data.data.url
        data.otp = response.data.data.otp
    } catch (error) {
        toastError(error)
    }
}

async function handleCopy(text: string) {
    try {
        // Fuera de https y localhost, navigator.clipboard no existe.
        await navigator.clipboard.writeText(text)
        toast.success('Copiado')
    } catch {
        toast.error('No se pudo copiar. Cópialo a mano.')
    }
}

</script>

<template>
    <Dialog>
        <form>
            <DialogTrigger as-child>
                <Button variant="outline" @click="handleLink(peer)">
                    <LinkIcon />
                </Button>
            </DialogTrigger>
            <DialogContent class="sm:max-w-[425px]">
                <DialogHeader>
                    <DialogTitle>{{ peer.name }}</DialogTitle>
                    <DialogDescription>Link vence en 15 minutos</DialogDescription>
                </DialogHeader>
                <div class="flex">
                    <InputGroup>
                        <InputGroupInput v-model="data.url" readonly />
                        <InputGroupAddon align="inline-end">
                            <InputGroupButton @click="handleCopy(data.url)" :disabled="!data.url" variant="secondary"
                                class="hover:cursor-pointer">
                                Copiar
                            </InputGroupButton>
                        </InputGroupAddon>
                    </InputGroup>
                </div>
                <div class="flex justify-center text-center text-5xl my-8">
                    <h3>{{ data.otp }}</h3>
                </div>
                <DialogFooter>
                    <div class="grid w-full gap-4">
                        <Button variant="outline" class="w-full" :disabled="!data.url" @click="handleCopy(data.otp)">
                            Copiar OTP
                        </Button>
                        <DialogClose as-child>
                            <Button class="w-full">
                                Cerrar
                            </Button>
                        </DialogClose>
                    </div>
                </DialogFooter>
            </DialogContent>
        </form>
    </Dialog>
</template>
