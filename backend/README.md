# Backend principal

Con este backend tienes un CRUD de peers. Tambien puedes configurar el servidor,
pero es una tarea a futuro.

No debe quedar expuesto a internet: que escuche solo en `127.0.0.1` y entra por
un tunel ssh o similar.

## Requisitos

- PHP 8.4 (8.4.3 o posterior) con las extensiones `ctype`, `filter`, `iconv`,
`json`, `mbstring`, `openssl`, `pdo_sqlite` y `curl`
- Composer, SQLite 3, OpenSSL, `sudo`, WireGuard e `iptables`
- Un servidor web. Los ejemplos usan nginx con PHP-FPM

En Debian 13:

```bash
sudo apt install nginx php8.4-fpm php8.4-cli php8.4-sqlite3 php8.4-mbstring \
  php8.4-curl composer git unzip sqlite3 openssl sudo wireguard-tools iptables
```

## Instalación

### 1. Clonar e instalar dependencias

Los ejemplos usan `/var/www/dashvpn`; si usas otra carpeta, cambia las rutas.

```bash
sudo install -d -o "$USER" -g "$(id -gn)" /var/www/dashvpn
git clone https://github.com/ericktucto/dashvpn.git /var/www/dashvpn
cd /var/www/dashvpn/backend
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
```

Todos los comandos que siguen se ejecutan desde `backend/`.

### 2. Base de datos

Ejecuta las migraciones de `databases/migrations`:

```bash
for f in databases/migrations/*.sql; do sqlite3 app.db < "$f"; done
```

### 3. Llaves publica y privada

```bash
bash ../scripts/keygen.sh
```

Genera `private.pem` y `public.pem`. La privada se queda aquí; la publica se
copia en `sharedlinks/keys/dashvpn.pem` (mira
[su README](../sharedlinks/README.md#3-llave-publica)).

### 4. Configuración

```bash
cp config.example.yml config.yml
```

- `env`: en el servidor **debe** ser `production`. Con cualquier otro valor
(`local` o `testing`) se generan claves falsas para el servidor y **no se toca
WireGuard**. Ademas, con `local` los errores muestran detalles internos.

- `definitions`: no cambies.

- `databases`: no cambies, el proyecto esta pensado para sqlite3. La ruta
(`./app.db`) es relativa a la carpeta de `config.yml`, y el archivo debe existir.

- `shared_api`: url del web publico (`sharedlinks`), sin `/` final, por ejemplo
`http://vpn.ejemplo.com:8383`. El backend le hace peticiones para crear los
links, y es la misma url que recibe quien abre el link.

- `shared_app`: nombre con el que este backend esta dado de alta en `apps` del
`config.yml` de `sharedlinks`. Si falta, `dashvpn`. La publica del paso 3 es la
que va en esa entrada.

- `private_key`: la llave privada del paso 3, con la ruta completa
(`/var/www/dashvpn/backend/private.pem`).

- `cors.origins`: origenes desde los que se abre el panel, tal como los escribe
el navegador (`http://localhost:8080`, sin `/` final), o `['*']`. El resto de
`cors` no necesitas cambiarlo.
Ojo: si el valor esta mal escrito (con `/` final, sin `http://`, sin ser una
lista, con la lista vacia, o `['*']` con `credentials: true`), **todas** las
rutas del backend responden 500. La causa sale en `/var/log/nginx/error.log`.

- `jwt.key`: un string de **al menos 32 caracteres**; con menos, el login
responde 401. Puedes generarlo con `openssl rand -hex 64`.

- `jwt.expires`: tiempo en segundos, por ejemplo 3600.

- `data.script`: ruta del script `wg-manager` del paso 5,
`/usr/local/bin/wg-manager`. El backend lo ejecuta con `sudo`.

- `data.config_dir`: carpeta de trabajo para las configuraciones de los peers
(sin `/` final), por ejemplo `/var/lib/dashvpn`. El paso 6 la crea.

- `data.ip` y `data.dns`: hoy no se usan. La IP publica del VPS y el DNS se
escriben en la pantalla **Server** del panel.

### 5. Script `wg-manager`

```bash
sudo install -o root -g root -m 755 ../scripts/wg-manager.sh /usr/local/bin/wg-manager
echo 'www-data ALL=(ALL) NOPASSWD: /usr/local/bin/wg-manager' | sudo tee /etc/sudoers.d/dashvpn
sudo chmod 440 /etc/sudoers.d/dashvpn
sudo visudo -c
```

`wg-manager` solo funciona con `sudo` desde un usuario que no sea `root`: lo que
lee y borra en `data.config_dir` lo hace con los permisos de ese usuario.

**Limite conocido:** quien controle el backend puede llegar a `root`. El panel
permite escribir `PostUp` y WireGuard lo ejecuta como `root`; es una función del
panel. Por eso el backend no debe exponerse, y `sharedlinks`, que es publico,
corre con [otro usuario](../sharedlinks/README.md#5-usuario-y-pool-de-php-fpm).

### 6. Permisos

PHP-FPM corre como `www-data`. Necesita leer `config.yml` y `private.pem`, y
escribir en la base de datos, en su carpeta y en `data.config_dir`:

```bash
sudo chgrp www-data . config.yml private.pem app.db
sudo chmod 1775 .
sudo chmod 640 config.yml private.pem
sudo chmod 660 app.db
sudo install -d -o www-data -g www-data -m 750 /var/lib/dashvpn
```

### 7. Reenvio de paquetes

Sin esto los peers no salen a internet ni se ven entre ellos:

```bash
echo 'net.ipv4.ip_forward=1' | sudo tee /etc/sysctl.d/99-wireguard.conf
sudo sysctl --system
```

Si tienes un firewall, abre el puerto UDP de WireGuard (51820 por defecto).

### 8. Servidor web

Apunta a `backend/public` y escucha solo en localhost, por ejemplo en
`/etc/nginx/sites-available/dashvpn-backend`:

```nginx
server {
    listen 127.0.0.1:8980;
    root /var/www/dashvpn/backend/public;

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
sudo ln -s /etc/nginx/sites-available/dashvpn-backend /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

## Primer uso

### Crear el primer usuario

Se crea con `POST /api/register`, enviando en la cabecera `X-Key` el valor de
`jwt.key`:

```bash
curl http://127.0.0.1:8980/api/register \
  -H 'Content-Type: application/json' \
  -H 'X-Key: TU_JWT_KEY' \
  -d '{"username": "admin", "password": "TU_CONTRASEÑA"}'
```

### Levantar la interfaz

La primera vez, crea el servidor en el panel (pantalla **Server**) y **despues**
levanta la interfaz a mano:

```bash
sudo systemctl enable --now wg-quick@wg0
sudo wg show
```

A partir de ahi los cambios de peers se aplican solos y la interfaz arranca con
el sistema. Con la interfaz apagada los cambios solo se guardan, y se aplican al
levantarla.

Si WireGuard no acepta un cambio, el panel lo dice, nada se modifica y la causa
sale en `/var/log/nginx/error.log`.

### Cambiar los datos del servidor

Guardar de nuevo la pantalla **Server** conserva los peers y las llaves. Hazlo
en este orden:

1. `sudo systemctl stop wg-quick@wg0`
2. Guarda los cambios en la pantalla **Server**.
3. `sudo systemctl start wg-quick@wg0`

No uses `restart` despues de guardar: ejecutaria el `PostDown` nuevo contra las
reglas viejas, fallaria y dejaria reglas de `iptables` huerfanas.

Si cambias el endpoint, el puerto, el DNS o la red, **vuelve a entregar** la
configuración a cada peer: la que ya tiene no cambia sola. Al cambiar la red (por
ejemplo de `10.20.0.x` a `10.30.0.x`) cada peer conserva su último número, y la
red de la VPN cambia tambien en sus IP permitidas; si alguno queda con la IP del
servidor, no se guarda nada hasta que le cambies la IP.

### Conectar un peer

La configuración de cada peer lleva `DNS =`, asi que un cliente Linux necesita
`resolvconf` (lo trae el paquete `openresolv` o `systemd-resolved`).

## Actualizar

Desde `backend/`, en este orden:

```bash
git pull
sudo install -o root -g root -m 755 ../scripts/wg-manager.sh /usr/local/bin/wg-manager
composer install --no-dev --optimize-autoloader
```

El segundo comando vuelve a instalar `wg-manager`: `git pull` no cambia la copia
de `/usr/local/bin`. Va justo despues de `git pull` porque el backend nuevo
necesita el script nuevo; no toques el panel entre uno y otro.

## Desarrollo

Con `env: local` no hace falta `sudo` ni tocar WireGuard (aunque si `wg`, para
generar las claves de los peers).

```bash
composer install
composer server   # http://localhost:8980
composer test
```
