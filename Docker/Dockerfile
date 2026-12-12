# PHP, Apache, and FFmpeg. Whisper is not in this image. Captions stay off
# until a later image adds whisper-cli and a model.
FROM php:8.4-apache-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        ffmpeg \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers proxy proxy_http \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/video-server

COPY . /var/www/video-server

RUN bash bin/install-tusd.sh \
    && install -m 0755 var/tusd/tusd /usr/local/bin/tusd \
    && install -m 0644 Docker/apache.conf /etc/apache2/sites-available/video.conf \
    && install -m 0644 Docker/php.ini /usr/local/etc/php/conf.d/video.ini \
    && install -m 0755 Docker/entrypoint.sh /usr/local/bin/video-entrypoint \
    && install -m 0644 Docker/render-config.php /usr/local/bin/video-render-config.php \
    && install -m 0644 Docker/wait-mysql.php /usr/local/bin/video-wait-mysql.php \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/fqdn.conf \
    && a2enconf fqdn \
    && a2dissite 000-default \
    && a2ensite video \
    && rm -rf var/tusd \
    && ln -sf /dev/stdout /var/log/apache2/video-access.log \
    && ln -sf /dev/stderr /var/log/apache2/video-error.log \
    && mkdir -p /data/uploads /data/published/media \
    && apachectl configtest \
    && chown -R www-data:www-data /var/www/video-server

EXPOSE 80

ENTRYPOINT ["bash", "/usr/local/bin/video-entrypoint"]
CMD ["web"]
