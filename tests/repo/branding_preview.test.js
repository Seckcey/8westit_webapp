'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const read = (file) => readFileSync(path.join(root, file), 'utf8');
const script = read('portal/public/assets/js/branding.js');

test('branding keeps the administrator gate, provider lookup and native save forms', () => {
  const page = read('portal/public/branding.php');
  assert.match(page, /enforce_https\(\);\s*\$user = require_admin\(\);/);
  assert.ok(page.indexOf('require_admin()') < page.indexOf('mp_brand_current_provider(db())'));
  assert.match(page, /\$available = mp_brand_current_provider\(db\(\)\) !== null/);
  assert.match(page, /if \(\$available\) \$brand = mp_brand_read\(db\(\), tenant_require\(\)\)/);
  assert.match(page, /csrf_check\(\);\s*if \(!\$available\) throw/);
  assert.match(page, /is_uploaded_file\(\$file\['tmp_name'\]\)/);
  assert.match(page, /filesize\(\$file\['tmp_name'\]\) > MP_BRAND_MAX_BYTES/);
  assert.match(page, /mp_brand_write\(db\(\), \(int\)\$user\['id'\], \$bytes\)/);
  const html = page.replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');
  const forms = [...html.matchAll(/<form\b([^>]*)>([\s\S]*?)<\/form>/g)];
  assert.equal(forms.length, 2);
  assert.match(forms[0][1], /method="post" enctype="multipart\/form-data"/);
  for (const [i, action] of ['upload', 'reset'].entries()) {
    assert.match(forms[i][1], /method="post"/);
    assert.doesNotMatch(forms[i][1], /\baction=/);
    assert.match(forms[i][2], new RegExp(`name="action" value="${action}"`));
    assert.match(forms[i][2], /name="csrf"/);
  }
  assert.match(forms[0][2], /name="logo" type="file"/);
  assert.doesNotMatch(script, /\bfetch\s*\(|XMLHttpRequest|sendBeacon|innerHTML|\.submit\s*\(|requestSubmit/);
});

function fixture() {
  const events = {};
  const input = { files: [], validity: '', addEventListener: (name, fn) => { events[name] = fn; }, setCustomValidity: (value) => { input.validity = value; } };
  Object.defineProperty(input, 'value', { get: () => input.files.length ? 'sample.png' : '', set: (value) => { if (value === '') input.files = []; } });
  const error = { hidden: true, textContent: '' };
  const status = { textContent: 'Your company logo is in use.' };
  const images = [0, 1, 2].map(() => ({ src: 'tenant-brand-logo.php', getAttribute: () => 'tenant-brand-logo.php' }));
  const urls = new Map(); let serial = 0; let allowReset = false;
  const reset = { addEventListener: (name, fn) => { events.reset = fn; }, getAttribute: () => 'Remove your logo and go back to the default?' };
  const pending = [];
  class FileReader {
    readAsDataURL(file) {
      this.readyState = 1;
      this.result = `data:image/png;base64,synthetic${++serial}`;
      urls.set(this.result.split(',')[1], file);
      queueMicrotask(() => { this.readyState = 2; this.onload(); });
    }
    abort() { this.readyState = 2; this.onabort(); }
  }
  class Image {
    set src(url) {
      const file = urls.get(url.split(',')[1]);
      this.naturalWidth = file.width; this.naturalHeight = file.height;
      const finish = () => file.corrupt ? this.onerror() : this.onload();
      if (file.delayed) pending.push(finish); else queueMicrotask(finish);
    }
  }
  vm.runInNewContext(script, {
    document: {
      querySelector: () => reset, querySelectorAll: () => images,
      getElementById: (id) => ({ 'company-logo': input, 'logo-preview-error': error, 'brand-preview-status': status })[id],
    },
    window: { confirm: () => allowReset, addEventListener: (name, fn) => { events[name] = fn; } },
    Image, FileReader, Uint8Array,
  });
  const choose = (file) => { input.files = file ? [file] : []; return events.change(); };
  return { input, error, status, images, urls, events, pending, choose, allowReset: () => { allowReset = true; } };
}
function imageFile(overrides = {}) {
  const file = { size: 1024, width: 180, height: 60, header: [137, 80, 78, 71, 13, 10, 26, 10], ...overrides };
  file.slice = () => ({ arrayBuffer: async () => Uint8Array.from(file.header).buffer });
  return file;
}

test('valid raster previews use local data images and are released when leaving the page', async () => {
  const f = fixture();
  for (const header of [[137, 80, 78, 71, 13, 10, 26, 10], [255, 216, 255], [82, 73, 70, 70, 0, 0, 0, 0, 87, 69, 66, 80]]) {
    await f.choose(imageFile({ header }));
    assert.ok(f.images.every((i) => i.src.startsWith('data:image/')));
    assert.equal(f.error.hidden, true);
    assert.equal(f.input.validity, '');
    assert.match(f.status.textContent, /Preview only/);
  }
  assert.equal(f.urls.size, 3);
  f.events.pagehide();
  assert.ok(f.images.every((i) => i.src === 'tenant-brand-logo.php'));
  assert.equal(f.input.value, '');
  assert.equal(f.input.files.length, 0);
  assert.equal(f.input.validity, '');
  assert.equal(f.error.hidden, true);
});

test('invalid, oversize and out-of-bounds images never replace the saved logo', async () => {
  for (const file of [imageFile({ header: [60, 115, 118, 103] }), imageFile({ size: 0 }), imageFile({ size: 2097153 }),
    imageFile({ width: 63 }), imageFile({ height: 31 }), imageFile({ width: 2401 }), imageFile({ height: 1201 })]) {
    const f = fixture();
    await f.choose(imageFile());
    await f.choose(file);
    assert.equal(f.error.hidden, false);
    assert.ok(f.input.validity.length > 0);
    assert.ok(f.images.every((i) => i.src === 'tenant-brand-logo.php'));
    await f.choose(null);
    assert.equal(f.input.validity, '');
    assert.equal(f.error.hidden, true);
  }
});

test('a browser decode failure leaves Save available for the existing server validation', async () => {
  const f = fixture();
  await f.choose(imageFile({ corrupt: true }));
  assert.equal(f.error.hidden, false);
  assert.match(f.error.textContent, /You can still choose Save company logo/);
  assert.equal(f.input.validity, '');
  assert.equal(f.input.files.length, 1);
  assert.ok(f.images.every((i) => i.src === 'tenant-brand-logo.php'));
  f.events.pagehide();
  assert.equal(f.input.files.length, 0);
  assert.equal(f.error.hidden, true);
  assert.equal(f.error.textContent, '');
});

test('leaving with a rejected file clears both the selection and stale error', async () => {
  const f = fixture();
  await f.choose(imageFile({ size: 2097153 }));
  assert.notEqual(f.input.validity, '');
  f.events.pagehide();
  assert.equal(f.input.files.length, 0);
  assert.equal(f.input.validity, '');
  assert.equal(f.error.hidden, true);
  assert.equal(f.error.textContent, '');
});

test('the gallery explicitly exercises the refused technician state', () => {
  const gallery = read('portal/tests/screens_gallery.mjs');
  assert.match(gallery, /'branding.php':\s*\[\{ state: 'default', roles: \['admin'\] \},\s*\{ state: 'technician-refused', roles: \['tech'\] \}/);
});

test('a slow previous selection cannot overwrite the most recent preview', async () => {
  const f = fixture();
  const first = f.choose(imageFile({ delayed: true }));
  await new Promise((resolve) => setImmediate(resolve));
  await f.choose(imageFile());
  const newest = f.images[0].src;
  f.pending[0]();
  await first;
  assert.ok(f.images.every((i) => i.src === newest));
  assert.equal(f.urls.size, 2);
});

test('reset uses the existing native form only after confirmation', () => {
  // The shared in-page dialog (assets/js/confirm.js, loaded in <head>) asks, from the form's data-confirm;
  // branding.js no longer asks in the browser's own box.
  const page = read('portal/public/branding.php');
  assert.match(page, /<form method="post" class="brand-reset" data-brand-reset data-confirm="Remove your logo and go back to the default\?" data-confirm-ok="[^"]+">/);
  assert.match(page, /<input type="hidden" name="action" value="reset"><button type="submit"/);
  assert.ok(!/confirm\(/.test(script), 'branding.js does not use the browser confirm box');
  const f = fixture();
  assert.equal(f.events.reset, undefined, 'and does not handle the reset form at all');
});
