<?php

declare(strict_types=1);

namespace Php\Pie\DependencyResolver\DependencyInstaller;

use Php\Pie\Platform\PackageManager;

class SystemDependenciesDefinition
{
    /** @param array<non-empty-string, array<non-empty-string, non-empty-string>> $definition */
    public function __construct(public readonly array $definition)
    {
    }

    /**
     * Checks for the existence of these libraries should be added into
     * {@see \Php\Pie\ComposerIntegration\PhpBinaryPathBasedPlatformRepository::addLibrariesUsingPkgConfig()}
     */
    public static function default(): self
    {
        return new self([
            'ortools' => [PackageManager::Brew->value => 'or-tools'],
            'sodium' => [
                PackageManager::Apt->value => 'libsodium-dev',
                PackageManager::Apk->value => 'libsodium-dev',
                PackageManager::Dnf->value => 'pkgconfig(libsodium)',
                PackageManager::Microdnf->value => 'pkgconfig(libsodium)',
                PackageManager::Yum->value => 'pkgconfig(libsodium)',
            ],
            'jpeg' => [
                PackageManager::Apt->value => 'libjpeg-dev',
                PackageManager::Apk->value => 'libjpeg-turbo-dev',
                PackageManager::Dnf->value => 'pkgconfig(libjpeg)',
                PackageManager::Microdnf->value => 'pkgconfig(libjpeg)',
                PackageManager::Yum->value => 'pkgconfig(libjpeg)',
            ],
            'zip' => [
                PackageManager::Apt->value => 'libzip-dev',
                PackageManager::Apk->value => 'libzip-dev',
                PackageManager::Dnf->value => 'pkgconfig(libzip)',
                PackageManager::Microdnf->value => 'pkgconfig(libzip)',
                PackageManager::Yum->value => 'pkgconfig(libzip)',
            ],
            'xslt' => [
                PackageManager::Apt->value => 'libxslt1-dev',
                PackageManager::Apk->value => 'libxslt-dev',
                PackageManager::Dnf->value => 'pkgconfig(libxslt)',
                PackageManager::Microdnf->value => 'pkgconfig(libxslt)',
                PackageManager::Yum->value => 'pkgconfig(libxslt)',
            ],
            'ffi' => [
                PackageManager::Apt->value => 'libffi-dev',
                PackageManager::Apk->value => 'libffi-dev',
                PackageManager::Dnf->value => 'pkgconfig(libffi)',
                PackageManager::Microdnf->value => 'pkgconfig(libffi)',
                PackageManager::Yum->value => 'pkgconfig(libffi)',
            ],
            'curl' => [
                PackageManager::Apt->value => 'libcurl4-openssl-dev',
                PackageManager::Apk->value => 'curl-dev',
                PackageManager::Dnf->value => 'pkgconfig(libcurl)',
                PackageManager::Microdnf->value => 'pkgconfig(libcurl)',
                PackageManager::Yum->value => 'pkgconfig(libcurl)',
            ],
            'gpgme' => [
                PackageManager::Apt->value => 'libgpgme-dev',
                PackageManager::Apk->value => 'gpgme-dev',
                PackageManager::Dnf->value => 'pkgconfig(gpgme)',
                PackageManager::Microdnf->value => 'pkgconfig(gpgme)',
                PackageManager::Yum->value => 'pkgconfig(gpgme)',
            ],
            'pam' => [
                PackageManager::Apt->value => 'libpam0g-dev',
                PackageManager::Apk->value => 'linux-pam-dev',
                PackageManager::Dnf->value => 'pkgconfig(pam)',
                PackageManager::Microdnf->value => 'pkgconfig(pam)',
                PackageManager::Yum->value => 'pkgconfig(pam)',
            ],
            'yaml' => [
                PackageManager::Apt->value => 'libyaml-dev',
                PackageManager::Apk->value => 'yaml-dev',
                PackageManager::Dnf->value => 'pkgconfig(yaml-0.1)',
                PackageManager::Microdnf->value => 'pkgconfig(yaml-0.1)',
                PackageManager::Yum->value => 'pkgconfig(yaml-0.1)',
            ],
            'uv' => [
                PackageManager::Apt->value => 'libuv1-dev',
                PackageManager::Apk->value => 'libuv-dev',
                PackageManager::Dnf->value => 'pkgconfig(libuv)',
                PackageManager::Microdnf->value => 'pkgconfig(libuv)',
                PackageManager::Yum->value => 'pkgconfig(libuv)',
            ],
            'uuid' => [
                PackageManager::Apt->value => 'uuid-dev',
                PackageManager::Apk->value => 'util-linux-dev',
                PackageManager::Dnf->value => 'pkgconfig(uuid)',
                PackageManager::Microdnf->value => 'pkgconfig(uuid)',
                PackageManager::Yum->value => 'pkgconfig(uuid)',
            ],
            'rdkafka' => [
                PackageManager::Apt->value => 'librdkafka-dev',
                PackageManager::Apk->value => 'librdkafka-dev',
                PackageManager::Dnf->value => 'pkgconfig(rdkafka)',
                PackageManager::Microdnf->value => 'pkgconfig(rdkafka)',
                PackageManager::Yum->value => 'pkgconfig(rdkafka)',
            ],
            'zlib' => [
                PackageManager::Apt->value => 'zlib1g-dev',
                PackageManager::Apk->value => 'zlib-dev',
                PackageManager::Dnf->value => 'pkgconfig(zlib)',
                PackageManager::Microdnf->value => 'pkgconfig(zlib)',
                PackageManager::Yum->value => 'pkgconfig(zlib)',
            ],
            'sasl' => [
                PackageManager::Apt->value => 'libsasl2-dev',
                PackageManager::Apk->value => 'cyrus-sasl-dev',
                PackageManager::Dnf->value => 'pkgconfig(libsasl2)',
                PackageManager::Microdnf->value => 'pkgconfig(libsasl2)',
                PackageManager::Yum->value => 'pkgconfig(libsasl2)',
            ],
            'memcached' => [
                PackageManager::Apt->value => 'libmemcached-dev',
                PackageManager::Apk->value => 'libmemcached-dev',
                PackageManager::Dnf->value => 'pkgconfig(libmemcached)',
                PackageManager::Microdnf->value => 'pkgconfig(libmemcached)',
                PackageManager::Yum->value => 'pkgconfig(libmemcached)',
            ],
            'imagemagick' => [
                PackageManager::Apt->value => 'libmagickwand-dev',
                PackageManager::Apk->value => 'imagemagick-dev',
                PackageManager::Dnf->value => 'pkgconfig(MagickWand)',
                PackageManager::Microdnf->value => 'pkgconfig(MagickWand)',
                PackageManager::Yum->value => 'pkgconfig(MagickWand)',
            ],
            'event' => [
                PackageManager::Apt->value => 'libevent-dev',
                PackageManager::Apk->value => 'libevent-dev',
                PackageManager::Dnf->value => 'pkgconfig(libevent)',
                PackageManager::Microdnf->value => 'pkgconfig(libevent)',
                PackageManager::Yum->value => 'pkgconfig(libevent)',
            ],
            'openssl' => [
                PackageManager::Apt->value => 'libssl-dev',
                PackageManager::Apk->value => 'openssl-dev',
                PackageManager::Dnf->value => 'pkgconfig(openssl)',
                PackageManager::Microdnf->value => 'pkgconfig(openssl)',
                PackageManager::Yum->value => 'pkgconfig(openssl)',
            ],
            'ssh2' => [
                PackageManager::Apt->value => 'libssh2-1-dev',
                PackageManager::Apk->value => 'libssh2-dev',
                PackageManager::Dnf->value => 'pkgconfig(libssh2)',
                PackageManager::Microdnf->value => 'pkgconfig(libssh2)',
                PackageManager::Yum->value => 'pkgconfig(libssh2)',
            ],
            'vips' => [
                PackageManager::Apt->value => 'libvips-dev',
                PackageManager::Apk->value => 'vips-dev',
                PackageManager::Dnf->value => 'pkgconfig(vips)',
                PackageManager::Microdnf->value => 'pkgconfig(vips)',
                PackageManager::Yum->value => 'pkgconfig(vips)',
            ],
        ]);
    }
}
