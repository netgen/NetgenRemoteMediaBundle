Netgen Remote Media Bundle upgrade instructions
===============================================

Upgrade from 3.1 to 4.0
-----------------------

### Upgrade `composer.json`

* Require `netgen/remote-media-bundle` `^4.0` and run `composer update`.
* The integration packages, [netgen/remote-media-ibexa](https://github.com/netgen/remote-media-ibexa) and [netgen/layouts-remote-media](https://github.com/netgen-layouts/layouts-remote-media), need a release which allows `netgen/remote-media-bundle` `^4.0`. Upgrade them together with the bundle.

### Assets

* The frontend assets are rebuilt. Run `php bin/console assets:install` again.

### Database

* Version 4.0 ships the `Version040000`, `Version040100` and `Version040200` migrations. Back up the `ngrm_remote_resource` and `ngrm_remote_resource_location` tables first, then run them with:

    ```
    php bin/console doctrine:migrations:migrate --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    ```

* The migration adds the nullable `position` column to `ngrm_remote_resource_location`. The form stores the order of a field's resources in it. Existing locations have no position.
* Run it before you generate the migration of a `OneToOne` relation (see below) with `doctrine:migrations:diff`. Otherwise the diff also adds `position`, and `Version040000` then fails with "Duplicate column name 'position'". The other way round, the `SET l.position = 0` of the example fails if `Version040000` didn't run.
* Pass the diff the `--filter-expression` from [Upgrade from 3.0.1 to 3.0.2](#upgrade-from-301-to-302), so it doesn't drop `ngrm_migration_versions`.
* The `down()` method drops the column together with the stored order.
* `Version040100` changes the columns which were stored with the Doctrine `array` and `object` types. Doctrine DBAL 4 has no such types anymore. The values are converted in place:
    * `ngrm_remote_resource.folder` becomes a `TEXT` column with the folder path (`root/child`).
    * `ngrm_remote_resource.tags`, `metadata` and `context`, and `ngrm_remote_resource_location.crop_settings`, become `JSON` columns.
* The getters and setters of `RemoteResource` and `RemoteResourceLocation` are unchanged, they still take and return `Folder` and `CropSettings` objects. Only code which reads the columns directly with SQL is affected.
* `Version040100` runs on MySQL only. It reads all rows first and changes nothing if a value can't be converted, for example a folder name with a `/` or tags which contain objects. The error lists up to 20 such values with their table, column and ID. Fix them and run the migration again.
* MySQL commits schema changes right away, so `Version040100` doesn't run in a transaction. If it fails while updating, restore the backup.
* To see the statements first, run it with `--dry-run`. It reads the rows and changes nothing. Add `--write-sql=<file>` to write them to a file, which can be run with the `mysql` client and `--default-character-set=utf8mb4`. Without `--dry-run`, `--write-sql` also runs the migration.
* It takes about a minute for 165,000 resources and 175,000 locations.
* MySQL sorts the keys of JSON objects, so `getMetadata()` and `getContext()` can return the keys in a different order than before. The values are the same.
* The `down()` method converts the values back and restores the old column types.
* Clear the cache pool of the bundle after the upgrade (`netgen_remote_media.cache.pool`, `cache.app` by default), for example with `php bin/console cache:pool:clear cache.app`. It contains remote resources serialized with the old folder property.
* If the Doctrine metadata cache is stored outside of the Symfony cache directory (for example in Redis), clear it after the upgrade with `php bin/console doctrine:cache:clear-metadata`.

### Cloudinary asset IDs as remote IDs

In 3.x the remote ID of a Cloudinary resource was `<type>|<resource_type>|<public_id>`, eg. `upload|image|media/dog.jpg`. It changed whenever the resource was renamed or moved, so a renamed resource was lost locally. In 4.0 the remote ID is the Cloudinary asset ID (eg. `ede59e6d3befdc65a8adc2f381c0f96f`), which never changes. The public ID, `type` and `resource_type` are stored in the new `provider_data` JSON column and are used only to build the delivery URLs and to rename the resource.

#### Database

* `Version040200` adds the `legacy_remote_id` (unique) and `provider_data` (`JSON`) columns to `ngrm_remote_resource`. It copies every remote ID to `legacy_remote_id` and splits it into `provider_data`. The remote IDs themselves are not changed: they are switched to asset IDs by the backfill command below.
* It also removes `signature` and `overwritten` from the stored `metadata`, they were values of one upload response only.
* It runs on MySQL and MariaDB only and, like `Version040100`, not in a transaction. Before it changes anything it checks that every remote ID has the `<type>|<resource_type>|<public_id>` form. If not, it lists up to 20 of them and stops.
* It can be run again after it failed halfway: it adds only the missing columns and index, and fills only the rows without `provider_data`.
* Run the migrations once, from one process (eg. a Kubernetes Job before the rollout), not from the entrypoint of every pod. Doctrine Migrations has no lock, pods which run them at the same time fail on the columns another pod has just added.
* The `down()` method rebuilds the remote IDs from `provider_data`, also of resources which have an asset ID by then, and drops both columns. If two resources would get the same remote ID (eg. a `duplicate` of the backfill report), it lists them and changes nothing. Merge or delete them and run it again.

#### Backfill the asset IDs

Run the backfill command after the migration:

```
php bin/console netgen:remote_media:cloudinary:backfill_asset_ids
php bin/console netgen:remote_media:cloudinary:backfill_asset_ids --force
```

* It lists all assets of the cloud with the Search API, 500 per request, and matches them to the stored resources by `type`, `resource_type` and public ID. **The Search API counts against the Admin API rate limit**: a cloud with 100,000 assets needs about 200 requests. When fewer than `--min-remaining` (default 20) requests remain, it waits for the limit to reset. If another client used up the limit meanwhile, it waits and repeats the request up to 3 times.
* Without `--force` it changes nothing and only writes the report. With `--force` it writes the asset IDs of the matched resources. The legacy remote ID stays in `legacy_remote_id`. Resources which 3.x stored after the migration (eg. during a rolling deploy) get their `legacy_remote_id` here. The `provider_data` of every switched resource is rebuilt from its remote ID, which also repairs resources renamed by 3.x after the migration.
* The report (`--report=<file>`, by default `ngrm_asset_id_backfill_<date>.csv` in the current directory) is opened before the assets are listed and written even if writing to the database fails. In a container, point it to a persistent volume or copy it out before the container is gone. It lists every resource which still has a legacy remote ID, with one of these statuses:
    * `matched`: the asset was found, its asset ID is (or with `--force` will be) written.
    * `duplicate`: the asset ID is already the remote ID of another stored resource. Both rows point to the same asset. They are not merged, move the locations of one to the other and delete it by hand.
    * `candidate`: the public ID wasn't found, but an asset with the same MD5 (`etag`) was. The resource was probably renamed or moved on the cloud. Check it and fix it by hand.
    * `missing`: the asset is gone from the cloud.
    * `deleted`: a `missing` resource without locations, deleted with `--delete-missing`.
* `--delete-missing` (only together with `--force`) deletes the `missing` resources which have no locations. Missing resources which are still used are only reported. Nothing is deleted if fewer assets were listed than the Search API counted. The Search API indexes new uploads with a short delay, so don't run it during a rollout, while 3.x pods still upload.
* The command can be run again any time. It only handles the resources which still have a legacy remote ID.

Resources which the command doesn't switch also get the asset ID later, when they are loaded from the cloud and stored again (eg. by the form or a named object) or when a webhook notification about them arrives.

`netgen:remote_media:refresh` skips the resources which still have a legacy remote ID or no `provider_data` and reports how many there are, run the backfill first. It never deletes them.

#### Rollout

1. Back up `ngrm_remote_resource`.
2. Run the migrations once (eg. from a Job), not from every pod.
3. Run the backfill command without `--force` and check the report.
4. Run it with `--force` after all pods run 4.0, so it also switches the resources 3.x pods stored during the rollout. Add `--delete-missing` if wanted.
5. Clear the cache pool of the bundle (`netgen_remote_media.cache.pool`), it contains resources with the old remote IDs.
6. Fix the `duplicate` and `candidate` resources of the report by hand.

#### Code changes

* `RemoteResource::getRemoteId()` returns the asset ID. Code which parses the remote ID (eg. splits it by `|`) must use `getProviderData()` (`public_id`, `type` and `resource_type`) or `CloudinaryRemoteId::fromResource()` instead.
* Remote IDs in the legacy form still work everywhere a remote ID is taken (`loadByRemoteId()`, `loadFromRemote()`, named objects, the form payload, search queries), but trigger a deprecation. Support for them will be removed in 5.0. Replace the legacy remote IDs in the configuration of named objects and in your code with asset IDs. The asset ID of a stored resource is its remote ID.
* `loadByRemoteId()` with a legacy remote ID finds the resource by the remote ID it had before 4.0, even if it was renamed since, or a resource which is not switched to its asset ID yet. It doesn't look up resources by their current public ID.
* `loadFromRemote()` returns a resource which is not stored yet. With a legacy remote ID, its remote ID is the asset ID, so check with `loadByRemoteId()` if the resource is already stored before you store it, or pass it to `store()`. `store()` also finds a resource stored before 4.0 which the backfill didn't switch yet: its remote ID is still the legacy remote ID of the current public ID.
* `RemoteResourceFactory` (Cloudinary) requires `asset_id` in the data it creates a resource from.
* `GatewayInterface` (Cloudinary) has the new `getByAssetId()` and `resolve()` methods. `get()` still loads by the public ID. Custom gateways and decorators must implement the new methods.
* The resources are deleted by their asset ID on Cloudinary. Before they are updated or moved, their public ID is checked with a free Upload API call. If the resource was renamed on the cloud meanwhile, it's found by the asset ID (one Admin API call) and the new public ID and URL are stored, in the fixed folder mode also the folder and name.

### Code changes

* `ProviderInterface::generateLocationHtmlTag()` is now part of the interface. Custom providers which don't extend `AbstractProvider` must implement it. In 3.1 they triggered a deprecation and the TWIG runtime applied the location overrides itself.
* The data of `RemoteMediaType` is now always a Doctrine `ArrayCollection` of `RemoteResourceLocation` objects. This is also the case with `'upload_limit' => 1`, then the collection has 0 or 1 items. The new `upload_limit` option defaults to `null` (unlimited). Add `'upload_limit' => 1` to fields which should keep accepting one resource:

    ```php
    $builder->add('images', RemoteMediaType::class, [
        'upload_limit' => 1,
    ]);
    ```

* Every entity property used by a `RemoteMediaType` field must be a to-many relation. A field bound to a single `RemoteResourceLocation` fails with a `TransformationFailedException`. See below how to migrate a `OneToOne` relation.
* An empty field is now an empty collection, not `null`. The `NotBlank` and `NotNull` constraints accept an empty collection, so they no longer make the field required. Replace them with `Count`:

    ```php
    use Symfony\Component\Validator\Constraints\Count;

    $builder->add('images', RemoteMediaType::class, [
        'upload_limit' => 1,
        'constraints' => [new Count(min: 1)],
    ]);
    ```

    The same goes for constraints on the entity property (`#[Assert\Count(min: 1)]` instead of `#[Assert\NotBlank]` or `#[Assert\NotNull]`), and for code which checks the value against `null`.
* `RemoteMediaType` has only one child now, the hidden JSON field `collectionPayload`. The children `locationId`, `remoteId`, `type`, `altText`, `caption`, `altTextOverride`, `captionOverride`, `watermarkText`, `tags`, `cropSettings` and `source` are removed. Custom form themes which render them, and code which submits them (tests, import scripts), must use `collectionPayload` instead. Its format is described in [FORM.md](FORM.md#how-the-field-is-submitted).
* A submission without `collectionPayload` keeps the field's value. Send an empty list, `[]`, to clear the field.
* If a resource no longer exists on the remote, the form and the CKEditor `location/create` and `location/update` endpoints keep it. The change is stored locally and a warning with the remote ID is logged. In 3.x the resource was deleted together with all its locations. `RemoteResourceService::handleRemoteUpdate()` returns `false` in that case. The Cloudinary notification callback and `netgen:remote_media:refresh --delete` still delete such resources.
* `ProviderInterface::storeLocation()`, `store()`, `removeLocation()` and `remove()` flush the entity manager, as before, so the location or resource has its ID when they return. Doctrine ORM 2 flushes only the given entity, but runs all scheduled orphan removals with it, also those of other entities. Code which calls them while a form is submitted, before it is validated, deletes the items the editor removed from an `orphanRemoval` collection even if the form is invalid. With the data of `RemoteMediaType` now always a collection, this concerns every field. Persist new locations there with the entity manager instead (`$entityManager->persist($location)`) and let the flush which saves the form write them, see [FORM.md](FORM.md#add-relation-to-your-entity).
* Constructor changes, if you create these services yourself:
    * `RemoteMediaType` takes the `RemoteResourceService` as the 3rd argument.
    * `RemoteResourceService` takes an optional logger as the 2nd argument.
    * The `Configuration` controller takes `VueTranslations` instead of `TranslatorInterface` as the 2nd argument.
    * The folder `Load` controller takes the translator as the 2nd argument.
    * The `Configuration` controller takes the CSRF protection service (`netgen_remote_media.security.csrf_protection`) as an optional 6th argument.
    * The `Upload` controller takes the folder mode and `use_asset_folder_as_public_id_prefix` as the optional 4th and 5th argument.

### Migrate a `OneToOne` relation to a collection

Change the relation of the entity as shown in [FORM.md](FORM.md#add-relation-to-your-entity): a `ManyToMany` relation with a unique inverse join column, `#[ORM\OrderBy(['position' => 'ASC'])]`, `addX()` and `removeX()` methods, and no setter which replaces the collection.

Then move the data in a Doctrine migration of your project. Run `Version040000` first (see [Database](#database)), then generate the migration with `php bin/console doctrine:migrations:diff` and the `--filter-expression` from [Upgrade from 3.0.1 to 3.0.2](#upgrade-from-301-to-302), then add the `INSERT` and `UPDATE` statements between the creation of the join table and the drop of the old column. Without them the existing relations are lost. Run it with `php bin/console doctrine:migrations:migrate`.

For an entity table `my_entity` with the column `remote_resource_location_id`, mapped as in [FORM.md](FORM.md#add-relation-to-your-entity), the whole migration is (MySQL):

```php
<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261114000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move my_entity.remote_resource_location_id to the my_entity_image join table';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on MySQL.');

        $this->addSql('CREATE TABLE my_entity_image (my_entity_id INT NOT NULL, remote_resource_location_id INT NOT NULL, INDEX IDX_113C6D80677473C9 (my_entity_id), UNIQUE INDEX UNIQ_113C6D80B29166B0 (remote_resource_location_id), PRIMARY KEY(my_entity_id, remote_resource_location_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE my_entity_image ADD CONSTRAINT FK_113C6D80677473C9 FOREIGN KEY (my_entity_id) REFERENCES my_entity (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE my_entity_image ADD CONSTRAINT FK_113C6D80B29166B0 FOREIGN KEY (remote_resource_location_id) REFERENCES ngrm_remote_resource_location (id) ON DELETE CASCADE');

        // Added by hand: move the existing relations and give them a position
        $this->addSql('INSERT INTO my_entity_image (my_entity_id, remote_resource_location_id) SELECT id, remote_resource_location_id FROM my_entity WHERE remote_resource_location_id IS NOT NULL');
        $this->addSql('UPDATE ngrm_remote_resource_location l INNER JOIN my_entity_image i ON i.remote_resource_location_id = l.id SET l.position = 0');

        // The name of the old foreign key is in your generated migration, or in SHOW CREATE TABLE my_entity
        $this->addSql('ALTER TABLE my_entity DROP FOREIGN KEY FK_OLD_FOREIGN_KEY_NAME');
        $this->addSql('ALTER TABLE my_entity DROP remote_resource_location_id');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on MySQL.');

        $this->addSql('ALTER TABLE my_entity ADD remote_resource_location_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE my_entity ADD CONSTRAINT FK_OLD_FOREIGN_KEY_NAME FOREIGN KEY (remote_resource_location_id) REFERENCES ngrm_remote_resource_location (id) ON DELETE SET NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_OLD_INDEX_NAME ON my_entity (remote_resource_location_id)');

        // Keeps the first resource of each collection, the others are dropped from the entity
        $this->addSql('UPDATE my_entity e SET e.remote_resource_location_id = (SELECT i.remote_resource_location_id FROM my_entity_image i INNER JOIN ngrm_remote_resource_location l ON l.id = i.remote_resource_location_id WHERE i.my_entity_id = e.id ORDER BY l.position, l.id LIMIT 1)');

        $this->addSql('DROP TABLE my_entity_image');
    }
}
```

The index and foreign key names above are the ones Doctrine generates for these table and column names. Take the names from your generated migration. The locations themselves stay in `ngrm_remote_resource_location`, only the link moves to the join table.

### Templates

* `@NetgenRemoteMedia/form/remote_media_type.html.twig` renders the `collectionPayload` field instead of the `locationId` and `source` fields.
* `@NetgenRemoteMedia/app/interactions.html.twig` takes three new parameters: `locations` (a list of `RemoteResourceLocation` objects), `upload_limit` and `location_source`. `upload_limit` defaults to `1`. The `location_id` parameter is removed. Pass `locations`, and `collectionPayload` in `input_fields`, like `remote_media_type.html.twig` does. The `variation_settings_json` parameter is removed, crop settings are read from the locations.
* Both `interactions.html.twig` and `select_folder.html.twig` get their translations from the new `ngrm_vue_translations()` TWIG function. Templates which override them should do the same.
* The `ngremotemedia.nb.yaml` translations are removed. Symfony falls back from `nb` to `no`.

### `/configuration` endpoint

* The `translations` of the `/configuration` response (used by the CKEditor plugin) are now the same list as in the form widget. The legacy keys (`Search for media`, `Cancel`, `next`, `prev` etc.) and the keys of removed labels are gone, and the keys of the upload panel, the media picker and reordering are added.

### `ngrm-change` event

* The `detail` of the `ngrm-change` browser event now also has `config`, the configuration of the widget.
* `detail.selectedImage.uploadedResources` holds all resources of the field, in order. The other fields of `selectedImage` still describe the first resource.
* In form fields the widget posts only the `collectionPayload` input, named `inputFields.collectionPayload` in `detail`. The named inputs of 3.x (`remoteId`, `locationId` etc.) are not rendered anymore. Listeners which read them must read `collectionPayload` or `selectedImage.uploadedResources`. In CKEditor (`mode: 'embed'`) the named inputs stay.
* The text inputs (alt text, caption, overrides, watermark text and CSS class) still send the event 500 ms after the typing stopped, now also after a paste with the mouse. Hosts which read the value from the event right after an edit, for example on save, call `window.ngrmFlushPendingChanges(root)` first: every widget inside `root` (the whole document if it's left out) sends its waiting events at once, synchronously, and the function returns `true` if there was one. See [FORM.md](FORM.md#reading-the-value-from-the-ngrm-change-event).

### Markup of the interface

The interface of 3.x had one resource and one row of buttons. Scripts, styles and browser tests which use the following elements must be updated:

* `.ngremotemedia-remove-file`, the button which removed the resource, is gone. Every item of the field has its own `.remove-file-btn` button.
* `.ngremotemedia-scale`, the button which opened the cropping interface, is gone. Every image of the field has its own `.crop-file-btn` button.
* `.ngremotemedia-local-file-container` with the `.ngremotemedia-local-file.upload-from-disk` quick upload button and its file input is gone. Files are added in the upload panel, `.multi-upload-inline`, which has an unnamed file input.
* The `new_file` key of `inputFields` (`input_fields` in the templates) is not read anymore, there is no input of that name.
* The hidden `input.media-id` inputs with the remote ID and the crop settings are gone. In form fields the value is in the `collectionPayload` input, in CKEditor the named inputs stay, without that class.
* `.ngremotemedia-remote-file`, the button which opens the media browser, stays.

### Blocked form submit

* While files in the upload panel are waiting to be uploaded, uploading or failed, the widget blocks the submit of the form it is in. A failed file has to be retried or removed first, so it's not dropped without the editor noticing. A `<button>` without a `type` attribute is a submit button and is blocked like the others. It cancels both the click on a submit button and the `submit` event, in the capture phase on `document`, and shows a message above the panel. If the field is not visible, for example in an inactive tab, the message is also shown on top of the page.
* Submit buttons with the `formnovalidate` or the `data-ngrm-skip-submit-block` attribute are never blocked, so Cancel or Delete draft buttons keep working. Add `data-ngrm-skip-submit-block` to other buttons which leave the form without saving.
* Hosts which react to the submit button themselves (for example the loading state of a Sylius `loadable` form) see neither event. If they change their state in some other way before the submit, they can undo it on the bubbling `ngrm-submit-blocked` event of the widget. Its `detail` has `form` (the blocked form) and `message` (the message shown to the editor).
* Hosts which save without submitting a form (for example through AJAX) get no `submit` event to block. They call the global function `window.ngrmBlockSubmitIfUploadsPending(root)` before saving, and don't save when it returns `true`:

    ```js
    if (window.ngrmBlockSubmitIfUploadsPending && window.ngrmBlockSubmitIfUploadsPending(formElement)) {
        return;
    }
    ```

    The function looks at every upload panel inside `root` (an element, the whole document if it's left out). If one of them has unfinished files, that panel shows the same message as for a blocked submit and dispatches `ngrm-submit-blocked`, with the closest form of the panel or `null` as `form`. Otherwise the function does nothing and returns `false`.
* The root element of every upload panel (`.multi-upload-inline`) has the `data-ngrm-uploads-pending` attribute with the current number of unfinished files, `0` if there are none.

### CSRF protection

* The AJAX endpoints which change something can require a CSRF token, with `csrf_protection: true` in the bundle configuration. It's disabled by default, nothing changes without it. Before you enable it, make sure every place which configures the widget or calls the endpoints itself sends the token, see [INSTALL.md](INSTALL.md#csrf-protection-of-the-ajax-endpoints). The templates of the bundle, the `/configuration` endpoint and the CKEditor plugin do that already.

### Upload endpoint

* The upload endpoint answers a missing file, an unsupported visibility and a failed file upload with `400 Bad Request` and the translated message in `detail` of a JSON body. In 3.x it threw an `InvalidArgumentException`, which ended in a `500` response.
* An empty file and a file over the upload size limit are also answered with `400 Bad Request` and the translated message in `detail`. The limit is the smaller of `upload_max_filesize` and `post_max_size` of PHP, or the file size limit of the Cloudinary plan. Both ended in a `500` response before.
* The upload endpoint refuses a file whose folder path and file name have more than 240 characters together, with `400 Bad Request` and the message in `detail`. They become the public ID of the resource on Cloudinary (`<folder>/<file name>`), which can have at most 255 characters, the rest is kept for the suffix of unique file names and an appended extension. In the dynamic folder mode without `use_asset_folder_as_public_id_prefix` the folder is not part of the public ID, so only the file name is counted. The upload panel shows the same error on the file's row before it uploads anything, the file can be renamed there.

Upgrade from 3.0.3 to 3.1.0
---------------------------

### Database

* Version 3.1.0 ships the `Version030100` migration. Run it with:

    ```
    php bin/console doctrine:migrations:migrate --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    ```

* The migration adds the nullable `alt_text_override` and `caption_override` columns to `ngrm_remote_resource_location`. Existing locations have no overrides, so they keep using the alt text and caption stored on the cloud.
* If the columns already exist (for example, added with `doctrine:schema:update` while testing an untagged version), the migration fails. Mark it as executed instead:

    ```
    php bin/console doctrine:migrations:version 'Netgen\RemoteMedia\Migrations\Doctrine\Version030100' --add --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    ```

* The `down()` method drops both columns together with the stored overrides.
* If the Doctrine metadata cache is stored outside of the Symfony cache directory (for example in Redis), clear it after the upgrade with `php bin/console doctrine:cache:clear-metadata`. Otherwise Doctrine keeps using the old mapping and loading a location fails with `Typed property Netgen\RemoteMedia\API\Values\RemoteResourceLocation::$altTextOverride must not be accessed before initialization`.

### Code changes

* `ProviderInterface` declares the new method `generateLocationHtmlTag()` with `@method`, it will be added to the interface in 4.0. `AbstractProvider` implements it. Custom providers which don't extend `AbstractProvider` keep working, but `ngrm_remote_resource_location_html_tag` triggers a deprecation for them. Implement the method before upgrading to 4.0.
* The overrides are used only where a location is rendered through `ngrm_remote_resource_location_html_tag`, `ngrm_remote_resource_variation_html_tag`, `location.altText` or `location.caption`. Templates which read the values from `location.remoteResource` keep showing the values from the cloud, see [form documentation](FORM.md#alt-text-and-caption-overrides).
* Projects which build the form data of a remote media field manually (outside of the `RemoteMediaType` form, for example in import scripts) must send the current `altTextOverride` and `captionOverride` of the location. A missing key is saved as an empty override, as for the other location fields.

Upgrade from 3.0.1 to 3.0.2
---------------------------

### Database

* Version 3.0.2 ships the `Version030002` migration. Run it with:

    ```
    php bin/console doctrine:migrations:migrate --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    ```

* The migration creates the `ngrm_remote_media_content_link` table used by `netgen/remote-media-ibexa` and the `nglayouts_remote_media_item` table used by `netgen/layouts-remote-media`. The tables are created also if those packages are not installed, they stay empty and unused then.
* Tables which already exist (for example created with `doctrine:schema:update`) are kept with their data. The migration only widens `nglayouts_remote_media_item.value` to `varchar(768)` with the `utf8mb4_bin` collation.
* `netgen/remote-media-ibexa` and `netgen/layouts-remote-media` ship no migrations of their own, the command above is the only one to run.
* All Netgen Remote Media packages share the migrations of this bundle and the version table `ngrm_migration_versions`. One command then updates the database of every installed package, and the tables of the integration packages are always created after `ngrm_remote_resource_location`, which they reference.
* The `down()` method drops both tables together with their data.
* If your project runs `doctrine:migrations:diff` without the integration packages, the diff proposes to drop the two tables. Hide them with the `schema_filter` of the Doctrine DBAL connection:

    ```yaml
    doctrine:
        dbal:
            schema_filter: '~^(?!(ngrm_remote_media_content_link|nglayouts_remote_media_item)$)~'
    ```

* Do not hide the `ngrm_migration_versions` table (for example with `~^(?!ngrm_)~`). The migrations of this bundle do not find the table then and the second run of the command fails with `TableExistsException`.
* The diff also proposes to drop `ngrm_migration_versions`, since it is the version table of this bundle and not of the project. This was already the case in 3.0.1. To exclude it, pass a filter to the diff command, which replaces `schema_filter` for that run, so repeat the project filters in it:

    ```
    php bin/console doctrine:migrations:diff --filter-expression='~^(?!(ngrm_migration_versions|ngrm_remote_media_content_link|nglayouts_remote_media_item)$)~'
    ```

Upgrade from 3.0.0 to 3.0.1
---------------------------

### Database

* Version 3.0.1 ships the `Version030001` migration. Run it with:

    ```
    php bin/console doctrine:migrations:migrate --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    ```

* The migration rebuilds the `ngrm_remote_resource` and `ngrm_remote_resource_location` tables, which took about 10 s on a database with ~164,000 resources and ~171,000 locations (MySQL 8.4).
* The `down()` method fails if longer values than the old column limits already exist.

Upgrade from 2.0 to 3.0
-----------------------

Version 3.0 is a major release. The bundle is decoupled from eZ / Ibexa and contains only the core features, so there are a lot of breaking changes. See [CHANGELOG](CHANGELOG.md) for the full list of changes.

### Upgrade `composer.json`

* Require `netgen/remote-media-bundle` `^3.0` and run `composer update`. The bundle now requires `doctrine/doctrine-migrations-bundle`.
* If you use Ibexa CMS, also require [netgen/remote-media-ibexa](https://github.com/netgen/remote-media-ibexa), which provides the field type, the admin UI integration and the rich text integration that were removed from this bundle.
* PHP 8.1+, Symfony 5.4 or 6.2+ (Symfony 7 is not supported), `doctrine/orm` 2.10+, `doctrine/doctrine-bundle` 2.4+ and `cloudinary/cloudinary_php` 2.9+ are required.
* `netgen/open-graph-bundle` is no longer supported and the Open Graph handler is removed.
* The Composer package type is now `symfony-bundle`.

### Database

* The `ngremotemedia_field_link` table is no longer used.
* The bundle maps two new entities to the `ngrm_remote_resource` and `ngrm_remote_resource_location` tables with Doctrine XML mappings.
* The tables are created by the Doctrine migration shipped with the bundle (own configuration `migrations/doctrine.yaml`, version table `ngrm_migration_versions`). Run it with:

    ```
    php bin/console doctrine:migrations:migrate --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    ```

* If the tables already exist (for example, created with `doctrine:schema:update` on an untagged 3.0), the migration fails. Create the version table, mark the migration as executed and run the migrations again:

    ```
    php bin/console doctrine:migrations:sync-metadata-storage --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    php bin/console doctrine:migrations:version 'Netgen\RemoteMedia\Migrations\Doctrine\Version030000' --add --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    php bin/console doctrine:migrations:migrate --configuration=vendor/netgen/remote-media-bundle/migrations/doctrine.yaml
    ```
* Data migration from the v2 data to the new tables is not part of this bundle yet, v2 data is not migrated automatically.

### Configuration

* Siteaccess aware configuration is removed. Move `netgen_remote_media.system.<siteaccess>.image_variations.<content type>.<variation>` to `netgen_remote_media.image_variations.<variation group>.<variation>`, content types are replaced by variation groups.
* The `netgen_remote_media.cloudinary.cache_ttl` parameter has been removed. Use `netgen_remote_media.cache.ttl` (default `7200`) instead.
* The `ezpublish.cache_pool` service is no longer used. Use `netgen_remote_media.cache.pool` (default `cache.app`) and make sure the pool is tag-aware. See [Install instructions](INSTALL.md) for more info.
* The new `netgen_remote_media.cloudinary.folder_mode` option defaults to `dynamic`. Version 2 had no such option and worked as `fixed`, so set it to `fixed` if your Cloudinary account uses fixed folder mode.
* Import the new routing file, the eZ admin routes are removed:

```yaml
netgen_remote_media:
    resource: "@NetgenRemoteMediaBundle/Resources/config/routing.yml"
```

* Run `php bin/console assets:install` again, the frontend assets are rebuilt.
* The main `ngremotemedia-type` CSS class has been renamed to `ngremotemedia-container`, update your custom styles.

### Breaking changes

* `Netgen\Bundle\RemoteMediaBundle\Core\FieldType\RemoteMedia\Value` has been removed. Use `Netgen\RemoteMedia\API\Values\RemoteResource`.
* `Netgen\Bundle\RemoteMediaBundle\Core\FieldType\RemoteMedia\Variation` has been removed. Use `Netgen\RemoteMedia\API\Values\RemoteResourceVariation`.
* `Netgen\Bundle\RemoteMediaBundle\RemoteMedia\Provider\Cloudinary\Search\Query` has been removed. Use `Netgen\RemoteMedia\API\Search\Query`.
* `Netgen\Bundle\RemoteMediaBundle\RemoteMedia\Provider\Cloudinary\Search\Result` has been removed. Use `Netgen\RemoteMedia\API\Search\Result`.
* `RemoteMediaProvider` has been removed. Use `Netgen\RemoteMedia\API\ProviderInterface` (service `netgen_remote_media.provider`).
* `VariationResolver` has been removed. Use `Netgen\RemoteMedia\Core\Resolver\Variation`.
* `VariationResolver::getVariationsForContentType()` has been removed. Use `Variation::getAvailableVariations(?string $group = null)`.
* `Result::getResults()` has been removed. Use `Result::getResources()`, which returns an array of `RemoteResource` objects instead of the raw Cloudinary response.
* `TransformationHandlersCompilerPass` has been renamed to `TransformationHandlersPass`.
* Exceptions have moved from `Netgen\Bundle\RemoteMediaBundle\Exception` to `Netgen\RemoteMedia\Exception`.
* Twig functions `netgen_remote_variation`, `netgen_remote_variation_embed`, `netgen_remote_video`, `netgen_remote_video_embed`, `netgen_remote_video_thumbnail`, `netgen_remote_download`, `netgen_remote_media` and `netgen_remote_media_embed` have been removed. Use the `ngrm_*` functions, for example `ngrm_remote_resource_variation`, `ngrm_remote_resource_html_tag`, `ngrm_video_thumbnail` and `ngrm_remote_resource_download_url`.
* The `scaling_format` Twig filter has been renamed to `ngrm_scaling_format`.
* Command `netgen:ngremotemedia:usage` has been renamed to `netgen:remote_media:usage`.
* Commands `netgen:ngremotemedia:add:data`, `netgen:ngremotemedia:add:field`, `netgen:ngremotemedia:migrate:ezimage` and `netgen:ngremotemedia:refresh:ez_fields` have been removed. Use `netgen:remote_media:refresh` to refresh stored resources.
* Most classes are now `final`. Refactor your overrides to use the decorator pattern instead.

### Changes in `RemoteResource`

* It does not extend the eZ field type value anymore, it is a standalone value object with private properties and getters.
* It has an `id` (the ID of the stored resource, `null` if the resource is fetched from remote) and a `remoteId` which uniquely identifies the resource on the cloud.
* The provider merges the parameters needed to identify the resource (for Cloudinary `type`, resource type and public ID) into the single `remoteId` string.
* A single `type` replaces `mediaType`, `audio` and `document` are new types.
* It has a single `url` instead of both URL and secure URL.
* `altText`, `caption` and `tags` are separate properties instead of being part of the metadata array.
* `variations` are removed, crop settings are now stored on the `RemoteResourceLocation` object.
* Metadata is a plain array available through `getMetadata()`.
* Tags can be manipulated with `hasTag()`, `addTag()` and `removeTag()`.

### Changes in `Query` and `Result`

* `Query` receives arrays of types, folders, tags and remote IDs instead of single values.
* `Result` has no static `fromResponse()` constructor anymore, it is provider independent.

### Deprecations

There are no deprecations in Netgen Remote Media 3.0.
