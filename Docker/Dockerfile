# whisper.cpp and the English base model. The compiler does not stay in the app image.
# base.en is the model bin/ubuntu.sh installs. A larger model is a different file.
FROM debian:bookworm-slim AS whisper

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        cmake \
        curl \
        g++ \
        git \
        make \
        pkg-config \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /src
ARG WHISPER_VERSION=v1.9.6
RUN git clone --depth 1 --branch "${WHISPER_VERSION}" https://github.com/ggml-org/whisper.cpp.git

WORKDIR /src/whisper.cpp
RUN cmake -S . -B build \
        -DCMAKE_BUILD_TYPE=Release \
        -DBUILD_SHARED_LIBS=OFF \
        -DGGML_NATIVE=OFF \
        -DWHISPER_BUILD_TESTS=OFF \
        -DWHISPER_BUILD_SERVER=OFF \
    && cmake --build build -j"$(nproc)" --target whisper-cli \
    && bash models/download-ggml-model.sh base.en \
    && test "$(stat -c%s models/ggml-base.en.bin)" -ge 100000000 \
    && install -m 0755 build/bin/whisper-cli /usr/local/bin/whisper-cli \
    && install -m 0644 models/ggml-base.en.bin /opt/ggml-base.en.bin

# Playback. Apache, PHP, and the app. No encoder, no Whisper, no tusd.
FROM php:8.4-apache-bookworm AS serve

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/video-server

COPY . /var/www/video-server

RUN install -m 0644 Docker/apache-serve.conf /etc/apache2/sites-available/video.conf \
    && install -m 0644 Docker/php.ini /usr/local/etc/php/conf.d/video.ini \
    && install -m 0755 Docker/entrypoint.sh /usr/local/bin/video-entrypoint \
    && install -m 0644 Docker/render-config.php /usr/local/bin/video-render-config.php \
    && install -m 0644 Docker/wait-mysql.php /usr/local/bin/video-wait-mysql.php \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/fqdn.conf \
    && a2enconf fqdn \
    && a2dissite 000-default \
    && a2ensite video \
    && ln -sf /dev/stdout /var/log/apache2/video-access.log \
    && ln -sf /dev/stderr /var/log/apache2/video-error.log \
    && mkdir -p /data/published/media \
    && apachectl configtest \
    && chown -R www-data:www-data /var/www/video-server

EXPOSE 80

ENTRYPOINT ["bash", "/usr/local/bin/video-entrypoint"]
CMD ["web"]

# Manage and the worker. Same app as serve, plus the encoder, Whisper, and tusd.
FROM serve AS manage

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        ffmpeg \
        libgomp1 \
    && a2enmod proxy proxy_http \
    && rm -rf /var/lib/apt/lists/*

COPY --from=whisper /usr/local/bin/whisper-cli /usr/local/bin/whisper-cli
COPY --from=whisper /opt/ggml-base.en.bin /var/www/video-server/models/ggml-base.en.bin

RUN bash bin/install-tusd.sh \
    && install -m 0755 var/tusd/tusd /usr/local/bin/tusd \
    && rm -rf var/tusd \
    && install -m 0644 Docker/apache.conf /etc/apache2/sites-available/video.conf \
    && mkdir -p /data/uploads /data/published/media \
    && apachectl configtest \
    && chown www-data:www-data /var/www/video-server/models/ggml-base.en.bin
