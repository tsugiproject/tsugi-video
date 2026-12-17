(() => {
  // The embed URL is a page in its own window and only the video inside an iframe.
  if (document.body.classList.contains('embed-page')) {
    let framed = true;
    try {
      framed = window.self !== window.top;
    } catch (e) {
      framed = true;
    }
    document.body.classList.toggle('embed-standalone', !framed);
  }

  const embedCode = document.getElementById('embed-code');
  if (embedCode) embedCode.addEventListener('click', () => embedCode.select());

  const v = document.getElementById('video');
  if (!v) return;
  // Chrome's kebab menu and Safari's controls list playback speed. Firefox's
  // controls do not, including the context menu on a Media Source video.
  const firefox = /Firefox\//.test(navigator.userAgent);
  if (firefox) playbackSpeed(v);
  if (v.dataset.view) {
    let counted = false;
    v.addEventListener('play', () => {
      if (counted) return;
      counted = true;
      fetch(v.dataset.view, {method: 'POST', cache: 'no-store'}).catch(() => {});
    });
  }
  const url = v.dataset.hls;

  if (v.canPlayType('application/vnd.apple.mpegurl')) {
    v.src = url;
    return;
  }
  if (window.Hls && Hls.isSupported()) {
    const hls = new Hls({ enableWorker: true });
    hls.loadSource(url);
    hls.attachMedia(v);
    hls.on(Hls.Events.ERROR, (_, data) => {
      if (data.fatal) document.getElementById('play-error').textContent = 'Playback error: ' + data.details;
    });
    // Firefox will not paint a <track> on a Media Source video. Draw the cue instead.
    if (firefox) firefoxCaptions(v, hls);
    return;
  }
  document.getElementById('play-error').textContent = 'HLS is unsupported in this browser. Install the local hls.js bundle using bin/install-hlsjs.sh.';
})();

function playbackSpeed(video) {
  const rates = [0.25, 0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];
  const storageKey = 'tsugi-playback-rate';
  const stage = video.parentElement;
  if (!stage) return;

  const root = document.createElement('div');
  root.className = 'speed';
  const toggle = document.createElement('button');
  toggle.type = 'button';
  toggle.className = 'speed-toggle';
  toggle.title = 'Playback speed';
  toggle.setAttribute('aria-haspopup', 'listbox');
  toggle.setAttribute('aria-expanded', 'false');

  const menu = document.createElement('div');
  menu.className = 'speed-menu';
  menu.id = 'playback-speed';
  menu.hidden = true;
  menu.setAttribute('role', 'listbox');
  menu.setAttribute('aria-label', 'Playback speed');
  toggle.setAttribute('aria-controls', menu.id);

  const options = rates.map((rate) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.setAttribute('role', 'option');
    button.dataset.rate = String(rate);
    button.textContent = speedLabel(rate);
    menu.append(button);
    return button;
  });

  root.append(toggle, menu);
  stage.append(root);

  let chosen = readSpeed(storageKey);

  function paint() {
    const rate = Number.isFinite(video.playbackRate) ? video.playbackRate : 1;
    toggle.textContent = Math.abs(rate - 1) < 0.01 ? 'Speed' : speedLabel(rate);
    toggle.setAttribute('aria-label', 'Playback speed ' + speedLabel(rate));
    root.classList.toggle('speed-changed', Math.abs(rate - 1) > 0.01);
    for (const button of options) {
      const on = Math.abs(Number(button.dataset.rate) - rate) < 0.01;
      button.setAttribute('aria-selected', on ? 'true' : 'false');
    }
  }

  function apply(rate) {
    chosen = rate;
    video.defaultPlaybackRate = rate;
    if (video.playbackRate !== rate) video.playbackRate = rate;
    paint();
  }

  function open(show) {
    menu.hidden = !show;
    toggle.setAttribute('aria-expanded', show ? 'true' : 'false');
    if (!show) return;
    const selected = options.find((button) => button.getAttribute('aria-selected') === 'true');
    (selected || options[0]).focus();
  }

  toggle.addEventListener('click', () => open(menu.hidden));
  menu.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : event.target.parentElement;
    const button = target && target.closest('button');
    if (!button || !menu.contains(button)) return;
    const rate = Number(button.dataset.rate);
    apply(rate);
    writeSpeed(storageKey, rate);
    open(false);
    toggle.focus();
  });
  video.addEventListener('ratechange', (event) => {
    paint();
    if (!event.isTrusted) return;
    chosen = video.playbackRate;
    writeSpeed(storageKey, chosen);
  });
  video.addEventListener('loadedmetadata', () => apply(chosen));
  apply(chosen);

  document.addEventListener('pointerdown', (event) => {
    if (menu.hidden || root.contains(event.target)) return;
    open(false);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || menu.hidden) return;
    open(false);
    toggle.focus();
  });
  root.addEventListener('focusout', () => {
    setTimeout(() => {
      if (!root.contains(document.activeElement)) open(false);
    }, 0);
  });
}

function speedLabel(rate) {
  return String(Number(rate.toFixed(2))) + '\u00d7';
}

function readSpeed(key) {
  try {
    const value = Number(localStorage.getItem(key));
    if (Number.isFinite(value) && value >= 0.25 && value <= 4) return value;
  } catch (e) {}
  return 1;
}

function writeSpeed(key, rate) {
  try {
    localStorage.setItem(key, String(rate));
  } catch (e) {}
}

function firefoxCaptions(video, hls) {
  const trackEls = [...video.querySelectorAll('track')];
  if (!trackEls.length) return;
  video.classList.add('firefox-captions');

  const box = document.createElement('div');
  box.className = 'captions';
  video.parentElement.append(box);

  const cues = new Map();

  function showing() {
    return trackEls.find((el) => el.track && el.track.mode === 'showing') || null;
  }

  function render() {
    box.replaceChildren();
    const el = showing();
    if (!el) return;
    const time = video.currentTime || 0;
    for (const cue of cues.get(el) || []) {
      if (time < cue.start || time >= cue.end) continue;
      const line = document.createElement('span');
      line.textContent = cue.text;
      box.append(line);
    }
  }

  Promise.all(trackEls.map((el) => fetch(el.src).then((response) => response.text()).then((text) => {
    cues.set(el, parseVtt(text));
  }))).then(render).catch(() => {});

  // hls.js attaches after the track is parsed and can leave a default track disabled.
  function showDefault() {
    const preferred = trackEls.find((el) => el.default) || trackEls[0];
    const track = preferred.track;
    if (track && track.mode !== 'showing') track.mode = 'showing';
    render();
  }

  hls.on(Hls.Events.MANIFEST_PARSED, showDefault);
  video.addEventListener('timeupdate', render);
  video.addEventListener('seeked', render);
  video.textTracks.addEventListener('change', render);
}

function parseVtt(text) {
  const cues = [];
  for (const block of text.replace(/\r/g, '').split(/\n\n+/)) {
    const lines = block.split('\n').filter((line) => line.trim() !== '');
    const timingIndex = lines.findIndex((line) => line.includes('-->'));
    if (timingIndex < 0) continue;
    const [start, end] = lines[timingIndex].split('-->').map((part) => vttTime(part.trim().split(/\s+/)[0]));
    cues.push({ start, end, text: lines.slice(timingIndex + 1).join('\n').trim() });
  }
  return cues;
}

function vttTime(value) {
  const parts = value.split(':').map(Number);
  if (parts.length === 3) return parts[0] * 3600 + parts[1] * 60 + parts[2];
  return parts[0] * 60 + parts[1];
}
