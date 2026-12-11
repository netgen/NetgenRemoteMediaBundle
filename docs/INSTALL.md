# Installation instructions for Netgen Remote Media Bundle

## Configure the bundle

In `config.yml` add basic configuration:

```yaml
netgen_remote_media:
    provider: cloudinary
    account_name: [your_cloud_name]
    account_key: [your_key]
    account_secret: [your_secret]
```

**Note:** Currently `cloudinary` is the only supported provider.

### Cache configuration

This bundle has a PSR6 compatible remote media provider for Cloudinary which caches all requests towards Cloudinary to prevent breaking the API rate limit and to improve performance. You can manually configure cache pool as well as desired TTL:

```yaml
netgen_remote_media:
    cache:
        pool: cache.app
        ttl: 7200
```

Above shown are the default used parameters. For more information about creating and configuring cache pools, see https://symfony.com/doc/current/cache.html.

**Warning:** the provider uses tagging functionality to be able to invalidate cache on eg. resource upload, edit or delete. In order to support cache tagging, a corresponding tag-aware pool has to be used. If you use a non-tag-aware pool, tagging will be disabled which means that you will experience some issues while using the bundle. Eg. newly uploaded resource might not be visible immediately (until the cache doesn't expire) in the browser or search.

### Cloudinary configuration

#### Folder mode

On June 4th, 2024, Cloudinary has introduced a setting called `folder_mode` which changes the connection between folders and resource public ID. This required some changes in how this bundle works. You can read more [here](https://cloudinary.com/documentation/folder_modes).

All new accounts are automatically set to `dynamic` mode and this can't be changed, while old accounts are still in `fixed` mode. This can be changed but once changed to `dynamic`, it can't be switched back.

So in order to support both modes, there's a parameter with the same name here, and it has to be properly configured. You can check your mode in your Cloudinary dashboard.

**WARNING:** in `dynamic` mode the folder is only metadata and the public ID does not contain it. Uploading a file with the same name to a different folder fails, because a resource with that public ID already exists. To allow it, enable either `unique_filenames` ([see below](#unique-filenames)) or `use_asset_folder_as_public_id_prefix` ([see below](#asset-folder-as-public-id-prefix)).

```yaml
netgen_remote_media:
    cloudinary:
        folder_mode: dynamic
```

Default value is `dynamic` and another available mode is `fixed` (for old accounts).

#### Caching and logging requests

There are three Cloudinary API gateways implemented:

 * API gateway to query Cloudinary API directly
 * PSR6 cached gateway which internally uses API and caches all requests
 * Monolog logger gateway which logs all queries towards API

It's possible to configure both caching and logging which will decide about gateways being used:

```yaml
netgen_remote_media:
    cloudinary:
        cache_requests: true
        log_requests: false
```

By default, caching is enabled and logging is disabled. If both caching and logging is enabled, gateways will be used with the following order:

```
Cached gateway -> Logger gateway -> API gateway
```

So that logger logs only direct requests towards the API.

**Note:** for caching to work, cache has to be configured (see [Cache configuration](#cache-configuration)) .

#### Auth token for protected resources (Cloudinary Premium)

This bundle also supports and implements Cloudinary's functionality to have protected resources, which are not publicly available by default, but you need to authenticate first and get a signed URL with a token that is valid for a specific amount of time. Read more about this on the Cloudinary site: [Media Access Control and Authentication](https://cloudinary.com/documentation/control_access_to_media).

For this to work, you need Cloudinary premium account since we use token based authentication for that which is a premium feature (read more: [Token ]()). For this you need an encryption key from Cloudinary (read more on the above link how to get it) which will automatically enable this feature. The key can be configured here:

```yaml
netgen_remote_media:
    cloudinary:
        encryption_key: [YOUR_CLOUDINARY_ENCRYPTION_KEY]
```

#### Append extension to files

Cloudinary by default doesn't add extension to `image` (including also some documents, like PDF) and `video` (including audio) resources. So if you upload eg. `sample.jpg` or `sample.pdf`, it will be uploaded as `sample`. This is because transformations, since those files can be served in different formats (eg. you can serve `sample.jpg` in PNG or WEBP or any other image format, and you can serve PDFs or videos as images, like a screenshot). RAW files don't have this problem, and they are uploaded with an extension.

This can be problematic because, once you upload an extensionless resource, that name will be taken and you can't upload any other file with that name. Eg. if you upload `sample.jpg`, any other file named `sample` (eg. `sample.pdf` or `sample.zip`) will fail to upload because resource with the same name already exists.

In order to avoid that, this bundle appends extension to     files (eg. `sample.jpg` will become `sample_jpg.jpg` before upload). This can be configured with: 

```yaml
netgen_remote_media:
    cloudinary:
        append_extension: true
```

(default: `true`)

**WARNING:** if you disable it, you have to be careful when eg. uploading resources via scripts, because you will have to handle the existing resource exception and, if you use overwrite flag, you will overwrite the existing resource which can be a completely different file (eg. you can overwrite an image `sample.jpg` with a document `sample.pdf` and break your website).

#### Unique filenames

If you want to avoid all problems related to existing resources, you can enable the flag for unique filenames. This is a Cloudinary's built-in feature which will append a unique string to the filename before the extension. This can be configured with:

```yaml
netgen_remote_media:
    cloudinary:
        unique_filenames: true
```

(default: `false`)

**WARNING:** if you enable this, all resources will be always unique and you can easily create a mess on your cloud by uploading the same identical file multiple times.

#### Asset folder as public ID prefix

In `dynamic` folder mode, this option prefixes the public ID with the folder the resource is uploaded to (eg. `folder/subfolder/filename`). The same file can then be uploaded to different folders, while uploading a file with the same name to the same folder still fails.

It uses Cloudinary's `use_asset_folder_as_public_id_prefix` upload parameter, so the rest of the public ID is still generated by Cloudinary (`append_extension` and `unique_filenames` work as before).

```yaml
netgen_remote_media:
    cloudinary:
        use_asset_folder_as_public_id_prefix: true
```

(default: `false`)

**Note:** the option only applies in `dynamic` folder mode. In `fixed` mode the folder is always a part of the public ID, so the option is ignored.

**WARNING:** if a resource is later moved to another folder, its public ID is not changed. The prefix then shows the folder the resource was uploaded to, not the current one. URLs keep working.

### Upload prefix

If you need to change Cloudinary API url (to use eg. GEO specific URLs), there's a parameter `upload_prefix` (set to `https://api.cloudinary.com` by default):

```yaml
netgen_remote_media:
    upload_prefix: 'https://api.cloudinary.com'
```

### CSRF protection of the AJAX endpoints

The AJAX endpoints of the interface which change something (`resource/upload`, `folder/create`, `location/create`, `location/update` and `location/delete`) can require a CSRF token. The protection is disabled by default. Enable it with:

```yaml
netgen_remote_media:
    csrf_protection: true
```

It needs `symfony/security-csrf` with `framework.csrf_protection` enabled, and a session, since the token is stored there. A request without a valid token gets `403 Forbidden` with the translated message in `detail` of a JSON body.

The interface sends the token in the `X-CSRF-Token` header. It reads it from `csrfToken` in its configuration, which is set by:

* the templates of the form fields (`@NetgenRemoteMedia/app/interactions.html.twig` and `select_folder.html.twig`), with the `ngrm_csrf_token()` TWIG function,
* the `/configuration` endpoint, which the CKEditor plugin is configured with (pass its response as `config` of the plugin). The plugin sends the token for `location/create`, `location/update` and `location/delete` too.

An application which builds the configuration of the widget itself, or calls the endpoints from its own code, has to add the token before it enables the protection: `csrfToken` in the configuration, from `ngrm_csrf_token()` or the `netgen_remote_media.security.csrf_protection` service (`getToken()`), and the `X-CSRF-Token` header in its own requests. That's why the protection is not enabled by default.

## Require the bundle

Run the following from your website root folder:

```
$ composer require netgen/remote-media-bundle:^4.0
```

## Activate the bundle

Activate the bundle in `config/bundles.php` file by adding it to the array:

```php
return [
    ...

    Netgen\Bundle\RemoteMediaBundle\NetgenRemoteMediaBundle(),
];
```

## Add routing

This bundle has some internal Symfony routes. In order for them to work, include them in your main `config/routes.yaml`:

```yaml
netgen_remote_media:
    resource: "@NetgenRemoteMediaBundle/Resources/config/routing.yml"
```

## Database

The bundle ships Doctrine migrations which create its database tables. They require MySQL or MariaDB.

The migrations also create the tables of [netgen/remote-media-ibexa](https://github.com/netgen/remote-media-ibexa) and [netgen/layouts-remote-media](https://github.com/netgen-layouts/layouts-remote-media), even if those packages are not installed. Those packages ship no migrations of their own. All Netgen Remote Media packages share the migrations of this bundle and one version table, `ngrm_migration_versions`, because:

* one command updates the database of every installed package, instead of a separate command and version table for each package
* the tables are always created in the right order, the tables of the integration packages reference `ngrm_remote_resource_location`

Run the migrations with:

```
php bin/console doctrine:migrations:migrate --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
```

Run this command after every update of the bundle or of the integration packages, for example as part of your deployment, so new migrations are applied. You can also run it automatically by adding it to the Composer `post-update-cmd` (and/or `post-install-cmd`) scripts in your `composer.json`:

```json
{
    "scripts": {
        "post-update-cmd": [
            "@php bin/console doctrine:migrations:migrate --no-interaction --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml"
        ]
    }
}
```

## Configure Cloudinary webhook notifications (optional)

If you want to be able to manage resources through Cloudinary interface as well, you might want to configure the [Cloudinary webhook notifications](Cloudinary/WEBHOOK_NOTIFICATIONS.md). Read more on the link.

## Clear the caches

Run the following command:

```
$ php bin/console cache:clear
```
