FROM php:8.5-cli

# Trixie no longer ships UW c-client, required by PECL imap.
RUN sed -i 's|http://deb.debian.org|https://deb.debian.org|g' /etc/apt/sources.list.d/debian.sources \
 && echo 'deb https://deb.debian.org/debian bookworm main' >/etc/apt/sources.list.d/imap.list \
 && apt-get update -qq \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
    libc-client2007e-dev libkrb5-dev libssl-dev dovecot-imapd unzip \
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
RUN composer validate --strict && composer install --no-interaction --no-progress --prefer-dist
COPY imap-cleaner.php ./
COPY resources/ resources/
COPY src/ src/
COPY tests/ tests/
COPY phpstan.neon .php-cs-fixer.dist.php ./
ENTRYPOINT ["sh", "/app/tests/start.sh"]
