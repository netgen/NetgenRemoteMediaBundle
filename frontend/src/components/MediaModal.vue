<template>
  <modal v-bind:title="this.config.translations.browse_title" @close="$emit('close')">
    <media-facets :config="config" :tags="tags" :types="types" :visibilities="visibilities" :facets="facets" :facets-loading="facetsLoading" @change="handleFacetsChange" />
    <media-gallery
        :translations="config.translations"
        :media="media"
        :canLoadMore="canLoadMore"
        :selectedMediaId="selectedMediaId"
        :loading="loading"
        :error="loadError"
        :multi-select="multiSelect"
        :selection-limit="selectionLimit"
        :current-count="currentCount"
        :existing-ids="existingIds"
        @loadMore="handleLoadMore"
        @media-selected="item => $emit('media-selected', item)"
        @media-multi-selected="items => $emit('media-multi-selected', items)"
    />
    <i v-if="loading" class="ng-icon ng-spinner" />
  </modal>
</template>

<script>
import MediaFacets from "./MediaFacets";
import MediaGallery from "./MediaGallery";
import debounce from "debounce";
import Modal from "./Modal";
import { FOLDER_ROOT } from "../constants/facets";

const NUMBER_OF_ITEMS = 25;

export default {
  name: "MediaModal",
  props: {
    config: Object,
    tags: Array,
    types: Array,
    visibilities: Array,
    facetsLoading: Boolean,
    selectedMediaId: String,
    paths: Object,
    multiSelect: {
      type: Boolean,
      default: false
    },
    selectionLimit: {
      type: Number,
      default: 0
    },
    currentCount: {
      type: Number,
      default: 0
    },
    existingIds: {
      type: Array,
      default: () => []
    }
  },
  components: {
    "media-facets": MediaFacets,
    "media-gallery": MediaGallery,
    modal: Modal
  },
  data() {
    let folder = null;

    if (this.config.parentFolder) {
      folder = this.config.parentFolder.id;
    }

    if (this.config.folder) {
      folder = this.config.folder.id;
    }

    return {
      media: [],
      canLoadMore: false,
      nextCursor: null,
      loading: true,
      loadError: null,
      facets: {
        folder: folder,
        type: "",
        query: "",
        tag: "",
        visibility: ""
      }
    };
  },
  methods: {
    debouncedLoad: debounce(function(options) {
      this.load(options);
    }, 500),
    async load({ patch } = { patch: false }) {
      this.loading = true;
      this.abortController && this.abortController.abort();
      this.abortController = new AbortController();

      let query = {
        limit: NUMBER_OF_ITEMS,
        offset: patch ? this.media.length : 0,
      };

      if (this.facets.query) {
        query['query'] = this.facets.query;
      }

      if (this.config.allowedTypes.length > 0) {
        query['type'] = this.config.allowedTypes;
      }

      if (this.facets.type) {
        query['type'] = this.facets.type;
      }

      if (this.facets.folder) {
        query['folder'] = this.facets.folder === FOLDER_ROOT
          ? ''
          : this.facets.folder;
      }

      if (this.config.allowedTags.length > 0) {
        query['tag'] = this.config.allowedTags;
      }

      if (this.facets.tag) {
        query['tag'] = this.facets.tag;
      }

      if (this.config.allowedVisibilities.length > 0) {
        query['visibility'] = this.config.allowedVisibilities;
      }

      if (this.facets.visibility) {
        query['visibility'] = this.facets.visibility;
      }

      if (patch && this.nextCursor) {
        query['next_cursor'] = this.nextCursor;
      }

      let queryString = '';
      for (const [key, value] of Object.entries(query)) {
        if (queryString !== '') {
          queryString += '&';
        }

        if (value.constructor === Array) {
          queryString += (key + '[]=');
          queryString += value.join('&' + key + '[]=');
        } else {
          queryString += (key + '=' + value);
        }
      }

      const url = `${this.paths.browse_resources}?${encodeURI(queryString)}`;

      try {
        const response = await fetch(url, {
          signal: this.abortController.signal
        });
        if (!response.ok) {
          throw new Error(`Loading the media failed with status ${response.status}`);
        }

        // Fails for a body which is not JSON, eg. the HTML of an error page.
        const media = await response.json();
        if (!media || !Array.isArray(media.hits)) {
          throw new Error('Unexpected list of media');
        }

        this.media = patch ? this.media.concat(media.hits) : media.hits;
        this.canLoadMore = media.load_more;
        this.nextCursor = media.next_cursor;
        this.loadError = null;
        this.loading = false;
      } catch (err) {
        // The request was aborted by a newer one, which is still loading.
        if (err.name === 'AbortError' || err.code === 20) {
          return;
        }

        // What is already listed stays when loading more of it fails.
        if (!patch) {
          this.media = [];
          this.canLoadMore = false;
        }
        this.loadError = this.config.translations.browse_error || 'Loading the media failed. Try again.';
        this.loading = false;
      }
    },
    handleLoadMore() {
      this.debouncedLoad({ patch: true });
    },
    handleFacetsChange(change) {
      this.facets = {
        ...this.facets,
        ...change
      };

      this.debouncedLoad();
    }
  },
  mounted() {
    this.load();
  }
};
</script>

<!-- Add "scoped" attribute to limit CSS to this component only -->
<style scoped lang="scss">
.ng-spinner {
  position: fixed;
  top: 50%;
  left: 50%;
  transform: translate(-50%, -50%);

  &:before {
    display: inline-block;
    animation: spinning 1500ms linear infinite;
  }
}
</style>
