# Web publico

Para entregar archivos de texto: una aplicación dada de alta sube el archivo y
recibe un link que vence a los 15 minutos y un código de 6 dígitos. El
[backend](../backend/README.md) de DashVPN la usa para compartir la configuración
de los peers, y cualquier otra aplicación puede usarla igual. Esta aplicación
**si** debe ser publica.

## Requisitos

- PHP 8.4 (8.4.3 o posterior) con las extensiones `ctype`, `filter`, `iconv`,
`json`, `mbstring`, `openssl` y `pdo_sqlite`
- Composer, SQLite 3 y un servidor web. Los ejemplos usan nginx con PHP-FPM

En Debian 13:

```bash
sudo apt install nginx php8.4-fpm php8.4-cli php8.4-sqlite3 php8.4-mbstring \
  composer git unzip sqlite3
```

## Instalación

### 1. Clonar e instalar dependencias

Si ya clonaste el repositorio para el [backend](../backend/README.md), salta el
`git clone`.

```bash
sudo install -d -o "$USER" -g "$(id -gn)" /var/www/dashvpn
git clone https://github.com/ericktucto/dashvpn.git /var/www/dashvpn
cd /var/www/dashvpn/sharedlinks
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
```

Todos los comandos que siguen se ejecutan desde `sharedlinks/`.

### 2. Base de datos

```bash
for f in databases/migrations/*.sql; do sqlite3 sharedlinks.db < "$f"; done
```

### 3. Llave publica

Copia en `keys/dashvpn.pem` el `public.pem` que generaste en el paso 3 del
[backend](../backend/README.md). Si esta en el mismo servidor:

```bash
mkdir -p keys
cp ../backend/public.pem keys/dashvpn.pem
```

La llave privada nunca se copia aquí.

### 4. Configuración

```bash
cp config.example.yml config.yml
```

- `env`: en el servidor debe ser `production`, como viene en el ejemplo. Con
`local`, los errores internos se muestran al visitante.

- `databases`: no cambies, el proyecto esta pensado para sqlite3. La ruta
(`./sharedlinks.db`) es relativa a la carpeta de `config.yml`, y el archivo debe
existir.

- `apps`: las aplicaciones que pueden crear links, cada una con la ruta de su
llave publica. La de ejemplo (`dashvpn: ./keys/dashvpn.pem`) es la del paso 3. Las
rutas relativas parten de la carpeta de `config.yml`. Mira
[Aplicaciones](#aplicaciones).

### 5. Usuario y pool de PHP-FPM

Esta aplicación es publica, asi que corre con su propio usuario y no con
`www-data`: ese grupo lee `private.pem` y `config.yml` del backend y abre su
socket de PHP-FPM. El usuario `dashvpn-links` no tiene shell ni carpeta personal,
y **no debe estar en el grupo `www-data`**.

```bash
sudo useradd --system --user-group --no-create-home --home-dir /nonexistent \
  --shell /usr/sbin/nologin dashvpn-links
```

Crea su pool. El socket es de `www-data` para que nginx pueda conectarse:

```bash
sudo tee /etc/php/8.4/fpm/pool.d/dashvpn-sharedlinks.conf >/dev/null <<'EOF'
[dashvpn-sharedlinks]
user = dashvpn-links
group = dashvpn-links
listen = /run/php/dashvpn-sharedlinks.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 5
EOF
sudo php-fpm8.4 -t && sudo systemctl reload php8.4-fpm
```

### 6. Permisos

El pool necesita escribir en la base de datos y en su carpeta:

```bash
sudo chgrp dashvpn-links . sharedlinks.db
sudo chmod 1775 .
sudo chmod 660 sharedlinks.db
```

`config.yml` y las llaves de `keys/` tambien tiene que poder leerlos.

Si el backend esta en este servidor, comprueba que `dashvpn-links` no llega a sus
secretos ni a `wg-manager`:

```bash
sudo -u dashvpn-links head -c 0 ../backend/private.pem && echo 'MAL: lee private.pem'
sudo -u dashvpn-links head -c 0 ../backend/config.yml && echo 'MAL: lee config.yml'
sudo -u dashvpn-links head -c 0 ../backend/app.db && echo 'MAL: lee app.db'
sudo -u dashvpn-links sudo -n /usr/local/bin/wg-manager get-keys /var/lib/dashvpn >/dev/null \
  && echo 'MAL: puede usar wg-manager'
```

Las tres primeras deben fallar con «Permiso denegado» y la ultima porque `sudo`
pide contraseña. No debe salir ningun `MAL`.

### 7. Servidor web

Apunta a `sharedlinks/public`, por ejemplo en
`/etc/nginx/sites-available/dashvpn-sharedlinks`:

```nginx
server {
    listen 8383;
    root /var/www/dashvpn/sharedlinks/public;

    location / {
        try_files $uri /index.php$is_args$args;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/dashvpn-sharedlinks.sock;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/dashvpn-sharedlinks /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

Por el link viaja la clave privada del peer: en internet usa HTTPS.

La url de este sitio es la que debes poner en `shared_api` del backend.

## Aplicaciones

Cada aplicación genera su propio par de llaves y entrega solo la publica. La
privada no sale de la aplicación, y `sharedlinks` no genera llaves.

### Dar de alta

En el ejemplo la aplicación se llama `reportes`. En su máquina:

```bash
openssl genrsa -out reportes.key 2048
openssl rsa -in reportes.key -pubout -out reportes.pem
```

Copia `reportes.pem` a `sharedlinks/keys/` y añade la aplicación a `config.yml`:

```yml
apps:
  dashvpn: ./keys/dashvpn.pem
  reportes: ./keys/reportes.pem
```

`dashvpn-links` tiene que poder leer el archivo. No hay que reiniciar nada.

### Dar de baja

Borra su linea de `apps` y su llave de `keys/`. Desde ese momento recibe un
`401`. Los links que ya habia creado siguen valiendo hasta que venzan: si no
quieres esperar, [anulalos](#anular-un-link) antes.

## API

```
POST /api/links
```

El cuerpo es JSON:

| Campo | Descripción |
| --- | --- |
| `name` | Nombre del archivo que descarga el visitante. De 1 a 100 letras, números, espacios, `.`, `_` o `-`, sin empezar por punto |
| `contents` | El texto del archivo, en UTF-8, no vacío y de hasta 256 KB |
| `qr` | Opcional, `true` para mostrar un QR (`false` si no se envía). Solo aparece si `contents` no pasa de 1000 bytes |
| `once` | Opcional, `true` para que el link solo se abra una vez (`false` si no se envía). Mira [Links de un solo uso](#links-de-un-solo-uso) |

Solo se admite texto, no archivos binarios.

Y estas cabeceras identifican a la aplicación:

| Cabecera | Valor |
| --- | --- |
| `Content-Type` | `application/json` |
| `X-App` | El nombre de la aplicación en `apps` |
| `X-Timestamp` | La hora actual, en segundos desde 1970 |
| `X-Signature` | En base64, la firma RSA-SHA256 con la llave privada de: `X-Timestamp`, un salto de linea (`\n`) y el cuerpo, byte por byte como se envía |

Ejemplo completo, con la llave creada arriba. Cambia `URL` por la dirección
publica de este sitio:

```bash
URL=http://localhost:8383
BODY='{"name": "ventas.csv", "contents": "mes,total\nenero,100\n", "qr": false}'
TS=$(date +%s)
SIGNATURE=$(printf '%s\n%s' "$TS" "$BODY" | openssl dgst -sha256 -sign reportes.key | openssl base64 -A)

curl -sS "$URL/api/links" \
  -H 'Content-Type: application/json' \
  -H 'X-App: reportes' \
  -H "X-Timestamp: $TS" \
  -H "X-Signature: $SIGNATURE" \
  --data-binary "$BODY"
```

Responde `201`:

```json
{"data":{"slug":"9f1c2b7a4d8e4f0a8b3c6d5e2f1a0b9c","otp":"123456","exp":"2026-12-30T18:58:01+00:00"}}
```

El link que se entrega al visitante es la dirección publica del sitio seguida del
`slug` (`$URL/9f1c2b7a...`), y se abre con el código `otp`. La aplicación no elige
el `slug`: cada petición crea un link nuevo.

Cada firma crea un solo link: para reintentar una petición, fírmala otra vez con la
hora actual. Dos peticiones con el mismo cuerpo en el mismo segundo tienen la misma
firma. Si tu aplicación puede enviarlas, añade al cuerpo un campo que cambie, por
ejemplo `"id"` con un valor al azar: los campos que no están en la tabla se ignoran.

| Respuesta | Causa |
| --- | --- |
| `401` | Falta una cabecera, la aplicación no esta dada de alta, la firma no vale o la hora difiere en más de 5 minutos |
| `400` | El cuerpo no es JSON o no es UTF-8 |
| `422` | Falta un campo o no vale; `errors` dice cual |
| `409` | Esa firma ya se usó. Solo al crear un link |
| `413` | El cuerpo pasa de 1 MB |
| `415` | El `Content-Type` no es `application/json` |
| `429` | La aplicación llego a su [tope de links](#limite-de-intentos); `Retry-After` dice cuántos segundos esperar |
| `500` | Fallo de la instalación, por ejemplo una llave que no se puede leer. La causa sale en el log |

### Links de un solo uso

Con `"once": true`, el link se gasta al poner el código correcto, y su contenido
se borra de la base de datos en ese momento. Ver el formulario o fallar el código
no lo gasta. Quien lo abra despues ve «Ya se usó».

El visitante puede descargar el archivo mientras no cierre ni recargue la pagina.
Si la cierra antes, o se corta la conexión justo al abrirla, hay que crear otro
link.

### Saber si un link se abrió

```
POST /api/links/status
```

Solo responde a la aplicación que creó el link. El cuerpo lleva su `slug`, y las
cabeceras y la firma son las mismas que para crear uno. Con las variables del
ejemplo anterior:

```bash
BODY='{"slug": "9f1c2b7a4d8e4f0a8b3c6d5e2f1a0b9c"}'
TS=$(date +%s)
SIGNATURE=$(printf '%s\n%s' "$TS" "$BODY" | openssl dgst -sha256 -sign reportes.key | openssl base64 -A)

curl -sS "$URL/api/links/status" \
  -H 'Content-Type: application/json' \
  -H 'X-App: reportes' \
  -H "X-Timestamp: $TS" \
  -H "X-Signature: $SIGNATURE" \
  --data-binary "$BODY"
```

Responde `200`:

```json
{"data":{"slug":"9f1c2b7a4d8e4f0a8b3c6d5e2f1a0b9c","opened_at":"2026-12-30T18:45:10+00:00","exp":"2026-12-30T18:58:01+00:00"}}
```

`opened_at` es la primera vez que alguien puso el código correcto, o `null` si
nadie lo hizo. No dice si llego a descargar el archivo.

Se puede preguntar hasta un día despues de que venza. Pasado ese tiempo responde
`404`, igual que con un link que no existe o que es de otra aplicación. Los demás
errores son los de la tabla de arriba.

### Anular un link

```
POST /api/links/revoke
```

Hace que el link venza en ese momento y borra su contenido. Quien lo abra despues
ve «Expirado». Solo puede hacerlo la aplicación que lo creó, y se firma igual que
las demás peticiones. El cuerpo lleva el `slug` y `"revoke": true`:

```json
{"slug":"9f1c2b7a4d8e4f0a8b3c6d5e2f1a0b9c","revoke":true}
```

Responde como al [preguntar si se abrió](#saber-si-un-link-se-abrió). Mira
`opened_at`: si no es `null`, alguien vio el contenido antes de que lo anularas, y
anular el link no lo cambia. Si era la configuración de un peer, borra el peer.

Anularlo otra vez, o cuando ya venció, no cambia nada.

### Hora de los servidores

La hora de este servidor y la de cada aplicación tienen que estar sincronizadas:
con más de 5 minutos de diferencia todo responde `401`. Con `timedatectl` debe
salir `System clock synchronized: yes`.

## Links vencidos

Los links guardan claves privadas, asi que el nombre, el contenido y el código de
los vencidos se borran de la base de datos cada vez que se crea, se abre o se
consulta cualquier link. Un día despues se borra tambien el resto, que solo sirve
para [saber si se abrió](#saber-si-un-link-se-abrió). Si nadie usa el sitio, el
ultimo se queda guardado: para que no dependa de eso, añade con `crontab -e` esta
linea, que hace lo mismo cada 15 minutos:

```
*/15 * * * * sqlite3 /var/www/dashvpn/sharedlinks/sharedlinks.db "UPDATE sharedlinks SET name = '', contents = '', otp = '' WHERE exp <= datetime('now'); DELETE FROM sharedlinks WHERE exp <= datetime('now', '-1 day')"
```

La hora de `exp` es la de PHP, UTC si no has cambiado `date.timezone`.

## Limite de intentos

Para que nadie adivine el código, los envíos del formulario estan limitados:

- Por IP: 10 intentos. Se recupera uno cada 90 segundos.
- Por link, sumando todas las IP: 30 intentos. Se recupera uno cada 30 segundos.

Al agotarlos la respuesta es un `429` con la pagina «Demasiados intentos», tambien
si el código es el correcto. Hay que esperar y volver a intentarlo. Abrir el link
no gasta intentos. Los envíos que llegan a la vez pueden pasar el máximo por
algunos intentos.

La API (`/api/links`) tiene un tope por aplicación: 100 links seguidos, y se
recupera uno cada 9 segundos. Como un link dura 15 minutos, una aplicación tiene
como mucho unos 200 vivos. Cuentan todas las peticiones bien firmadas, tambien
las que responden `400` o `422`; las que no pasan la firma o repiten una ya usada
no gastan nada.
Preguntar si un link se abrió tiene un tope aparte: 300 preguntas seguidas, y se
recupera una cada 3 segundos. Anular links tambien: 100 seguidos, y se recupera
uno cada 9 segundos.

Los contadores se guardan en `var/rate-limit`, y los caducados se borran solos,
como mucho cada 15 minutos. La carpeta la crea `dashvpn-links`: bastan los
permisos del paso 6, que hacen falta tanto para abrir links como para crearlos.
Puedes borrarla para reiniciar los contadores:

```bash
sudo rm -rf var/rate-limit
```

### Si hay un proxy delante

Con un proxy delante (Cloudflare, otro nginx...) **tienes que configurar**
`trusted_proxies` en `config.yml`. Si no, todas las visitas parecen venir de la
misma IP y comparten los 10 intentos. Pon la IP o el rango del proxy:

```yml
trusted_proxies: 127.0.0.1 # nginx en la misma maquina
# trusted_proxies: [10.0.0.0/8] # una red privada
```

El proxy tiene que escribir las cabeceras `X-Forwarded-*`, no reenviar las del
visitante. En nginx:

```nginx
proxy_set_header Host $host;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header X-Forwarded-Host $host;
proxy_set_header X-Forwarded-Port $server_port;
```

## Actualizar

Desde `sharedlinks/`:

```bash
git pull
composer install --no-dev --optimize-autoloader
```

Con eso basta, sin migraciones ni cambios en `config.yml`, salvo que vengas de una
de estas versiones.

### Desde una versión que acepta firmas repetidas

Si esta orden no escribe nada, te falta una migración:

```bash
sqlite3 sharedlinks.db .schema | grep signatures
```

Ejecutala justo despues de `git pull`: hasta entonces no se pueden crear links. No
borra los guardados.

```bash
sqlite3 sharedlinks.db < databases/migrations/2027_01_01_18_00_00_create_signatures_table.sql
```

### Desde una versión sin links de un solo uso

Si esta orden no escribe nada, te falta una migración:

```bash
sqlite3 sharedlinks.db .schema | grep opened_at
```

Ejecutala **una sola vez**, justo despues de `git pull`: hasta entonces el sitio
responde 500. No borra los links guardados.

```bash
sqlite3 sharedlinks.db < databases/migrations/2026_12_31_12_00_00_add_opened_at_to_sharedlinks_table.sql
```

Si añadiste a `crontab` la linea de [Links vencidos](#links-vencidos), cambiala
por la nueva. La anterior borra los links al vencer, y despues no podrias saber si
se abrieron.

### Desde una versión con `key_public`

Si tu `config.yml` tiene `key_public`, además de los dos comandos anteriores
sigue estos pasos. La API cambio, asi que **actualiza el backend a la vez**: con
solo uno de los dos actualizado no se puede compartir. Los links creados antes
dejan de funcionar.

1. Ejecuta estas dos migraciones, en este orden y **una sola vez**. Borran los
links guardados.

    ```bash
    sqlite3 sharedlinks.db < databases/migrations/2026_12_30_17_30_00_recreate_sharedlinks_table.sql
    sqlite3 sharedlinks.db < databases/migrations/2026_12_31_12_00_00_add_opened_at_to_sharedlinks_table.sql
    ```

2. Mueve la llave publica:

    ```bash
    mkdir -p keys
    mv public.pem keys/dashvpn.pem
    ```

3. En `config.yml`, cambia la linea de `key_public` por:

    ```yml
    apps:
      dashvpn: ./keys/dashvpn.pem
    ```

### Desde una versión que corre como `www-data`

Antes esta aplicación usaba el mismo PHP-FPM que el backend. Despues de
`git pull` y `composer install`, sigue estos pasos en orden. El sitio funciona
durante los cuatro primeros; el paso 5 hace el cambio, y quien lo visite en ese
instante puede ver un error.

1. En `config.yml`, comprueba que `env` es `production`.
2. Crea el usuario y el pool del [paso 5](#5-usuario-y-pool-de-php-fpm), con su
recarga de PHP-FPM. El pool anterior sigue atendiendo.
3. Comprueba que el usuario nuevo puede leer la configuración y las llaves. Debe
salir `bien`:

    ```bash
    sudo -u dashvpn-links head -c 0 config.yml keys/*.pem && echo bien
    ```

4. En nginx, apunta este sitio al socket nuevo. Todavia **no recargues**:

    ```bash
    sudo sed -i 's#unix:/run/php/php8.4-fpm.sock;#unix:/run/php/dashvpn-sharedlinks.sock;#' \
      /etc/nginx/sites-available/dashvpn-sharedlinks
    grep fastcgi_pass /etc/nginx/sites-available/dashvpn-sharedlinks
    sudo nginx -t
    ```

    `grep` debe mostrar `dashvpn-sharedlinks.sock`. Si tu archivo es distinto,
    cambia `fastcgi_pass` a mano.

5. Cambia los permisos, borra `var/` y recarga nginx, todo seguido. `var/` es de
`www-data` y con ella el usuario nuevo no podria guardar los contadores de
intentos:

    ```bash
    sudo chgrp dashvpn-links . sharedlinks.db && sudo rm -rf var && sudo systemctl reload nginx
    ```

6. Abre un link para probar y haz la comprobación del [paso 6](#6-permisos).

## Desarrollo

Las pruebas necesitan las dependencias de desarrollo y, en Debian,
`php8.4-xml`:

```bash
composer install
composer test
node --test tests/js/*.test.mjs   # los scripts de las páginas, sin instalar nada más
```

Usan `config.testing.yml`, con la base de datos en memoria y llaves que se generan
al momento: no leen ni cambian `config.yml`, `sharedlinks.db` ni `var/`.

Para probar en tu máquina, cambia `env` a `local` en `config.yml`: así ves el
detalle de los errores.

```bash
composer server   # http://localhost:8383
```
