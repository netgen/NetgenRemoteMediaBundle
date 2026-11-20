const RETRY_DELAY_MS = 5000;

// Remembers the images which failed to load, by URL, so a component can show
// something else in their place. A failure can be a passing one (eg. the
// network), so every URL gets one more try before it stays marked. A resource
// whose URL changes is not marked anymore.
export default {
  data() {
    return {
      brokenImageUrls: [],
    };
  },
  created() {
    // Not reactive: only bookkeeping of the retries.
    this.retriedImageUrls = [];
    this.brokenImageTimers = [];
  },
  methods: {
    isBrokenImageUrl(url) {
      return this.brokenImageUrls.includes(url);
    },
    markBrokenImageUrl(url) {
      if (!this.brokenImageUrls.includes(url)) {
        this.brokenImageUrls.push(url);
      }

      if (this.retriedImageUrls.includes(url)) {
        return;
      }

      this.retriedImageUrls.push(url);
      this.brokenImageTimers.push(
        setTimeout(() => {
          this.brokenImageUrls = this.brokenImageUrls.filter(brokenUrl => brokenUrl !== url);
        }, RETRY_DELAY_MS)
      );
    },
  },
  beforeDestroy() {
    this.brokenImageTimers.forEach(timer => clearTimeout(timer));
  },
};
