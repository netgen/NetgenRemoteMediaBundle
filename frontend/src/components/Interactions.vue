<template>
  <div>
    <preview
      ref="preview"
      :config="config"
      :field-id="fieldId"
      :selected-image="localSelectedImage"
      :is-croppable="hasCroppableVariations"
      @preview-change="dispatchVanillaChangeEvent"
      @remove-resource="handleRemoveResource"
      @reorder-resources="handleReorderResources"
      @update-resource="handleUpdateResource"
      @update-image="handleUpdateImage"
      @move-resource="handleMoveResource"
      @crop-resource="handleCropClicked"
    >
    </preview>

    <div
      v-if="limitNotice"
      class="limit-indicator limit-reached"
      role="alert"
    >
      <i class="fa fa-info-circle"></i>
      <span>{{ limitNotice }}</span>
    </div>

    <div
      :id="'ngremotemedia-buttons-' + fieldId"
      :data-id="fieldId"
      class="ngremotemedia-buttons"
    >
      <input
        :value="getBrowseButtonLabel()"
        class="ngremotemedia-remote-file btn"
        type="button"
        @click="handleBrowseMediaClicked"
      />
    </div>

    <multi-upload-inline
      v-if="!config.disableUpload"
      :config="config"
      :visibilities="visibilities"
      :upload-limit="uploadLimit"
      :current-count="currentFileCount"
      :existing-ids="fieldResourceIds"
      :field-id="fieldId"
      :facets-ready="facetsLoaded"
      @all-uploaded="handleMultiResourcesUploaded"
      @queue-change="queuedUploadCount = $event"
      @facets-needed="ensureFacets"
    >
    </multi-upload-inline>

    <portal :to="`ngrm-body-modal-${fieldId}`">
      <crop-modal
        v-if="cropModalOpen"
        :available-variations="config.availableVariations"
        :selected-image="cropTargetImage"
        :translations="config.translations"
        @change="handleVariationCropChange"
        @close="handleCropModalClose"
      >
      </crop-modal>

      <media-modal
        v-if="mediaModalOpen"
        :config="config"
        :paths="config.paths"
        :selected-media-id="localSelectedImage.id"
        :tags="tags"
        :types="types"
        :visibilities="visibilities"
        :facets-loading="facetsLoading"
        :multi-select="!isSingleMode"
        :selection-limit="uploadLimit"
        :current-count="currentFileCount + queuedUploadCount"
        :existing-ids="existingResourceIds"
        @close="handleMediaModalClose"
        @media-selected="handleMediaSelected"
        @media-multi-selected="handleMediaMultiSelected"
      >
      </media-modal>
    </portal>
    <portal-target
      ref="modalPortal"
      :class="`ngrm-model-portal-${fieldId}`"
      :name="`ngrm-body-modal-${fieldId}`"
    >
    </portal-target>
  </div>
</template>

<script>
import Preview from "./Preview";
import MediaModal from "./MediaModal";
import CropModal from "./CropModal";
import MultiUploadInline from "./MultiUploadInline";
import { registerWidget, unregisterWidget } from "../utility/widgets";

// The alt text, caption and tags of a resource are stored in the cloud, once for
// all its locations. Fields on the page showing the same resource tell each other
// about a change with this event on the document, so they show and post the same.
const CLOUD_VALUES_EVENT = "ngrm-cloud-values-sync";
const CLOUD_VALUE_FIELDS = ["alternateText", "caption", "tags"];
const CLOUD_VALUES_CHANGE_DELAY_MS = 500;
const FACETS_TIMEOUT_MS = 15000;

let resourceUidCounter = 0;
const nextResourceUid = () => `ngrm-r-${Date.now().toString(36)}-${++resourceUidCounter}`;
const createEmptyImageState = (source = null) => ({
  id: "",
  locationId: "",
  name: "",
  type: "image",
  format: "",
  url: "",
  previewUrl: "",
  browseUrl: "",
  alternateText: "",
  caption: "",
  watermarkText: "",
  altTextOverride: "",
  captionOverride: "",
  tags: [],
  size: 0,
  variations: {},
  height: 0,
  width: 0,
  selectedVariation: null,
  cssClass: "",
  source,
  uploadedResources: [],
});

export default {
  name: "Interactions",
  props: ["fieldId", "config", "selectedImage"],
  components: {
    preview: Preview,
    "media-modal": MediaModal,
    "crop-modal": CropModal,
    "multi-upload-inline": MultiUploadInline,
  },
  computed: {
    uploadLimit() {
      return Number(this.config.uploadLimit || 0);
    },
    // With a limit of 1 a new pick or upload replaces the current item.
    isSingleMode() {
      return this.uploadLimit === 1;
    },
    resources() {
      return this.localSelectedImage.uploadedResources || [];
    },
    currentFileCount() {
      return this.resources.length;
    },
    fieldResourceIds() {
      return this.resources.map((resource) => resource.id).filter(Boolean);
    },
    // Marked as "Added" in the picker; with a limit of 1 picking replaces, so nothing is marked.
    existingResourceIds() {
      return this.isSingleMode ? [] : this.fieldResourceIds;
    },
    hasCroppableVariations() {
      return Object.keys(this.config.availableVariations).length > 0;
    },
    cropTargetImage() {
      return this.resources[this.cropTargetIndex] || this.localSelectedImage;
    },
  },
  data() {
    return {
      localSelectedImage: this.normalizeSelectedImage(this.selectedImage),
      mediaModalOpen: false,
      cropModalOpen: false,
      types: [],
      tags: [],
      visibilities: [],
      facetsLoading: false,
      facetsRequested: false,
      // Set by the first answer of the facets, also a failed one. Uploads wait for it only.
      facetsLoaded: false,
      cropTargetIndex: 0,
      limitNotice: null,
      limitNoticeTimer: null,
      // Files waiting in the upload panel; the picker counts them towards the limit.
      queuedUploadCount: 0,
    };
  },
  methods: {
    getBrowseButtonLabel() {
      if (this.currentFileCount === 0) {
        return this.config.translations.interactions_select_media || "Select media";
      }

      return this.config.translations.interactions_manage_media || "Manage media";
    },

    handleRemoveResource(index) {
      const resources = [...this.resources];
      resources.splice(index, 1);
      this.setResources(resources);
      this.dispatchVanillaChangeEvent();
    },

    handleReorderResources(newList) {
      const ordered = Array.isArray(newList) ? newList : this.resources;
      this.setResources(ordered);
      this.dispatchVanillaChangeEvent();
    },

    handleUpdateResource({ index, field, value }) {
      if (index < 0 || index >= this.resources.length) return;
      // A value edited here is this field's own again, also in an embed.
      const resources = this.resources.map((resource, i) =>
        i === index ? { ...resource, [field]: value, takenOver: resource.takenOver.filter((name) => name !== field) } : resource
      );
      this.setResources(resources);
      this.announceCloudValue(resources[index], field, value);
    },

    announceCloudValue(resource, field, value) {
      if (!resource.id || !CLOUD_VALUE_FIELDS.includes(field)) {
        return;
      }

      // A CKEditor embed stores its changes right away, so its value is already stored.
      const stored = this.config.mode === "embed";

      document.dispatchEvent(
        new CustomEvent(CLOUD_VALUES_EVENT, {
          detail: { source: this, remoteId: resource.id, field, value, stored },
        })
      );
    },

    // Takes over a value edited in another field. The values loaded by this field
    // (`loaded`) stay as they are, so the server sees the new value as a change here too.
    // A value an embed already stored becomes the loaded value instead, so changing it
    // back in the form field is still a change.
    // A CKEditor embed stores its changes right away, so it only shows a value taken
    // over: the value is stored by the field it was edited in. The field is marked in
    // `takenOver`, and the embed keeps the stored value when it saves something else.
    handleCloudValueAnnounced(event) {
      const { source, remoteId, field, value, stored } = event.detail;
      if (source === this || !this.resources.some((resource) => resource.id === remoteId)) {
        return;
      }

      const isEmbed = this.config.mode === "embed";
      this.setResources(
        this.resources.map((resource) => {
          if (resource.id !== remoteId) {
            return resource;
          }

          const takenOver = isEmbed ? [...new Set([...resource.takenOver, field])] : resource.takenOver;
          const loadedKey = field === "alternateText" ? "altText" : field;
          const loaded =
            stored && !isEmbed ? { ...resource.loaded, [loadedKey]: Array.isArray(value) ? [...value] : value } : resource.loaded;

          return { ...resource, [field]: Array.isArray(value) ? [...value] : value, takenOver, loaded };
        })
      );

      if (isEmbed) {
        return;
      }

      // Hosts which listen to the change event get one, when the typing has stopped.
      // The changed field is named as the preview names it for its own inputs.
      const index = this.resources.findIndex((resource) => resource.id === remoteId);
      const fieldKey = { alternateText: "altText", caption: "caption", tags: "tags][" }[field];
      const changedField = `${this.config.inputFields._collection || this.fieldId}[${index}][${fieldKey}]`;

      clearTimeout(this.cloudValuesChangeTimer);
      this.cloudValuesChangedField = changedField;
      this.cloudValuesChangeTimer = setTimeout(() => {
        this.cloudValuesChangeTimer = null;
        this.dispatchVanillaChangeEvent(changedField);
      }, CLOUD_VALUES_CHANGE_DELAY_MS);
    },

    // Embed-level settings (CSS class, variation) live on the image, not on a resource.
    handleUpdateImage({ field, value }) {
      this.localSelectedImage = {
        ...this.localSelectedImage,
        [field]: value,
      };
    },

    handleMoveResource({ from, to }) {
      const resources = [...this.resources];
      if (from < 0 || from >= resources.length || to < 0 || to >= resources.length) {
        return;
      }

      const [movedItem] = resources.splice(from, 1);
      resources.splice(to, 0, movedItem);
      this.setResources(resources);
      this.dispatchVanillaChangeEvent();
    },

    handleMediaMultiSelected(items) {
      this.appendResources(items.map((item) => this.normalizeResource(item)));
      this.mediaModalOpen = false;
      this.resetDomAfterModal();
      this.dispatchVanillaChangeEvent();
    },

    normalizeSelectedImageForCollectionMode() {
      if (this.resources.length > 0) {
        this.setResources(this.resources.map((item) => this.normalizeResource(item)));
        return;
      }

      this.localSelectedImage = this.normalizeSelectedImage(this.localSelectedImage);
    },

    getEmptyImageState() {
      return createEmptyImageState(this.config.locationSource || null);
    },

    // Skips resources already in the gallery (they share alt text, caption and tags stored in the cloud)
    // and stops at the upload limit instead of letting the save fail server-side.
    appendResources(newResources) {
      const knownIds = new Set(this.resources.map((resource) => resource.id));
      const uniqueResources = newResources.filter((resource) => {
        if (knownIds.has(resource.id)) {
          return false;
        }
        knownIds.add(resource.id);
        return true;
      });

      const freeSlots = this.uploadLimit > 1 ? Math.max(this.uploadLimit - this.currentFileCount, 0) : uniqueResources.length;
      if (uniqueResources.length > freeSlots) {
        const template = this.config.translations.limit_reached || 'File limit reached (%limit% maximum)';
        this.showLimitNotice(template.replace('%limit%', this.uploadLimit));
      }

      this.setResources([...this.resources, ...uniqueResources.slice(0, freeSlots)]);
    },

    normalizeResource(item) {
      const alternateText = item.altText || item.alt_text || item.alternateText || item.alternate_text || "";
      const caption = item.caption || "";
      const tags = item.tags || [];

      return {
        uid: item.uid || nextResourceUid(),
        id: item.remoteId || item.remote_id || item.id || "",
        locationId: item.locationId || item.location_id || "",
        name: item.filename || item.name || "",
        type: item.type || "image",
        format: item.format || "",
        url: item.url || "",
        previewUrl: item.previewUrl || item.preview_url || "",
        browseUrl: item.browseUrl || item.browse_url || item.previewUrl || item.preview_url || item.url || "",
        alternateText,
        caption,
        watermarkText: item.watermarkText || "",
        altTextOverride: item.altTextOverride || "",
        captionOverride: item.captionOverride || "",
        tags,
        // The cloud values as loaded, kept through later edits. The server writes
        // only the values which differ from them, see RemoteMediaTransformer.
        loaded: item.loaded || { altText: alternateText, caption, tags: [...tags] },
        // The cloud values only shown here, taken over from another field, see handleCloudValueAnnounced().
        takenOver: item.takenOver || [],
        size: item.size || 0,
        variations: item.variations || {},
        height: item.height || 0,
        width: item.width || 0,
        source: item.source || this.config.locationSource || "",
      };
    },

    normalizeSelectedImage(image) {
      const selectedImage = image || this.getEmptyImageState();
      const uploadedResources = Array.isArray(selectedImage.uploadedResources)
        ? selectedImage.uploadedResources
        : [];

      if (uploadedResources.length > 0) {
        const resources = uploadedResources.map((item) => this.normalizeResource(item));
        const firstResource = resources[0];

        return {
          ...this.getEmptyImageState(),
          ...selectedImage,
          ...firstResource,
          selectedVariation: selectedImage.selectedVariation || null,
          cssClass: selectedImage.cssClass || "",
          uploadedResources: resources,
        };
      }

      if (selectedImage.id) {
        const resource = this.normalizeResource(selectedImage);

        return {
          ...this.getEmptyImageState(),
          ...selectedImage,
          ...resource,
          selectedVariation: selectedImage.selectedVariation || null,
          cssClass: selectedImage.cssClass || "",
          uploadedResources: [resource],
        };
      }

      return {
        ...this.getEmptyImageState(),
        ...selectedImage,
        uploadedResources: [],
      };
    },

    setResources(resources) {
      if (resources.length === 0) {
        this.localSelectedImage = {
          ...this.getEmptyImageState(),
          // With a limit of 1 the watermark text outlives the item: the next one
          // picked or uploaded takes it over, also after the item was removed.
          watermarkText: this.isSingleMode ? this.localSelectedImage.watermarkText || "" : "",
        };
        return;
      }

      const normalizedResources = resources.map((item) => this.normalizeResource(item));
      const firstResource = normalizedResources[0];

      this.localSelectedImage = {
        ...this.localSelectedImage,
        ...firstResource,
        selectedVariation: this.localSelectedImage.selectedVariation || null,
        cssClass: this.localSelectedImage.cssClass || "",
        uploadedResources: normalizedResources,
      };
    },

    dispatchVanillaChangeEvent(inputField = "modal") {
      this.$nextTick(function() {
        this.dispatchChangeEventNow(inputField);
      });
    },
    dispatchChangeEventNow(inputField) {
      this.$el.dispatchEvent(
        new CustomEvent("ngrm-change", {
          detail: {
            inputFields: this.config.inputFields,
            selectedImage: this.localSelectedImage,
            fieldId: this.fieldId,
            changedField: inputField,
            config: this.config,
          },
          bubbles: true,
        })
      );
    },
    // Sends the change events which wait for the typing to stop at once, the state
    // they carry is already up to date. Returns whether there was one.
    flushPendingChanges() {
      const fields = this.$refs.preview ? this.$refs.preview.takePendingChanges() : [];

      if (this.cloudValuesChangeTimer) {
        clearTimeout(this.cloudValuesChangeTimer);
        this.cloudValuesChangeTimer = null;
        fields.push(this.cloudValuesChangedField);
      }

      fields.forEach((field) => this.dispatchChangeEventNow(field));

      return fields.length > 0;
    },
    prepareDomForModal() {
      const query = document.querySelector(".ez-page-builder-wrapper");
      if (query) {
        query.style.transform = "none";
      }
    },
    resetDomAfterModal() {
      const query = document.querySelector(".ez-page-builder-wrapper");
      if (query) {
        query.removeAttribute("style");
      }
    },
    handleMediaModalClose() {
      this.mediaModalOpen = false;
      this.resetDomAfterModal();
      this.dispatchVanillaChangeEvent();
    },
    handleCropModalClose() {
      this.cropModalOpen = false;
      this.resetDomAfterModal();
      this.dispatchVanillaChangeEvent();
    },
    handleMediaSelected(item) {
      // Enforce upload limit (uploadLimit === 0 means unlimited; uploadLimit === 1 replaces).
      if (this.uploadLimit > 1 && this.currentFileCount >= this.uploadLimit) {
        const template = this.config.translations.limit_reached || 'File limit reached (%limit% maximum)';
        this.showLimitNotice(template.replace('%limit%', this.uploadLimit));
        this.mediaModalOpen = false;
        this.resetDomAfterModal();
        return;
      }

      const newResource = this.normalizeResource(item);
      if (this.isSingleMode && !newResource.watermarkText) {
        newResource.watermarkText = this.localSelectedImage.watermarkText || "";
      }
      const allResources =
        this.isSingleMode ? [newResource] : [...this.resources, newResource];

      this.setResources(allResources);

      this.mediaModalOpen = false;
      this.resetDomAfterModal();
      this.dispatchVanillaChangeEvent();
    },
    showLimitNotice(message) {
      this.limitNotice = message;
      if (this.limitNoticeTimer) clearTimeout(this.limitNoticeTimer);
      this.limitNoticeTimer = setTimeout(() => { this.limitNotice = null; }, 5000);
    },
    handleVariationCropChange(newValues) {
      const resources = [...this.resources];
      const target = resources[this.cropTargetIndex] || this.localSelectedImage;
      const updatedTarget = {
        ...target,
        variations: {
          ...(target.variations || {}),
          ...newValues,
        },
      };

      if (resources[this.cropTargetIndex]) {
        resources.splice(this.cropTargetIndex, 1, updatedTarget);
        this.setResources(resources);
      } else {
        this.localSelectedImage = updatedTarget;
      }

      this.dispatchVanillaChangeEvent();
    },
    handleCropClicked(index = 0) {
      this.cropTargetIndex = index;
      this.cropModalOpen = true;
      this.prepareDomForModal();
    },
    // The facets are loaded when they are first needed, not for every field on the page:
    // when the media browser opens (every time, as its lists can change) and when the
    // first file is added to the upload panel (once, for the visibilities).
    ensureFacets() {
      if (!this.facetsRequested) {
        this.fetchFacets();
      }
    },
    async fetchFacets() {
      this.facetsRequested = true;
      this.facetsLoading = true;

      // An endpoint which doesn't answer is given up on, the lists then come from
      // the configuration of the field, as when the request fails.
      const abortController = new AbortController();
      const abortTimer = setTimeout(() => abortController.abort(), FACETS_TIMEOUT_MS);

      try {
        const response = await fetch(this.config.paths.load_facets, { signal: abortController.signal });
        const data = await response.json();

        this.types = [];
        this.tags = [];
        this.visibilities = [];

        data.types.forEach((type) => {
          if (this.config.allowedTypes.indexOf(type.id) !== -1 || this.config.allowedTypes.length === 0) {
            this.types.push(type);
          }
        });

        data.tags.forEach((tag) => {
          if (this.config.allowedTags.indexOf(tag.id) !== -1 || this.config.allowedTags.length === 0) {
            this.tags.push(tag);
          }
        });

        data.visibilities.forEach((visibility) => {
          if (this.config.allowedVisibilities.indexOf(visibility.id) !== -1 || this.config.allowedVisibilities.length === 0) {
            this.visibilities.push(visibility);
          }
        });
      } catch (error) {
        this.types = this.config.allowedTypes.map((id) => ({ id, name: id }));
        this.tags = this.config.allowedTags.map((id) => ({ id, name: id }));
        this.visibilities = this.config.allowedVisibilities.map((id) => ({ id, name: id }));
      } finally {
        clearTimeout(abortTimer);
        this.facetsLoading = false;
        this.facetsLoaded = true;
      }
    },
    async handleBrowseMediaClicked() {
      this.mediaModalOpen = true;
      this.prepareDomForModal();
      this.fetchFacets();
    },
    handleMultiResourcesUploaded(resources) {
      if (resources.length > 0) {
        const uploadedResources = resources.map((item) => this.normalizeResource(item));
        if (this.isSingleMode) {
          // Replaces the current item and keeps its watermark text, like picking does.
          const newResource = uploadedResources[0];
          if (!newResource.watermarkText) {
            newResource.watermarkText = this.localSelectedImage.watermarkText || "";
          }
          this.setResources([newResource]);
        } else {
          this.appendResources(uploadedResources);
        }
      }

      this.dispatchVanillaChangeEvent();
    },
  },
  watch: {
    selectedImage: function() {
      this.localSelectedImage = this.normalizeSelectedImage(this.selectedImage);
      this.$emit("selectedImageChanged", this.localSelectedImage);
    },
  },
  mounted() {
    this.normalizeSelectedImageForCollectionMode();
    registerWidget(this);

    this.cloudValuesListener = (event) => this.handleCloudValueAnnounced(event);
    document.addEventListener(CLOUD_VALUES_EVENT, this.cloudValuesListener);

    // The modals are shown in a target moved to <body>, out of containers which would
    // clip them. It is this instance's own target: the CKEditor plugin renders a widget
    // again as a new instance with the same field id, and destroys the old one. The
    // target is taken back then, otherwise a modal open at that moment stays on the
    // page with nothing left to close it.
    this.modalPortalEl = this.$refs.modalPortal.$el;
    document.body.prepend(this.modalPortalEl);
  },
  beforeDestroy() {
    unregisterWidget(this);
    if (this.modalPortalEl.parentNode) {
      this.modalPortalEl.parentNode.removeChild(this.modalPortalEl);
    }
    if (this.limitNoticeTimer) clearTimeout(this.limitNoticeTimer);
    clearTimeout(this.cloudValuesChangeTimer);
    document.removeEventListener(CLOUD_VALUES_EVENT, this.cloudValuesListener);
  },
};
</script>
