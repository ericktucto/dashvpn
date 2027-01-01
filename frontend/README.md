# Panel (frontend)

Panel de DashVPN: Vue 3 + TypeScript + Vite + Tailwind CSS + shadcn-vue + Pinia.
Habla con el [backend](../backend/README.md). No debe quedar expuesto a internet.

## Requisitos

- Node.js `^20.19.0` o `>=22.12.0`
- pnpm

Lo que se sirve es la carpeta `dist/`, asi que puedes compilar en otra maquina y
copiar solo esa carpeta al servidor.

## Compilar

Desde `frontend/`:

```bash
cp .env.example .env
pnpm install --frozen-lockfile
pnpm run build
```

En `.env`, `VITE_API_URL` es la url del backend **vista desde tu navegador**, sin
`/` final. Queda fijada al compilar: si la cambias, vuelve a compilar.

- Si `VITE_API_URL` no está definida, `pnpm run build` y `pnpm run dev` se
  detienen: ejecuta `cp .env.example .env` y pon tu url.
- Definida pero vacía (`VITE_API_URL=`), el panel llama a su mismo origen: úsalo
  si el mismo nginx sirve el panel y envía `/api/` al backend.

Si pnpm se detiene con `ERR_PNPM_IGNORED_BUILDS` (`vue-demi`), compila asi:

```bash
node_modules/.bin/vue-tsc -b && node_modules/.bin/vite build
```

## Servidor web

Apunta a `frontend/dist` y escucha solo en localhost, por ejemplo en
`/etc/nginx/sites-available/dashvpn-panel`:

```nginx
server {
    listen 127.0.0.1:8080;
    root /var/www/dashvpn/frontend/dist;

    # Solo se ejecuta codigo del propio panel y ninguna web puede incrustarlo.
    # En connect-src va la url del backend, la misma que VITE_API_URL.
    add_header Content-Security-Policy "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self' http://localhost:8980; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" always;
    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy no-referrer always;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/dashvpn-panel /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

Si el panel abre pero no carga nada, revisa `connect-src`: con otra url del
backend, el navegador bloquea las peticiones.

Para entrar desde tu equipo, abre un tunel al panel y al backend, y visita
`http://localhost:8080` (con `VITE_API_URL=http://localhost:8980`):

```bash
ssh -L 8080:127.0.0.1:8080 -L 8980:127.0.0.1:8980 usuario@tu-servidor
```

## Desarrollo

```bash
pnpm run dev
```

## Carpetas

- `src/modules/{auth,peers,server}`: cada modulo con sus paginas, componentes y
servicios
- `src/components/shared`: componentes propios comunes
- `src/components/ui`: componentes de shadcn-vue
- `src/{layouts,lib,router,types}`
