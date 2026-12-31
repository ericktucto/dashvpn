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

- `cors`: no cambies.

- `apps`: las aplicaciones que pueden crear links, cada una con la ruta de su
llave publica. La de ejemplo (`dashvpn: ./keys/dashvpn.pem`) es la del paso 3. Las
rutas relativas parten de la carpeta de `config.yml`. Mira
[Aplicaciones](#aplicaciones).

### 5. Permisos

PHP-FPM corre como `www-data` y necesita escribir en la base de datos y en su
carpeta:

```bash
sudo chgrp www-data . sharedlinks.db
sudo chmod 1775 .
sudo chmod 660 sharedlinks.db
```

### 6. Servidor web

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
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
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

`www-data` tiene que poder leer el archivo. No hay que reiniciar nada.

### Dar de baja

Borra su linea de `apps` y su llave de `keys/`. Desde ese momento recibe un
`401`. Los links que ya habia creado siguen valiendo hasta que venzan.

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

| Respuesta | Causa |
| --- | --- |
| `401` | Falta una cabecera, la aplicación no esta dada de alta, la firma no vale o la hora difiere en más de 5 minutos |
| `400` | El cuerpo no es JSON o no es UTF-8 |
| `422` | Falta un campo o no vale; `errors` dice cual |
| `413` | El cuerpo supera el limite del servidor web (1 MB en nginx) |
| `500` | Fallo de la instalación, por ejemplo una llave que no se puede leer. La causa sale en el log |

### Hora de los servidores

La hora de este servidor y la de cada aplicación tienen que estar sincronizadas:
con más de 5 minutos de diferencia todo responde `401`. Con `timedatectl` debe
salir `System clock synchronized: yes`.

## Links vencidos

Los links guardan claves privadas, asi que los vencidos se borran de la base de
datos cada vez que se crea otro. Si no quieres depender de eso, añade con
`crontab -e` esta linea, que los borra cada 15 minutos:

```
*/15 * * * * sqlite3 /var/www/dashvpn/sharedlinks/sharedlinks.db "DELETE FROM sharedlinks WHERE exp <= datetime('now')"
```

La hora de `exp` es la de PHP, UTC si no has cambiado `date.timezone`.

## Limite de intentos

Para que nadie adivine el código, los envíos del formulario estan limitados:

- Por IP: 10 intentos. Se recupera uno cada 90 segundos.
- Por link, sumando todas las IP: 30 intentos. Se recupera uno cada 30 segundos.

Al agotarlos la respuesta es un `429` con la pagina «Demasiados intentos», tambien
si el código es el correcto. Hay que esperar y volver a intentarlo. Abrir el link
no gasta intentos, y la API (`/api/links`) no tiene limite. Los envíos que
llegan a la vez pueden pasar el máximo por algunos intentos.

Los contadores se guardan en `var/rate-limit`. La carpeta la crea `www-data`:
bastan los permisos del paso 5. Puedes borrarla para reiniciar los contadores:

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

### Desde una versión con `key_public`

Si tu `config.yml` tiene `key_public`, además de los dos comandos anteriores
sigue estos pasos. La API cambio, asi que **actualiza el backend a la vez**: con
solo uno de los dos actualizado no se puede compartir. Los links creados antes
dejan de funcionar.

1. Ejecuta la migración nueva, **una sola vez**. Borra los links guardados.

    ```bash
    sqlite3 sharedlinks.db < databases/migrations/2026_12_30_17_30_00_recreate_sharedlinks_table.sql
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

## Desarrollo

Las pruebas necesitan las dependencias de desarrollo y, en Debian,
`php8.4-xml`:

```bash
composer install
composer test
```

Usan `config.testing.yml`, con la base de datos en memoria y llaves que se generan
al momento: no leen ni cambian `config.yml`, `sharedlinks.db` ni `var/`.

Para probar en tu máquina, cambia `env` a `local` en `config.yml`: así ves el
detalle de los errores.

```bash
composer server   # http://localhost:8383
```
