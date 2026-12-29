#!/bin/sh
set -eu

SERVER_NAME="${SERVER_NAME:-www.example.com}"
LOG_LEVEL="${LOG_LEVEL:-info}"
TZ="${TZ:-Asia/Shanghai}"
PHP_MEMORY_LIMIT="${PHP_MEMORY_LIMIT:-512M}"
ENABLE_FFMPEG="${ENABLE_FFMPEG:-false}"
ENABLE_IPV6="${ENABLE_IPV6:-false}"

HTTP_PORT="${HTTP_PORT:-80}"
HTTPS_PORT="${HTTPS_PORT:-443}"

ENABLE_HTTPS="${ENABLE_HTTPS:-false}"
FORCE_HTTPS="${FORCE_HTTPS:-false}"
CERT_FILE="${CERT_FILE:-/etc/ssl/certs/server.crt}"
KEY_FILE="${KEY_FILE:-/etc/ssl/private/server.key}"

echo 'Updating configurations'

# Optional ffmpeg installation
if [ "$ENABLE_FFMPEG" = "true" ]; then
    echo "Using Aliyun mirror for package installation..."
    sed -i 's/dl-cdn.alpinelinux.org/mirrors.aliyun.com/g' /etc/apk/repositories
    if ! command -v ffmpeg >/dev/null 2>&1; then
        echo "Installing ffmpeg..."
        apk update
        apk add --no-cache ffmpeg
    else
        echo "ffmpeg is already installed."
    fi
else
    echo "Skipping ffmpeg installation."
fi

# Validate certificate files for HTTPS
if [ "$ENABLE_HTTPS" = "true" ]; then
    if [ ! -f "$CERT_FILE" ] || [ ! -f "$KEY_FILE" ]; then
        echo "ERROR: ENABLE_HTTPS=true but certificate files not found!"
        exit 1
    fi
fi

# Create reusable FastCGI configuration file
echo "Creating reusable FastCGI configuration file: /etc/nginx/php-fastcgi.conf"
cat <<'EOF' > /etc/nginx/php-fastcgi.conf
include fastcgi_params;
fastcgi_pass 127.0.0.1:9000;
fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
fastcgi_param HTTPS $https if_not_empty;
fastcgi_param REWRITE_ENABLE 1;
fastcgi_buffers 16 32k;
fastcgi_buffer_size 32k;
fastcgi_index index.php;
fastcgi_read_timeout 300s;
fastcgi_send_timeout 300s;
EOF


# Generate Nginx configuration
echo "Generating Nginx configuration..."

# Common locations config
cat <<'EOF' > /etc/nginx/common-locations.conf
autoindex off;

# Block /data except icon directory
location ^~ /data/ {
    deny all;
}
location ^~ /data/icon/ {
    allow all;
}

# Rewrite endpoints
location = / { rewrite ^ /index.php?$query_string last; }
location = /tv.m3u { rewrite ^ /index.php?type=m3u&$query_string last; }
location = /tv.txt { rewrite ^ /index.php?type=txt&$query_string last; }
location = /t.xml { rewrite ^ /index.php?type=xml&$query_string last; }
location = /t.xml.gz { rewrite ^ /index.php?type=gz&$query_string last; }

# PHP FastCGI
location ~ \.php$ {
    include /etc/nginx/php-fastcgi.conf;
}

# Allow larger uploads
client_max_body_size 100M;

# Gzip 压缩文本类响应（XMLTV / JSON / M3U 体积可降 80% 以上）
gzip on;
gzip_comp_level 5;
gzip_min_length 1024;
gzip_proxied any;
gzip_vary on;
gzip_types text/plain text/css application/json application/xml text/xml application/javascript text/javascript application/vnd.apple.mpegurl image/svg+xml;
EOF


# Use /tmp for all temporary files
if ! grep -q "nginx-client-body" /etc/nginx/nginx.conf; then
    sed -i '/http {/a \
    client_body_temp_path /tmp/nginx-client-body;\n\
    fastcgi_temp_path /tmp/nginx-fastcgi;\n\
    proxy_temp_path /tmp/nginx-proxy;\n\
    uwsgi_temp_path /tmp/nginx-uwsgi;\n\
    scgi_temp_path /tmp/nginx-scgi;\n\
    ' /etc/nginx/nginx.conf
fi

# Build Nginx server blocks
if [ "$ENABLE_HTTPS" = "true" ]; then

    if [ "$FORCE_HTTPS" = "true" ]; then
cat <<EOF > /etc/nginx/http.d/default.conf
server {
    listen ${HTTP_PORT};
    listen [::]:${HTTP_PORT};
    server_name ${SERVER_NAME};
    return 301 https://\$host\$request_uri;
}
EOF
    else
cat <<EOF > /etc/nginx/http.d/default.conf
server {
    listen ${HTTP_PORT};
    listen [::]:${HTTP_PORT};
    server_name ${SERVER_NAME};
    root /htdocs;

    include /etc/nginx/common-locations.conf;

    access_log /dev/null;
    error_log /dev/stderr ${LOG_LEVEL};
}
EOF
    fi

# HTTPS block
cat <<EOF >> /etc/nginx/http.d/default.conf

server {
    listen ${HTTPS_PORT} ssl;
    listen [::]:${HTTPS_PORT} ssl;
    server_name ${SERVER_NAME};

    ssl_certificate     ${CERT_FILE};
    ssl_certificate_key ${KEY_FILE};

    root /htdocs;

    include /etc/nginx/common-locations.conf;

    access_log /dev/null;
    error_log /dev/stderr ${LOG_LEVEL};
}
EOF

else

# HTTP only
cat <<EOF > /etc/nginx/http.d/default.conf
server {
    listen ${HTTP_PORT};
    listen [::]:${HTTP_PORT};
    server_name ${SERVER_NAME};
    root /htdocs;

    include /etc/nginx/common-locations.conf;

    access_log /dev/null;
    error_log /dev/stderr ${LOG_LEVEL};
}
EOF

fi

# IPv6 control (default OFF)
if [ "$ENABLE_IPV6" != "true" ]; then
    echo "IPv6 disabled by configuration, removing IPv6 listen directives"
    sed -i '/listen \[::\]/d' /etc/nginx/http.d/default.conf
fi

# Apply PHP settings
sed -i "s/memory_limit = .*/memory_limit = ${PHP_MEMORY_LIMIT}/" /etc/php83/php.ini
sed -i "s#^;date.timezone =\$#date.timezone = \"${TZ}\"#" /etc/php83/php.ini
sed -i "s/upload_max_filesize = .*/upload_max_filesize = 100M/" /etc/php83/php.ini
sed -i "s/post_max_size = .*/post_max_size = 100M/" /etc/php83/php.ini
sed -i "s/^max_execution_time = .*/max_execution_time = 300/" /etc/php83/php.ini

# PHP 性能与安全基线：启用 opcache（无需每次请求重新编译 PHP 文件），关闭 expose_php
mkdir -p /etc/php83/conf.d
cat <<'EOF' > /etc/php83/conf.d/99-iptv-tuning.ini
opcache.enable=1
opcache.enable_cli=1
opcache.memory_consumption=128
opcache.interned_strings_buffer=16
opcache.max_accelerated_files=10000
opcache.validate_timestamps=0
opcache.save_comments=1
realpath_cache_size=4096K
realpath_cache_ttl=600
expose_php=Off
EOF

# Run PHP-FPM as nginx user
sed -i 's/^user = .*/user = nginx/' /etc/php83/php-fpm.d/www.conf
sed -i 's/^group = .*/group = nginx/' /etc/php83/php-fpm.d/www.conf

# 调整 php-fpm 进程池（Alpine 默认 pm.max_children=5，并发稍高即排队）；缺少配置项时追加
sed -i -e 's/^pm = .*/pm = dynamic/' \
       -e 's/^pm.max_children = .*/pm.max_children = 32/' \
       -e 's/^pm.start_servers = .*/pm.start_servers = 4/' \
       -e 's/^pm.min_spare_servers = .*/pm.min_spare_servers = 2/' \
       -e 's/^pm.max_spare_servers = .*/pm.max_spare_servers = 8/' \
       -e 's/^pm.max_requests = .*/pm.max_requests = 500/' \
       -e 's/^;*slowlog = .*/slowlog = \/proc\/self\/fd\/2/' \
       -e 's/^;*request_slowlog_timeout = .*/request_slowlog_timeout = 10s/' \
       /etc/php83/php-fpm.d/www.conf
for kv in "pm = dynamic" "pm.max_children = 32" "pm.start_servers = 4" "pm.min_spare_servers = 2" "pm.max_spare_servers = 8" "pm.max_requests = 500"; do
    key=$(echo "$kv" | cut -d'=' -f1 | tr -d ' ')
    grep -q "^${key} =" /etc/php83/php-fpm.d/www.conf || printf '%s\n' "$kv" >> /etc/php83/php-fpm.d/www.conf
done

# Set system timezone
if [ -e /etc/localtime ]; then rm -f /etc/localtime; fi
ln -s /usr/share/zoneinfo/${TZ} /etc/localtime

echo 'Running crond.php, php-fpm and nginx'

# Change ownership of /htdocs
chown -R nginx:nginx /htdocs
chmod 755 /htdocs

# Change session directory permissions
chmod 1777 /tmp

# Run crond.php as nginx user
if [ -f /htdocs/crond.php ]; then
    cd /htdocs
    su -s /bin/sh -c "php crond.php &" "nginx"
fi

# Start services
memcached -u nobody -d
php-fpm83 -D
exec nginx -g 'daemon off;'