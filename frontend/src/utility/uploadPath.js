// The folder and the file name of an upload can have this many characters
// together, the remote ID built out of them has to fit its database column.
// The same limit as Upload::MAX_PATH_LENGTH of the upload endpoint.
export const MAX_UPLOAD_PATH_LENGTH = 220;

// Counted in characters, as the server does, not in UTF-16 code units.
export const uploadPathLength = (folder, filename) =>
  Array.from((folder ? `${folder}/` : '') + filename).length;
