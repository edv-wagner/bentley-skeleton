# syntax=docker/dockerfile:1.7
#
# One image, used unchanged in development and production (ADR-0004). Dev and prod differ in
# configuration and in what compose mounts over the top — not in what is built. "Works on my
# machine" therefore means considerably more here than usual.

# The FrankenPHP release this image is built from, used by BOTH frankenphp stages below.
#
# One variable for both on purpose. We compile our own frankenphp binary (stage 3) and run it
# against the base image's libphp (stage 4), so the two must come from the same release — a
# binary built against one PHP release's headers loaded against a different libphp is exactly
# the kind of breakage that shows up as a segfault under load rather than a build error. The
# floating `php8.5` tag would let those drift apart silently on any upstream release.
#
# Bumping this is a deliberate, verifiable act: change it, rebuild, run the suite (ADR-0032).
ARG FRANKENPHP_VERSION=1.14.1

# ---------------------------------------------------------------- 1. PHP dependencies
FROM composer:2 AS vendor

WORKDIR /app
COPY backend/composer.json backend/composer.lock backend/symfony.lock ./

# --no-scripts because the application source is not here yet: Symfony's post-install
# scripts would try to warm a cache for code that does not exist. The cache mount makes a
# rebuild after an unrelated change nearly free.
#
# Two things guard against a flaky install:
#
#  1. COMPOSER_AUTH, passed as a build secret when available. Composer fetches dist zipballs
#     for GitHub-hosted packages from api.github.com, which is aggressively rate-limited for
#     unauthenticated callers — the failure surfaces as an opaque HTTP 504 partway through.
#     A token removes the cause rather than the symptom. Supply it in CI with
#     `--secret id=composer_auth,src=<file>` containing composer's auth.json shape.
#  2. A bounded retry, because even authenticated the endpoint returns the occasional 504,
#     and a lockfile install is deterministic — retrying cannot install anything different.
RUN --mount=type=cache,target=/tmp/composer \
    --mount=type=secret,id=composer_auth,required=false \
    export COMPOSER_CACHE_DIR=/tmp/composer \
    && export COMPOSER_AUTH="$(cat /run/secrets/composer_auth 2>/dev/null || true)" \
    && for attempt in 1 2 3 4 5; do \
        composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader \
            && break; \
        if [ "$attempt" = 5 ]; then echo "composer install failed after 5 attempts" >&2; exit 1; fi; \
        echo "composer install failed (attempt $attempt) — retrying in $((attempt * 5))s" >&2; \
        sleep $((attempt * 5)); \
    done

# ---------------------------------------------------------------- 2. SPA build
FROM node:26-alpine AS spa

WORKDIR /spa
COPY frontend/package.json frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci
COPY frontend/ ./
RUN npm run build

# ---------------------------------------------------------------- 3. The frankenphp binary
# Compile frankenphp ourselves, from the release's own source, with its vulnerable Go modules
# upgraded first.
#
# Why this exists at all: everything Trivy flagged on `usr/local/bin/frankenphp` is a Go
# module COMPILED INTO the upstream binary — six HIGH/CRITICAL findings across x/crypto, grpc
# and kin-openapi. The `apt-get upgrade` in the next stage cannot reach them, and neither could
# a newer tag: when this stage was written, `php8.5`, `1.12.7-php8.5` and `1-php8.5` were one
# digest, and upstream ships its releases against whatever modules were current when it cut
# them. So the choice was to accept them with an expiry date forever, or to rebuild the binary.
# This rebuilds it (ADR-0032).
#
# The builder image is the upstream `builder` stage: it already carries the full frankenphp
# source at /go/src/app, the Go toolchain, libphp, the watcher library and the CGO_* flags the
# link needs. We change nothing about the build except the module versions — the resulting
# binary reports the same FrankenPHP, PHP and Caddy versions as the upstream binary of the same
# release and exposes an IDENTICAL Caddy module set (compare on each bump, see ADR-0032) and
# PHP extension list.
FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-builder-php8.5 AS frankenphp-src

# Re-declared to bring the global ARG into this stage. A global ARG reaches `FROM` lines but
# NOT the body of a stage, and the version is stamped into the binary's version string below —
# under `set -u` an out-of-scope ARG is an unbound variable that fails the build. It picks up
# the global default, so there is still one place to change the version.
ARG FRANKENPHP_VERSION

# The modules that keep producing advisories, floated to their newest release so a REBUILD
# closes tomorrow's CVE without anyone editing this file. That is the point: `main` stays
# current by building, not by somebody remembering to bump a pin.
#
# Only these float. The FrankenPHP, PHP and Caddy versions stay pinned by FRANKENPHP_VERSION
# above, so what floats is transitive library code, never the server we run. When a float
# breaks compilation the BUILD fails, which is loud and ships nothing — the failure mode we
# want. Add a module here when Trivy names one; that is a one-line change.
#
# A module may be pinned instead when its newest release is the vulnerable one (ADR-0035).
ARG GO_MODULE_UPGRADES="golang.org/x/crypto@latest google.golang.org/grpc@latest github.com/getkin/kin-openapi@latest"

# Changing this re-runs the layer, so `@latest` actually re-resolves instead of being served
# from a cached layer that pinned itself the day it was first built. CI passes the date.
ARG SECURITY_REFRESH=0

# The Go standard library is compiled into the binary as well, so a fix in net/http or
# crypto/tls reaches it only through a newer Go. The builder ships whatever Go was current when
# the image was cut and forbids switching (`GOTOOLCHAIN=local`); `toolchain@patch` moves it to
# the newest PATCH release of the same Go line on every rebuild — never to a new minor, whose
# behaviour changes are not ours to take on unannounced.
RUN set -eux; \
    echo "security refresh: ${SECURITY_REFRESH}"; \
    cd /go/src/app/caddy; \
    export GOTOOLCHAIN=auto; \
    go get toolchain@patch; \
    go version; \
    go get ${GO_MODULE_UPGRADES}; \
    go mod tidy; \
    cd frankenphp; \
    GOBIN=/usr/local/bin ../../go.sh install -buildvcs=false \
        -ldflags "-w -s \
        -X 'github.com/caddyserver/caddy/v2.CustomVersion=FrankenPHP v${FRANKENPHP_VERSION} PHP ${PHP_VERSION} Caddy' \
        -X 'github.com/caddyserver/caddy/v2.CustomBinaryName=frankenphp' \
        -X 'github.com/caddyserver/caddy/v2/modules/caddyhttp.ServerHeader=FrankenPHP Caddy'"; \
    frankenphp version

# ---------------------------------------------------------------- 4. Runtime
FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-php8.5 AS runtime

# OpenTelemetry is a build-time opt-in: opentelemetry-auto-symfony hard-requires the
# extension, so it has to exist when composer installs, regardless of the runtime env flag
# that decides whether it actually traces (ADR-0017).
ARG WITH_OTEL=0

# Re-declared in this stage: an ARG is scoped to the stage that declares it, and without it
# the upgrade below runs from a layer cached the day it was first built. That is how the image
# came to ship linux-libc-dev 6.12.105-1 while 6.12.107-1 — which fixes three HIGH findings —
# had been in the mirror for days: the layer was never re-run, so `apt-get upgrade` had
# nothing to do. CI passes today's date; local `make up` leaves it at 0 and stays cached.
ARG SECURITY_REFRESH=0

# Patch the base image's OS packages before anything else.
#
# Everything Trivy flags on this image comes from the base — 56 HIGH findings on the first
# clean CI run, every one of them a Debian package with a published fix that the upstream
# image simply had not rebuilt against. Upgrading here fixes all of them at build time
# instead of accepting them, which is the difference between a scan that means something and
# a list of things somebody stopped reading.
#
# It does cost reproducibility: two builds of the same Dockerfile can pull different package
# versions. That is the right trade for a security baseline — pin the base image by digest if
# you need bit-identical rebuilds.
RUN echo "security refresh: ${SECURITY_REFRESH}" \
    && apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

RUN install-php-extensions \
        pdo_pgsql \
        redis \
        intl \
        opcache \
        zip \
    && if [ "$WITH_OTEL" = "1" ]; then install-php-extensions opentelemetry; fi

WORKDIR /app

# Non-root. FrankenPHP binds :80 and :443 inside the container, so it needs the capability
# to bind privileged ports without being root.
# Our binary, not the base image's. Placed here so the setcap below applies to it, and after
# the apt/extension layers so a rebuilt binary does not invalidate them.
COPY --from=frankenphp-src /usr/local/bin/frankenphp /usr/local/bin/frankenphp

RUN groupadd -g 1000 app \
    && useradd -u 1000 -g app -m -s /bin/sh app \
    && setcap cap_net_bind_service=+ep /usr/local/bin/frankenphp \
    && mkdir -p /app/var /data /config \
    && chown -R app:app /app /data /config

COPY --chown=app:app backend/ /app/
COPY --from=vendor  --chown=app:app /app/vendor /app/vendor
COPY --from=spa     --chown=app:app /spa/dist   /app/public/
COPY --chown=app:app docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile
COPY --chown=app:app docker/frankenphp/php.ini   /usr/local/etc/php/conf.d/app.ini

# Dependencies that only exist for tests and code generation must not ship.
RUN rm -rf /app/tests /app/fixtures /app/var/cache/* /app/var/log/*

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    # Written at build time; the read-only rootfs in compose.prod.yaml means nothing may
    # write to the image at runtime, so the cache has to already be warm.
    SERVER_NAME=:80

# The authoritative classmap and the warm cache are built here, as root, and composer is
# removed again afterwards: a build tool in a production image is extra attack surface for
# no runtime benefit. Both steps must happen at build time because the production container
# runs with a read-only root filesystem — nothing can be generated on first request.
COPY --from=vendor /usr/bin/composer /usr/local/bin/composer

# Empty stand-ins for the runtime secrets, at the paths compose mounts them on.
#
# `cache:warmup --env=prod` below RESOLVES every env var the prod configuration names, and
# `%env(file:...)%` insists on a regular file that exists — /dev/null is a character device
# and is rejected. Docker mounts the real secrets over this directory at runtime, so these
# files are never read by a running container; they exist so the image can be built at all.
RUN mkdir -p /run/secrets \
    && for s in app_secret jwt_passphrase totp_secret_key db_password db_owner_password; do \
         : > "/run/secrets/$s"; \
       done

# The image carries no .env, and nothing in it decides the configuration (ADR-0041).
#
# backend/.env is excluded from the build context. The warmup boots the kernel and needs a .env
# to exist, so it gets the committed TEMPLATE for the length of this one RUN and the file is gone
# again before the layer is written — no placeholder secrets, nothing a published image could be
# suspected of leaking. The secret slots in the template are empty, and that is enough: the prod
# configuration reads the secrets from the stand-in files above, not from the environment.
#
# At runtime the deployment's own backend/.env reaches the container as real environment
# variables (compose.prod.yaml, env_file). The .env.local.php below returns an empty array, which
# tells Symfony's Dotenv not to look for a .env file at all. A variable the deployment did not
# set therefore fails with "Environment variable not found" — loudly, and bin/install looks for
# exactly that in a throwaway container before it replaces anything — instead of quietly taking
# a development default from a file baked in by whoever built the image. That quiet default is
# how production ran with HSTS off and DEFAULT_URI=http://localhost while backend/.env on the
# server said otherwise.
RUN cp /app/.env.example /app/.env \
    && composer dump-autoload --classmap-authoritative --no-dev \
    && php bin/console cache:warmup --env=prod --no-debug \
    && rm -f /app/.env /usr/local/bin/composer \
    && printf '<?php\n\n// See the Dockerfile: the configuration comes from the environment only.\nreturn [];\n' > /app/.env.local.php \
    && chown -R app:app /app/vendor /app/var

USER app

# Readiness, not liveness: the container is only "healthy" once its dependencies answer.
HEALTHCHECK --interval=15s --timeout=5s --start-period=30s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:80/health/ready") === false ? 1 : 0);'

EXPOSE 80 443 443/udp

CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]

# ---------------------------------------------------------------- 5. Development
# Extends the production runtime rather than diverging from it: same base, same extensions,
# same web server, same user. What dev adds is the require-dev packages (makers, fixtures,
# Foundry, the debug toolbar), Xdebug, and an opcache configuration that notices edits.
#
# A dev container cannot simply run the production image with APP_ENV=dev: config/bundles.php
# enables dev-only bundles, and those are not installed by `composer install --no-dev`, so
# the kernel fails to boot on the first request.
FROM runtime AS dev

USER root

# Development reads backend/.env like any Symfony app does. Without this, a dev image run
# without the source mount would inherit the runtime stage's "environment only" switch.
RUN rm -f /app/.env.local.php

COPY --from=vendor /usr/bin/composer /usr/local/bin/composer
COPY docker/frankenphp/php.dev.ini /usr/local/etc/php/conf.d/zz-dev.ini

RUN install-php-extensions xdebug

# Restore what the production stage stripped, then install with dev dependencies.
COPY --chown=app:app backend/composer.json backend/composer.lock backend/symfony.lock /app/
RUN --mount=type=cache,target=/tmp/composer \
    --mount=type=secret,id=composer_auth,required=false \
    export COMPOSER_CACHE_DIR=/tmp/composer \
    && export COMPOSER_AUTH="$(cat /run/secrets/composer_auth 2>/dev/null || true)" \
    && export COMPOSER_ALLOW_SUPERUSER=1 \
    && for attempt in 1 2 3 4 5; do \
        composer install --no-scripts --no-interaction --prefer-dist && break; \
        if [ "$attempt" = 5 ]; then exit 1; fi; \
        sleep $((attempt * 5)); \
    done \
    && rm -rf /app/var/cache/* \
    && chown -R app:app /app/vendor /app/var

ENV APP_ENV=dev \
    APP_DEBUG=1 \
    XDEBUG_MODE=off

USER app

# Nothing is warmed here: the source is bind-mounted over this image, so a cache built now
# would describe code that is about to be replaced.
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
