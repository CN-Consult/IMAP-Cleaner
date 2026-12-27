FROM php:8.5-cli-trixie AS build

# Trixie no longer ships UW c-client, required by PECL imap.
RUN sed -i 's|http://deb.debian.org|https://deb.debian.org|g' /etc/apt/sources.list.d/debian.sources \
 && echo 'deb https://deb.debian.org/debian bookworm main' >/etc/apt/sources.list.d/imap.list \
 && apt-get update -qq \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
    libc-client2007e-dev libkrb5-dev libssl-dev unzip \
 && rm -rf /var/lib/apt/lists/* /etc/apt/sources.list.d/imap.list

RUN set -eu; for package in imap-1.0.3 mailparse-3.2.3; do \
    curl -fsSL "https://pecl.php.net/get/$package.tgz" -o /tmp/ext.tgz; \
    case "$package" in \
      imap-*) hash=0c2c0b1f94f299004be996b85a424e3d11ff65ac0a3c980db3213289a4a3faaf ;; \
      mailparse-*) hash=abd4264cea71c6c3cf317f30415760e7648542d440087528105c53c41c09679b ;; \
    esac; echo "$hash  /tmp/ext.tgz" | sha256sum -c -; \
    tar xzf /tmp/ext.tgz -C /tmp; cd "/tmp/$package"; phpize; \
    if [ "$package" = imap-1.0.3 ]; then ./configure --with-kerberos --with-imap-ssl; else ./configure; fi; \
    make -j2 >/dev/null; make install; docker-php-ext-enable "${package%-*}"; \
    done; php --ri imap; php --ri mailparse

RUN curl -fsSL https://getcomposer.org/download/2.11.4/composer.phar -o /usr/local/bin/composer \
 && echo '564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de  /usr/local/bin/composer' | sha256sum -c - \
 && chmod +x /usr/local/bin/composer
RUN docker-php-ext-install pcntl
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer validate --strict && composer install --no-dev --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist
COPY imap-cleaner.php ./
COPY resources/ resources/
COPY src/ src/
COPY licenses/ licenses/
RUN composer dump-autoload --no-dev --optimize --no-scripts \
 && composer check-platform-reqs --no-dev \
 && php -r 'require "vendor/autoload.php"; ImapCleaner\Commands\ContinuousCleaner\Webserver::prepareDashboardAssets();' \
 && cp vendor/almasaeed2010/adminlte/LICENSE licenses/AdminLTE.txt \
 && rm -rf vendor/almasaeed2010

FROM debian:trixie-slim
COPY --from=build /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/
RUN sed -i 's|http://deb.debian.org|https://deb.debian.org|g' /etc/apt/sources.list.d/debian.sources \
 && apt-get -o Acquire::https::CaInfo=/etc/ssl/certs/ca-certificates.crt update --error-on=any \
 && DEBIAN_FRONTEND=noninteractive apt-get -o Acquire::https::CaInfo=/etc/ssl/certs/ca-certificates.crt install -y --no-install-recommends \
    ca-certificates lighttpd tini libreadline8t64 libxml2 libsqlite3-0 libcurl4t64 libonig5 libargon2-1 libsodium23 libpam0g libgssapi-krb5-2 \
 && rm -rf /var/lib/apt/lists/* \
 && install -d -o 10001 -g 10001 -m 0700 /data
COPY --from=build /lib/libc-client.so.2007e /usr/lib/
COPY --from=build /usr/local/bin/php /usr/local/bin/php-cgi /usr/local/bin/
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY docker/php.ini /usr/local/etc/php/php.ini
COPY docker/lighttpd.conf /etc/lighttpd/cleaner.conf
COPY docker/entrypoint.sh /usr/local/bin/cleaner
WORKDIR /app
COPY --from=build /app/ /app/
RUN ln -s /data /app/data && chmod 755 /usr/local/bin/cleaner
ENV IMAP_CLEANER_SECURE_COOKIE=1
USER 10001:10001
RUN php imap-cleaner.php --version && php-cgi -v && lighttpd -tt -f /etc/lighttpd/cleaner.conf
VOLUME ["/data"]
EXPOSE 8080
HEALTHCHECK --interval=15s --timeout=5s --start-period=15s --retries=3 \
    CMD ["php","-r","exit(@file_get_contents('http://127.0.0.1:8080/health.php') === 'ok' ? 0 : 1);"]
ENTRYPOINT ["/usr/bin/tini","--","/usr/local/bin/cleaner"]
CMD ["mailbox:continuousCleaner"]
