// The header with the CSRF token for the endpoints which change something. The
// token is in the configuration only with "netgen_remote_media.csrf_protection"
// enabled, otherwise there is no header.
export const csrfHeaders = config => (config && config.csrfToken ? { 'X-CSRF-Token': config.csrfToken } : {});
