FROM php:8.2-apache

# Bot runtimes: Python (venv), Node.js, git (GitHub deploy), util-linux (setsid)
RUN apt-get update \
 && apt-get install -y --no-install-recommends python3 python3-venv python3-pip nodejs npm git util-linux ca-certificates \
 && rm -rf /var/lib/apt/lists/*

# Upload limit 1 MB
RUN printf "upload_max_filesize=1M\npost_max_size=2M\n" > /usr/local/etc/php/conf.d/uploads.ini

ENV DB_FILE=/data/database.db \
    BOTS_DIR=/data/bots

COPY . /var/www/html/

RUN rm -f /var/www/html/Dockerfile /var/www/html/README.md /var/www/html/.gitignore \
 && mkdir -p /data/uploads /data/bots \
 && rm -rf /var/www/html/uploads \
 && ln -s /data/uploads /var/www/html/uploads \
 && chown -R www-data:www-data /var/www/html /data

EXPOSE 80
