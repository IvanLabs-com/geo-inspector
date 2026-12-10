#!/bin/bash
# Provision the geoinspector Incus container: Debian trixie, nginx, PHP 8.4-FPM,
# MariaDB, WP-CLI, mkcert TLS for geoinspector.test, plugin bind-mounted from the repo.
# Idempotent enough to re-run. Usage: .dev/provision.sh
set -euo pipefail

NAME=geoinspector
DOMAIN=geoinspector.test
IP=10.10.10.236
ROOT=/var/www/$NAME
REPO="$(cd "$(dirname "$0")/.." && pwd)"
DEV="$REPO/.dev"
ADMIN_USER=admin
ADMIN_PASS="${ADMIN_PASS:-123456}"   # local .test site only; override with ADMIN_PASS=… .dev/provision.sh
EDITOR_USER=editor1
DB_PASS_FILE="$DEV/.dbpass"

[ -f "$DB_PASS_FILE" ] || { head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' > "$DB_PASS_FILE"; chmod 600 "$DB_PASS_FILE"; }
DB_PASS="$(cat "$DB_PASS_FILE")"

if ! incus info "$NAME" >/dev/null 2>&1; then
  incus init images:debian/trixie "$NAME" -c raw.idmap="both 1000 1000" -c boot.autostart=true \
    -c limits.memory=1GiB
  incus config device add "$NAME" eth0 nic network=incusbr0 name=eth0 ipv4.address="$IP"
  incus config device add "$NAME" plugin disk source="$REPO" path="$ROOT/wp-content/plugins/geo-inspector"
  incus start "$NAME"
  for i in $(seq 1 30); do incus exec "$NAME" -- getent hosts deb.debian.org >/dev/null 2>&1 && break; sleep 2; done
fi

x() { incus exec "$NAME" -- bash -lc "$1"; }

x "export DEBIAN_FRONTEND=noninteractive; apt-get update -q && apt-get install -yq --no-install-recommends \
  nginx mariadb-server php8.4-fpm php8.4-cli php8.4-mysql php8.4-curl php8.4-xml php8.4-mbstring \
  php8.4-intl php8.4-zip php8.4-gd php8.4-opcache curl ca-certificates unzip less git composer"

# WP-CLI
x "[ -x /usr/local/bin/wp ] || { curl -fsSLo /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar && chmod +x /usr/local/bin/wp; }"

# TLS via mkcert (CA lives on the host, only the leaf cert goes into the container)
mkdir -p "$DEV/certs"
[ -f "$DEV/certs/$DOMAIN.pem" ] || (cd "$DEV/certs" && mkcert "$DOMAIN")
x "mkdir -p /etc/ssl/$NAME"
incus file push "$DEV/certs/$DOMAIN.pem" "$NAME/etc/ssl/$NAME/$DOMAIN.pem"
incus file push "$DEV/certs/$DOMAIN-key.pem" "$NAME/etc/ssl/$NAME/$DOMAIN-key.pem"
x "chmod 640 /etc/ssl/$NAME/*-key.pem && chgrp www-data /etc/ssl/$NAME/*-key.pem"
# Let the container trust the mkcert CA too (for loopback REST calls / site health)
incus file push "$(mkcert -CAROOT)/rootCA.pem" "$NAME/usr/local/share/ca-certificates/mkcert-root.crt"
x "update-ca-certificates >/dev/null"

cat > "$DEV/nginx.conf" <<NGINX
server {
    listen 80;
    server_name $DOMAIN;
    return 301 https://\$host\$request_uri;
}
server {
    listen 443 ssl;
    http2 on;
    server_name $DOMAIN;
    ssl_certificate     /etc/ssl/$NAME/$DOMAIN.pem;
    ssl_certificate_key /etc/ssl/$NAME/$DOMAIN-key.pem;
    root $ROOT;
    index index.php;
    client_max_body_size 64m;
    location / { try_files \$uri \$uri/ /index.php?\$args; }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }
    location ~ /\.(?!well-known) { deny all; }
}
NGINX
incus file push "$DEV/nginx.conf" "$NAME/etc/nginx/sites-available/$NAME"
x "ln -sf /etc/nginx/sites-available/$NAME /etc/nginx/sites-enabled/$NAME; rm -f /etc/nginx/sites-enabled/default; nginx -t && systemctl reload nginx"
x "grep -q '$DOMAIN' /etc/hosts || echo '127.0.0.1 $DOMAIN' >> /etc/hosts"

# Database
x "mariadb -e \"CREATE DATABASE IF NOT EXISTS wp_$NAME CHARACTER SET utf8mb4; \
  CREATE USER IF NOT EXISTS 'wp_$NAME'@'localhost' IDENTIFIED BY '$DB_PASS'; \
  GRANT ALL ON wp_$NAME.* TO 'wp_$NAME'@'localhost'; FLUSH PRIVILEGES;\""

# WordPress
x "mkdir -p $ROOT && chown www-data:www-data $ROOT"
W="cd $ROOT && runuser -u www-data -- wp"
x "$W core is-installed 2>/dev/null" || {
  x "$W core download --skip-content || true"
  x "$W config create --dbname=wp_$NAME --dbuser=wp_$NAME --dbpass='$DB_PASS' --skip-check --force \
     --extra-php <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'DISABLE_WP_CRON', false );
PHP"
  x "mkdir -p $ROOT/wp-content/themes $ROOT/wp-content/uploads && chown www-data:www-data $ROOT/wp-content $ROOT/wp-content/plugins && chown -R www-data:www-data $ROOT/wp-content/themes $ROOT/wp-content/uploads"
  x "$W core install --url=https://$DOMAIN --title='GEO Inspector Lab' --admin_user=$ADMIN_USER \
     --admin_password='$ADMIN_PASS' --admin_email=admin@$DOMAIN --skip-email"
  x "$W theme install twentytwentyfive --activate"
  x "$W plugin install classic-editor"   # installed but inactive: toggle to test the meta box
  x "$W user create $EDITOR_USER editor1@$DOMAIN --role=editor --user_pass=\$(head -c 18 /dev/urandom | base64)"
  x "$W user create author1 author1@$DOMAIN --role=author --user_pass=\$(head -c 18 /dev/urandom | base64)"
}

# Separate test install (table prefix wptest_) selected by GEO_INSPECTOR_TESTS=1,
# so PHPUnit never touches the dev site's settings, keys, posts or audits.
x "grep -q GEO_INSPECTOR_TESTS $ROOT/wp-config.php || sed -i \"s/^\\\$table_prefix = 'wp_';/\\\$table_prefix = getenv( 'GEO_INSPECTOR_TESTS' ) ? 'wptest_' : 'wp_';/\" $ROOT/wp-config.php"

# Real cron every minute so audits don't wait for traffic (spec §10)
x "echo '* * * * * www-data cd $ROOT && /usr/local/bin/wp --url=https://$DOMAIN geo-inspector run-queue --quiet; /usr/local/bin/wp --url=https://$DOMAIN cron event run --due-now --quiet' > /etc/cron.d/wp-$NAME" || true
x "command -v cron >/dev/null || DEBIAN_FRONTEND=noninteractive apt-get install -yq cron"

cat > "$DEV/credentials.env" <<CRED
WP_URL=https://$DOMAIN
WP_ADMIN_USER=$ADMIN_USER
WP_ADMIN_PASSWORD=$ADMIN_PASS
CRED
chmod 600 "$DEV/credentials.env"
echo "OK: https://$DOMAIN  ($IP)"
grep -q "$DOMAIN" /etc/hosts || echo "ACTION NEEDED: echo '$IP $DOMAIN' | sudo tee -a /etc/hosts"
