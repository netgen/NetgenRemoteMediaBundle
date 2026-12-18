# Netgen Remote Media Bundle changelog

## 4.0.0

### BC breaks

* `generateLocationHtmlTag()` is added to `ProviderInterface` (it was declared with `@method` since 3.1), custom providers which don't extend `AbstractProvider` must implement it, the TWIG runtime no longer falls back to `generateHtmlTag()`
* `RemoteMediaType` data is always an `ArrayCollection` of `RemoteResourceLocation` objects, also with `'upload_limit' => 1` (0 or 1 items), entities need a to-many relation instead of a single `RemoteResourceLocation`, see [UPGRADE.md](UPGRADE.md)
* `RemoteMediaType` throws a `TransformationFailedException` when its data is a single `RemoteResourceLocation`
* an empty `RemoteMediaType` field is an empty collection instead of `null`, the `NotBlank` and `NotNull` constraints no longer make the field required, use `Count(min: 1)`
* `RemoteMediaType` has a single child, the JSON `collectionPayload` field, the `locationId`, `remoteId`, `type`, `altText`, `caption`, `altTextOverride`, `captionOverride`, `watermarkText`, `tags`, `cropSettings` and `source` children are removed, custom form themes which render them must be updated
* old named fields (`remoteId`, `locationId` etc.) posted for a `RemoteMediaType` field make the form invalid with an "extra fields" error
* `RemoteMediaType` constructor takes the `RemoteResourceService` as the 3rd argument and `RemoteResourceService` takes an optional logger as the 2nd argument
* `Configuration` controller takes `VueTranslations` instead of `TranslatorInterface` as the 2nd argument
* the folder `Load` controller takes the translator as the 2nd argument
* the `Configuration` controller takes the CSRF protection service as an optional 6th argument
* `@NetgenRemoteMedia/app/interactions.html.twig` takes `locations`, `upload_limit` (defaults to `1`) and `location_source`, the `variation_settings_json` parameter is removed
* `@NetgenRemoteMedia/app/interactions.html.twig` no longer takes `location_id`, pass `locations` and add `collectionPayload` to `input_fields`
* `RemoteResourceService::handleRemoteUpdate()` (CKEditor `location/create` and `location/update`) and `RemoteMediaType` no longer delete a resource which doesn't exist on the remote anymore, the change is stored locally only, a warning with the remote ID is logged and `handleRemoteUpdate()` returns `false`
* the frontend assets are rebuilt, run `assets:install` again
* minimum PHP version is now 8.3
* supported Symfony versions are 5.4, 7.4 and 8.x (6.x is no longer supported)
* supported Doctrine ORM versions are 2.20+ and 3.6+
* `cloudinary/cloudinary_php` is now required in version 3.3+
* conflicts with `doctrine/common` below 3.1, which can't create Doctrine ORM 2 proxies for methods with union types
* data transformers now declare `mixed` parameter and return types
* `VisibilityType::toCloudinaryAccessMode()` is removed
* the code uses PHP 8.3: the value objects (`Folder`, `CropSettings`, `RemoteResourceVariation`, `Result`, `FileStruct`, `ResourceStruct`), controllers and most services are `readonly` classes, constants of final classes are typed, protected properties of final classes are private, overriding methods have `#[\Override]`
* `ResourceStruct::getResourceType()` and `ResourceStruct::getFilename()` return `string` instead of `?string`, the controllers return `JsonResponse` instead of `Response`
* the `ngrm_remote_resource.folder` column stores the folder path as `TEXT`, `tags`, `metadata` and `context` of `ngrm_remote_resource` and `crop_settings` of `ngrm_remote_resource_location` are `JSON` columns, Doctrine DBAL 4 has no `array` and `object` types anymore, run the `Version040100` migration which converts the stored values, the entity getters and setters are unchanged, clear the cache pool of the bundle, see [UPGRADE.md](UPGRADE.md)
* the remote ID of a Cloudinary resource is its asset ID instead of `<type>|<resource_type>|<public_id>`, the public ID, `type` and `resource_type` are in the new `provider_data` of `RemoteResource` (`getProviderData()`), run the `Version040200` migration and the `netgen:remote_media:cloudinary:backfill_asset_ids` command, see [UPGRADE.md](UPGRADE.md)
* the Cloudinary `RemoteResourceFactory` requires `asset_id` in the data
* the Cloudinary `GatewayInterface` has the new `getByAssetId()` and `resolve()` methods, custom gateways must implement them
* `CloudinaryApiGateway::setServices()` takes the bundle's `Gateway\UploadApi` instead of the SDK's `UploadApi`
* the `metadata` of a Cloudinary resource no longer has `signature` and `overwritten`, `Version040200` removes them from the stored resources
* the Cloudinary notification callback finds the resources by their asset ID, it no longer calls the Cloudinary API, a renamed or moved resource keeps its remote ID and locations

### Deprecated

* remote IDs in the `<type>|<resource_type>|<public_id>` form (`loadByRemoteId()`, `loadFromRemote()`, named objects, the form payload and search queries), use asset IDs, the support will be removed in 5.0
* `RemoteResource::getLegacyRemoteId()`

### Added

* `upload_limit` option on `RemoteMediaType` (`null` for unlimited, the default, or a positive integer), it limits the number of resources in the interface and is checked on the server
* multi-upload interface with drag and drop, per-file name, folder, visibility and overwrite, retry of failed uploads and a folder tree selector
* a file which is uploading can be removed from the upload panel, that cancels its upload
* an upload times out after 3 minutes without progress, once the whole file is sent the upload panel waits up to 30 minutes for the response
* selecting several resources at once in the media picker, resources already in the field are marked as added
* reordering of the field's resources by drag and drop, with buttons and in a compact view with small tiles for long galleries, the page scrolls while an item is dragged to its edge
* `position` on `RemoteResourceLocation` (`getPosition()` and `setPosition()`), the form sets it to the index of the location in the collection, use `#[ORM\OrderBy(['position' => 'ASC'])]` to load the collection in that order
* Doctrine migration `Version040000` which adds the `position` column to `ngrm_remote_resource_location`
* Doctrine migration `Version040100` which converts the serialized folders to paths and the other serialized values to JSON, it runs on MySQL only and lists the values it can't convert without changing anything
* `CropSettings::toArray()`
* `ngrm_vue_translations()` TWIG function which returns the translated labels of the interface, the templates and the `/configuration` endpoint build the labels from the same list
* `validators` translation domain with the `ngrm.form.upload_limit_exceeded` message (en, hr and no), it says how many resources are over the limit (`{{ excess }}`)
* a resource can be added to a `RemoteMediaType` field only once: a `collectionPayload` entry without `locationId` is ignored if an earlier entry, or any entry with a `locationId`, has the same `remoteId`, stored locations of the same resource are kept
* a submission of a `RemoteMediaType` field without `upload_limit` can add at most 100 resources which are not stored locally yet (`RemoteMediaCollectionTransformer::MAX_REMOTE_LOOKUPS`), each of them is an API call, with more the form is invalid and shows the `ngrm.form.remote_lookups_exceeded` message
* `config` in the `detail` of the `ngrm-change` browser event, and `selectedImage.uploadedResources` with all resources of the field
* the form blocks the submit while files are waiting to be uploaded, uploading or failed, and dispatches the `ngrm-submit-blocked` browser event
* `loaded` in the `collectionPayload` entries, the alt text, caption and tags the widget loaded, `RemoteMediaType` writes to the cloud only the values which differ from them, so the same resource in several fields of one form doesn't lose a change made in one of them
* fields of one page which show the same resource share its alt text, caption and tags from the cloud: a value edited in one field is taken over by the inputs of the others, also between form fields and CKEditor 5 embeds
* `takenOver` in the CKEditor `location/update` body, the cloud values the embed only shows because they were edited in another field, the resource keeps its stored values for them
* the widget disables the `collectionPayload` input rendered by the form theme once it's loaded, so the field is posted once
* the media browser and the folder selector show an error when their list can't be loaded, the folder selector with a link to retry
* submit buttons with the `formnovalidate` or `data-ngrm-skip-submit-block` attribute are never blocked
* `window.ngrmBlockSubmitIfUploadsPending(root)` for applications which save without a form submit, it returns `true`, shows the message and dispatches `ngrm-submit-blocked` when an upload panel inside `root` has unfinished files, and the `data-ngrm-uploads-pending` attribute with their number on every upload panel, see [form documentation](FORM.md#saving-while-files-are-not-uploaded)
* `window.ngrmFlushPendingChanges(root)` which makes the widgets inside `root` send the `ngrm-change` events that wait for the typing in a text input to stop at once, for applications which read the value from the event, see [form documentation](FORM.md#reading-the-value-from-the-ngrm-change-event)
* optional CSRF protection of the AJAX endpoints which change something (`csrf_protection`, disabled by default), the interface and the CKEditor plugin send the token from `csrfToken` of their configuration in the `X-CSRF-Token` header, the form templates and `/configuration` set it, see [installation instructions](INSTALL.md#csrf-protection-of-the-ajax-endpoints)
* `ngrm_csrf_token()` TWIG function
* translations for the texts of the folder picker (`ngrm.edit.vue.upload.folder_select.*`)
* `RemoteMediaType` logs a warning with the remote ID when a submitted resource exists neither locally nor on the remote, the resource is left out of the value as before
* `vuedraggable` frontend dependency
* `legacy_remote_id` and `provider_data` columns of `ngrm_remote_resource` (`Version040200` migration)
* `netgen:remote_media:cloudinary:backfill_asset_ids` command which switches the remote IDs of resources stored before 4.0 to asset IDs, with a CSV report, `--force`, `--delete-missing` and `--min-remaining`
* `CloudinaryRemoteId::fromResource()`, `isLegacyRemoteId()`, `getAssetId()`, `getLegacyRemoteId()` and `getProviderData()`
* the Cloudinary notification callback handles `rename` and `resource_display_name_changed`, updates the folder, name and display name on `move`, and the folders of the stored resources on `move_or_rename_asset_folder` (dynamic folder mode)

### Changed

* the upload endpoint returns `400` with the translated message in `detail` for a missing file, an unsupported visibility and a failed file upload, instead of throwing an `InvalidArgumentException` (`500`)
* the upload endpoint returns `400` with the translated message in `detail` when the folder and the file name have more than 240 characters together (`Upload::MAX_PATH_LENGTH`), they become the public ID on Cloudinary, which is limited to 255 characters (the folder counts only where it's part of the public ID, not in the dynamic folder mode without `use_asset_folder_as_public_id_prefix`), the upload panel refuses such a file before uploading it
* the upload endpoint returns `400` with the translated message in `detail` for an empty file and for a file over the size limit of the server or of the Cloudinary plan, instead of `500` (`ngrm.edit.vue.upload.error.empty_file` and `file_too_large`)
* the folder load endpoint returns `404` with the translated message in `detail` for a folder which doesn't exist, instead of a `500` error page, the media browser, the folder tree of the upload panel and the folder picker of `RemoteMediaFolderType` show it (`ngrm.edit.vue.upload.error.folder_not_found`)
* the upload endpoint uploads to the root folder also when `folder` is `undefined` or `(root)`, next to an empty value and `null` as before, these are the values the interface can send for the root, a folder with one of these names can't be uploaded to
* `RemoteMediaType` errors (eg. over the upload limit) are attached to the field instead of the parent form, `error_bubbling` is `false`
* `RemoteMediaType` without resources is empty for Symfony (`FormInterface::isEmpty()`), also with the `[]` payload, so an optional embedded form whose fields are all empty gets no object created out of its `empty_data`
* `/configuration` returns all translations of the interface, so the CKEditor plugin also gets the labels of the upload panel and the media picker
* the text inputs of the widget send `ngrm-change` 500 ms after the last input or key, as before, now also after a paste with the mouse, the event names the field by its current position in the field (the `v-debounce` directive is not used for it anymore)
* the frontend lock file is re-resolved, which upgrades Vue from 2.6 to 2.7, `vue-select` from 3.2 to 3.20 and `@babel/core` from 7.6 to 7.28
* `regenerator-runtime` is a direct frontend dependency, the re-resolved Babel needs it
* `RemoteResourceService::handleRemoteUpdate()` compares and stores the tags sorted
* `RemoteResourceService::handleRemoteUpdate()` stores an empty alt text or caption as `null`
* English labels of the interface use sentence case
* Norwegian translations cover the whole interface
* the Croatian label of the root folder is `(korijenska mapa)`
* the Cloudinary provider reads the alt text of a resource loaded from the API (eg. `loadFromRemote()`) from `alt` in the context, as it's written, it was always `null` (`alt_text` is still read for older resources)
* the console commands are configured with `#[AsCommand]`
* `CloudinaryApiGateway` passes its Cloudinary configuration to the SDK API clients instead of relying on the global instance
* `AbstractProvider` calls `EntityManager::flush()` without the entity (the argument is removed in Doctrine ORM 3), on Doctrine ORM 2 storing or removing a resource or a location also flushes the other pending changes of the entity manager
* Cloudinary resources are deleted by their asset ID (`asset/destroy`, an Upload API call)
* before a Cloudinary resource is updated or moved, its public ID is checked with `explicit` (free), a resource renamed on the cloud meanwhile is found by its asset ID (one Admin API call)
* moving a resource in the fixed folder mode renames it and reloads it by the asset ID, the resource keeps its remote ID and locations
* `netgen:remote_media:refresh` skips resources which still have a legacy remote ID or no provider data

### Removed

* `ngremotemedia.nb.yaml` translations, Symfony falls back from `nb` to `no`
* unused interface labels (`Search for media`, `Cancel`, `next`, `prev` etc.) from the widget and `/configuration` translations, the interface uses the `ngrm.edit.vue.*` keys
* unused `ngrm.edit.vue.*` labels (`browse.empty_folder`, `browse.empty_folder_hint`, `browse.select`, `browse.load_more`, `interactions.remove_media`, `interactions.quick_upload`, `upload.modal_title` and `upload.button.upload`)
* the upload modal, uploads go through the upload panel
* `symfony/proxy-manager-bridge` dependency (it was not used)
* the `access_mode` upload parameter, Cloudinary no longer supports it, the visibility is still set with `type` and `access_control`

### Fixed

* API usage no longer fails when Cloudinary does not return the rate limit reset header
* bundle configuration no longer defines default values on required nodes (invalid since Symfony 8)
* counting the resources in a folder searches by `asset_folder` in the dynamic folder mode, it always searched by `folder`, which only the fixed folder mode has

## 3.3.3

### Fixed

* the Cloudinary provider reads the alt text of a resource loaded from the API (eg. `loadFromRemote()`) from `alt` in the context, as it's written, it was always `null` (`alt_text` is still read for older resources)
* the Croatian label of the root folder is `(korijenska mapa)`, and a typo in the existing resource upload errors

## 3.3.2

Same code as 3.3.1, the tag was created on the wrong commit. The fixes are in 3.3.3.

## 3.3.1

### Fixed

* a resource which isn't stored locally yet, picked in several `RemoteMediaType` fields of one form, is loaded from the remote once and stored once, the save no longer fails with a duplicate entry on the `ngrm_remote_resource` remote ID
* the media modal of a CKEditor embed closes after a pick, and the modals of the next widget open in `<body>` instead of a stale target (the CKEditor plugin renders the widget again as a new instance with the same field id)
* the modals close on Escape, except in a folder select, where Escape closes the menu
* Enter in the media browser search no longer throws `TypeError: null is not a function`

## 3.3.0

### Added

* `deleteOwnLocations(form)` export of the CKEditor 5 plugin, which deletes all locations the editors in the form (or on the page) created or copied, also those still in the editor data, unless an editor outside the form references them, for integrations to call when the editor data is discarded (e.g. a cancelled edit), as those locations were never saved

## 3.2.0

### Added

* CKEditor 5 plugin `copyLocationsOnChange` option, for integrations whose stored editor data is shared by versions, translations or copies: stored locations are never changed nor deleted, the first change of an element creates a copy of its location with the change and switches the element to it (opening the editor without changes creates nothing)
* CKEditor 5 plugin `onError` option, called with a translated message and the error when loading, creating or updating a location fails (defaults to `console.error`), with the `ngrm.edit.vue.ckeditor.*` translations
* `waitForLocationRequests()` and `hasPendingLocationRequests()` exports of the CKEditor 5 plugin, to check for and wait for pending location requests before submitting editor data (an element whose location is still being created would be stored without it)
* `deleteUnusedLocations(form)` export of the CKEditor 5 plugin, which deletes the locations the editors in the form (or on the page) created or copied (and, without `copyLocationsOnChange`, the stored locations they loaded) which no editor on the page references anymore, for integrations which save the editor data otherwise than by submitting the form containing the editor
* `getUnusedStoredLocations(form)` export of the CKEditor 5 plugin, which returns, with `copyLocationsOnChange`, the IDs of the stored locations the editors in the form (or on the page) loaded which no editor on the page references anymore (replaced by copies or of removed elements), for integrations to send along with the saved data, so the server deletes those which no other stored data references

### Changed

* CKEditor 5 plugin deletes locations when the editor data is saved instead of when an element is removed or its resource replaced, so an element brought back through undo, paste or drag and drop keeps its location: on submit of the form containing the editor, the locations which no editor on the page references anymore are deleted (requests are sent with `keepalive`, so they complete after the page is left)
* CKEditor 5 plugin location requests of one element run one after another, so an update always targets the location created by the request before it

### Fixed

* CKEditor 5 plugin sends the configured `source` when updating a location, so the location keeps it after the first edit
* CKEditor 5 plugin keeps the stored CSS class and variation when the editor data is saved before the selected image is loaded or when loading it fails
* CKEditor 5 plugin no longer silently stores an element without a location when creating the location fails, the element goes back to the previously selected resource and `onError` is called
* CKEditor 5 plugin clears the location of an element when its resource is removed in the interface, instead of keeping the previous location

## 3.1.0

### Added

* alt text and caption overrides on `RemoteResourceLocation` (`alt_text_override` and `caption_override` columns), stored only on the location and never sent to the cloud, they take precedence over the values stored on the cloud
* the overrides are editable in the interface (form and CKEditor 5 plugin) next to the cloud values, and configurable for named locations (`alt_text` and `caption`), see [form documentation](FORM.md#alt-text-and-caption-overrides) and [named objects](NAMED_OBJECTS.md)
* `RemoteResourceLocation::getAltText()` and `RemoteResourceLocation::getCaption()` which return the override when it's set and the value from the cloud otherwise
* `ngrm_remote_resource_location_html_tag` TWIG function and `ProviderInterface::generateLocationHtmlTag()` which render the resource of a location with its overrides
* Doctrine migration `Version030100` which adds the two columns

### Deprecated

* not implementing `generateLocationHtmlTag()` in custom providers which don't extend `AbstractProvider` is deprecated, the method is declared with `@method` on `ProviderInterface` and will be added to the interface in 4.0, until then the TWIG runtime applies the overrides itself and calls `generateHtmlTag()` for such providers

## 3.0.3

### Added

* CKEditor 5 plugin `fieldId` option accepts a `(editor) => string` function
* CKEditor 5 plugin `format` option to replace how the remote media element is stored in editor data (default `htmlFormat` keeps the existing `div.ngremotemedia-cke5` markup)

### Fixed

* CKEditor 5 plugin is a regular function, so it loads without transpilation (CKEditor instantiates function plugins with `new`, which fails for arrow functions)
* CKEditor 5 plugin field ids are unique per inserted element (previously a count-based suffix could repeat after removing an element)
* CKEditor 5 plugin `config` option is deep merged over the defaults, so partial `paths`/`translations`/`inputFields` no longer drop the remaining keys
* CKEditor 5 plugin restores element alignment when loading stored data, and stores it as valid `text-align` CSS
* CKEditor 5 plugin no longer requests the selected image for elements stored without a location
* CKEditor 5 plugin ignores invalid stored alignment values (earlier versions stored `"undefined"`), so saving unchanged content no longer adds `text-align:undefined;`
* CKEditor 5 plugin keeps the default selected image when the selected image request fails, instead of storing the error response

## 3.0.2

### Added

* Doctrine migration `Version030002` which creates the `ngrm_remote_media_content_link` table of [netgen/remote-media-ibexa](https://github.com/netgen/remote-media-ibexa) and the `nglayouts_remote_media_item` table of [netgen/layouts-remote-media](https://github.com/netgen-layouts/layouts-remote-media), the tables are created even if those packages are not installed
* the migration widens the `value` column of an already existing `nglayouts_remote_media_item` table to `varchar(768)` with the case-sensitive `utf8mb4_bin` collation, existing tables and data are kept

### Changed

* `netgen/remote-media-ibexa` and `netgen/layouts-remote-media` do not ship their own migrations, all tables of the Netgen Remote Media packages are created by the migrations of this bundle with the single version table `ngrm_migration_versions`, so one command updates the database of every installed package and the tables are always created in the right order, see [installation instructions](INSTALL.md#database)

## 3.0.1

### Fixed

* `url` and `original_filename` of remote resources are widened to `TEXT` (non-ASCII filenames are percent-encoded and overflowed `varchar(255)`)
* `remote_id` is widened to `varchar(768)` and switched to the case-sensitive `utf8mb4_bin` collation (Cloudinary public ids are case-sensitive)

### Added

* index on `ngrm_remote_resource_location.source` (named location lookups were full table scans)
* all changes are applied by the Doctrine migration `Version030001`

## 3.0.0

### BC breaks

* the bundle is decoupled from eZ / Ibexa: the field type, legacy bridge, admin UI integration, XmlText / RichText converters and eZ commands are removed, use [netgen/remote-media-ibexa](https://github.com/netgen/remote-media-ibexa) for the Ibexa integration
* `netgen/open-graph-bundle` is no longer supported and the Open Graph handler is removed
* requires PHP 8.1+, Symfony 5.4 or 6.2+ (Symfony 7 is excluded by the Composer constraints), `doctrine/orm` 2.10+, `doctrine/doctrine-bundle` 2.4+ and `cloudinary/cloudinary_php` 2.9+ (Cloudinary SDK v1 is no longer supported)
* Composer package type is now `symfony-bundle` (was `ezplatform-bundle`) and all non-bundle code lives in the new `Netgen\RemoteMedia\` namespace (`lib/`)
* the `ngremotemedia_field_link` table and the `RemoteMediaFieldLink` entity are removed, resources are stored in the new `ngrm_remote_resource` and `ngrm_remote_resource_location` tables (Doctrine XML mappings) created by the shipped Doctrine migration `Version030000`, v2 data is not migrated automatically
* `Netgen\Bundle\RemoteMediaBundle\Core\FieldType\RemoteMedia\Value` is replaced by `Netgen\RemoteMedia\API\Values\RemoteResource` (identified by `remoteId`) and `RemoteResourceLocation` (crop settings, watermark text, source), `Variation` is replaced by `RemoteResourceVariation`
* `Provider\Cloudinary\Search\Query` and `Result` are replaced by `Netgen\RemoteMedia\API\Search\Query` and `Result` (`getResults()` is now `getResources()` and returns `RemoteResource` objects)
* `RemoteMediaProvider` is replaced by `Netgen\RemoteMedia\API\ProviderInterface` (service `netgen_remote_media.provider`), its methods take `RemoteResource` / `RemoteResourceLocation` objects
* `VariationResolver` is replaced by `Netgen\RemoteMedia\Core\Resolver\Variation`, `getVariationsForContentType()` is replaced by `getAvailableVariations(?string $group)`
* configuration is no longer siteaccess aware, `system.<siteaccess>.image_variations.<content type>` is now `image_variations.<variation group>` at the top level of `netgen_remote_media`
* `cloudinary.folder_mode` is a new option which defaults to `dynamic`, 2.x had no such option and worked as `fixed`, so set it to `fixed` if your Cloudinary account uses fixed folder mode
* the `netgen_remote_media.cloudinary.cache_ttl` parameter and the `ezpublish.cache_pool` service are replaced by the `cache.pool` (default `cache.app`, use a tag-aware pool) and `cache.ttl` (default `7200`) options
* Twig functions `netgen_remote_*` are replaced by `ngrm_*` functions (`ngrm_remote_resource`, `ngrm_remote_resource_variation`, `ngrm_remote_resource_html_tag`, `ngrm_video_thumbnail`, `ngrm_remote_resource_download_url`, ...) and the `scaling_format` filter is now `ngrm_scaling_format`
* console command `netgen:ngremotemedia:usage` is now `netgen:remote_media:usage`, the other `netgen:ngremotemedia:*` commands are removed
* eZ admin routes are removed, routing now imports `@NetgenRemoteMediaBundle/Resources/config/routing.yml` (ajax routes `netgen_remote_media_ajax_*` and the Cloudinary notify callback)
* `TransformationHandlersCompilerPass` is renamed to `TransformationHandlersPass` and most classes are now `final`, use decoration instead of extension
* frontend assets are rebuilt (run `assets:install` again) and the main CSS class `ngremotemedia-type` is renamed to `ngremotemedia-container`

### Added

* `cloudinary.folder_mode` option (`dynamic` / `fixed`) with support for both Cloudinary folder modes
* Doctrine migration `Version030000` which creates the `ngrm_remote_resource` and `ngrm_remote_resource_location` tables, with its own configuration `migrations/doctrine.yaml` and version table `ngrm_migration_versions`, see [installation instructions](INSTALL.md#database)
* `doctrine/doctrine-migrations-bundle` is now required
* `cloudinary.use_asset_folder_as_public_id_prefix` option which prefixes the public ID with the asset folder in `dynamic` folder mode, so the same file can be uploaded to different folders
* `cloudinary.append_extension`, `cloudinary.unique_filenames`, `cloudinary.cache_requests`, `cloudinary.log_requests` and `cloudinary.encryption_key` options
* `named_objects` configuration with `ngrm_named_remote_resource` and `ngrm_named_remote_resource_location` Twig functions
* `templates.view_resource` configuration
* `RemoteMediaType` and `RemoteMediaFolderType` Symfony form types (options like `variation_group`, `allowed_types`, `parent_folder`, `disable_upload`, `hide_filename` and `upload_context`)
* CKEditor 5 plugin for inserting remote media into rich text
* protected resources, with `ngrm_authenticate_remote_resource` and `ngrm_authenticate_remote_resource_location` Twig functions
* watermark text on resource locations, uploading from an external URL and moving resources between folders
* `netgen:remote_media:refresh` command for refreshing stored resources
* `NotificationReceivedEvent` dispatched on every Cloudinary webhook notification
* the Cloudinary notify callback handles resource move, display name change and asset folder move / rename notifications (move and display name only in `dynamic` folder mode)
* transformation handlers `flags`, `gravity`, `opacity` and `watermark_text`
* `audio` and `document` resource types
* `ngrm-change` browser event (`detail`: `inputFields`, `selectedImage`, `fieldId`, `changedField`) dispatched by the Vue app so custom listeners can react to a selection change, each field instance has its own modal portal
* Croatian translations

### Changed

* minimum version of `cloudinary/cloudinary_php` is now 2.9 (required for `asset_folder` and `use_asset_folder_as_public_id_prefix` upload parameters)
* resource name is resolved from the Cloudinary `display_name` (Cloudinary resolves public ID and display name from the original filename)
* password-protected PDFs are uploaded as `raw` resources
* upload error for an existing resource now names the folder when the conflict is limited to that folder
* the Vue app is reworked and the assets are rebuilt

### Fixed

* Doctrine XML mappings use the correct `http://` namespaces, so they pass Doctrine XML validation (`validate_xml_mapping`)
* `symfony/serializer` and `symfony/translation` are now required (the bundle depends on both but did not declare them)

## 1.1.11

### Fixed

* cache keys for resource listings and fetching of a single resource
  are now generated with having 'type' in mind (image/video)

## 1.1.10

### Fixed

* remove slashes from cache key generation (fixes folders listing issue)

## 1.1.9

### Added

* cache TTL is exposed through the parameter `netgen_remote_media.cloudinary.cache_ttl`

### Changed

* non-media files now get uploaded with original extension

## 1.1.8

### Added

* support caching in both 5.4 and 6 version of eZ (stash PSR-6 support change in 0.14)
* cache getting resource by id from Cloudinary
* invalidate cache of the resource when updating

## 1.1.7

### Fixed

* enable caching for listings

##  1.1.6

### Removed

* removed controls on the video by default, can be added manually by user

##  1.1.5

### Fixed

* Cloudinary provider now returns empty `Value` when empty resource id is provided

## 1.1.4

### Fixed

* undefined offset error when requesting non-existent resource id
* validation for required field

## 1.1.3

### Fixed

* ezjscpacker does not have an issue anymore with handlebars

## 1.1.2

### Fixed

* cropping is now always correctly saved when switching between formats

## 1.1.1

### Removed

* Netgen Admin UI menu plugin is now disabled as it is not used, and caused double legacy aside template to show up

## 1.1

### Added

* introduced cached gateway
* folder support (browsing/searching and uploading)
* tests
* opengraph handler for [NetgenOpenGraphBundle](https://github.com/netgen/NetgenOpenGraphBundle)
* persist connection between remote media and content for embedded media
* preview formats in the configuration are made configurable

### Fixed

* several bugfixes
* administration interface has been cleaned up and improved

### Changed

* browse and search is now separated for images/documents and videos/audio files
* improved cropping interface
* search by name prefix and search by tag have been separated

### Removed

* support for eZExceed

## 1.0.11-alpha

### Fixed

* fixed `load more` functionality when searching for remote image

## 1.0.10-alpha

### Added

* add `toString` and `fromString` methods to legacy datatype implementation

## 1.0.9-alpha

### Added

* option to use subdomains on Cloudinary

## 1.0.8-alpha

### Fixed

* fix listing of images when browsing in administration
* bugfix on videos in legacy
### Changed

* require latest 1.x version of Cloudinary API
* better configuration for embedded images

## 1.0.7-alpha

### Fixed

* field template configuration

## 1.0.6-alpha

### Changed

* wrap inline image together with caption for easier styling

## 1.0.5-alpha

### Added

* add caption to images embedded in ezxml text

## 1.0.4-alpha

### Fixed

* make sure configuration is merged correctly, and the values are not overwritten

## 1.0.3-alpha

### Added

* add migration command
* test for existence of array offset before testing it's value

## 1.0.2-alpha

### Fixed

* enable overwriting of the media on Cloudinary.

## 1.0.1-alpha

### Added

* CS fixer and travis configuration
* support for 'invalidate' option on media upload

### Fixed

* bugfix when no default configuration has been set

## 1.0-alpha

* Initial release
