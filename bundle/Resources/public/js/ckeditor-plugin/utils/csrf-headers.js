import { pluginKey } from '../constants';

// The header with the CSRF token from the configuration of the plugin (`config.csrfToken`,
// as returned by the /configuration endpoint). Without a token there is no header.
const csrfHeaders = (editor) => {
  const config = editor.config.get(pluginKey).config || {};

  return config.csrfToken ? { 'X-CSRF-Token': config.csrfToken } : {};
};

export default csrfHeaders;
