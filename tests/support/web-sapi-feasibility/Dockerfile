FROM php:8.5-fpm@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9
RUN apt-get update \
 && apt-get install -y --no-install-recommends libc-ares-dev libssl-dev libz-dev xz-utils ca-certificates \
    python3 libfcgi-bin openssl \
 && rm -rf /var/lib/apt/lists/*
RUN curl --fail --silent --show-error https://curl.se/download/curl-8.14.1.tar.xz -o /tmp/curl.tar.xz \
 && cd /tmp \
 && printf '%s  curl.tar.xz\n' f4619a1e2474c4bbfedc88a7c2191209c8334b48fa1f4e53fd584cc12e9120dd | sha256sum -c - \
 && tar xJf curl.tar.xz && cd curl-8.14.1 \
 && ./configure --prefix=/opt/vat-cares --enable-ares --enable-versioned-symbols --with-openssl \
    --without-libpsl --without-libidn2 --disable-static \
 && make -C lib -j4 && make -C lib install
ENV LD_LIBRARY_PATH=/opt/vat-cares/lib
COPY fpm-request.php run-fpm.py /probe/
CMD ["python3", "/probe/run-fpm.py"]
