FROM boxproject/box:4.7.0 AS box_base
FROM alpine:3.24 AS alpine_base
FROM fedora:44 AS fedora_base
FROM ubuntu:26.04 AS ubuntu_base
FROM ubuntu:22.04 AS ubuntu_2204_base
FROM debian:trixie AS debian_trixie_base
FROM ghcr.io/homebrew/brew:4.6.20 AS homebrew_base
FROM redhat/ubi9-minimal:9.8 AS ubi9_base

FROM box_base AS build_pie_phar
RUN apk add git
COPY . /app
RUN cd /app && touch creating_this_means_phar_will_never_be_verified && /box.phar compile

FROM alpine_base AS test_pie_installs_build_tools_on_alpine
RUN apk add php php-phar php-mbstring php-iconv php-openssl bzip2-dev libbz2
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install --auto-install-build-tools -v asgrim/example-pie-extension:2.0.5
RUN apk del .php-pie-deps
RUN pie show
RUN pie install --auto-install-build-tools --auto-install-system-dependencies --force -v php/sodium

FROM fedora_base AS test_pie_installs_build_tools_on_fedora
RUN dnf install -y php php-pecl-zip unzip bzip2-devel
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install --auto-install-build-tools -v asgrim/example-pie-extension:2.0.5
RUN pie show

FROM quay.io/rockylinux/rockylinux:10 AS test_pie_installs_build_tools_on_rocky
RUN dnf install -y php8.4-cli epel-release unzip
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install --auto-install-build-tools -vv asgrim/example-pie-extension:2.0.5
RUN pie show

FROM ubi9_base AS test_pie_installs_build_tools_on_ubi9
RUN microdnf module enable -y php:8.3 && microdnf install -y php-cli php-pecl-zip unzip
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install --auto-install-build-tools -v asgrim/example-pie-extension:2.0.5
RUN pie show

FROM ubuntu_base AS test_pie_installs_build_tools_on_ubuntu
RUN apt-get update && apt-get install -y php unzip libbz2-dev
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install --auto-install-build-tools -v asgrim/example-pie-extension:2.0.5
RUN pie show

FROM debian_trixie_base AS test_pie_installs_build_tools_for_target_php_version_with_sury
RUN apt-get update && apt-get install -y lsb-release ca-certificates curl \
    && curl -sSLo /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb \
    && dpkg -i /tmp/debsuryorg-archive-keyring.deb \
    && echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list \
    && apt-get update && apt-get install -y php8.4-cli unzip libbz2-dev
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install --auto-install-build-tools -v asgrim/example-pie-extension:2.0.5
RUN php -v | grep '^PHP 8\.4\.'
RUN php8.4 -m | grep -x example_pie_extension

FROM ubuntu_base AS test_pie_runs_with_ext_psr_loaded
RUN apt-get update && apt-get install -y php-cli php8.5-psr
RUN php -m | grep -x psr
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie show

FROM homebrew_base AS homebrew_base_with_pie
RUN brew update && brew install php
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
USER root
RUN rm -f /etc/apt/sources.list.d/github-cli.list && apt-get update && apt-get install -y unzip
RUN apt-get remove --allow-remove-essential -y apt
USER linuxbrew

FROM homebrew_base_with_pie AS test_pie_installs_build_tools_with_brew
RUN pie install --auto-install-build-tools -v asgrim/example-pie-extension:2.0.5
RUN pie show

FROM homebrew_base_with_pie AS test_pie_installs_extension_using_pcre_with_brew
# apcu 5.1.28 does not compile against PHP 8.6; unpin once a release supports it
RUN brew install php@8.5 && brew unlink php && brew link --force --overwrite php@8.5
RUN pie install --auto-install-build-tools -v apcu/apcu
RUN php -m | grep -i apcu

FROM homebrew_base_with_pie AS test_pie_installs_bundled_gd_against_php_with_gd_features_with_brew
RUN grep -x '#define HAVE_GD_FREETYPE 1' "$(php-config --include-dir)/main/php_config.h"
RUN pie install --auto-install-build-tools --force -v php/gd

FROM ubuntu_base AS test_pie_installs_system_deps_on_ubuntu
RUN apt-get update && apt install -y unzip curl wget gcc make autoconf libtool bison re2c pkg-config libzip-dev libssl-dev libonig-dev
RUN mkdir -p /opt/php \
    && mkdir -p /tmp/php \
    && cd /tmp/php \
    && wget -O php.tgz https://www.php.net/distributions/php-8.4.17.tar.gz \
    && tar zxf php.tgz \
    && rm php.tgz \
    && cd * \
    && ./buildconf --force \
    && ./configure --prefix=/opt/php --disable-all --enable-phar --enable-filter --enable-mbstring --with-openssl --with-iconv --with-zip \
    && make -j$(nproc) \
    && make install
ENV PATH="$PATH:/opt/php/bin"
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install -v --auto-install-system-dependencies --force php/sodium
RUN pie cleanup -v \
    && php -d extension=sodium -m | grep -q '^sodium$' \
    && ! dpkg -s libsodium-dev \
    && dpkg -s make

FROM alpine_base AS test_pie_installs_system_deps_on_alpine
RUN apk add php php-phar php-mbstring php-iconv php-openssl bzip2-dev libbz2 build-base autoconf bison re2c libtool php85-dev
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install -v --auto-install-system-dependencies --force php/sodium
RUN pie cleanup -v \
    && php -m | grep -q '^sodium$' \
    && ! apk info -e libsodium-dev \
    && apk info -e build-base \
    && apk info -e .php-pie-runtime-deps

FROM alpine_base AS test_pie_installs_bundled_gd_against_php_with_gd_features_on_alpine
RUN apk add php php-phar php-mbstring php-iconv php-openssl build-base autoconf libtool pkgconf php85-dev \
    freetype-dev libjpeg-turbo-dev libpng-dev libwebp-dev libavif-dev libxpm-dev
RUN grep -x '#define HAVE_GD_FREETYPE 1' "$(php-config --include-dir)/main/php_config.h"
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install -v --force php/gd
RUN LD_BIND_NOW=1 php -m | grep -x gd

FROM fedora_base AS test_pie_installs_system_deps_on_fedora
RUN dnf install -y php php-pecl-zip unzip gcc make autoconf bison re2c libtool php-devel
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install -v --auto-install-system-dependencies --force php/sodium

FROM ubuntu_2204_base AS test_pie_installs_on_php_with_three_argument_hash_file
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y php8.1-cli php8.1-dev unzip ca-certificates gcc make autoconf libtool
RUN php -r 'exit(version_compare(PHP_VERSION, "8.1.20", "<") ? 0 : 1);'
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install -v apcu/apcu
RUN pie show

FROM quay.io/rockylinux/rockylinux:8 AS test_lib64_detection_on_rocky8
RUN dnf module enable -y php:8.2 && dnf install -y php-cli php-devel unzip gcc gcc-c++ make autoconf bison flex libtool git cmake openssl-devel cyrus-sasl-devel
RUN git clone --depth 1 --branch 1.1.4 https://github.com/awesomized/libmemcached /tmp/libmemcached \
    && cmake -S /tmp/libmemcached -B /tmp/libmemcached/build -DBUILD_TESTING=OFF -DBUILD_DOCSONLY=OFF -DENABLE_SASL=ON \
    && cmake --build /tmp/libmemcached/build -j$(nproc) \
    && cmake --install /tmp/libmemcached/build
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie install -v php-memcached/php-memcached

FROM ubuntu_base AS test_pie_installs_previously_downloaded_extension_without_network
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y php-cli php-dev unzip gcc make autoconf libtool
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie download --no-cache -v asgrim/example-pie-extension:2.0.5
RUN --network=none pie install -v asgrim/example-pie-extension:2.0.5
RUN php -m | grep -x example_pie_extension
RUN pie show | grep -F '(from 🥧 asgrim/example-pie-extension:2.0.5 ✅)'

FROM php:8.4-cli AS test_pie_installs_previously_downloaded_pre_packaged_binary_without_network
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y unzip $PHPIZE_DEPS
COPY --from=build_pie_phar /app/pie.phar /usr/local/bin/pie
RUN pie download --no-cache -v asgrim/example-pie-extension:2.0.10
RUN --network=none pie install -v asgrim/example-pie-extension:2.0.10
RUN php -m | grep -x example_pie_extension
RUN pie show | grep -F '(from 🥧 asgrim/example-pie-extension:2.0.10 ✅)'
