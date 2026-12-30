const { createApp } = Vue

createApp({
    methods: {
        download() {
            const file = new Blob([window.sharedlink.contents], { type: "text/plain;charset=utf-8" })
            const fileURL = URL.createObjectURL(file)
            const a = document.createElement("a")
            a.href = fileURL
            a.download = window.sharedlink.name
            a.click()
        },
    },
    mounted() {
        document.getElementById('formotp').classList.remove('hidden')
        if (!window.sharedlink.qr) return
        // QRious guarda un byte por letra: se le pasan los bytes en UTF-8 para no perder tildes.
        const bytes = new TextEncoder().encode(window.sharedlink.contents)
        new QRious({
            element: document.getElementById('qrcode'),
            value: String.fromCharCode(...bytes),
            size: 300,
            padding: 20,
        })
    }
}).mount('#app')

