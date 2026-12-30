# Web publico

Para compartir los peers: entrega la configuración mediante un link que vence a
los 15 minutos y un código de 6 dígitos. Esta aplicación **si** debe ser
publica.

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

Copia aquí el `public.pem` que generaste en el paso 3 del
[backend](../backend/README.md). Si esta en el mismo servidor:

```bash
cp ../backend/public.pem .
```

La llave privada nunca se copia aquí.

### 4. Configuración

```bash
cp config.example.yml config.yml
```

- `env`: en el servidor debe ser `production`.

- `databases`: no cambies, el proyecto esta pensado para sqlite3. La ruta
(`./sharedlinks.db`) es relativa a la carpeta de `config.yml`, y el archivo debe
existir.

- `cors`: no cambies.

- `key_public`: la llave publica del paso 3, con la ruta completa
(`/var/www/dashvpn/sharedlinks/public.pem`).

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
