// The folder and the file name of an upload can have this many characters
// together: they become the public ID on Cloudinary, which is limited to 255
// characters, and the name can still get a suffix there.
// The same limit as Upload::MAX_PATH_LENGTH of the upload endpoint.
export const MAX_UPLOAD_PATH_LENGTH = 240;

// Counted in characters, as the server does, not in UTF-16 code units. The folder
// counts only where it is part of the public ID (`folderScopedUploads` of the
// widget configuration): not in the dynamic folder mode of Cloudinary, unless
// the asset folder is used as the prefix of the public ID.
export const uploadPathLength = (folder, filename, folderInPublicId = true) =>
  Array.from((folder && folderInPublicId ? `${folder}/` : '') + filename).length;
