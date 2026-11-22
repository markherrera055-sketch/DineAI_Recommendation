import api from './api';

/** The file name from a Content-Disposition header, or the fallback. */
function filenameFrom(header, fallback) {
  const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(header ?? '');
  return match ? decodeURIComponent(match[1]) : fallback;
}

/**
 * Downloads a report from the Laravel API (e.g. a CSV export) with the signed-in session,
 * using the same query parameters as the list on screen. Empty parameters are dropped.
 */
export async function downloadReport(path, params = {}, fallbackName = 'dineai-report.csv') {
  const query = Object.fromEntries(Object.entries(params).filter(([, value]) => value !== '' && value != null));
  const response = await api.get(path, { params: query, responseType: 'blob', timeout: 60000 });
  const url = URL.createObjectURL(response.data);
  const link = document.createElement('a');

  link.href = url;
  link.download = filenameFrom(response.headers['content-disposition'], fallbackName);
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/**
 * A failed blob request carries its JSON error as a Blob; turn it back into JSON so
 * describeApiError() can show the server's message.
 */
export async function readBlobError(error) {
  const data = error?.response?.data;
  if (data instanceof Blob && data.type.includes('json')) {
    try {
      error.response.data = JSON.parse(await data.text());
    } catch {
      // Leave the original error as it is.
    }
  }
  return error;
}
