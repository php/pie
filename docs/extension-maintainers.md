---
title: Extension Maintainers
order: 3
---
# PIE for Extension Maintainers

## The PIE build & install steps

### Non-Windows (e.g. Linux, OSX, etc.)

PIE follows the usual [PHP extension build and install process](https://www.php.net/manual/en/install.pecl.phpize.php),
namely:

 * `phpize` to set up the PHP API parameters. The person installing the
   extension may specify `--with-phpize-path` if `phpize` is not in the path.
 * `./configure` to configure the build parameters and libraries for the
   specific system. The person installing the extension may specify the
   configure options that you have specified in `composer.json`. See the
   [Configure Options](#configure-options) documentation for how to do this.
 * `make` to actually build the extension. This will try to detect the number
   of parallel processes to run automatically, but the person installing may
   override this with `--make-parallel-jobs N` or `-jN` options.
 * `make install` to install the extension to the configured PHP installation.
   If PIE does not have permissions to write to the installation location, it
   will attempt to elevate privileges with `sudo`.

Note that this does mean the systems you are running PIE on need to have the
appropriate build tools installed. A useful resource for building extensions
and how PHP's internal works is the [PHP Internals Book](https://www.phpinternalsbook.com/).

### Windows

For Windows systems, extension maintainers must provide pre-built binaries. See
the [Windows Support](#windows-support) section below for details on how to
do this in the right way for PIE.

## How to add PIE support for your extension

Adding PIE support for your extension is relatively straightforward, and the
flow is quite similar to adding a regular PHP package into Packagist.

### Extensions already on PECL

If you are a maintainer of an existing PECL extension, here are a few helpful
pieces of information for some context:

 - For an extension already in PECL, the `package.xml` is no longer needed if
   you no longer want to publish to PECL. If you want to keep publishing to
   PECL for now, then you can keep `package.xml` maintained.
 - The `package.xml` lists each release explicitly. With PIE, this is no longer
   necessary, as Packagist will pick up tags or branch aliases in the same
   way that regular Composer packages do. This means that to release your
   package, you need to push a tag and release.
 - In the default setup, the contents of the package are determined by the
   [Git archive](https://git-scm.com/docs/git-archive) for the tag or revision
   of the release. You can exclude files and paths from the archive with the
   [export-ignore](https://git-scm.com/docs/git-archive#Documentation/git-archive.txt-export-ignore)
   attribute.

### Add a `composer.json` to your extension

The first step to adding PIE support is adding a `composer.json` to your
extension repository. Most of the typical fields are the same as a regular
Composer package, with a few notable exceptions:

 * The `type` MUST be either `php-ext` for a PHP Module (this will be most
   extensions), or `php-ext-zend` for a Zend Extension.
 * An additional `php-ext` section MAY exist (see below for the directives
   that can be within `php-ext`)
 * The Composer package name (i.e. the top level `name` field) MUST follow
   the usual Composer package name format, i.e. `<vendor>/<package>`.
 * However, please note that the Composer package name for a PIE extension
   MUST NOT share the same Composer package name as a regular PHP package, even
   if they have different `type` fields.

#### The `php-ext` definition

##### `extension-name`

The `extension-name` MAY be specified, and MUST conform to the usual extension
name regular expression, which is defined in
[\Php\Pie\ExtensionName::VALID_PACKAGE_NAME_REGEX](../src/ExtensionName.php).
If the `extension-name` is not specified, the `extension-name` will be derived
from the Composer package name, with the vendor prefix removed. For example,
given a `composer.json` with:

```json
{
    "name": "myvendor/myextension"
}
```

The extension name would be derived as `myextension`. The `myvendor/` vendor
prefix is removed.

> [!WARNING]
> If your Composer package name would result in an invalid PHP extension name,
> you MUST specify the `extension-name` directive. For example a Composer
> package name `myvendor/my-extension` would result in an invalid PHP extension
> name, since hypens are not allowed, so you MUST specify a valid
> `extension-name` for this Composer package name.

The `extension-name` SHOULD NOT be prefixed with `ext-` as is a convention in
Composer when using `require`.

An example of `extension-name` being used:

```json
{
    "name": "xdebug/xdebug",
    "php-ext": {
        "extension-name": "xdebug"
    }
}
```

##### `priority`

`priority` forms part of the `ini` filename to control ordering of extensions,
if the target platform uses the multiple INI files in a directory.

##### `support-zts` and `support-nts`

Indicates whether the extension supports Zend Thread-Safe (ZTS) and non-Thread-
Safe (NTS) modes. Both these flags default to `true` if not specified, but if
your extension does not support either mode, it MUST be specified, and will
mean the extension will not be installable on the target platform.

Theoretically, it is possible to specify `false` for both `support-zts` and
`support-nts`, but this will mean your package cannot be installed anywhere, so
is not advisable.

##### `configure-options`

This is a list of parameters that may be passed to the `./configure` command.
Each item of the list is a JSON object with:

 * `name`, the parameter name itself
 * `description`, a helpful description of what the parameter does
 * optionally, `needs-value`, a boolean to tell PIE whether the parameter is a
   simple flag (typically used for `--enable-this-flag` type parameters), or if
   the parameter should have a value specified (typically used for
   `--with-library-path=...` type parameters, where a value must be given by
   the end user)

When an end user is installing an extension with PIE, they may specify any
defined `configure-options` that are passed to `./configure`. For example, if
an extension defines the following `composer.json`:

```json
{
    "name": "myvendor/myext",
    "php-ext": {
        "extension-name": "myext",
        "configure-options": [
            {
                "name": "enable-my-flag",
                "description": "Should my flag be enabled",
                "needs-value": false
            },
            {
                "name": "with-some-lib",
                "description": "Specify the path to some-lib",
                "needs-value": true
            }
        ]
    }
}
```

Then the `pie build` or `pie install` commands may be invoked in the following
ways to achieve the desired configuration:

 * `pie install myvendor/myext`
   * This will simply invoke `./configure` without any parameters
 * `pie install myvendor/myext --enable-my-flag`
   * This will invoke `./configure --enable-my-flag`
 * `pie install myvendor/myext --with-some-lib=/path/to/somelib`
   * This will invoke `./configure --with-some-lib=/path/to/somelib`
 * `pie install myvendor/myext --enable-my-flag --with-some-lib=/path/to/somelib`
   * This will invoke `./configure --enable-my-flag --with-some-lib=/path/to/somelib`

Note that it is not possible for end users of PIE to specify configuration
options that have not been defined in your extension's `configure-options`
definition. Using the same example above `composer.json`, invoking PIE with
an invalid option, such as `pie install myvendor/myext --something-else` will
result in an error `The "--something-else" option does not exist.`. The
exception is `--with-libdir`, which PIE supports for every extension, and
passes automatically when the target PHP was built with it; you do not need to
declare it in `configure-options`.

If an end user does not specify a flag defined in the `configure-options`
definition, it will not be passed to `./configure`. There is no way to specify
a default value in the `configure-options` definition. Your `config.m4` should
handle this accordingly.

##### `build-path`

The `build-path` setting may be used if your source code is not in the root
of your repository. For example, if your repository structure is like:

```text
/
  docs/
  src/
    config.m4
    config.w32
    myext.c
    ...etc
```

In this case, the actual extension source code would be built in `src/`, so you
should specify this path in `build-path`, for example:

```json
{
    "name": "myvendor/myext",
    "php-ext": {
        "extension-name": "myext",
        "build-path": "src"
    }
}
```

The `build-path` may contain some templated values which are replaced:

 * `{version}` to be replaced with the package version. For example a package
   with version 1.2.3 with a `build-path` of `myext-{version}` the actual build
   path would become `myext-1.2.3`.

##### `download-url-method`

The `download-url-method` directive allows extension maintainers to
change the behaviour of downloading the source package. This should be defined
as a list of supported methods, but for backwards compatibility a single
string may be used.

The possible values are:

 - `composer-default`
 - `pre-packaged-source`
 - `pre-packaged-binary`

The default value, if nothing is specified is `["composer-default"]`.

###### composer-default

Setting this to `composer-default`, which is the default value if nothing is
specified, will use the default behaviour implemented by Composer, which is
to use the standard ZIP archive from the GitHub API (or other source control
system). PIE will then build and install the extension from source.

###### pre-packaged-source

Using `pre-packaged-source` will locate a source code package in the release
assets list based matching one of the following naming conventions:

* `php_{ExtensionName}-{Version}-src.tgz` (e.g. `php_myext-1.20.1-src.tgz`)
* `php_{ExtensionName}-{Version}-src.zip` (e.g. `php_myext-1.20.1-src.zip`)
* `{ExtensionName}-{Version}.tgz` (this is intended for backwards
  compatibility with PECL packages)

This is useful for scenarios where you might need additional dependencies
pulled into the source build, which would not be available if you downloaded
the ZIP archive from your repository. For example, if your extension uses Git
Submodules to include third party libraries statically in the build.

###### pre-packaged-binary

> [!CAUTION]
> If your extension depends on dynamically linked libraries, it is **not
> recommended** to use `pre-packaged-binary` option, as the correct version,
> or at least compatible linked libraries may not be available on the end
> user's system. Use with caution!

Using `pre-packaged-binary` will attempt to locate a Zip (or TGZ) archive in
the release assets list based on matching one of the following naming
conventions:

  * `php_{ExtensionName}-{Version}_php{PhpVersion}-{Arch}-{OS}-{Libc}-{Debug}-{TSMode}.{Format}`

The replacements are:

  * `{ExtensionName}` the name of your extension, e.g. `yourext` (hint: this
    is not your Composer package name!)
  * `{PhpVersion}` the major and minor version of PHP, e.g. `8.5`
  * `{Version}` the version of your extension, e.g. `1.20.1`
  * `{Arch}` the architecture of the binary, one of `x86`, `x86_64`, `arm64`
  * `{OS}` the operating system, one of `windows`, `darwin`, `linux`, `bsd`, `solaris`, `unknown`
  * `{Libc}` the libc flavour, one of `glibc`, `musl`, `bsdlibc`
  * `{Debug}` the debug mode, one of `debug`, `nodebug` (or omitted)
  * `{TSMode}` the thread safety mode, one of `zts`, `nts` (or omitted)
  * `{Format}` the archive format, one of `zip`, `tgz` - note that ZIP is
    preferred as it means there are fewer dependencies for the end user

> [!TIP]
> In order to generate pre-built binaries for PIE, you could use the
> [php/pie-ext-binary-builder](https://github.com/php/pie-ext-binary-builder)
> GitHub Action. This will build and name the assets correctly for you.

Some examples of valid asset names:

 * `php_yourext-4.1_php8.4-x86_64-linux-glibc.zip` (or `php_yourext-4.1_php8.4-x86_64-glibc-nts.zip`)
 * `php_yourext-4.1_php8.4-x86_64-linux-musl.zip` (or `php_yourext-4.1_php8.4-x86_64-musl-nts.zip`)
 * `php_yourext-4.1_php8.4-arm64-linux-glibc.zip` (or `php_yourext-4.1_php8.4-arm64-glibc-nts.zip`)
 * `php_yourext-4.1_php8.4-arm64-linux-musl.zip` (or `php_yourext-4.1_php8.4-arm64-musl-nts.zip`)
 * `php_yourext-4.1_php8.4-x86_64-linux-glibc-zts.zip`
 * `php_yourext-4.1_php8.4-x86_64-linux-musl-zts.zip`
 * `php_yourext-4.1_php8.4-arm64-linux-glibc-zts.zip`
 * `php_yourext-4.1_php8.4-arm64-linux-musl-zts.zip`
 * `php_yourext-4.1_php8.4-x86_64-linux-glibc-debug.zip`
 * `php_yourext-4.1_php8.4-x86_64-linux-musl-debug.zip`
 * `php_yourext-4.1_php8.4-arm64-linux-glibc-debug.zip`
 * `php_yourext-4.1_php8.4-arm64-linux-musl-debug.zip`

It is recommended that `pre-packaged-binary` is combined with `composer-default`
as a fallback mechanism, if a particular combination is supported, but not
pre-packaged on the release, e.g. `"download-url-method": ["pre-packaged-binary", "composer-default"]`.
PIE will try to find a pre-packaged binary asset first, but if it cannot
find an appropriate binary, it will download the source code and build it
in the traditional manner.

```json
{
    "name": "myvendor/myext",
    "php-ext": {
        "download-url-method": ["pre-packaged-binary", "composer-default"]
    }
}
```

> [!NOTE]
> The `pie build` command does not use `pre-packaged-binary` by default, so
> that it always compiles from source. If `pre-packaged-binary` is the only
> `download-url-method` listed, `pie build` will fail for your extension, and
> end users will need to use `pie install` instead.

##### `os-families` restrictions

The `os-families` and `os-families-exclude` directive allow extention maintainers
to restrict the Operating System compatibility.

 * `os-families` An array of OS families to mark as compatible with the extension.
   (e.g. `"os-families": ["windows"]` for an extension only available on Windows)
 * `os-families-exclude` An array of OS families to mark as incompatible with the
   extension. (e.g. `"os-families-exclude": ["windows"]` for an extension that
   cannot be installed available on Windows)

The list of accepted OS families: "windows", "bsd", "darwin", "solaris", "linux",
"unknown"

> [!WARNING]
> Only one of `os-families` and `os-families-exclude` can be defined.

#### Extension dependencies

Extension authors may define some dependencies in `require`, but typically,
most extensions would not need to define dependencies, except for the PHP
versions supported by the extension, and system libraries.

Dependencies on a regular PHP package (such as `monolog/monolog`) SHOULD NOT be
specified in your extension's `require` section.

##### The PHP version constraint

The `php` constraint in your `require` section tells PIE which PHP versions
your extension supports. It is the only machine-readable signal a user gets
before the extension is built, so it is worth keeping accurate.

Every PHP minor release changes the internal API. Extensions that use it may
therefore compile on one PHP version and fail to build on the next. Because of
this, an extension cannot claim compatibility with all future PHP minor
versions. The recommended practice is to bound the constraint to the next PHP
minor version the extension does not support, so that it covers the PHP minor
versions the extension is actually built and tested against:

```json
{
    "require": {
        "php": ">=8.1,<8.5"
    }
}
```

Here, the extension supports PHP 8.1 to 8.4, and 8.5 is the next minor version
it has not been verified on.

The upper bound SHOULD be moved only once the extension has been verified on
the new PHP version, and the constraint SHOULD be updated in the same release
as any other change that affects compatibility.

> [!NOTE]
> The constraint is not retroactive. It applies to the release it is published
> in, and released versions cannot be changed. Tightening the constraint
> therefore only reaches users with the next release of your extension.

To try your extension on a PHP version that is outside of the constraint, for
example while preparing support for a new PHP release, use `pie install
--force`. This ignores the platform requirements and installs the extension
anyway.

##### Dependencies on other extensions

Dependencies on other extensions may be defined, for example `ext-json`.

It is worth noting that if your extension does define a dependency on another
dependency, and this is not available, someone installing your extension would
receive a message such as:

```
Cannot use myvendor/myextension's latest version 1.2.3 as it requires
ext-something * which is missing from your platform.
```

##### System Library Dependencies

In PIE 1.4.0, the ability for extension authors to define system library
dependencies was added, and in some cases, automatically install them.

The following libraries are supported at the moment. **If you would like to add
a library, please [open a discussion](https://github.com/php/pie/discussions)
in the first instance.** Don't just open a PR without discussing first please!

We are adding libraries and improving this feature over time. If the automatic
install of a system dependency that is supported below in your package manager
is NOT working, then please [report a bug](https://github.com/php/pie/issues).

| Library         | Checked by PIE | Auto-installs in |
|-----------------|----------------|------------------|
| lib-curl        | ✅              | apt, apk, dn     |
| lib-enchant     | ✅              | ❌                |
| lib-enchant-2   | ✅              | ❌                |
| lib-sodium      | ✅              | apt, apk, dnf    |
| lib-ffi         | ✅              | apt, apk, dnf    |
| lib-xslt        | ✅              | apt, apk, dnf    |
| lib-zip         | ✅              | apt, apk, dnf    |
| lib-png         | ✅              | ❌                |
| lib-avif        | ✅              | ❌                |
| lib-webp        | ✅              | ❌                |
| lib-jpeg        | ✅              | apt, apk, dnf    |
| lib-xpm         | ✅              | ❌                |
| lib-freetype2   | ✅              | ❌                |
| lib-gdlib       | ✅              | ❌                |
| lib-gmp         | ✅              | ❌                |
| lib-gpgme       | ✅              | apt, apk, dnf    |
| lib-pam         | ✅              | apt, apk, dnf    |
| lib-sasl        | ✅              | apt, apk, dnf    |
| lib-onig        | ✅              | ❌                |
| lib-odbc        | ✅              | ❌                |
| lib-capstone    | ✅              | ❌                |
| lib-pcre        | ✅              | ❌                |
| lib-edit        | ✅              | ❌                |
| lib-snmp        | ✅              | ❌                |
| lib-argon2      | ✅              | ❌                |
| lib-uriparser   | ✅              | ❌                |
| lib-exslt       | ✅              | ❌                |
| lib-yaml        | ✅              | apt, apk, dnf    |
| lib-uv          | ✅              | apt, apk, dnf    |
| lib-uuid        | ✅              | apt, apk, dnf    |
| lib-rdkafka     | ✅              | apt, apk, dnf    |
| lib-ortools     | ✅              | brew             |
| lib-zlib        | ✅              | apt, apk, dnf    |
| lib-memcached   | ✅              | apt, apk, dnf    |
| lib-imagemagick | ✅              | apt, apk, dnf    |
| lib-event       | ✅              | apt, apk, dnf    |
| lib-openssl     | ✅              | apt, apk, dnf    |
| lib-ssh2        | ✅              | apt, apk, dnf    |
| lib-vips        | ✅              | apt, apk, dnf    |

For `lib-ortools`, PIE checks the CP-SAT header, shared library and CMake version
file in the OR-Tools C++ installation. For a custom SDK, set `ORTOOLS_ROOT`
or pass `--with-ortools=PREFIX` if the extension declares that option. The explicit
option takes precedence. Homebrew can install the `or-tools` formula.

#### Checking the extension will work

First up, you can use `composer validate` to check your `composer.json` is
formatted correctly, e.g.:

```shelle
$ composer validate
./composer.json is valid
```

You may then use `pie install` to install your extension while in its directory:

```shell
$ cd /path/to/my/extension
$ pie install
🥧 PHP Installer for Extensions (PIE) 1.0.0, from The PHP Foundation
Installing PIE extension from /home/james/workspace/phpf/example-pie-extension
This command may need elevated privileges, and may prompt you for your password.
You are running PHP 8.4.8
Target PHP installation: 8.4.8 nts, on Linux/OSX/etc x86_64 (from /usr/bin/php8.4)
Found package: asgrim/example-pie-extension:dev-main which provides ext-example_pie_extension
Extracted asgrim/example-pie-extension:dev-main source to: /home/james/.config/pie/php8.4_572ee73609adb95bf0b8539fecdc5c0e/vendor/asgrim/example-pie-extension
Build files cleaned up.
phpize complete.
Configure complete.
Build complete: /home/james/.config/pie/php8.4_572ee73609adb95bf0b8539fecdc5c0e/vendor/asgrim/example-pie-extension/modules/example_pie_extension.so
Cannot write to /usr/lib/php/20240924, so using sudo to elevate privileges.
Install complete: /usr/lib/php/20240924/example_pie_extension.so
✅ Extension is enabled and loaded in /usr/bin/php8.4
```

##### Building without installing

If you want to just test the build of your application, without installling it
to your target PHP version, you will first need to your extension directory as
a "path" type repository:

```shell
$ cd /path/to/my/extension
$ pie repository:add path .
🥧 PHP Installer for Extensions (PIE) 1.0.0, from The PHP Foundation
You are running PHP 8.4.8
Target PHP installation: 8.4.8 nts, on Linux/OSX/etc x86_64 (from /usr/bin/php8.4)
The following repositories are in use for this Target PHP:
  - Path Repository (/home/james/workspace/phpf/example-pie-extension)
  - Packagist
```

Then you may test that it builds with:

```shell
$ pie build asgrim/example-pie-extension:*@dev
```

> [!TIP]
> Since your extension is not yet published to Packagist, you should specify
> `*@dev` as the version constraint, otherwise PIE will not find your extension
> as the default stability is `stable`.

### Submit the extension to Packagist

Once you have committed your `composer.json` to your repository, you may then
submit it to Packagist in the same way as any other package.

 * Head to [https://packagist.org/packages/submit](https://packagist.org/packages/submit)
 * Enter the URL of your repository and follow the instructions.

### Windows Support

In order to support Windows users, you must publish pre-built DLLs, as PIE does
not currently support building DLLs on the fly. The expected workflow for
Windows-compatible releases is:

 - The release is made on GitHub (only GitHub is supported at the moment)
 - A CI pipeline runs to build the release assets, e.g. in a GitHub Action
 - The resulting build assets are published to the GitHub release in a ZIP file

##### PHP-provided GitHub automation (recommended)

We **highly** recommend using the `php/php-windows-builder` action to automate
this process. PHP provides a
[set of GitHub Actions](https://github.com/php/php-windows-builder) that enable
extension maintainers to easily build and release the Windows compatible
assets. An example workflow that uses these actions:

```yaml
name: Publish Windows Releases
on:
   release:
      types: [published]

permissions:
   contents: write

jobs:
   get-extension-matrix:
      runs-on: ubuntu-latest
      outputs:
         matrix: ${{ steps.extension-matrix.outputs.matrix }}
      steps:
         - name: Checkout
           uses: actions/checkout@v4
         - name: Get the extension matrix
           id: extension-matrix
           uses: php/php-windows-builder/extension-matrix@v1
   build:
      needs: get-extension-matrix
      runs-on: ${{ matrix.os }}
      strategy:
         matrix: ${{fromJson(needs.get-extension-matrix.outputs.matrix)}}
      steps:
         - name: Checkout
           uses: actions/checkout@v4
         - name: Build the extension
           uses: php/php-windows-builder/extension@v1
           with:
              php-version: ${{ matrix.php-version }}
              arch: ${{ matrix.arch }}
              ts: ${{ matrix.ts }}
   release:
      runs-on: ubuntu-latest
      needs: build
      if: ${{ github.event_name == 'release' }}
      steps:
         - name: Upload artifact to the release
           uses: php/php-windows-builder/release@v1
           with:
              release: ${{ github.event.release.tag_name }}
              token: ${{ secrets.GITHUB_TOKEN }}
```

Check out some more examples and usage here: [https://github.com/php/php-windows-builder?tab=readme-ov-file#examples](https://github.com/php/php-windows-builder?tab=readme-ov-file#examples)

#### Manual definition

> [!WARNING]
> We highly recommend using the `php/php-windows-builder` action provided by
> the PHP group as your automated release process, as mentioned above. If you
> manually define your workflow, you must accept that there may be breakages,
> or flow changes that mean you must maintain your own pipeline.

##### Manual artifact naming scheme

If, for some reason, the `php/php-windows-builder` automation above is not
possible, you can manually build the PIE-compatible packages, but you must
ensure you stick to the conventions defined here.

The name of the ZIP file, and the DLL contained within must be:

* `php_{extension-name}-{tag}-{php-maj/min}-{ts|nts}-{compiler}-{arch}.zip`
* Example: `php_xdebug-3.3.2-8.3-ts-vs16-x86_64.zip`

The descriptions of these items:

* `extension-name` the name of the extension, e.g. `xdebug`
* `tag` for example `3.3.0alpha3` - defined by the tag/release you have made
* `php-maj/min` - for example `8.3` for PHP 8.3.*
* `compiler` - usually something like `vc6`, `vs16` - fetch from
  'PHP Extension Build' flags in `php -i`
* `ts|nts` - Thread-safe or non-thread safe.
* `arch` - for example `x86_64`.
   * Windows: use a hint from `Architecture` from `php -i` (see below)
   * non-Windows: check `PHP_INT_SIZE` - 4 for 32-bit, 8 for 64-bit.

Note the architecture name will likely need normalising, since different
platforms name architectures differently. PIE expects the following normalised
architectures:

 * `x86_64` (normalised from `x64`, `x86_64`, `AMD64`)
 * `arm64` (normalised from `arm64`)
 * `x86` (any other value)

For the latest map (in case documentation is not up to date), check out
`\Php\Pie\Platform\Architecture::parseArchitecture`.

##### Contents of the Windows ZIP

The pre-built ZIP should contain at minimum a DLL named in the same way as the
ZIP itself, for example
`php_{extension-name}-{tag}-{php-maj/min}-{ts|nts}-{compiler}-{arch}.dll`.
The `.dll` will be moved into the PHP extensions path, and renamed, e.g.
to `C:\path\to\php\ext\php_{extension-name}.dll`. The ZIP file may include
additional resources, such as:

* `php_{extension-name}-{tag}-{php-maj/min}-{ts|nts}-{compiler}-{arch}.pdb` -
  this will be moved alongside the `C:\path\to\php\ext\php_{extension-name}.dll`
* `*.dll` - any other `.dll` would be moved alongside `C:\path\to\php\php.exe`
* Any other file, which would be moved
  into `C:\path\to\php\extras\{extension-name}\.`

## Other features

### Placeholder Replacement

To help backwards compatibility with PECL extensions, PIE supports some automatic placeholder replacements within
all `.c` and .`h` files found within the downloaded source directory. These placeholders are replaced after the
download step, and before the build step. PIE will automatically replace the following placeholders:

| Placeholder                                           | Description                                                                                                                            | Example                     |
|-------------------------------------------------------|----------------------------------------------------------------------------------------------------------------------------------------|-----------------------------|
| `@name@`, `@package_name@`, `@package-name@`          | The short, internal name of the PHP extension (e.g., `xdebug`). _Note: this is not the Packagist package name (e.g. `xdebug/xdebug`)_. | `xdebug`                    |
| `@version@`, `@package_version@`, `@package-version@` | The "pretty" version of the package defined in `composer.json`.                                                                        | `3.3.2`                     |
| `@release_date@`, `@release-date@`                    | The formatted release date according to Composer package metadata.                                                                     | `2024-01-15T10:00:00+00:00` |
| `@php_bin@`, `@php-bin@`                              | The full path to the PHP binary executable used during the build.                                                                      | `/usr/bin/php8.4`           |
