# Qualimetrix - Docker Image
# Multi-stage build for minimal image size

# Build stage
FROM php:8.4-cli-alpine AS builder

RUN apk add --no-cache bash curl unzip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /build

# Copy composer files
COPY composer.json composer.lock ./

# Composer writes the root version during install, before Box dumps the autoloader.
ARG COMPOSER_ROOT_VERSION
RUN composer install \
    --no-dev \
    --no-scripts \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --no-autoloader

# Copy source code
COPY . .

RUN composer dump-autoload --no-dev --no-interaction --optimize \
    && QMX_BOX_USE_CURL=1 bash scripts/build-phar.sh

# Final stage
FROM php:8.4-cli-alpine

LABEL maintainer="FractalizeR"
LABEL description="Qualimetrix - PHP Static Analysis Tool"

# pcntl lets PID 1 handle interruption and release report and worker temporaries.
# The base PHP CLI supplies sqlite3, posix and proc_open.
RUN php --ri sqlite3 && docker-php-ext-install pcntl && apk add --no-cache git

# The first run creates /cache/qmx as a private directory for its UID; use a
# separate cache volume when running the image as another user.
ENV XDG_CACHE_HOME=/cache
RUN mkdir -m 1777 /cache

# Set working directory for analyzed projects
WORKDIR /app

# amphp/parallel needs the resolved filename to end in .phar.
COPY --from=builder --chmod=755 /build/build/qmx.phar /usr/local/bin/qmx.phar
RUN ln -s qmx.phar /usr/local/bin/qmx

# Set entrypoint
ENTRYPOINT ["qmx"]

# No default command, deliberately.
#
# This said `analyze` from the repository's first commit and there has never
# been such a command, so `docker run qmx` exited 3 with
# `Command "analyze" is not defined.` The obvious repair -- `check .` -- is
# worse than the bug it fixes: /app is empty unless the caller mounts
# something, and `check` over an empty tree reports "No violations found" and
# exits 0. A forgotten `-v` would turn a loud refusal into a permanently green
# run in someone's CI.
#
# With no CMD the entrypoint prints usage, which is the honest answer to
# "you did not say what to do". Every documented invocation passes a command.
