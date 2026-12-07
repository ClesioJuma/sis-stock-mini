FROM php:7.0-apache

ARG APP_VERSION=dev
ENV APP_VERSION=${APP_VERSION}
ENV TZ=Africa/Maputo

RUN echo "date.timezone=Africa/Maputo" > /usr/local/etc/php/conf.d/timezone.ini \
 && a2enmod rewrite

# Debian Stretch EOL -> usar archive.debian.org
RUN sed -i 's|http://deb.debian.org/debian|http://archive.debian.org/debian|g' /etc/apt/sources.list \
 && sed -i 's|http://security.debian.org/debian-security|http://archive.debian.org/debian-security|g' /etc/apt/sources.list \
 && sed -i '/stretch-updates/d' /etc/apt/sources.list \
 && echo 'Acquire::Check-Valid-Until "false";' > /etc/apt/apt.conf.d/99no-check-valid-until \
 && echo 'Acquire::AllowInsecureRepositories "true";' > /etc/apt/apt.conf.d/99allow-insecure \
 && echo 'Acquire::AllowDowngradeToInsecureRepositories "true";' >> /etc/apt/apt.conf.d/99allow-insecure

RUN apt-get -o Acquire::AllowInsecureRepositories=true \
            -o Acquire::AllowDowngradeToInsecureRepositories=true \
            -o Acquire::Check-Valid-Until=false update \
 && apt-get -y --allow-unauthenticated install \
    curl \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libicu-dev \
    libzip-dev \
    zlib1g-dev \
 && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd \
    --with-freetype-dir=/usr/include/ \
    --with-jpeg-dir=/usr/include/ \
 && docker-php-ext-install -j$(nproc) mysqli pdo pdo_mysql mbstring gd zip

RUN mkdir -p /var/lib/php/sessions \
 && chown -R www-data:www-data /var/lib/php/sessions \
 && chmod 0775 /var/lib/php/sessions

RUN { \
      echo 'session.save_handler = files'; \
      echo 'session.save_path = "/var/lib/php/sessions"'; \
    } > /usr/local/etc/php/conf.d/99-session-path.ini \
 && { \
      echo 'session.upload_progress.enabled = Off'; \
      echo 'memory_limit = -1'; \
      echo 'upload_max_filesize = 64M'; \
      echo 'post_max_size = 64M'; \
      echo 'max_execution_time = 300'; \
    } > /usr/local/etc/php/conf.d/zz-php2shell-mitigation.ini

COPY docker/vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

COPY . /var/www/html/
RUN mkdir -p /var/www/html/application/cache /var/www/html/application/logs \
 && chown -R www-data:www-data /var/www/html/application/cache /var/www/html/application/logs \
 && chmod -R 0775 /var/www/html/application/cache /var/www/html/application/logs

HEALTHCHECK --interval=10s --timeout=5s --start-period=15s --retries=3 \
  CMD php -r '$c=@file_get_contents("http://127.0.0.1/health"); if($c===false){exit(1);} $d=json_decode($c,true); exit(isset($d["status"])&&$d["status"]==="ok"?0:1);'

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["apache2-foreground"]
