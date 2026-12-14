<h1 align="center">Image Storage</h1>

<p align="center">:city_sunset: Extension for <a href="https://github.com/68publishers/file-storage">68publishers/file-storage</a> that can generate images on-the-fly and more!</p>
<p align="center">Based on <a href="https://github.com/thephpleague/flysystem">thephpleague/flysystem</a> and <a href="https://github.com/Intervention/image">intervention/image</a></p>

<p align="center">
<a href="https://github.com/68publishers/image-storage/actions"><img alt="Checks" src="https://badgen.net/github/checks/68publishers/image-storage/master"></a>
<a href="https://coveralls.io/github/68publishers/image-storage?branch=master"><img alt="Coverage Status" src="https://coveralls.io/repos/github/68publishers/image-storage/badge.svg?branch=master"></a>
<a href="https://packagist.org/packages/68publishers/image-storage"><img alt="Total Downloads" src="https://badgen.net/packagist/dt/68publishers/image-storage"></a>
<a href="https://packagist.org/packages/68publishers/image-storage"><img alt="Latest Version" src="https://badgen.net/packagist/v/68publishers/image-storage"></a>
<a href="https://packagist.org/packages/68publishers/image-storage"><img alt="PHP Version" src="https://badgen.net/packagist/php/68publishers/image-storage"></a>
</p>

## Installation

The best way to install 68publishers/image-storage is using Composer:

```sh
$ composer require 68publishers/image-storage
```

Requirements: PHP `^8.3`, [68publishers/file-storage](https://github.com/68publishers/file-storage) `^2.0` and `tg666/image` `^2.7.4` (a fork of `intervention/image` 2). The optional integrations support `nette/di` `^3.0.10`, `nette/application` `^3.1.8`, `latte/latte` `^3.0` and `symfony/console` `^5.4 || ^6.4 || ^7.0 || ^8.0`.

## Upgrade

### From 2.0 to 2.1

There are no BC breaks in the API or the configuration. The new [image limits](#image-limits), [markers of failed variants and the lock](#failed-variants-and-concurrent-requests) are off unless configured.
The behaviour of the local image server changed:

- Error responses contain a generic message by the status only (`Bad request.`, `Forbidden.`, `Not found.`, `Internal server error.`, `Service unavailable.`), the original exception is the previous exception of `ResponseException`.
- Error responses are JSON (`Content-Type: application/json; charset=utf-8`) with `X-Content-Type-Options: nosniff`.
- The bodies of 403 and 404 responses changed too (e.g. `Source file not found.` and the text of the signature error are `Not found.` and `Forbidden.` now).
- Invalid input (invalid modifiers in the URL, `w`/`h` smaller than 1, images over the limits) returns the status 400 instead of 500.
- A computed width or height smaller than 1 px (e.g. `w:1` of a wide image) is 1 px for all fits. Before, only the Imagick `stretch` fit worked, the other fits failed with 500.
- `ImageServerPresenter` logs server errors (5xx) with the original (previous) exception instead of `ResponseException`, an expected 503 (a variant locked by another request) and errors repeated from a marker of a failed variant are not logged.
- Error responses can contain the `Retry-After` header (503).
- Image responses never contain the `Set-Cookie` header.
- `ImagePersister::delete()` deletes also the markers of failed variants (`<variant>.failed`) of the source.
- `symfony/lock` is an optional dependency (`suggest`) for the lock of variants, the versions `^5.4 || ^6.4 || ^7.0 || ^8.0` are supported.

### From 1.x to 2.0

- The minimal PHP version is 8.3.
- `68publishers/file-storage` `^2.0` is required, upgrade it together with this package (see [its upgrade notes](https://github.com/68publishers/file-storage#upgrade)).
- `symfony/console` older than 5.4 is no longer supported.
- The command `image-storage:lambda:dump-config` has no static property `$defaultName` anymore, its name is defined by the `#[AsCommand]` attribute. The command name is unchanged.
- There are no other BC breaks in the API or the configuration.

## Integration into Nette Framework

Firstly, please read a documentation of [68publishers/file-storage](https://github.com/68publishers/file-storage/blob/master/README.md).

### File storage configuration example

Each image-storage is based on file-storage. so firstly we need to register our storage under the file-storage extension.
Here is an example configuration:

```neon
68publishers.file_storage:
    storages:
        local:
            config:
                base_path: /images
                signature_key: my-arbitrary-private-key
                allowed_pixel_density: [ 1, 2, 3 ]
                allowed_resolutions: [ 50x50, 200x200, 300x300, 200x, x200 ]
                allowed_qualities: [ 50, 80, 100 ]
                encode_quality: 90
                cache_max_age: 31536000
            filesystem:
                adapter: League\Flysystem\Local\LocalFilesystemAdapter(%wwwDir%/images)
            assets:
                assets/image/noimage.png: noimage/default.png # copy the default no-image
                assets/image/noimage_user.png: noimage/user.png # copy the default no-image for users
```

#### Storage config options

| Name                     | Type                       | Default    | Description                                                                                                                                                        |
|--------------------------|----------------------------|------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| base_path                | string                     | `''`       | Base path to a directory where the files are accessible.                                                                                                           |
| host                     | null or string             | `null`     | Hostname, use if the files are not stored locally or if you want to generate an absolute links                                                                     |
| version_parameter_name   | string                     | `_v`       | A query parameter's name used for a file's version (just for a cache).                                                                                             |
| signature_parameter_name | string                     | `_s`       | A query parameter's name used for a signature token.                                                                                                               |
| signature_key            | null or string             | `null`     | Your private signature key used for a token encryption. Signatures in requests are checked and validated only if this parameter is set.                            |
| signature_algorithm      | string                     | `sha256`   | An algorithm used for encryption of signatures (HMAC).                                                                                                             |
| modifier_separator       | string                     | `,`        | A separator for modifier definitions in a path. For example if you set this parameter as `;` then a modifier string in a path will look like this: `w:100;o:auto`. |
| modifier_assigner        | string                     | `:`        | An assigner for modifier definitions in a path. For example if you set this parameter as `=` then a modifier string in a path will look like this: `w=100,o=auto`. |
| allowed_pixel_density    | array<int> or array<float> | `[]`       | An array of allowed pixed densities. The validation is enabled when the array is not empty.                                                                        |
| allowed_resolutions      | array<string>              | `[]`       | An array of allowed resolutions like `100x`, `x200` or `100x200`. The validation is enabled when the array is not empty.                                           |
| allowed_qualities        | array<int>                 | `[]`       | An array of allowed qualities. The validation is enabled when the array is not empty.                                                                              |
| encode_quality           | int                        | `90`       | An encode quality for cached images.                                                                                                                               |
| cache_max_age            | int                        | `31536000` | The maximum cache age in seconds. The value is used for HTTP headers Cache-Control and Expires.                                                                    |
| disable_signature_on_known_modifiers | bool           | `false`    | The signature is neither generated nor required for modifiers that are defined by presets (including all descriptor variants).                                     |

### Image storage configuration example

Now we can register the `ImageStorageExtension` and define the `local` image-storage:

```neon
extensions:
    68publishers.image_storage: SixtyEightPublishers\ImageStorage\Bridge\Nette\DI\ImageStorageExtension

68publishers.image_storage:
    driver: gd # "gd" or "imagick" or "68publishers.imagick", the default is "gd"
    storages:
        local:
            source_filesystem:
                adapter: League\Flysystem\Local\LocalFilesystemAdapter(%appDir%/../private-data/images)
                config: [] # an optional config for source filesystem adapter
            server: local # the short form of "server: {type: local}", "local" or "external", the default is "local"
            route: yes # registers automatically ImageServer presenter into your Router. The option can be applied only if the "server" option is set to "local" and the option "base_path" is set in the FileStorage config
            no_image:
                default: noimage/default.png
                user: noimage/user.png
            no_image_patterns:
                user: '^user_avatar\/' # the noimage "user" will be used for missing files with paths that matches this regex
            presets:
                my_preset:
                    modifiers:
                      w: 150
                      ar: '2x1.5'
                my_preset_2:
                    modifiers:
                        ar: 1x2
                    w: [300, 600, 900]
                    defaultW: 600
```

A full example with all options of the extension (recommended values; without the options `limits` and `server` the extension behaves as 2.0):

```neon
68publishers.image_storage:
    driver: imagick
    limits: # global for all storages, see "Image limits"
        max_width: 5000
        max_height: 5000
        max_frames: 100
        max_pixels: 50000000
        imagick:
            memory: 256MiB
            disk: null # 64 B × max_pixels if max_pixels is set
            time: 30
    storages:
        local:
            source_filesystem:
                adapter: League\Flysystem\Local\LocalFilesystemAdapter(%appDir%/../private-data/images)
                config: []
            server: # see "Image server"
                type: local
                failed_variant_ttl: 3600 # disabled by default
                lock_wait: 5
                lock_factory: @lock.factory # not set by default
            route: yes # not set by default
            no_image: []
            no_image_patterns: []
            presets: []
            modifiers: ['@default']
            applicators: ['@default']
            validators: ['@default']
        cdn:
            source_filesystem:
                adapter: League\Flysystem\AwsS3V3\AwsS3V3Adapter(...)
            server: external
```

### Image limits

Source images are checked before they are decoded, both when a file is uploaded (`createResource*()`) and when the image server generates a variant.
The type of the content is checked also without limits: `getimagesize()` must read the header, otherwise `UnreadableImageSizeException` is thrown,
and the type it detects must be one of `SupportedType`, whatever the extension of the path says, otherwise `UnsupportedImageTypeException` is thrown.
`SupportedType` has JPEG, PNG, GIF, WebP and AVIF by default; `SupportedType::setSupportedTypes()` replaces the list, so list the default types too to keep them.
Only raster types are accepted, a type is listed by one of these MIME types:

| Type | MIME types |
|---|---|
| JPEG | `image/jpeg`, `image/jpg`, `image/pjpeg` |
| PNG | `image/png`, `image/x-png` |
| GIF | `image/gif` |
| WebP | `image/webp`, `image/x-webp` |
| AVIF | `image/avif` |
| BMP | `image/bmp`, `image/x-bmp`, `image/x-ms-bmp`, `image/ms-bmp` |
| WBMP | `image/vnd.wap.wbmp` |
| ICO | `image/vnd.microsoft.icon`, `image/x-icon` |
| PSD | `image/psd`, `image/vnd.adobe.photoshop`, `image/x-photoshop` |
| TIFF | `image/tiff` |

Another type `getimagesize()` detects (e.g. SVG and HEIF since PHP 8.5) is refused also when it is listed.
With the `imagick` drivers, ImageMagick reads the image (and pings it) with the coder of the detected type (`JPEG:<path>`), it would choose the coder by the content itself, also by bytes inside a segment of a JPEG.
A file whose name ends with `]` is read through a temporary symbolic link (ImageMagick reads `photo.jpg[0]` as the first frame of `photo.jpg`).
A source that is not a local file (a data URI or the content itself, accepted without limits only) can not be checked.

The check of the limits does not decode pixels:

- `getimagesize()` reads the width and height from the header (for a GIF the logical screen).
- For a JPEG, the size of the first frame is read also as libjpeg (used by GD and ImageMagick) finds it, the bigger of both sizes is checked. A JPEG in which libjpeg finds no frame before the scan is refused with `UnreadableImageSizeException`.
- With the `imagick` drivers, `Imagick::pingImage()` then reads the headers of all frames for the number of frames (the screen size × frames is checked against `max_pixels`).
- Only if `max_frames` is set, the size of each frame is read and checked against `max_width`, `max_height` and `max_pixels` too (a frame can be bigger than the GIF screen).
  The list length stays limited to `max_frames` + 1 for the ping, an image with more frames is rejected as soon as the limit is reached (the reported number of frames is then `max_frames` + 1).
  Reading the sizes costs time growing with the square of the number of frames (about a minute for 20 000 frames, the ImageMagick `time` limit does not stop it), so keep `max_frames` reasonably low (e.g. 100).
- Without `max_frames`, the sizes of the frames are not read: a frame bigger than the GIF screen passes `max_width`, `max_height` and `max_pixels`,
  only the ImageMagick `width`/`height`/`area` resource limits stop it during decoding (status 500). Set `max_frames` whenever you set the other limits.
  The width, height and area resource limits of ImageMagick are lifted for the ping and restored right after it. They are process-wide, other threads of a ZTS runtime (e.g. FrankenPHP) see the lifted values for the duration of the ping.
- Formats added by `SupportedType::setSupportedTypes()` are checked the same way: with the `imagick` drivers and `max_frames`, each frame (e.g. a page of a TIFF or a layer of a PSD) is checked against the limits, otherwise the size `getimagesize()` reads (for a TIFF the first page).

An image over the limits is not decoded and the exception `SixtyEightPublishers\ImageStorage\Exception\ImageLimitExceededException` is thrown.
With the limits set, `createResourceFromFile()` accepts a local file or a URL only (not a data URI or the content itself), and `createResourceFromPsrStream()` decodes the checked file at the stream's `uri`.
The exception extends `SixtyEightPublishers\FileStorage\Exception\FilesystemException` (the exception thrown for images that can not be decoded) and tells which limit was exceeded (`getLimit()`, `getActual()`, `getAllowed()`).
`UnreadableImageSizeException` and `UnsupportedImageTypeException` extend it too, the image server returns the status 400 for all three.

No limit is set by default (the same as 2.0), each limit works independently: a limit that is not set is not checked and the ImageMagick resource limit keeps its default.
The values below are recommended. The limits are global for all storages because the ImageMagick resource limits are global for the process.
Each value can be an integer or a string, e.g. from an ENV variable (`::env(IMAGE_MAX_WIDTH, '')`). `null` or an empty string means "not set", so an ENV variable can be left empty.

```neon
68publishers.image_storage:
    limits:
        max_width: 5000 # px
        max_height: 5000 # px
        max_frames: 100 # frames of an animated image, counted with the "imagick" and "68publishers.imagick" drivers only (GD decodes the first frame only)
        max_pixels: 50000000 # frames × width × height
        imagick: # ImageMagick resource limits, set with the "imagick" and "68publishers.imagick" drivers only
            memory: 256MiB # bytes or a number with a suffix K, M, G, T (KB, KiB etc. are the same, always 1024-based); used for the "memory" and "map" resources
            disk: null # the same format as "memory", if not set and max_pixels is set: 64 B × max_pixels (3.2 GB here)
            time: 30 # seconds, see below
```

With the `imagick` drivers the configured limits are also set as ImageMagick resource limits (`width`, `height`, `area` = `max_pixels`, `list-length` = `max_frames` + 1, `memory`, `map`, `disk` and `time`).
A pixel cache that does not fit into `memory` is stored on the disk. ImageMagick 7 needs up to 16 B per pixel and resizing or encoding (e.g. an image with an alpha channel to JPEG) keeps more copies,
so if `disk` is not set and `max_pixels` is, the disk limit is derived from `max_pixels` to let every image within the other limits be processed. If you set `disk` explicitly, keep it at least about 32 B × `max_pixels`.
The encoded source and variant are held in PHP strings, so `memory_limit` of PHP must be big enough for them too.
The `time` resource limit of ImageMagick counts the time of the whole process (not of one image), it is enforced loosely and depends on the ImageMagick version
(some versions end the process when it is exceeded). It is not a hard bound of one image; leave it unset for long-running processes (workers, batch commands).
The lock of a variant expires after `time` + 10 s (40 s if `time` is not set), so a slow generation can be started a second time by another request.
Generated variants are limited too: the `Resize` applicator checks the computed width and height of a variant (after the pixel density) against `max_width` and `max_height`,
and frames × width × height against `max_pixels` (all frames are resized by the `68publishers.imagick` driver), for all drivers before the image is resized.
A bigger variant throws `ImageLimitExceededException` (the image server returns 400). With the `imagick` drivers the `width` and `height` resource limits apply as well.
The `Resize` applicator gets the limits by autowiring, also if it is listed in the `applicators` option.
Known limitation: a variant of an animated image generated by the `68publishers.imagick` driver can end with one frame only (the frames are merged by the encoder).

### Animated GIFs

Animated GIFs are not supported by [intervention/image](https://github.com/Intervention/image) but this package comes with a custom `imagick` driver that supports it.
The driver is used when you pass a value `68publishers.imagick` into a `driver` option.

### Basic usage

Basic usage is similar to usage of the `file-storage`.

#### Persisting files

Files persisting is almost the same as persisting in the `file-storage` but source images are stored without a file extension.

```php
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;

/** @var ImageStorageInterface $storage */

# Create resource from local file or url:
$resource = $storage->createResourceFromFile(
    $storage->createPathInfo('test/my-image.jpeg'),
    __DIR__ . '/path/to/my-image.jpeg'
);

$storage->save($resource);

# Create resource from a file that is stored in storage:
$resource = $storage->createResource(
    $storage->createPathInfo('test/my-image')
);

# Copy to the new location
$storage->save($resource->withPathInfo(
    $storage->createPathInfo('test/my-image-2')
));
```

#### Check a file existence

```php
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;

/** @var ImageStorageInterface $storage */

$pathInfo = $storage->createPathInfo('test/my-image');

if ($storage->exists($pathInfo)) {
    echo 'source image exists!';
}

if ($storage->exists($pathInfo->withModifiers(['w' => 150]))) {
    echo 'cached image with width 150 in JPEG (default) format exists!';
}

if ($storage->exists($pathInfo->withModifiers(['w' => 150])->withExtension('webp'))) {
    echo 'cached image with width 150 in WEBP format exists!';
}
```

#### Deleting files

```php
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;
use SixtyEightPublishers\ImageStorage\Persistence\ImagePersisterInterface;

/** @var ImageStorageInterface $storage */

# delete all cached images only:
$storage->delete($storage->createPathInfo('test/my-image'), [
    ImagePersisterInterface::OPTION_DELETE_CACHE_ONLY => TRUE,
]);

# delete cached images and source image:
$storage->delete($storage->createPathInfo('test/my-image'));

# delete only cached image with 200px width in PNG format
$storage->delete($storage->createPathInfo('test/my-image.png')->withModifiers(['w' => 200]));
```

#### Create links to images

An original images are not accessible. If you want to access an original image you must request it with a modifier `['original' => TRUE]`.

```php
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;

/** @var ImageStorageInterface $storage */

$pathInfo = $storage->createPathInfo('test/my-image.png')
    ->withModifiers(['original' => TRUE])
    ->withVersion(time());

# /images/test/original/my-image.png?_v=1611837352
echo $storage->link($pathInfo);

# /images/test/original/my-image.webp?_v=1611837352
echo $storage->link($pathInfo->withExtension('webp'));

# /images/test/ar:2x1,w:200/my-image.webp?_v=1611837352&_s={GENERATED_SIGNATURE_TOKEN}
echo $storage->link($pathInfo->withExtension('webp')->withModifiers(['w' => 200, 'ar' => '2x1']));

# you can also wrap PathInfo to FileInfo object:
$fileInfo = $storage->createFileInfo($pathInfo);

# /images/test/original/my-image.png?_v=1611837352
echo $fileInfo->link();

# /images/test/original/my-image.webp?_v=1611837352
echo $fileInfo->withExtension('webp')->link();

# /images/test/ar:2x1,w:200/my-image.webp?_v=1611837352&_s={GENERATED_SIGNATURE_TOKEN}
echo $fileInfo->withExtension('webp')->withModifiers(['w' => 200, 'ar' => '2x1'])->link();
```

The HTML attribute `srcset` can be also generated:

```php
use SixtyEightPublishers\ImageStorage\ImageStorageInterface;
use SixtyEightPublishers\ImageStorage\Responsive\Descriptor\XDescriptor;
use SixtyEightPublishers\ImageStorage\Responsive\Descriptor\WDescriptor;

/** @var ImageStorageInterface $storage */

$pathInfo = $storage->createPathInfo('test/my-image.png')
    ->withModifiers(['w' => 200, 'ar' => '2x1'])
    ->withVersion(time());

/*
/images/test/ar:2x1,pd:1,w:200/my-image.png?_v=1611837352&_s={TOKEN} ,
/images/test/ar:2x1,pd:2,w:200/my-image.png?_v=1611837352&_s={TOKEN} 2.0x,
/images/test/ar:2x1,pd:3,w:200/my-image.png?_v=1611837352&_s={TOKEN} 3.0x
*/
echo $storage->srcSet($pathInfo, new XDescriptor(1, 2, 3));

/*
/images/test/ar:2x1,w:200/my-image.png?_v=1611837352&_s={TOKEN} 200w,
/images/test/ar:2x1,w:400/my-image.png?_v=1611837352&_s={TOKEN} 400w,
/images/test/ar:2x1,w:600/my-image.png?_v=1611837352&_s={TOKEN} 600w,
/images/test/ar:2x1,w:800/my-image.png?_v=1611837352&_s={TOKEN} 800w
*/
echo $storage->srcSet($pathInfo, new WDescriptor(200, 400, 600, 800));

# you can also wrap PathInfo to FileInfo object:
$fileInfo = $storage->createFileInfo($pathInfo);

echo $fileInfo->srcSet(new XDescriptor(1, 2, 3));
echo $fileInfo->srcSet(new WDescriptor(200, 400, 600, 800));
```

### Usage with Latte

```neon
extensions:
    68publishers.image_storage.latte: SixtyEightPublishers\ImageStorage\Bridge\Nette\DI\ImageStorageLatteExtension
```

The extension adds these functions into the Latte:

- `w_descriptor(...)` - a shortcut for `new SixtyEightPublishers\ImageStorage\Responsive\Descriptor\XDescriptor(...)`
- `x_descriptor(...)` - a shortcut for `new SixtyEightPublishers\ImageStorage\Responsive\Descriptor\WDescriptor(...)`
- `w_descriptor_range(int $min, int $max, int $step)` - a shortcut for `SixtyEightPublishers\ImageStorage\Responsive\Descriptor\WDescriptor::fromRange($min, $max, $step)`
- `no_image(?string $noImageName = NULL, ?string $storageName = NULL)` - creates a FilInfo object that contains path to no-image file

Basic usage:

```latte
{varType SixtyEightPublishers\ImageStorage\FileInfoInterface $fileInfo}

{* Note: method FileInfo::__toString() calls ::link() internally *}

<img src="{$fileInfo->link()}" alt="">
<img srcset="{$fileInfo->srcSet(x_descriptor(1, 2, 3))}" src="{$fileInfo}" alt="">

{* Create FileInfo from string *}
{var $fileInfo = file_info('test/my-image.png')->withModifiers(['o' => 90, 'ar' => '2x1'])}

<img srcset="{$fileInfo->srcSet(w_descriptor(400, 800, 1200))}" src="{$fileInfo}" alt="">

{* Create default NoImage if the variable doesn't exists *}
{var $fileInfo = ($fileInfo ?? no_image())->withModifiers(['o' => 90, 'ar' => '2x1'])}

<img srcset="{$fileInfo->srcSet(w_descriptor(400, 800, 1200))}" src="{$fileInfo}" alt="">
```

An advanced example with a tag `<picture>`:

```latte
{var $large = file_info('test/my-image.jpeg')->withModifiers([w => 1172, ar => '1x0.29'])}
{var $medium = $large->withModifiers([w => 768, ar => '1x0.59'])}

<picture>
    <source srcset="{$large->withExt('webp')->srcSet(w_descriptor_range(768, 1172 * 3, 200))}" media="(min-width: 768px)" sizes="(min-width: 1188px) calc(1188px - 2 * 0.5rem), (min-width: 992px) calc(100vw - 2 * 0.5rem), calc(100vw - 2 * 1.5rem)" type="image/webp">
    <source srcset="{$large->srcSet(w_descriptor_range(768, 1172 * 3, 200))}" media="(min-width: 768px)" sizes="(min-width: 1188px) calc(1188px - 2 * 0.5rem), (min-width: 992px) calc(100vw - 2 * 0.5rem), calc(100vw - 2 * 1.5rem)">
    <source srcset="{$medium->withExt('webp')->srcSet(w_descriptor_range(320, 768 * 3, 200))}" sizes="(min-width: 576px) calc(100vw - 2 * 1.5rem), calc(100vw - 2 * 0.5rem)" type="image/webp">
    <source srcset="{$medium->srcSet(w_descriptor_range(320, 768 * 3, 200))}" sizes="(min-width: 576px) calc(100vw - 2 * 1.5rem), calc(100vw - 2 * 0.5rem)">
    <img src="{$large}" alt="">
</picture>
```

### Symfony Console commands

The image-storage extends a command `file-storage:clean` with an option `cache-only` so the command now looks like this:

```bash
$ bin/console file-storage:clean [<storage>] [--namespace <value>] [--cache-only]
```

## Supported image formats and modifiers

### Image formats

- JPEG - `.jpeg` or `.jpg`
- Progressive JPEG - `.pjpg`
- PNG - `.png`
- GIF - `.gif`
- WEBP - `.webp`
- AVIF - `.avif`

### Modifiers

| Name          | Shortcut | Type              | Note                                                                                                                                                                     |
|---------------|----------|-------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Original      | original | -                 | A modifier without a value, use it if you want to return the original image                                                                                              |
| Height        | h        | Integer           | Can be restricted by parameter `AllowedResolutions`                                                                                                                      |
| Width         | w        | Integer           | Can be restricted by parameter `AllowedResolutions`                                                                                                                      |
| Pixel density | pd       | Integer or Float  | Can be restricted by parameter `AllowedPixelDensity`                                                                                                                     |
| Aspect ratio  | ar       | String            | Required format is `{Int or Float}x{Int or Float}` and a height or a width (not both) must be also defined. For example `w:200,ar:1x2` is an equivalent of `w:200,h:400` |
| Fit           | f        | String            | See [supported fits](#supported-fits) for the list of supported values                                                                                                   |
| Orientation   | o        | Integer or String | Allowed values are `auto, 0, 90, -90, 180, -180, 270, -270`                                                                                                              |
| Quality       | q        | Integer           | Can be restricted by parameter `AllowedQualities`                                                                                                                        |

### Supported fits

- `contain` - Preserving aspect ratio, resize the image to be as large as possible while ensuring its dimensions are less than or equal to both those specified.
- `stretch` - Ignore the aspect ratio of the input and stretch to both provided dimensions.
- `fill` - Preserving aspect ratio, contain within both provided dimensions using "letterboxing" where necessary.
- `crop-*` - Preserving aspect ratio, ensure the image covers both provided dimensions by cropping to fit.
    - `crop-center`
    - `crop-left`
    - `crop-right`
    - `crop-top`
    - `crop-top-left`
    - `crop-top-right`
    - `crop-bottom`
    - `crop-bottom-left`
    - `crop-bottom-right`

## Image server

### Local image server

The default image server for each storage is `local`. That means your application will handle requests and generate, store and serve modified images.
The extension automatically registers [ImageStoragePresenter](src/Bridge/Nette/Application/ImageServerPresenter.php) and Routes for local storages if the `route: true` option is set for the storage.
If you have this setting disabled, you must register the Presenter yourself.

Now you must modify the configuration of a web server. For example, if the webserver is Apache then modify a file `.htaccess` that is located in your www directory.

```apacheconf
# locale images
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^(images\/)(.+) index.php [L]
```

The Application will be called only if a static file has not yet been generated. Otherwise, the server will serve the static file.

#### Error responses

Error responses contain a generic message only (`Bad request.`, `Forbidden.`, `Not found.`, `Internal server error.`, `Service unavailable.`) and are sent as `application/json` with `X-Content-Type-Options: nosniff`.
The original exception is the previous exception of the `ResponseException`, the presenter logs server errors (5xx) with it if a `Psr\Log\LoggerInterface` service exists.
Invalid modifiers in the URL (including `w`/`h` smaller than 1) and images over the [limits](#image-limits) end with the status 400. A computed width or height smaller than 1 px (e.g. `w:1` of a wide image) is 1 px.

Image responses never contain the `Set-Cookie` header (e.g. of a session started during the startup of the application) because they are public and cached by shared caches.

#### Failed variants and concurrent requests

The options are set per storage and apply to the local image server only. Each value can be an integer or a string (e.g. from an ENV variable), `null` or an empty string means the default.

```neon
68publishers.image_storage:
    storages:
        local:
            server:
                type: local
                failed_variant_ttl: 3600 # seconds, null or 0 = disabled (the default)
                lock_wait: 5 # seconds a request waits for a variant generated by another request
                lock_factory: null # e.g. @lock.factory, a Symfony\Component\Lock\LockFactory service
```

When a variant can not be generated because of invalid input (status 400) or a source that can not be decoded, a marker file `<variant path>.failed` is written into the cache filesystem.
Other failures are not remembered, the variant is generated again by the next request: reading the source (also an incomplete read, the size of the copy is compared with the size of the source)
or writing the variant, and exhausted ImageMagick resources (memory, disk, time, e.g. under load).
For the next `failed_variant_ttl` seconds requests for the variant end with the same status without reading and decoding the source again, then the variant is generated again.
These repeated errors are not logged again (`ResponseException::isExpected()`), the failure is logged when it happens.
The marker contains the size and the time of the last modification of the source when the failed request read it; a marker of a source replaced meanwhile is ignored and deleted
(a replacement within the same second with the same size is not recognized, the marker then expires after `failed_variant_ttl`).
The markers are deleted together with the variants (deleting of the source image, `file-storage:clean`).
Deleting a single variant (a path info with modifiers) does not delete its marker, the marker expires after `failed_variant_ttl`.

While a request generates a variant, its marker has the state `pending` with the number of the attempt and a token of the generation, it is deleted when the variant is saved.
A process that ends during the generation (a fatal error such as the memory limit, a killed process) leaves it. A pending marker younger than the lock time (see below) is ignored,
an older one means the generation ended or is slower than the lock: the variant is generated once more, and when the second attempt leaves its marker too,
requests end with the status 500 for `failed_variant_ttl` seconds after the lock time. The marker contains the time it was written.
A pending marker found by a request that holds the lock of the variant counts as an ended attempt also when it is younger (lock stores such as `flock`, a semaphore
or PostgreSQL release the lock of a process that died). Without a lock, a request keeps the time of a younger pending marker, so the attempts of requests one after another end after the lock time too;
concurrent requests without a lock may start the attempts again. The failures with the status 400 are remembered with or without a lock, a generation that ended with a fatal error reliably only with `lock_factory`: set both.
A time in the marker later than the current time (e.g. a server with a clock ahead) is not used, the time of the file is.
A generation deletes or replaces only its own marker (by the token), not the marker of a generation that started after its lock expired;
a read and the following write or delete are not atomic, a marker written in between is lost and the attempts start again (up to two more generations;
every further race can start them again, so there is no fixed limit of the attempts).
With a lock shared by all instances that takes a generation slower than the lock; without a lock, or with a lock store of each instance, it happens to concurrent requests.
Version 2.1.0 does not read the markers of 2.1.1: it deletes them and generates the variant again, so while both versions run (a rolling deployment) or after going back to 2.1.0 a failed variant is generated again.

If the option `lock_factory` is set (requires `symfony/lock`), each variant is generated by one request at a time, other requests for the same variant wait for it at most `lock_wait` seconds, then the status 503 with the header `Retry-After` is returned (not logged, it is an expected condition).
The lock expires after `limits.imagick.time` (30 s if not set) + 10 seconds, so a killed process does not block the variant for long (see the note about `time` in [Image limits](#image-limits)).
If the lock store is not available, the variant is generated without the lock. `Retry-After` is at least 1 s, also with `lock_wait: 0` (no waiting).
With more than one instance (several pods or servers sharing the cache), the lock store must be shared by all of them, e.g. Redis (`RedisStore`) or a database.
That is the only way to keep one generation per variant and a correct count of attempts: a lock store local to each instance (`FlockStore`, `SemaphoreStore`) does not see the locks of the other instances,
concurrent generations of the same variant then run on every instance and may be answered with the status 500.

### External image server: an integration with AWS S3 and image-storage-lambda

The image storage can be integrated with the Amazon S3 object storage and the package [68publishers/image-storage-lambda](https://github.com/68publishers/image-storage-lambda). So your image storage can be completely serverless!
Of course, you can deploy the `image-storage-lambda` application manually and also synchronize options from the `image-storage` with the `image-storage-lambda` manually.

At least you can follow these simple steps for a partial integration:

1) Create a deployment bucket on the S3

When you deploy the AWS SAM application in guide mode (`sam deploy --guided`) the deployment bucket will be created automatically. But the application will be built in a non-guided mode so we must create the bucket manually.
If you don't know how to create an S3 bucket please follow the [Amazon documentation](https://docs.aws.amazon.com/AmazonS3/latest/gsg/CreatingABucket.html). We recommend to enable versioning on this bucket.

2) Required packages `league/flysystem-aws-s3-v3` (the S3 adapter for Flysystem) and `yosymfony/toml` (suggested by this package) in your application

```bash
$ composer require league/flysystem-aws-s3-v3 yosymfony/toml
```

3) Configure the image storage with the S3 filesystem (an example with a minimal configuration):

```neon
services:
    s3_client:
        class: Aws\S3\S3Client([... your S3 config ...])
        autowired: no

68publishers.file_storage:
    storages:
        s3_images:
            config:
                # configure what you want but omit the `host` option for now
            filesystem:
                adapter: League\Flysystem\AwsS3V3\AwsS3V3Adapter(@s3_client, my-awesome-cache-bucket) # the bucket doesn't exists at this point
            # if you have your own no-images:
            assets:
                %assetsDir%/noimage: noimage

68publishers.image_storage:
    storages:
        s3_images:
            source_filesystem:
                adapter: League\Flysystem\AwsS3V3\AwsS3V3Adapter(@s3_client, my-awesome-source-bucket) # the bucket doesn't exists at this point
            server: external
            # if you have your own no-images:
            no_image:
                default: noimage/default.png
                user: noimage/user.png
            no_image_patterns:
                user: '^user_avatar\/'
```

4) Register and configure the compiler extension `ImageStorageLambdaExtension`

```neon
extensions:
    68publishers.image_storage.lambda: SixtyEightPublishers\ImageStorage\Bridge\Nette\DI\ImageStorageLambdaExtension

68publishers.image_storage.lambda:
    output_dir: %appDir%/config/image-storage-lambda # the default path
    stacks:
        s3_images:
            s3_bucket: {NAME OF YOUR DEPLOYMENT BUCKET FROM THE STEP 1}
            region: eu-central-1

            # optional settings:
            stack_name: my-awesome-image-storage # the storage name is used by default
            version: 2.0 # default is 1.0
            s3_prefix: custom-prefix # the stack_name is used by default
            confirm_changeset: yes # must be changeset manually confirmed during deploy? the default value is false
            capabilities: CAPABILITY_IAM # default, CAPABILITY_IAM or CAPABILITY_NAMED_IAM

            # optional, automatically detected from AwsS3V3Adapter by default
            source_bucket_name: source-bucket-name
            cache_bucket_name: cache-bucket-name
```

5) Generate configuration for the `image-storage-lambda`

```sh
$ php bin/console image-storage:lambda:dump-config
```

The configuration file will be placed by default in a directory `app/config/image-storage-lambda/my-awesome-image-storage/samconfig.toml`. Keep this file versioned in the Git.

6) Download `image-storage-lambda`, build and deploy!

Firstly setup your local environment by requirements defined [here](https://github.com/68publishers/image-storage-lambda#requirements). Then download the package outside your project.

```sh
$ git clone https://github.com/68publishers/image-storage-lambda.git image-storage-lambda
$ cd ./image-storage-lambda
```

Unfortunately SAM CLI doesn't allow you to define a path to your `samconfig.toml` file (related issue https://github.com/awslabs/aws-sam-cli/issues/1615) at this moment.
So you must copy the config to the root of the `image-storage-lambda` application.
And then you can build and deploy the application!

```sh
$ cp ../my-project/app/config/image-storage-lambda/my-awesome-image-storage/samconfig.toml samconfig.toml
$ sam build
$ sam deploy
```

7) Set the CloudFront URL as a host in the image storage config

The URL of your CloudFront distribution is listed in Outputs after a successful deployment. More information are [here](https://github.com/68publishers/image-storage-lambda#what-is-the-url-of-my-api).

```neon
# ...
68publishers.image_storage:
    storages:
        s3_images:
            config:
                host: {CLOUDFRONT URL}
# ...
```

## Contributing

Before opening a pull request, please check your changes using the following commands

```sh
$ make init # to pull and start all docker images

$ make cs.check
$ make stan
$ make tests.all
```
