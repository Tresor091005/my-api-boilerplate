FROM serversideup/php:8.4-frankenphp AS base

USER root
RUN install-php-extensions intl bcmath
# The base image ships an older Composer; keep it on the latest stable.
RUN composer self-update --stable

# DuckDB and its Excel extension, for imports and exports. Change the version and every checksum together.
ARG DUCKDB_VERSION=2.0.1
RUN set -eu; \
    case "$(dpkg --print-architecture)" in \
        amd64) arch=amd64; \
            cli=b676268be4d39e4e41a904442c9796c9914e645cc085c7505f048f2c992b5eca; \
            excel=d4506dfb3e737625a26e8c83da66916801c3f962729cf7736ed0b5603ff5283d ;; \
        arm64) arch=arm64; \
            cli=84e37891fcc45c887e30220f51a4914995cd8174139e87f8efd311ac83c956a7; \
            excel=b356be75abe1073f091d9f95ac944615ed942992618711155c4153b67d11a275 ;; \
        *) echo "No DuckDB build for this architecture." >&2; exit 1 ;; \
    esac; \
    cd /tmp; \
    curl -fsSL -o duckdb.tar.gz "https://github.com/duckdb/duckdb/releases/download/v${DUCKDB_VERSION}/duckdb-cli-linux-${arch}.tar.gz"; \
    curl -fsSL -o excel.gz "https://extensions.duckdb.org/v${DUCKDB_VERSION}/linux_${arch}/excel.duckdb_extension.gz"; \
    echo "${cli}  duckdb.tar.gz" | sha256sum -c -; \
    echo "${excel}  excel.gz" | sha256sum -c -; \
    tar -xzf duckdb.tar.gz -C /usr/local/bin duckdb; \
    mkdir -p /usr/local/lib/duckdb; \
    gunzip -c excel.gz > /usr/local/lib/duckdb/excel.duckdb_extension; \
    chmod 755 /usr/local/bin/duckdb; \
    chmod 644 /usr/local/lib/duckdb/excel.duckdb_extension; \
    rm duckdb.tar.gz excel.gz

USER www-data
WORKDIR /var/www/html


FROM base AS runtime

COPY --chown=www-data:www-data . .

RUN mkdir -p \
        storage/app/public \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && composer install \
        --no-dev \
        --prefer-dist \
        --no-interaction \
        --no-progress \
        --optimize-autoloader

COPY --chmod=755 docker/app/entrypoint.runtime.sh /etc/entrypoint.d/10-app-runtime.sh


# Keep development last until the Compose files select build targets explicitly.
FROM base AS development

USER root

ARG USER_ID=1000
ARG GROUP_ID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends git \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pcov \
    && docker-php-serversideup-set-id www-data "${USER_ID}:${GROUP_ID}" \
    && docker-php-serversideup-set-file-permissions --owner "${USER_ID}:${GROUP_ID}"

USER www-data

COPY --chmod=755 docker/app/entrypoint.development.sh /etc/entrypoint.d/10-app-development.sh
