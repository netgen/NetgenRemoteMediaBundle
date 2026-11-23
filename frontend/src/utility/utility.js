export const encodeQueryData = data => {
  const ret = [];
  for (let d in data)
    ret.push(encodeURIComponent(d) + '=' + encodeURIComponent(data[d]));
  return ret.join('&');
};

export const capitalizeFirstLetter = str => str[0].toUpperCase() + str.slice(1);

export const kebabToCamelCase = str => {
  const [first, ...rest] = str.split('-');
  return [first, ...rest.map(capitalizeFirstLetter)].join('');
};

export const format = (num, decimals) => {
  const multiplyer = Math.pow(10, decimals);
  return parseFloat(Math.round(num * multiplyer) / multiplyer).toFixed(
    decimals
  );
};

const sizeDimensionsMap = {
  B: 'KB',
  KB: 'MB',
  MB: 'GB',
  GB: 'TB'
};
export const formatByteSize = (size, dim = 'B') => {
  const nextDim = sizeDimensionsMap[dim];

  if (!nextDim || size < 1024) {
    return `${format(size, 2)} ${dim}`;
  }

  return formatByteSize(size / 1024, nextDim);
};

// The message of a 4xx response of the bundle's endpoints, null if it has none. The
// message of a server error is not meant for editors, the caller shows its own.
export const responseErrorDetail = async response => {
  if (response.status >= 500) {
    return null;
  }

  try {
    const data = await response.json();

    return data && typeof data === 'object' ? data.detail || data.message || null : null;
  } catch (error) {
    return null;
  }
};
