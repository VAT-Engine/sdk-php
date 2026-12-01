FROM php:8.5-fpm@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9 AS threaded

RUN apt-get update \
 && apt-get install -y --no-install-recommends libfcgi-bin openssl python3 zip unzip \
 && rm -rf /var/lib/apt/lists/*

ADD --checksum=sha256:04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec \
    https://getcomposer.org/download/2.11.3/composer.phar /usr/local/share/composer.phar

FROM alpine:3.24.4@sha256:0f49f331d9212aff11b932863be4eb01cdf962969aa86dab7d1ee21ac6f5f52b AS alpine

RUN apk add --no-cache \
    apache2=2.4.71-r0 apache2-proxy=2.4.71-r0 c-ares=1.34.9-r0 fcgi=2.4.6-r0 \
    libcurl=8.23.0-r0 openssl php85=8.5.13-r0 php85-apache2=8.5.13-r0 \
    php85-curl=8.5.13-r0 php85-fpm=8.5.13-r0 php85-iconv=8.5.13-r0 php85-openssl=8.5.13-r0 php85-phar=8.5.13-r0 \
    php85-zip=8.5.13-r0 python3

ADD --checksum=sha256:04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec \
    https://getcomposer.org/download/2.11.3/composer.phar /usr/local/share/composer.phar

CMD ["python3", "/sdk/tests/support/web-sapi/run.py"]
