import Vue from 'vue';
import PortalVue from 'portal-vue';
import vueDebounce from 'vue-debounce'
import './scss/ngremotemedia.scss';
import 'cropperjs/dist/cropper.css';
import Interactions from './components/Interactions';
import { initDirective } from './utility/directives';
import './utility/polyfills';
import SelectFolderInteraction from "./components/SelectFolderInteraction.vue";
import { blockSubmitIfUploadsPending } from './utility/uploadPanels';
import { flushPendingChanges } from './utility/widgets';

Vue.config.productionTip = false;
Vue.use(PortalVue);
Vue.use(vueDebounce);

// For hosts which save without a form submit (eg. through AJAX): the submit
// event the upload panels block never happens there. Called before saving, it
// returns true when an upload panel inside the root (the document by default)
// has unfinished files, and the save must not go on. The panels show their
// message and dispatch "ngrm-submit-blocked", as for a blocked form submit.
window.ngrmBlockSubmitIfUploadsPending = (root) => blockSubmitIfUploadsPending(root);

// The text inputs of a widget (alt text, caption, overrides, watermark text, CSS
// class) send "ngrm-change" only once the typing has stopped for 500 ms. Hosts
// which read the value from that event call this before they read it, eg. on
// save: every widget inside the root (the document by default) sends its waiting
// events at once, synchronously. Returns whether there was one.
window.ngrmFlushPendingChanges = (root) => flushPendingChanges(root);

// The CKEditor plugin renders a widget again on every change, which throws away
// the DOM of the previous instance. That instance is destroyed, otherwise its
// document listeners keep the whole component tree alive.
const destroyDetachedInstance = (key) => {
    const instance = window[key];
    if (instance && instance.$el && !document.documentElement.contains(instance.$el)) {
        instance.$destroy();
    }
};

const initInteractionsVue = (el) => {
    destroyDetachedInstance(`ngrm_interactions_vue_${el.dataset.id}`);

    window[`ngrm_interactions_vue_${el.dataset.id}`] = new Vue({
        el,
        directives: {
          init: initDirective
        },
        data: {
            config: {
                mode: 'field', // field | embed
                paths: {
                    browse_resources: '/resource/browse',
                    upload_resources: '/resource/upload',
                    load_facets: '/facets/load',
                    load_folders: '/folder/load',
                    create_folder: '/folder/create',
                },
                translations: {},
                inputFields: {
                    '_collection': 'remoteMedia',
                    'locationId': 'locationId',
                    'remoteId': 'remoteId',
                    'type': 'type',
                    'altText': 'altText',
                    'caption': 'caption',
                    'altTextOverride': 'altTextOverride',
                    'captionOverride': 'captionOverride',
                    'tags': 'tags[]',
                    'cropSettings': 'cropSettings',
                    'source': 'source',
                    'collectionPayload': 'collectionPayload',
                    'watermarkText': 'watermarkText',
                    'cssClass': 'cssClass',
                    'selectedVariation': 'selectedVariation',
                },
                availableVariations: [],
                allowedVisibilities: [],
                allowedTypes: [],
                allowedTags: [],
                parentFolder: null,
                folder: null,
                uploadContext: {},
                disableUpload: false,
                hideFilename: false,
                uploadLimit: 1,
                locationSource: null,
            },
            selectedImage: {
                id: '',
                locationId: '',
                name: '',
                type: 'image',
                format: '',
                url: '',
                browseUrl: '',
                browse_url: '',
                previewUrl: '',
                alternateText: '',
                caption: '',
                watermarkText: '',
                altTextOverride: '',
                captionOverride: '',
                tags: [],
                size: '',
                variations: {},
                height: 0,
                width: 0,
                selectedVariation: null,
                cssClass: '',        
                uploadedResources: [],
            },
        },
        components: {
            'interactions': Interactions
        }
    });
};

const initSelectFolderVue = (el) => {
    destroyDetachedInstance(`ngrm_select_folder_vue_${el.dataset.id}`);

    window[`ngrm_select_folder_vue_${el.dataset.id}`] = new Vue({
        el,
        directives: {
            init: initDirective
        },
        data: {
            config: {
                paths: {
                    load_folders: '/folder/load',
                    create_folder: '/folder/create',
                },
                translations: {},
                inputFields: {
                    'folder': 'folder',
                },
            },
            selectedFolder: null
        },
        components: {
            'select-folder-interaction': SelectFolderInteraction
        }
    });
};

const observerCallback = () => {
    const interactionsContainers = document.getElementsByClassName('ngremotemedia-container');

    for(let i=0; i < interactionsContainers.length; i++) {
        const container = interactionsContainers[i];

        if (container.querySelector('interactions') === null) {
            continue;
        }

        initInteractionsVue(container);
    }

    const selectFolderContainers = document.getElementsByClassName('ngremotemedia-select-folder-container');

    for(let i=0; i < selectFolderContainers.length; i++) {
        const container = selectFolderContainers[i];

        if (container.querySelector('select-folder-interaction') === null) {
            continue;
        }

        initSelectFolderVue(container);
    }
};

const targetNode = document.body ? document.body : document;
const config = { attributes: true, childList: true, subtree: true };
const observer = new MutationObserver(observerCallback);

if (
  document.readyState === 'complete' ||
  (document.readyState !== 'loading' && !document.documentElement.doScroll)
) {
  observer.observe(targetNode, config);
  observerCallback();
} else {
  observer.observe(targetNode, config);
  document.addEventListener('DOMContentLoaded', observerCallback, { once: true });
}
