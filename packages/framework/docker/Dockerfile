# Test image: PHP with GD, which the image optimizer needs.
ARG PHP=8.3
FROM php:${PHP}-cli
RUN apt-get update -qq && apt-get install -qq -y libjpeg-dev libpng-dev libwebp-dev >/dev/null \
 && docker-php-ext-configure gd --with-jpeg --with-webp >/dev/null && docker-php-ext-install -j4 gd pcntl >/dev/null
