import './style.css'
import { createApp } from 'vue'
import App from './App.vue'
import { createPinia } from 'pinia'
import { router } from './router'
import { axios } from './lib/axios'
import { isSessionExpired } from './lib/errors'

// Quien hizo la petición avisa del error; aquí solo se vuelve al login.
axios.interceptors.response.use(undefined, (error) => {
    if (isSessionExpired(error)) {
        localStorage.removeItem('token')
        router.push({ name: 'auth@login' })
    }
    return Promise.reject(error)
})

createApp(App)
    .use(router)
    .use(createPinia())
    .mount('#app')
