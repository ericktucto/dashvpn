# DASHVPN

Dashboard ligero para Wireguard. Es para un uso básico. Adminstra tus peers.

## ¿Que contiene?

Tres aplicaciones, cada una en su carpeta y con su propio README:

| Carpeta | Aplicación | Tecnologia | Guia |
| --- | --- | --- | --- |
| `backend/` | API que gestiona WireGuard | PHP (Touch Framework) + sqlite3 | [backend/README.md](backend/README.md) |
| `sharedlinks/` | Web publico para entregar peers y otros archivos con un código | PHP (Touch Framework) + sqlite3 | [sharedlinks/README.md](sharedlinks/README.md) |
| `frontend/` | Panel | Vue 3 + Tailwind CSS + shadcn-vue + Pinia | [frontend/README.md](frontend/README.md) |

Ademas, en `scripts/` estan `keygen.sh` (llaves publica y privada) y
`wg-manager.sh` (lo que el backend ejecuta con `sudo` sobre WireGuard).

El panel y el backend no deben exponerse a internet: accede de forma privada (por
ejemplo mediante un tunel ssh). El web publico si debe estar expuesto, porque
sirve para compartir los peers mediante links y un código de 6 dígitos. No es solo
para DashVPN: cualquier aplicación que des de alta puede subir un archivo de texto
y recibir su link y su código.

## TODOS

Existen varias tareas y puedes encontrarlas en el archivo `TODO.md`.

## Instalación

Sigue las guias en este orden:

1. [Backend](backend/README.md): dependencias, base de datos, llaves,
`config.yml`, `wg-manager` y servidor web.
2. [Web publico](sharedlinks/README.md): necesita la llave publica del backend.
3. [Panel](frontend/README.md): `pnpm install --frozen-lockfile` y
`pnpm run build`.
4. [Primer uso](backend/README.md#primer-uso): crear el usuario, crear el
servidor y levantar la interfaz.

## Actualizar una instalación existente

Para recibir los cambios del backend (incluido `wg-manager`, que hay que volver a
instalar), sigue [Actualizar](backend/README.md#actualizar). Para los de
`sharedlinks`, que puede necesitar una migración, sigue
[su propia guia](sharedlinks/README.md#actualizar).

Si vienes de una versión con todo en la raíz, sigue antes los pasos de abajo.

### Carpetas nuevas

Las aplicaciones se movieron de carpeta. En una instalación anterior, desde la
raíz del repositorio y despues de `git pull`.

**El backend queda caido desde el `git pull` hasta que termines todos los pasos.**

1. Comprueba que tienes PHP 8.4 (8.4.3 o posterior).
2. Mueve los archivos del backend, que no estan en git. Hazlo antes de cualquier
otra cosa: en la raíz ya no estan ignorados.

    ```bash
    mv config.yml app.db private.pem public.pem backend/
    ```

3. Instala las dependencias en `backend/` y en `sharedlinks/` con
`composer install --no-dev --optimize-autoloader`. En la raíz quedan restos de
antes que ya no se usan y puedes borrar: `vendor/`, `composer.lock` y
`clockwork/`.
4. En `backend/config.yml`:
    - `private_key`: nueva ruta, `.../backend/private.pem`.
    - `databases.sqlite.path`: `./app.db` (antes `../app.db`).
    - `cors.origins`: ahora si se aplica (antes se admitia cualquier origen).
    Debe ser `['*']` o los origenes exactos del panel. Un valor mal escrito (con
    `/` final, sin `http://`, sin ser una lista, con la lista vacia, o `['*']`
    con `credentials: true`) hace que **todas** las rutas del backend respondan
    500; la causa sale en `/var/log/nginx/error.log`.
    - `jwt.key`: al menos 32 caracteres.
    - `data.script` y `env: production`, como explica el
    [README del backend](backend/README.md#4-configuración).
5. En `sharedlinks/config.yml`, `databases.sqlite.path`: `./sharedlinks.db`
(antes `../sharedlinks.db`). El archivo de la base de datos no se mueve.
Si tiene `key_public`, sigue tambien
[estos pasos](sharedlinks/README.md#desde-una-versión-con-key_public).
6. En nginx, el `root` del backend pasa de `public` a `backend/public`.
7. Ajusta los permisos de
[backend/](backend/README.md#6-permisos) y sigue los pasos de abajo para
`sharedlinks/`.

### `sharedlinks` con usuario propio y `wg-manager`

Si `sharedlinks` corre como `www-data`, sigue en este orden:

1. [Actualiza el backend](backend/README.md#actualizar), que incluye volver a
instalar `wg-manager`.
2. Instala las dependencias de `sharedlinks/` y pasalo a
[su propio usuario](sharedlinks/README.md#desde-una-versión-que-corre-como-www-data).

## ¿Como contribuir al proyecto?

1. Crea fork y mandas PR.
2. Puedes ayudarme a mejorar el frontend, backend o web público. Creando pruebas
unitarias o terminando la lista de `TODO.md`
3. Creando issues. Si encuentras un bug, lo mejor es crear un issue.

## FAQ

- ¿Por que Touch Framework?
Este proyecto salió por la necesidad de tener un dashboard minimalista, tengo un
vps con estas caracteristicas:
| Recurso        | Valor                  |
| -------------- | ---------------------- |
| CPU            | 2 vCPU (AMD EPYC 7551) |
| RAM            | ~1 GB                  |
| Disco          | 45 GB SSD              |
| Swap           | 4.7 GB                 |
| Virtualización | KVM                    |
tambien mis necesidades con un vpn wireguard es básico, nada complejo.

- ¿Por que no otro dashboard (como wg-easy)?
Si tu vps o servidor te permite, usa wg-easy, esta este proyecto resuelve necesidades
mías por el vps que tengo.

- ¿Se dar ayuda monetaria?
Si, aunque actualmente no tengo patreon, ko-fi, etc. puedes escribirme a [erick@ericktucto.com](mailto:erick@ericktucto.com)
mas a delante estare agregando esas formas de ayuda monetaria.

- ¿Por que php?
El proyecto cumple.

