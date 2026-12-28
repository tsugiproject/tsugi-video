// Folder upload for the collection that is already selected. The folder name
// the person drops is not stored. Resume state includes the host, person, and
// collection, so the same file going to two collections is two uploads.

import { Uppy, Dashboard, Tus, GoldenRetriever } from './uppy.min.mjs';

function usableUploadUrl(url) {
  try {
    const parsed = new URL(url);
    return parsed.protocol === 'http:' || parsed.protocol === 'https:';
  } catch {
    return false;
  }
}

// A bad Location from tusd is remembered by the browser and then every retry
// throws before a byte is sent. Drop those resumes so the next try starts over.
function forgetBrokenResumeUrls() {
  try {
    const drop = [];
    for (let i = 0; i < localStorage.length; i++) {
      const key = localStorage.key(i);
      if (!key || !key.startsWith('tus::')) continue;
      const raw = localStorage.getItem(key) || '';
      let url = raw;
      try {
        const stored = JSON.parse(raw);
        if (stored && typeof stored.uploadUrl === 'string') url = stored.uploadUrl;
      } catch {
        // Older tus clients stored the bare URL.
      }
      if (!usableUploadUrl(url)) drop.push(key);
    }
    for (const key of drop) localStorage.removeItem(key);
  } catch {
    // Private browsing can refuse storage. A new upload still works.
  }
}

function forgetBrokenFileUrls(uppy) {
  for (const file of uppy.getFiles()) {
    const url = file.tus && file.tus.uploadUrl;
    if (!url || usableUploadUrl(url)) continue;
    const tus = { ...file.tus };
    delete tus.uploadUrl;
    uppy.setFileState(file.id, { tus });
  }
}

forgetBrokenResumeUrls();

const base = (window.VIDEO_BASE || '').replace(/\/$/, '');
const api = (path) => base + path;
const field = document.querySelector('[name=collection]');
const panel = document.getElementById('bulk-mode');
const target = document.getElementById('uppy');
const status = document.getElementById('bulk-status');
let current = null;
let token = null;
let loading = 0;

function say(message) {
  if (status) status.textContent = message || '';
}

function inboxParts(file) {
  const raw = String((file.meta && file.meta.relativePath) || file.relativePath || file.name || '');
  return raw.split(/[/\\]/).filter((part) => part && part !== '.');
}

function skippedFolder(parts, skipFolders) {
  const skip = new Set((skipFolders || []).map((name) => String(name).toLowerCase()));
  return parts.slice(0, -1).some((part) => skip.has(part.toLowerCase()));
}

function inboxRelative(file) {
  const parts = inboxParts(file);
  if (parts.some((part) => part === '..')) {
    return new Error('That file path is not allowed');
  }
  // A dropped folder's first segment is the folder itself. rsync with a
  // trailing slash does the same thing. A lone file keeps its name.
  if (parts.length > 1) parts.shift();
  return parts.join('/');
}

function allowed(relative, extensions) {
  const extension = relative.split('.').pop().toLowerCase();
  return extensions.includes(extension);
}

async function session(slug, force) {
  if (!force && token && token.collection === slug && token.expires > Math.floor(Date.now() / 1000) + 120) {
    return token;
  }
  const response = await fetch(api('/api/collections/' + encodeURIComponent(slug) + '/uploads/session'), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: '{}',
    cache: 'no-store',
  });
  const text = await response.text();
  let data;
  try {
    data = JSON.parse(text);
  } catch {
    throw new Error((text || 'Could not start the upload').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240));
  }
  if (!response.ok) throw new Error(data.error || 'Could not start the upload');
  token = data;
  return data;
}

function storedUpload(file) {
  return !!(file.progress && file.progress.uploadComplete) && !file.error;
}

// Name and length. The checkbox sends every file even when both match.
function uploadWithoutChecking() {
  const box = document.getElementById('upload-all');
  return !!(box && box.checked);
}

async function storedSizes(slug) {
  const response = await fetch(api('/api/collections/' + encodeURIComponent(slug) + '/files'), { cache: 'no-store' });
  const text = await response.text();
  let data;
  try {
    data = JSON.parse(text);
  } catch {
    throw new Error((text || 'Could not check which files are already here').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240));
  }
  if (!response.ok) throw new Error(data.error || 'Could not check which files are already here');
  const sizes = new Map();
  for (const file of data.stored || []) {
    if (file && typeof file.path === 'string' && typeof file.bytes === 'number') {
      sizes.set(file.path, file.bytes);
    }
  }
  return sizes;
}

// Files this size or smaller are compared by SHA-256 when the name and length match.
const HASH_LIMIT = 2 * 1024 * 1024;

function relativePath(file) {
  return (file.meta && file.meta.relativePath) || file.name;
}

function sameLength(file, sizes) {
  const relative = relativePath(file);
  return sizes.has(relative) && sizes.get(relative) === file.size;
}

async function fileHash(file) {
  const blob = file.data;
  if (!blob || typeof blob.arrayBuffer !== 'function') {
    throw new Error('Could not read a file to check');
  }
  const digest = await crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
  return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

async function storedHashes(slug, paths) {
  const response = await fetch(api('/api/collections/' + encodeURIComponent(slug) + '/hashes'), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ paths }),
    cache: 'no-store',
  });
  const text = await response.text();
  let data;
  try {
    data = JSON.parse(text);
  } catch {
    throw new Error((text || 'Could not check which files are already here').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240));
  }
  if (!response.ok) throw new Error(data.error || 'Could not check which files are already here');
  const hashes = new Map();
  for (const file of data.files || []) {
    if (file && typeof file.path === 'string' && typeof file.sha256 === 'string') {
      hashes.set(file.path, file.sha256);
    }
  }
  return hashes;
}

function leftHere(count) {
  if (count === 1) return 'Left 1 file that is already here.';
  return 'Left ' + count + ' files that are already here.';
}

function uploadButton() {
  return target ? target.querySelector('.uppy-StatusBar-actionBtn--upload') : null;
}

function markUploadPreparing(busy) {
  const button = uploadButton();
  if (!button) return;
  button.classList.toggle('busy', busy);
  if (busy) button.setAttribute('aria-busy', 'true');
  else button.removeAttribute('aria-busy');
}

function refreshClear() {
  const row = document.getElementById('bulk-clear');
  const done = document.getElementById('clear-completed');
  const all = document.getElementById('clear-uploads');
  if (!row || !done || !all) return;
  const files = current ? current.getFiles() : [];
  const completed = files.filter(storedUpload);
  row.hidden = files.length === 0;
  done.disabled = completed.length === 0;
  all.disabled = files.length === 0;
}

function clearUploads(mode) {
  if (!current) return;
  const files = current.getFiles();
  const busy = files.some((file) => file.progress && file.progress.uploadStarted && !file.progress.uploadComplete && !file.error);
  if (mode === 'all' && busy && !confirm('Clear the list and stop uploads that are still running? Files already stored stay in the collection.')) {
    return;
  }
  const targets = mode === 'all' ? files : files.filter(storedUpload);
  for (const file of targets) current.removeFile(file.id);
  if (current.getFiles().length === 0) {
    try { localStorage.removeItem('uppyState:' + current.getID()); } catch { /* storage can be blocked */ }
    say('');
  }
  refreshClear();
}

function destroy() {
  if (current) {
    current.destroy();
    current = null;
  }
  if (target) target.replaceChildren();
  refreshClear();
}

async function mount(slug) {
  const ticket = ++loading;
  destroy();
  if (!slug || !panel || !target) {
    if (panel) panel.hidden = true;
    say('');
    return;
  }
  panel.hidden = false;
  say('Preparing upload…');
  let data;
  try {
    data = await session(slug, true);
  } catch (error) {
    if (ticket !== loading) return;
    say(error.message);
    return;
  }
  if (ticket !== loading) return;
  const extensions = data.extensions || [];
  const skipFolders = data.skip_folders || [];
  const uppy = new Uppy({
    id: 'tsugi-' + data.user + '-' + slug,
    autoProceed: false,
    restrictions: { maxFileSize: data.max_bytes },
    onBeforeFileAdded(file) {
      if (skippedFolder(inboxParts(file), skipFolders)) return false;
      const relative = inboxRelative(file);
      if (relative instanceof Error) return relative;
      if (!relative || !allowed(relative, extensions)) return false;
      return {
        ...file,
        meta: { ...file.meta, relativePath: relative, name: file.name, type: file.type },
      };
    },
  });
  uppy.use(Dashboard, {
    inline: true,
    target,
    height: 390,
    width: '100%',
    fileManagerSelectionType: 'both',
    proudlyDisplayPoweredByUppy: false,
    note: 'One folder, or individual files. The selected folder name is not uploaded.',
    doneButtonHandler() { clearUploads('completed'); },
  });
  uppy.use(GoldenRetriever, { expires: 24 * 60 * 60 * 1000 });
  uppy.on('restored', () => forgetBrokenFileUrls(uppy));
  uppy.on('upload', () => {
    forgetBrokenFileUrls(uppy);
    markUploadPreparing(false);
    const output = document.getElementById('upload-status');
    if (output && output.textContent === 'Collection does not match') output.textContent = '';
  });
  uppy.use(Tus, {
    endpoint: data.endpoint,
    chunkSize: data.chunk_bytes,
    limit: data.concurrent,
    retryDelays: [0, 1000, 3000, 5000, 10000, 20000],
    removeFingerprintOnSuccess: true,
    allowedMetaFields: ['relativePath', 'name', 'type', 'collection'],
    fingerprint(file) {
      const relative = relativePath(file);
      const parts = ['tsugi-video', location.host, String(data.user), slug, relative, String(file.size), file.name];
      if (file.size > HASH_LIMIT) return Promise.resolve(parts.join('\n'));
      return fileHash(file).then((hex) => {
        parts.push(hex);
        return parts.join('\n');
      });
    },
    onBeforeRequest: async (request) => {
      const fresh = await session(slug, false);
      request.setHeader('X-Upload-Token', fresh.token);
    },
  });
  uppy.setMeta({ collection: slug });
  let leftBehind = 0;
  const start = uppy.upload.bind(uppy);
  uppy.upload = async () => {
    leftBehind = 0;
    markUploadPreparing(true);
    try {
      if (!uploadWithoutChecking()) {
        say('Checking which files are already here…');
        const sizes = await storedSizes(slug);
        const matched = uppy.getFiles().filter((file) => !storedUpload(file) && sameLength(file, sizes));
        const small = matched.filter((file) => file.size <= HASH_LIMIT);
        let hashes = new Map();
        if (small.length) {
          hashes = await storedHashes(slug, small.map((file) => relativePath(file)));
        }
        const present = [];
        for (const file of matched) {
          if (file.size > HASH_LIMIT) {
            present.push(file);
            continue;
          }
          const remote = hashes.get(relativePath(file));
          if (remote && remote === await fileHash(file)) present.push(file);
        }
        leftBehind = present.length;
        if (leftBehind) {
          uppy.removeFiles(present.map((file) => file.id));
          say(leftHere(leftBehind));
        }
        const waiting = uppy.getFiles().filter((file) => !storedUpload(file));
        if (waiting.length === 0) {
          refreshClear();
          if (leftBehind === 0) return await start();
          say(leftBehind === 1 ? 'That file is already here.' : 'All ' + leftBehind + ' files are already here.');
          return;
        }
      } else {
        say('Starting upload…');
      }
      return await start();
    } catch (error) {
      say(error instanceof Error ? error.message : 'Could not start the upload');
    } finally {
      markUploadPreparing(false);
    }
  };
  uppy.on('complete', (result) => {
    const stored = (result.successful || []).length;
    const failed = (result.failed || []).length;
    refreshClear();
    if (!stored && !failed && !leftBehind) return;
    let message = stored === 1 ? 'Stored 1 file.' : 'Stored ' + stored + ' files.';
    if (failed) message += ' ' + failed + ' failed.';
    if (leftBehind) message += ' ' + leftHere(leftBehind);
    message += ' Process media.yaml encodes videos that have not yet been encoded.';
    say(message);
    document.dispatchEvent(new Event('collection-changed'));
  });
  for (const event of ['file-added', 'file-removed', 'upload', 'upload-error', 'restored', 'cancel-all']) {
    uppy.on(event, refreshClear);
  }
  current = uppy;
  say('');
  refreshClear();
}

const clearCompleted = document.getElementById('clear-completed');
const clearAll = document.getElementById('clear-uploads');
if (clearCompleted) clearCompleted.addEventListener('click', () => clearUploads('completed'));
if (clearAll) clearAll.addEventListener('click', () => clearUploads('all'));

let shown = null;

function uploadVisible() {
  const panelTab = document.getElementById('panel-upload');
  return panelTab && !panelTab.hidden;
}

async function sync() {
  const slug = field ? field.value.trim() : '';
  if (!uploadVisible()) return;
  if (shown === slug && current) return;
  shown = slug;
  await mount(slug);
}

if (field) field.addEventListener('change', () => { sync(); });
sync();
