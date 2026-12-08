// The upload panels alive on the page. Hosts which save without submitting a
// form ask them whether files are still waiting, see main.js.
//
// The list is kept on window: a page can load this script more than once (eg.
// from two asset paths), and each copy would only know the panels it mounted.
const REGISTRY_KEY = '__ngrmUploadPanels';

const getPanels = () => {
  if (!(window[REGISTRY_KEY] instanceof Set)) {
    window[REGISTRY_KEY] = new Set();
  }

  return window[REGISTRY_KEY];
};

export const registerUploadPanel = panel => getPanels().add(panel);

export const unregisterUploadPanel = panel => getPanels().delete(panel);

// Makes every panel inside the root with unfinished files show why the save is
// blocked. Returns whether there was one.
export const blockSubmitIfUploadsPending = root => {
  const container = root instanceof Node ? root : document;
  let blocked = false;

  getPanels().forEach(panel => {
    if (panel.$el && container.contains(panel.$el) && panel.blockHostSubmit()) {
      blocked = true;
    }
  });

  return blocked;
};
