import path from 'node:path'
import { defineConfig, loadEnv } from 'vite'
import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig(({ mode, isPreview }) => {
    // Vacía es válida (mismo origen). `preview` sirve lo ya compilado.
    if (!isPreview && loadEnv(mode, process.cwd()).VITE_API_URL === undefined) {
        throw new Error('Falta VITE_API_URL. Ejecuta `cp .env.example .env` y pon en ella la url del backend.')
    }

    return {
        plugins: [vue(), tailwindcss()],
        resolve: {
            alias: {
                '@': path.resolve(import.meta.dirname, './src'),
            },
        },
    }
})

