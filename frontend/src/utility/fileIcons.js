const ARCHIVE = 'fa fa-file-archive-o';
const POWERPOINT = 'fa fa-file-powerpoint-o';
const WORD = 'fa fa-file-word-o';
const EXCEL = 'fa fa-file-excel-o';
const AUDIO = 'fa fa-file-audio-o';

const FORMAT_ICONS = {
  pdf: 'fa fa-file-pdf-o',
  zip: ARCHIVE,
  rar: ARCHIVE,
  ppt: POWERPOINT,
  pptx: POWERPOINT,
  doc: WORD,
  docx: WORD,
  xls: EXCEL,
  xlsx: EXCEL,
  aac: AUDIO,
  aiff: AUDIO,
  amr: AUDIO,
  flac: AUDIO,
  m4a: AUDIO,
  mp3: AUDIO,
  ogg: AUDIO,
  opus: AUDIO,
  wav: AUDIO,
  txt: 'fa fa-lg fa-file-text',
};

// Icon classes of a file shown without a thumbnail, by its format (the extension, without the dot).
export const fileIconClass = format =>
  FORMAT_ICONS[String(format || '').toLowerCase()] || 'fa fa-file';

export const fileExtension = filename => {
  const name = String(filename || '');
  const dot = name.lastIndexOf('.');

  return dot > 0 ? name.slice(dot + 1) : '';
};
