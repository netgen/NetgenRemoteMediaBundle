<template>
  <div>
    <input
      v-if="isCollectionMode"
      type="hidden"
      :name="config.inputFields.collectionPayload"
      :value="collectionPayloadJson"
    />

    <div
      v-if="resources.length > 0"
      class="ngremotemedia-multi-gallery"
      :class="{ 'is-compact': isCompact }"
    >
      <!-- Small tiles make a long gallery easier to reorder -->
      <div v-if="resources.length > 1" class="gallery-toolbar">
        <button
          type="button"
          class="btn btn-default btn-sm gallery-view-toggle"
          :aria-pressed="compactView ? 'true' : 'false'"
          @click="compactView = !compactView"
        >
          <i class="fa fa-bars" aria-hidden="true"></i>
          {{ compactView ? detailedViewLabel : compactViewLabel }}
        </button>
      </div>

      <!-- Dragging is done by the library itself (force-fallback), not by the drag and
           drop of the browser, so the page scrolls while an item is dragged to its edge -->
      <draggable
        :value="resources"
        @input="handleDraggableInput"
        @start="setDragging(true)"
        @end="setDragging(false)"
        handle=".drag-handle"
        :animation="200"
        :disabled="resources.length <= 1"
        :force-fallback="true"
        :scroll="true"
        :scroll-sensitivity="120"
        :scroll-speed="25"
        :bubble-scroll="true"
        class="gallery-draggable-container"
      >
      <div
        v-for="(resource, index) in resources"
        :key="resource.uid || resource.id || index"
        class="ngremotemedia-image"
      >
      <!-- Drag handle and position indicator - only show when multiple items -->
      <div class="image-header" v-if="resources.length > 1">
        <span class="drag-handle" aria-hidden="true" :title="dragLabel">
          <i class="fa fa-bars"></i>
        </span>
        <span class="position-indicator">{{ index + 1 }}</span>
        <!-- Reorder buttons for keyboard and screen reader users -->
        <div class="reorder-buttons">
          <button
            type="button"
            class="btn btn-sm btn-default reorder-btn"
            :disabled="index === 0"
            @click="$emit('move-resource', { from: index, to: index - 1 })"
            :title="movePreviousLabel"
            :aria-label="movePreviousLabel"
          >
            <i class="fa fa-arrow-left" aria-hidden="true"></i>
          </button>
          <button
            type="button"
            class="btn btn-sm btn-default reorder-btn"
            :disabled="index === resources.length - 1"
            @click="$emit('move-resource', { from: index, to: index + 1 })"
            :title="moveNextLabel"
            :aria-label="moveNextLabel"
          >
            <i class="fa fa-arrow-right" aria-hidden="true"></i>
          </button>
        </div>
      </div>

      <div class="image-wrap">
        <img
          v-if="resource.type === 'image' && !isBrokenImage(resource)"
          :src="getResourceImageUrl(resource)"
          :alt="resource.altTextOverride || resource.alternateText || ''"
          @error="handleResourceImageError($event, resource)"
        />
        <video
          v-else-if="resource.type === 'video'"
          :src="resource.previewUrl"
          controls
        ></video>
        <span v-else class="file-placeholder">
          <span class="icon-doc">
            <i :class="fileIconClass(resource.format)"></i>
          </span>
        </span>
      </div>

      <div class="image-meta">
        <!-- CKEditor embeds read these named fields; form fields post only collectionPayload -->
        <template v-if="!isCollectionMode">
          <input
            type="hidden"
            :name="getInputName('locationId', index)"
            :value="resource.locationId || ''"
          />
          <input
            type="hidden"
            :name="getInputName('type', index)"
            :value="resource.type"
          />
          <input
            type="hidden"
            :name="getInputName('remoteId', index)"
            :value="resource.id"
          />
          <input
            type="hidden"
            :name="getInputName('cropSettings', index)"
            :value="JSON.stringify(resource.variations || {})"
          />
          <input
            type="hidden"
            :name="getInputName('source', index)"
            :value="resource.source || config.locationSource || ''"
          />
        </template>

        <h3 class="title">{{ resource.name }}</h3>
        <p>
          {{ config.translations.preview_size }}:
          {{ formatSize(resource.size) }}
        </p>
        <p>{{ resource.type }} / {{ resource.format }}</p>

        <div class="image-meta-data">
          <!-- Alt text and caption stored in the cloud, shared by every location of the resource -->
          <div class="ngremotemedia-alttext">
            <label class="help-block description" :for="getInputId('altText', index)">
              {{ config.translations.preview_alternate_text }}
              <i v-if="config.translations.preview_alternate_text_info" class="fa fa-info-circle" data-toggle="tooltip" data-placement="right" :title="config.translations.preview_alternate_text_info"></i>
            </label>
            <input
              type="text"
              :id="getInputId('altText', index)"
              :name="getInputName('altText', index)"
              :value="resource.alternateText"
              @input="updateResource(index, 'alternateText', $event.target.value); scheduleChangeEvent(getFieldName('altText', index))"
              @keyup="scheduleChangeEvent(getFieldName('altText', index))"
              class="media-alttext data"
            />
          </div>

          <div class="ngremotemedia-caption">
            <label class="help-block description" :for="getInputId('caption', index)">
              {{ config.translations.preview_caption }}
              <i v-if="config.translations.preview_caption_info" class="fa fa-info-circle" data-toggle="tooltip" data-placement="right" :title="config.translations.preview_caption_info"></i>
            </label>
            <input
              type="text"
              :id="getInputId('caption', index)"
              :name="getInputName('caption', index)"
              :value="resource.caption"
              @input="updateResource(index, 'caption', $event.target.value); scheduleChangeEvent(getFieldName('caption', index))"
              @keyup="scheduleChangeEvent(getFieldName('caption', index))"
              class="media-caption data"
            />
          </div>

          <!-- Overrides of this location, on top of the values in the cloud -->
          <div class="ngremotemedia-alttext-override">
            <label class="help-block description" :for="getInputId('altTextOverride', index)">
              {{ config.translations.preview_alternate_text_override }}
              <i v-if="config.translations.preview_alternate_text_override_info" class="fa fa-info-circle" data-toggle="tooltip" data-placement="right" :title="config.translations.preview_alternate_text_override_info"></i>
            </label>
            <input
              type="text"
              :id="getInputId('altTextOverride', index)"
              :name="getInputName('altTextOverride', index)"
              :value="resource.altTextOverride"
              @input="updateResource(index, 'altTextOverride', $event.target.value); scheduleChangeEvent(getFieldName('altTextOverride', index))"
              @keyup="scheduleChangeEvent(getFieldName('altTextOverride', index))"
              :placeholder="resource.alternateText"
              class="media-alttext-override data"
            />
          </div>

          <div class="ngremotemedia-caption-override">
            <label class="help-block description" :for="getInputId('captionOverride', index)">
              {{ config.translations.preview_caption_override }}
              <i v-if="config.translations.preview_caption_override_info" class="fa fa-info-circle" data-toggle="tooltip" data-placement="right" :title="config.translations.preview_caption_override_info"></i>
            </label>
            <input
              type="text"
              :id="getInputId('captionOverride', index)"
              :name="getInputName('captionOverride', index)"
              :value="resource.captionOverride"
              @input="updateResource(index, 'captionOverride', $event.target.value); scheduleChangeEvent(getFieldName('captionOverride', index))"
              @keyup="scheduleChangeEvent(getFieldName('captionOverride', index))"
              :placeholder="resource.caption"
              class="media-caption-override data"
            />
          </div>

          <!-- Tags -->
          <div class="ngremotemedia-tags">
            <label class="help-block description" :for="getInputId('tags', index)">
              {{ config.translations.preview_tags }}
              <i v-if="config.translations.preview_tags_info" class="fa fa-info-circle" data-toggle="tooltip" data-placement="right" :title="config.translations.preview_tags_info"></i>
            </label>
            <v-select
              :input-id="getInputId('tags', index)"
              :options="config.allowedTags.length > 0 ? config.allowedTags : allTags"
              :taggable="config.allowedTags.length === 0"
              :multiple="true"
              :value="resource.tags"
              @input="handleMultiTagsInput(index, $event)"
            ></v-select>
            <select
              multiple
              hidden
              :name="getTagsInputName(index)"
              class="ngremotemedia-newtags"
            >
              <option
                v-for="tag in resource.tags"
                :key="tag"
                :value="tag"
                selected
                >{{ tag }}</option
              >
            </select>
          </div>

          <!-- Watermark Text -->
          <div class="ngremotemedia-watermark-text">
            <label class="help-block description" :for="getInputId('watermarkText', index)">
              {{ config.translations.preview_watermark_text }}
              <i v-if="config.translations.preview_watermark_text_info" class="fa fa-info-circle" data-toggle="tooltip" data-placement="right" :title="config.translations.preview_watermark_text_info"></i>
            </label>
            <input
              type="text"
              :id="getInputId('watermarkText', index)"
              :name="getInputName('watermarkText', index)"
              :value="resource.watermarkText"
              @input="updateResource(index, 'watermarkText', $event.target.value); scheduleChangeEvent(getFieldName('watermarkText', index))"
              @keyup="scheduleChangeEvent(getFieldName('watermarkText', index))"
              class="media-watermarktext data"
            />
          </div>

          <!-- Embed-only settings, stored on the embed by the CKEditor plugin -->
          <div v-if="isEmbed" class="ngremotemedia-css-class">
            <label class="help-block description" :for="getInputId('cssClass', index)">
              {{ config.translations.preview_css_class }}
              <i v-if="config.translations.preview_css_class_info" class="fa fa-info-circle" data-toggle="tooltip" data-placement="right" :title="config.translations.preview_css_class_info"></i>
            </label>
            <input
              type="text"
              :id="getInputId('cssClass', index)"
              :name="config.inputFields.cssClass"
              :value="selectedImage.cssClass"
              @input="updateImage('cssClass', $event.target.value); scheduleChangeEvent(config.inputFields.cssClass)"
              @keyup="scheduleChangeEvent(config.inputFields.cssClass)"
              class="media-css-class data"
            />
          </div>

          <div v-if="isEmbed && hasVariations" class="ngremotemedia-selected-variation">
            <input
              type="hidden"
              :name="config.inputFields.selectedVariation"
              :value="selectedImage.selectedVariation ? selectedImage.selectedVariation.value : ''"
            />
            <label class="help-block description" :for="getInputId('selectedVariation', index)">
              {{ config.translations.preview_selected_variation }}
              <i v-if="config.translations.preview_selected_variation_info" class="fa fa-info-circle" data-toggle="tooltip" data-placement="right" :title="config.translations.preview_selected_variation_info"></i>
            </label>
            <v-select
              :input-id="getInputId('selectedVariation', index)"
              :options="variationOptions"
              :value="selectedImage.selectedVariation"
              @input="handleVariationInput"
            />
          </div>
        </div>

        <div class="image-actions">
          <button
            v-if="isCroppableResource(resource)"
            type="button"
            class="btn btn-default btn-sm crop-file-btn"
            @click="$emit('crop-resource', index)"
          >
            <i class="fa fa-crop" aria-hidden="true"></i>
            {{ config.translations.interactions_scale }}
          </button>
          <button
            type="button"
            class="btn btn-danger btn-sm remove-file-btn"
            @click="$emit('remove-resource', index)"
          >
            <i class="fa fa-trash" aria-hidden="true"></i>
            {{ removeLabel }}
          </button>
        </div>
      </div>
      </div>
      </draggable>
    </div>

    <div v-else>
      <i>{{ config.translations.interactions_no_media_selected }}</i>
    </div>
  </div>
</template>

<script>
import { formatByteSize } from "../utility/utility";
import { fileIconClass } from "../utility/fileIcons";
import brokenImages from "../utility/brokenImages";
import vSelect from "vue-select";
import draggable from "vuedraggable";

const CHANGE_EVENT_DELAY_MS = 500;

export default {
  name: "Preview",
  mixins: [brokenImages],
  created() {
    // Not reactive: only kept to enable the inputs again when the widget is destroyed.
    this.serverRenderedPayloadInputs = [];
    // Not reactive: the timers of the change events waiting for the typing to stop, by field.
    this.pendingChangeTimers = {};
  },
  props: {
    config: Object,
    fieldId: String,
    selectedImage: Object,
    isCroppable: {
      type: Boolean,
      default: false,
    },
  },
  data() {
    return {
      allTags: [],
      compactView: false,
    };
  },
  components: {
    "v-select": vSelect,
    draggable,
  },
  computed: {
    resources() {
      return this.selectedImage.uploadedResources || [];
    },
    isEmbed() {
      return this.config.mode === "embed";
    },
    // Form fields always submit the whole value as collectionPayload, whatever the upload limit.
    // A CKEditor embed has no form: the plugin reads the single named fields instead.
    isCollectionMode() {
      return !this.isEmbed;
    },
    hasVariations() {
      return (this.config.allVariations || []).length > 0;
    },
    variationOptions() {
      return (this.config.allVariations || []).map((variationKey) => ({ label: variationKey, value: variationKey }));
    },
    dragLabel() {
      return this.config.translations.reorder_drag || "Drag to reorder";
    },
    movePreviousLabel() {
      return this.config.translations.reorder_move_previous || "Move to previous position";
    },
    moveNextLabel() {
      return this.config.translations.reorder_move_next || "Move to next position";
    },
    removeLabel() {
      return this.config.translations.multi_gallery_remove || "Remove";
    },
    compactViewLabel() {
      return this.config.translations.multi_gallery_compact_view || "Compact view";
    },
    detailedViewLabel() {
      return this.config.translations.multi_gallery_detailed_view || "Detailed view";
    },
    // A single item has nothing to reorder, it is always shown with its fields.
    isCompact() {
      return this.compactView && this.resources.length > 1;
    },
    collectionFieldName() {
      return this.config.inputFields._collection || this.fieldId;
    },
    collectionPayloadJson() {
      return JSON.stringify(
        this.resources.map((resource) => ({
          locationId: resource.locationId || "",
          remoteId: resource.id || "",
          type: resource.type || "",
          // Values in the cloud: a change updates the resource there, for every location.
          altText: resource.alternateText || "",
          caption: resource.caption || "",
          altTextOverride: resource.altTextOverride || "",
          captionOverride: resource.captionOverride || "",
          watermarkText: resource.watermarkText || "",
          tags: resource.tags || [],
          loaded: resource.loaded,
          cropSettings: JSON.stringify(resource.variations || {}),
          source: resource.source || this.config.locationSource || "",
        }))
      );
    },
  },
  methods: {
    // Without the drag and drop of the browser, moving the mouse with the button
    // down would select the text of the page.
    setDragging(dragging) {
      document.documentElement.classList.toggle("ngrm-dragging", dragging);
    },
    handleDraggableInput(newList) {
      this.$emit('reorder-resources', newList);
    },
    // State only; the debounced handlers send the change event, so CKEditor
    // does not re-render the widget while the user is still typing.
    updateResource(index, field, value) {
      this.$emit('update-resource', { index, field, value });
    },
    updateImage(field, value) {
      this.$emit('update-image', { field, value });
    },
    formatSize(bytes) {
      return formatByteSize(bytes);
    },
    // The preview variation is small and works for protected resources;
    // the original is only a fallback.
    getResourceImageUrl(resource) {
      return resource.previewUrl || resource.url;
    },
    handleResourceImageError(event, resource) {
      if (!resource.url || !resource.previewUrl || resource.url === resource.previewUrl || event.target.dataset.originalFallback === "1") {
        // Neither the preview nor the original can be shown, eg. a format the
        // browser doesn't know. The file icon takes the place of the broken image.
        this.markBrokenImageUrl(this.getResourceImageUrl(resource));
        return;
      }

      event.target.dataset.originalFallback = "1";
      event.target.src = resource.url;
    },
    isBrokenImage(resource) {
      return this.isBrokenImageUrl(this.getResourceImageUrl(resource));
    },
    fileIconClass,
    getInputId(fieldKey, index) {
      return `ngrm-${this.fieldId}-${index}-${fieldKey}`;
    },
    // Label used in change events; stable in both modes.
    getFieldName(fieldKey, index) {
      if (this.isCollectionMode) {
        return `${this.collectionFieldName}[${index}][${fieldKey}]`;
      }

      return this.config.inputFields[fieldKey] || fieldKey;
    },
    getTagsFieldName(index) {
      if (this.isCollectionMode) {
        return `${this.collectionFieldName}[${index}][tags][]`;
      }

      return this.config.inputFields.tags;
    },
    // Form input name; null in collection mode so only collectionPayload is submitted.
    getInputName(fieldKey, index) {
      if (this.isCollectionMode) {
        return null;
      }

      return this.getFieldName(fieldKey, index);
    },
    getTagsInputName(index) {
      if (this.isCollectionMode) {
        return null;
      }

      return this.getTagsFieldName(index);
    },
    isCroppableResource(resource) {
      return this.isCroppable && resource.type === "image";
    },
    handleMultiTagsInput(index, value) {
      this.allTags = [...new Set([...this.allTags, ...value])];
      this.updateResource(index, 'tags', value);
      this.dispatchChangeEvent(this.getTagsFieldName(index));
    },
    handleVariationInput(value) {
      this.updateImage('selectedVariation', value);
      this.dispatchChangeEvent(this.config.inputFields.selectedVariation);
    },
    dispatchChangeEvent(inputField) {
      this.$emit("preview-change", inputField);
    },
    // The text inputs send their change event once the typing has stopped for a
    // while, so CKEditor does not render the widget again while the user types.
    scheduleChangeEvent(inputField) {
      clearTimeout(this.pendingChangeTimers[inputField]);
      this.pendingChangeTimers[inputField] = setTimeout(() => {
        delete this.pendingChangeTimers[inputField];
        this.dispatchChangeEvent(inputField);
      }, CHANGE_EVENT_DELAY_MS);
    },
    // Cancels the change events which wait for the typing to stop and returns their
    // fields, the caller sends them at once (see `window.ngrmFlushPendingChanges`).
    takePendingChanges() {
      const fields = Object.keys(this.pendingChangeTimers);
      fields.forEach((field) => clearTimeout(this.pendingChangeTimers[field]));
      this.pendingChangeTimers = {};

      return fields;
    },
    // The form theme renders the payload input as well, so the field keeps its value
    // when the widget doesn't load. Once the widget is there, its own input is the one
    // to submit: the one rendered on the server is disabled, and the field is posted once.
    disableServerRenderedPayload() {
      const name = this.config.inputFields.collectionPayload;
      if (!this.isCollectionMode || !name || this._isDestroyed) {
        return;
      }

      const scope = this.$el.closest('form') || document;

      scope.querySelectorAll('input[type="hidden"]').forEach((input) => {
        if (input.name === name && !input.disabled && !input.closest('.ngremotemedia-container')) {
          input.disabled = true;
          this.serverRenderedPayloadInputs.push(input);
        }
      });
    },
    collectTags() {
      return [
        ...new Set(
          this.resources.reduce(
            (tags, resource) => tags.concat(resource.tags || []),
            []
          )
        ),
      ];
    },
  },
  mounted() {
    this.allTags = this.collectTags();
    // The input names are known once the configuration of the widget is read.
    this.$nextTick(() => this.disableServerRenderedPayload());
  },
  beforeDestroy() {
    this.setDragging(false);
    this.serverRenderedPayloadInputs.forEach((input) => {
      input.disabled = false;
    });
  },
  watch: {
    selectedImage: function() {
      this.allTags = this.collectTags();
    },
  },
};
</script>

<!-- Add "scoped" attribute to limit CSS to this component only -->
<style scoped lang="scss">
@import "../scss/variables";

// Multi-gallery layout for multiple uploaded images
.ngremotemedia-multi-gallery {
  margin-bottom: 20px;
  max-width: 100%;
  overflow: hidden;

  *,
  *:before,
  *:after {
    box-sizing: border-box;
  }

  .gallery-draggable-container {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(420px, 480px));
    gap: 24px;
    align-items: start;
    justify-content: start;
  }

  .gallery-toolbar {
    display: flex;
    justify-content: flex-end;
    margin-bottom: 12px;

    .gallery-view-toggle {
      padding: 6px 12px;
      border: 1px solid #ddd;
      border-radius: 4px;
      background-color: #fff;
      font-size: 13px;
      cursor: pointer;

      &[aria-pressed="true"] {
        border-color: #4a90e2;
        color: #4a90e2;
      }

      i {
        margin-right: 5px;
      }
    }
  }

  // Compact view: only what is needed to tell the items apart and to reorder them.
  &.is-compact {
    .gallery-draggable-container {
      grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
      gap: 12px;
    }

    .ngremotemedia-image {
      padding: 8px;

      .image-header {
        margin-bottom: 8px;
        padding-bottom: 8px;
      }

      .image-wrap {
        height: 110px;
        margin-bottom: 8px;
        padding: 6px;

        .file-placeholder {
          height: 98px;
        }
      }

      .image-meta {
        .title {
          margin-bottom: 0;
          font-size: 13px;
          overflow: hidden;
          text-overflow: ellipsis;
          white-space: nowrap;
        }

        p,
        .image-meta-data,
        .image-actions {
          display: none;
        }
      }
    }
  }

  .ngremotemedia-image {
    display: block;
    min-width: 0;
    width: 100%;
    max-width: 100%;
    border: 1px solid #ddd;
    border-radius: 4px;
    padding: 15px;
    background-color: #fff;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
    transition: box-shadow 0.2s, transform 0.2s;

    &.sortable-ghost {
      opacity: 0.5;
      background-color: #f0f8ff;
    }

    &.sortable-drag {
      box-shadow: 0 8px 16px rgba(0, 0, 0, 0.2);
      transform: rotate(2deg);
    }

    .image-header {
      display: flex;
      align-items: center;
      margin-bottom: 10px;
      padding-bottom: 10px;
      border-bottom: 1px solid #eee;
      min-width: 0;

      .drag-handle {
        flex: 0 0 auto;
        cursor: grab;
        padding: 8px;
        color: #999;
        font-size: 16px;
        border-radius: 4px;
        transition: color 0.2s, background-color 0.2s;

        &:hover {
          color: #333;
          background-color: #f5f5f5;
        }

        &:active {
          cursor: grabbing;
        }
      }

      .position-indicator {
        flex: 0 0 auto;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 28px;
        height: 28px;
        background-color: #4a90e2;
        color: white;
        border-radius: 50%;
        font-size: 12px;
        font-weight: 600;
        margin-left: 8px;
      }

      .reorder-buttons {
        margin-left: auto;
        display: flex;
        gap: 4px;
        flex: 0 0 auto;

        .reorder-btn {
          width: 32px;
          height: 32px;
          padding: 0;
          display: flex;
          align-items: center;
          justify-content: center;
          border: 1px solid #ddd;
          background-color: #fff;
          border-radius: 4px;
          cursor: pointer;
          transition: all 0.2s;

          &:hover:not(:disabled) {
            background-color: #f5f5f5;
            border-color: #4a90e2;
            color: #4a90e2;
          }

          &:disabled {
            opacity: 0.3;
            cursor: not-allowed;
          }

          i {
            font-size: 12px;
          }
        }
      }
    }

    .image-wrap {
      display: flex;
      margin-bottom: 15px;
      width: 100%;
      max-width: 100%;
      float: none;
      overflow: hidden;
      border-radius: 4px;
      height: 360px;
      padding: 24px;
      background-color: #f5f5f5;
      align-items: center;
      justify-content: center;

      img,
      video {
        width: 100%;
        height: 100%;
        display: block;
        object-fit: contain;
        border-radius: 4px;
      }

      .file-placeholder {
        position: relative;
        width: 100%;
        height: 220px;
        display: block;
        background-color: #f5f5f5;
        border-radius: 4px;

        .icon-doc {
          position: absolute;
          top: 50%;
          left: 50%;
          transform: translate(-50%, -50%);
          color: #999;
          font-size: 40px;
        }

        &:before {
          position: absolute;
          content: "";
        }

        &:before {
          background-color: rgba(0, 0, 0, 0.1);
          top: 0;
          bottom: 0;
          left: 0;
          right: 0;
          border-radius: 4px;
        }
      }
    }

    .image-meta {
      display: block;
      min-width: 0;
      width: 100%;
      max-width: 100%;
      float: none;

      .title {
        font-size: 16px;
        font-weight: 600;
        margin-bottom: 8px;
        color: #333;
        overflow-wrap: anywhere;
      }

      p {
        font-size: 13px;
        color: #666;
        margin-bottom: 4px;
      }

      .image-meta-data {
        display: block;
        margin-top: 15px;

        > div {
          display: block;
          min-width: 0;
          width: 100%;
          max-width: 100%;
          margin-bottom: 15px;

          .help-block.description {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #555;
            margin-bottom: 5px;
          }

          input[type="text"] {
            width: 100%;
            min-width: 0;
            padding: 8px;
            border: 1px solid #ddd;
            border-radius: 3px;
            font-size: 13px;

            &:focus {
              outline: none;
              border-color: #4a90e2;
              box-shadow: 0 0 0 2px rgba(74, 144, 226, 0.1);
            }
          }
        }

        .ngremotemedia-tags {
          .v-select {
            width: 100%;
            min-width: 0;
          }
        }

        > div:last-child {
          margin-bottom: 0;
        }
      }
    }

    .image-actions {
      display: block;
      width: 100%;
      max-width: 100%;
      float: none;
      margin-top: 15px;
      padding-top: 15px;
      border-top: 1px solid #ddd;

      .crop-file-btn,
      .remove-file-btn {
        width: 100%;
        padding: 8px;
        border: none;
        border-radius: 4px;
        cursor: pointer;
        font-size: 13px;
        margin-bottom: 8px;
      }

      .crop-file-btn {
        background-color: #f5f5f5;
        color: #333;

        &:hover {
          background-color: #e8e8e8;
        }
      }

      .remove-file-btn {
        background-color: #dc3545;
        color: white;
        margin-bottom: 0;

        &:hover {
          background-color: #c82333;
        }

        i {
          margin-right: 5px;
        }
      }
    }
  }

  @media (max-width: 520px) {
    .gallery-draggable-container {
      grid-template-columns: 1fr;
    }

    .ngremotemedia-image {
      padding: 12px;
    }
  }
}

// Single image layout (existing)
.ngremotemedia-image {
  .image-wrap {
    .file-placeholder {
      position: relative;
      max-width: 500px;
      height: 280px;
      display: block;
      margin-bottom: 4px;

      .icon-doc {
        position: absolute;
        top: 50%;
        left: 50%;
        transform: translate(-50%, -50%);
        color: $white;
        font-size: 40px;
      }

      &:before {
        position: absolute;
        content: "";
      }

      &:before {
        background-color: rgba(0, 0, 0, 0.7);
        top: 0;
        bottom: 0;
        left: 0;
        right: 0;
      }
    }
  }
}
</style>
