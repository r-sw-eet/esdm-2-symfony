FROM php:8.3-cli

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip git curl ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# Bake the upstream esdm CLI in so `esdmgen generate` can lint the model before
# generating. ESDM_VERSION pins the upstream esdm release.
ARG ESDM_VERSION=0.15.0
ARG TARGETARCH=amd64
RUN curl -fsSL "https://esdm.s3.fr-par.scw.cloud/${ESDM_VERSION}/esdm-linux-${TARGETARCH}" -o /usr/local/bin/esdm \
    && case "$TARGETARCH" in amd64) sum=db76e45729e5318023120143356df461dbddfbedf2108111c0d8b7b595f42a84 ;; arm64) sum=5076335000631e8701cf07fc610dcc86c806c7422fd86ad68eea27b212820019 ;; esac \
    && echo "$sum  /usr/local/bin/esdm" | sha256sum -c - \
    && chmod +x /usr/local/bin/esdm \
    && esdm version

WORKDIR /generator

COPY composer.json ./
# Only the packages of the tests need ext-mongodb.
RUN composer install --no-interaction --no-progress --no-dev --ignore-platform-req=ext-mongodb

COPY bin/ bin/
COPY src/ src/
COPY runtime/ runtime/

WORKDIR /work
ENTRYPOINT ["php", "/generator/bin/esdmgen"]
CMD ["targets"]
