// The widgets alive on the page. Hosts which read the value of a field from the
// "ngrm-change" event ask them to send the events still waiting, see main.js.
//
// The list is kept on window for the same reason as the one of the upload panels
// (uploadPanels.js): a page can load this script more than once.
const REGISTRY_KEY = '__ngrmWidgets';

const getWidgets = () => {
  if (!(window[REGISTRY_KEY] instanceof Set)) {
    window[REGISTRY_KEY] = new Set();
  }

  return window[REGISTRY_KEY];
};

export const registerWidget = widget => getWidgets().add(widget);

export const unregisterWidget = widget => getWidgets().delete(widget);

// Makes every widget inside the root send its waiting change events now. Returns
// whether there was one.
export const flushPendingChanges = root => {
  const container = root instanceof Node ? root : document;
  let flushed = false;

  getWidgets().forEach(widget => {
    if (widget.$el && container.contains(widget.$el) && widget.flushPendingChanges()) {
      flushed = true;
    }
  });

  return flushed;
};
