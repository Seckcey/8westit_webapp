/* Local logo preview only. The existing multipart form remains the only upload path. */
(function () {
  'use strict';
  const reset = document.querySelector('[data-brand-reset]');
  if (reset) reset.addEventListener('submit', function (event) {
    if (!window.confirm(reset.getAttribute('data-confirm'))) event.preventDefault();
  });
  const input = document.getElementById('company-logo');
  const error = document.getElementById('logo-preview-error');
  const status = document.getElementById('brand-preview-status');
  const images = Array.from(document.querySelectorAll('[data-brand-preview]'));
  if (!input || !error || !status || !images.length) return;
  const saved = images.map(function (image) { return image.getAttribute('src'); });
  const savedStatus = status.textContent;
  let revision = 0;
  let reader = null;

  function restore() {
    images.forEach(function (image, i) { image.src = saved[i]; });
    status.textContent = savedStatus;
    if (reader && reader.readyState === 1) reader.abort();
    reader = null;
  }
  function showError(message, blockSave = true) {
    restore();
    error.textContent = message;
    error.hidden = false;
    input.setCustomValidity(blockSave ? message : '');
  }
  // Match the supported raster formats by their bytes, not an upload name or browser MIME label.
  function supportedHeader(bytes) {
    const starts = function (offset, values) { return values.every(function (v, i) { return bytes[offset + i] === v; }); };
    if (starts(0, [137, 80, 78, 71, 13, 10, 26, 10])) return 'image/png';
    if (starts(0, [255, 216, 255])) return 'image/jpeg';
    if (starts(0, [82, 73, 70, 70]) && starts(8, [87, 69, 66, 80])) return 'image/webp';
    return null;
  }
  input.addEventListener('change', async function () {
    const current = ++revision;
    restore();
    error.hidden = true;
    error.textContent = '';
    input.setCustomValidity('');
    const file = input.files[0];
    if (!file) return;
    if (!file.size || file.size > 2097152) {
      showError('Choose a PNG, JPEG or WebP image no larger than 2 MB.');
      return;
    }
    try {
      const bytes = new Uint8Array(await file.slice(0, 12).arrayBuffer());
      if (current !== revision) return;
      const mime = supportedHeader(bytes);
      if (!mime) {
        showError('Choose a PNG, JPEG or WebP image. Your saved logo is still shown.');
        return;
      }
      // Milepost already permits data: images. No blob URL or content-policy change is needed.
      const localReader = new FileReader();
      reader = localReader;
      const data = await new Promise(function (resolve, reject) {
        localReader.onload = function () { resolve(localReader.result); };
        localReader.onerror = reject;
        localReader.onabort = reject;
        localReader.readAsDataURL(file);
      });
      if (current !== revision) return;
      reader = null;
      const url = 'data:' + mime + ';base64,' + data.slice(data.indexOf(',') + 1);
      const image = new Image();
      try {
        await new Promise(function (resolve, reject) {
          image.onload = resolve;
          image.onerror = reject;
          image.src = url;
        });
      } catch (failure) {
        if (current === revision) showError('Your browser could not preview this image. You can still choose Save company logo to have it checked. Your saved logo is shown.', false);
        return;
      }
      if (current !== revision) return;
      if (image.naturalWidth < 64 || image.naturalHeight < 32 || image.naturalWidth > 2400 || image.naturalHeight > 1200) {
        showError('Use an image between 64 × 32 and 2400 × 1200 pixels. Your saved logo is still shown.');
        return;
      }
      images.forEach(function (preview) { preview.src = url; });
      status.textContent = 'Preview only. Choose Save company logo to use this image.';
    } catch (failure) {
      if (current === revision) showError('That image could not be previewed. Choose another PNG, JPEG or WebP image.');
    }
  });
  window.addEventListener('pagehide', function () {
    ++revision;
    restore();
    input.value = '';
    input.setCustomValidity('');
    error.hidden = true;
    error.textContent = '';
  });
})();
