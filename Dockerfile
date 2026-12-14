FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libonig-dev libpq-dev \
    && docker-php-ext-install intl mbstring pdo_pgsql \
    && printf '%s\n' \
        'memory_limit=128M' \
        'max_execution_time=0' \
        'upload_max_filesize=64M' \
        'post_max_size=64M' \
        > /usr/local/etc/php/conf.d/memory-limit.ini \
    && rm -rf /var/lib/apt/lists/*
