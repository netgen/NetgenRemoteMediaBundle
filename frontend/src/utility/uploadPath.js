// The folder and the file name of an upload can have this many characters
// together: they become the public ID on Cloudinary, which is limited to 255
// characters, and the name can still get a suffix there.
// The same limit as Upload::MAX_PATH_LENGTH of the upload endpoint.
export const MAX_UPLOAD_PATH_LENGTH = 240;

// Counted in characters, as the server does, not in UTF-16 code units.
export const uploadPathLength = (folder, filename) =>
  Array.from((folder ? `${folder}/` : '') + filename).length;
