# Isolated Linux validation of the optional OpenSSL 3.5 ML-KEM provider.
# Install Composer dependencies on the host, then mount the checkout at /sdk.
ARG PHP_IMAGE=php:8.4-cli-trixie@sha256:150f2510d8d74a01a9dffa2fcaf1ec59050b9b8d6cf5c29ffa32b668f4fa0f01
FROM ${PHP_IMAGE}
RUN apt-get update \
    && apt-get install -y --no-install-recommends libgmp-dev libffi-dev libopus0 \
    && docker-php-ext-install -j1 gmp ffi \
    && rm -rf /var/lib/apt/lists/*
ENV MVO_MLKEM_LIBRARY=/usr/lib/x86_64-linux-gnu/libcrypto.so.3
ENV MVO_OPUS_LIBRARY=/usr/lib/x86_64-linux-gnu/libopus.so.0
WORKDIR /sdk
ENTRYPOINT ["php", "-d", "ffi.enable=true", "-d", "zend.assertions=1"]
