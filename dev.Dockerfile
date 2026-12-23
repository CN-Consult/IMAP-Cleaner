FROM php:7.3-cli

ADD https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

RUN chmod +x /usr/local/bin/install-php-extensions && \
    install-php-extensions imap mailparse @composer && \
    apt-get update && apt-get install -y procps iproute2


ENTRYPOINT sleep 18000
#ENTRYPOINT cd /app && ./dev-test.sh