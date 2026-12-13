FROM php:8.5-fpm

WORKDIR /var/www/html


RUN apt-get update && apt-get install -y \
    git \
    curl \
    qpdf \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libonig-dev \
    libxml2-dev \
    zip \
    unzip \
    libzip-dev \
    nodejs \
    npm \
    netcat-traditional


RUN apt-get clean && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd zip


COPY --from=composer:latest /usr/bin/composer /usr/bin/composer


COPY docker-entrypoint.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

COPY . /var/www/html

COPY php.ini /usr/local/etc/php/conf.d/uploads.ini

RUN composer install --no-interaction --no-plugins --no-scripts


RUN npm install && npm run build


EXPOSE 9000


ENTRYPOINT ["docker-entrypoint.sh"]

CMD ["php-fpm"]
