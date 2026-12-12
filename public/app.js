'use strict';

const $ = (id) => document.getElementById(id);
const EMOJI = '😀 😁 😂 🤣 😊 😉 😍 😘 😎 🤔 😅 😇 🙂 🙃 😴 😢 😭 😡 😱 🤯 🥳 🤝 👍 👎 👌 🙏 👏 💪 👀 🙌 ✅ ❌ ❗ ❓ ⏰ 📌 📎 📄 📦 🔧 💻 📱 ☕ 🍚 🎉 🎂 🔥 ❤️'.split(' ');
const REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

const state = {
  me: null,
  users: new Map(),
  chats: new Map(),
  filter: 'all',
  thread: null,      // { key, messages: Map, after, rev, hasMore, delivered, read, loaded }
  reply: null,
  editing: null,
  drafts: new Map(),
  unreadSeen: null,  // Map key -> jumlah, untuk mendeteksi pesan baru
  timer: null,
  syncing: null,
  listSignature: '',
  session: 0,
};

/* ---------- alat bantu ---------- */

function h(tag, props = {}, ...children) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (v === false || v === null || v === undefined) continue;
    if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
    else if (k === 'class') node.className = v;
    else if (k in node && typeof v !== 'string') node[k] = v;
    else node.setAttribute(k, v === true ? '' : v);
  }
  node.append(...children.filter((c) => c !== null && c !== undefined && c !== false));
  return node;
}

function icon(name, cls) {
  const ns = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(ns, 'svg');
  const use = document.createElementNS(ns, 'use');
  use.setAttribute('href', `#i-${name}`);
  svg.setAttribute('aria-hidden', 'true');
  if (cls) svg.setAttribute('class', cls);
  svg.append(use);
  return svg;
}

async function api(url, { method = 'GET', body, form } = {}) {
  const headers = { 'X-LanChat': '1' };
  if (body) headers['Content-Type'] = 'application/json';
  const res = await fetch(`/api/${url}`, { method, headers, body: form || (body ? JSON.stringify(body) : undefined) });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(data.error || 'Server tidak merespons dengan benar.');
    err.status = res.status;
    if (res.status === 401 && state.me) showAuth();
    throw err;
  }
  return data;
}

let toastTimer;
function toast(text) {
  const box = $('toast');
  // Dialog modal berada di lapisan teratas, jadi toast ikut dipindah ke dalamnya.
  ($('dialog').open ? $('dialog') : document.body).append(box);
  box.textContent = text;
  box.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { box.hidden = true; }, 3500);
}

/** Jalankan aksi dan tampilkan pesan bila gagal. */
async function attempt(fn) {
  try {
    await fn();
    return true;
  } catch (err) {
    toast(err.status ? err.message : 'Tidak bisa terhubung ke server.');
    return false;
  }
}

const parseTime = (s) => new Date(s.replace(' ', 'T') + '+07:00');
const clock = (s) => parseTime(s).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });

function dayLabel(s) {
  const date = parseTime(s);
  const today = new Date();
  const yesterday = new Date(Date.now() - 864e5);
  if (date.toDateString() === today.toDateString()) return 'Hari ini';
  if (date.toDateString() === yesterday.toDateString()) return 'Kemarin';
  return date.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
}

const shortTime = (s) => (dayLabel(s) === 'Hari ini' ? clock(s) : dayLabel(s) === 'Kemarin' ? 'Kemarin' : parseTime(s).toLocaleDateString('id-ID', { day: '2-digit', month: '2-digit', year: '2-digit' }));

const fileSize = (n) => (n > 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);

function avatar(chatOrUser, cls = '') {
  const isUser = 'username' in chatOrUser;
  const user = isUser ? chatOrUser : state.users.get(chatOrUser.peer);
  const name = isUser ? chatOrUser.username : chatOrUser.name;
  const node = h('span', { class: `avatar ${cls}`, 'aria-hidden': 'true' });
  if (!isUser && chatOrUser.type !== 'dm') node.classList.add('group');
  if (user?.avatar) {
    node.append(h('img', { src: `/api/avatar/${user.id}?v=${user.avatar}`, alt: '', width: '48', height: '48' }));
  } else {
    node.textContent = chatOrUser.type === 'all' ? 'RU' : name.split(' ').slice(0, 2).map((w) => [...w][0]).join('').toUpperCase();
  }
  if (user?.online && user.id !== state.me?.id) node.classList.add('online');
  return node;
}

/** Ganti isi elemen hanya bila berubah, supaya foto tidak berkedip tiap sinkronisasi. */
function setAvatar(slot, source, cls) {
  const next = avatar(source, cls);
  next.id = slot.id;
  if (slot.outerHTML !== next.outerHTML) slot.replaceWith(next);
}

/* ---------- dialog ---------- */

function openDialog(title, content, { cls = '' } = {}) {
  const dlg = $('dialog');
  dlg.className = cls;
  dlg.setAttribute('aria-label', title);
  dlg.replaceChildren(h('div', { class: 'dlg' },
    h('div', { class: 'dlg-head' },
      h('h2', {}, title),
      h('button', { type: 'button', class: 'icon-btn', 'aria-label': 'Tutup', onclick: closeDialog }, icon('close'))),
    ...content));
  if (!dlg.open) dlg.showModal();
}

function closeDialog() {
  const dlg = $('dialog');
  if (dlg.open) dlg.close();
}

function menuDialog(title, items, before) {
  openDialog(title, [before, h('div', { class: 'menu' }, ...items.filter(Boolean).map(([label, run, danger]) =>
    h('button', { type: 'button', class: danger ? 'danger' : '', onclick: () => { closeDialog(); run(); } }, label)))]);
}

function confirmDialog(title, text, label, run) {
  openDialog(title, [
    h('p', {}, text),
    h('button', { type: 'button', class: 'btn danger', onclick: () => { closeDialog(); run(); } }, label),
  ]);
}

/* ---------- masuk dan keluar ---------- */

let authMode = 'login';

function setAuthMode(mode) {
  authMode = mode;
  document.querySelectorAll('[data-mode]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.mode === mode)));
  $('division-field').hidden = mode === 'login';
  $('auth-error').hidden = true;
  const form = $('auth-form');
  form.querySelector('[type="submit"]').textContent = mode === 'login' ? 'Masuk ke chat' : 'Buat akun dan masuk';
  form.pin.autocomplete = mode === 'login' ? 'current-password' : 'new-password';
}

function showAuth() {
  state.session++;
  clearTimeout(state.timer);
  Object.assign(state, { me: null, thread: null, reply: null, editing: null, unreadSeen: null, listSignature: '' });
  state.users.clear();
  state.chats.clear();
  state.drafts.clear();
  closeDialog();
  $('messages').replaceChildren();
  $('chat-list').replaceChildren();
  $('message-input').value = '';
  $('search-input').value = '';
  $('app').classList.remove('open');
  $('app').hidden = true;
  $('boot').hidden = true;
  $('auth').hidden = false;
  document.title = 'LAN Chat Kantor';
  $('auth-form').reset();
  $('auth-form').username.focus();
}

async function enterApp() {
  state.session++;
  $('auth-error').hidden = true;
  await sync();
  $('boot').hidden = true;
  $('auth').hidden = true;
  $('app').hidden = false;
  $('thread').hidden = true;
  $('empty-pane').hidden = false;
  schedule();
  if (!state.me.has_pin) pinDialog(false);
}

function pinDialog(change) {
  const old = h('input', { type: 'password', inputmode: 'numeric', autocomplete: 'current-password', maxlength: '8' });
  const pin = h('input', { type: 'password', inputmode: 'numeric', autocomplete: 'new-password', maxlength: '8', pattern: '\\d{4,8}', required: true });
  openDialog(change ? 'Ganti PIN' : 'Buat PIN dulu', [
    change ? null : h('p', { class: 'muted' }, 'PIN dipakai untuk masuk lagi setelah keluar, termasuk dari perangkat lain.'),
    h('form', {
      onsubmit: (e) => {
        e.preventDefault();
        attempt(async () => {
          await api('pin', { method: 'POST', body: { pin: pin.value, old_pin: old.value } });
          state.me.has_pin = true;
          closeDialog();
          toast('PIN disimpan.');
        });
      },
    },
    change ? h('label', {}, 'PIN lama', old) : null,
    h('label', {}, 'PIN baru (4 sampai 8 angka)', pin),
    h('button', { type: 'submit', class: 'btn primary' }, 'Simpan PIN')),
  ]);
}

function logout() {
  if (!state.me.has_pin) return pinDialog(false);
  confirmDialog('Keluar dari akun?', 'Untuk masuk lagi, pakai nama dan PIN kamu.', 'Keluar', () =>
    attempt(async () => {
      await api('logout', { method: 'POST' });
      showAuth();
    }));
}

/* ---------- sinkronisasi ---------- */

function schedule() {
  clearTimeout(state.timer);
  state.timer = setTimeout(async () => {
    try {
      await sync();
      $('offline').hidden = true;
    } catch (err) {
      if (err.status !== 401) $('offline').hidden = false;
    }
    if (state.me) schedule();
  }, document.hidden ? 4000 : 1500);
}

/** Hanya satu sinkronisasi berjalan; permintaan berikutnya menunggu giliran. */
function sync() {
  const run = () => doSync();
  state.syncing = (state.syncing || Promise.resolve()).then(run, run);
  return state.syncing;
}

async function doSync() {
  const session = state.session;
  const t = state.thread;
  const params = new URLSearchParams();
  if (t) {
    params.set('chat', t.key);
    params.set('after', t.after);
    params.set('since', t.rev);
    if (!document.hidden) params.set('visible', '1');
  }
  let data;
  try {
    data = await api(`sync?${params}`);
  } catch (err) {
    // Dikeluarkan dari grup: tutup chat yang sedang dibuka.
    if (t && (err.status === 403 || err.status === 404) && state.thread === t) {
      closeThread();
      toast(err.message);
      return;
    }
    throw err;
  }
  if (session !== state.session) return;

  state.me = data.me;
  state.users = new Map(data.users.map((u) => [u.id, u]));
  state.chats = new Map(data.chats.map((c) => [c.key, c]));

  if (t && state.thread === t && data.thread) applyThread(t, data.thread);
  renderSidebar();
  renderHeader();
  notifyNew();
}

function notifyNew() {
  const current = new Map([...state.chats.values()].map((c) => [c.key, c.unread || 0]));
  let total = 0;
  let fresh = null;
  for (const [key, n] of current) {
    const chat = state.chats.get(key);
    if (chat.muted) continue;
    total += n;
    if (state.unreadSeen && n > (state.unreadSeen.get(key) || 0)) fresh = chat;
  }
  state.unreadSeen = current;
  document.title = total ? `(${total}) LAN Chat Kantor` : 'LAN Chat Kantor';
  if (!fresh) return;
  beep();
  if (document.hidden && window.Notification?.permission === 'granted') {
    const n = new Notification(fresh.name, { body: fresh.last?.text || 'Pesan baru', tag: fresh.key });
    n.onclick = () => { window.focus(); openThread(fresh.key); n.close(); };
  } else if (state.thread?.key !== fresh.key) {
    toast(`Pesan baru di ${fresh.name}`);
  }
}

let audio;
function beep() {
  try {
    if (localStorage.getItem('sound') === 'off') return;
  } catch { /* penyimpanan diblokir: tetap bunyi */ }
  if (!audio || audio.state !== 'running') return;
  const osc = audio.createOscillator();
  const gain = audio.createGain();
  osc.frequency.value = 740;
  gain.gain.setValueAtTime(0.08, audio.currentTime);
  gain.gain.exponentialRampToValueAtTime(0.001, audio.currentTime + 0.18);
  osc.connect(gain).connect(audio.destination);
  osc.start();
  osc.stop(audio.currentTime + 0.2);
}
// Browser hanya mengizinkan suara setelah pengguna menyentuh halaman.
addEventListener('pointerdown', () => {
  try { audio ||= new AudioContext(); audio.resume(); } catch { /* tanpa suara */ }
});

/* ---------- daftar chat ---------- */

function visibleChats() {
  const query = $('search-input').value.trim().toLowerCase();
  return [...state.chats.values()]
    .filter((c) => {
      if (query) return `${c.name} ${state.users.get(c.peer)?.division || ''}`.toLowerCase().includes(query);
      if (state.filter === 'unread') return c.unread > 0;
      if (state.filter === 'group') return c.type !== 'dm';
      return true;
    })
    .sort((a, b) =>
      (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0)
      || (b.last?.id || 0) - (a.last?.id || 0)
      || (b.type !== 'dm') - (a.type !== 'dm')
      || a.name.localeCompare(b.name, 'id'));
}

function renderSidebar() {
  const me = state.users.get(state.me.id);
  if (!me) return;
  setAvatar($('me-avatar'), me, 'small');
  $('me-name').textContent = me.username;
  $('me-division').textContent = me.division || me.about || 'Ketuk untuk ubah profil';

  const chats = visibleChats();
  const active = state.thread?.key;
  const signature = JSON.stringify([active, new Date().toDateString(), chats.map((c) => [c, state.users.get(c.peer)?.online, state.users.get(c.peer)?.avatar])]);
  if (signature === state.listSignature) return;
  state.listSignature = signature;

  const focused = document.activeElement?.closest?.('#chat-list button')?.dataset.key;
  const rows = chats.map((chat) => {
    const typing = chat.typing?.length;
    let preview = 'Belum ada pesan';
    if (typing) preview = chat.type === 'dm' ? 'sedang mengetik...' : `${chat.typing[0]} sedang mengetik...`;
    else if (chat.last) {
      const who = chat.last.sender_id === state.me.id ? 'Kamu: ' : chat.type === 'dm' ? '' : `${chat.last.sender_name}: `;
      preview = who + chat.last.text;
    } else if (chat.type === 'dm') preview = state.users.get(chat.peer)?.division || preview;

    return h('li', {}, h('button', {
      type: 'button', class: 'chat-row', 'data-key': chat.key,
      'aria-current': chat.key === active ? 'true' : false,
      onclick: () => openThread(chat.key),
    },
    avatar(chat),
    h('span', { class: 'body' },
      h('span', { class: 'line' },
        h('strong', { class: 'grow' }, chat.name),
        chat.last ? h('time', {}, shortTime(chat.last.at)) : null),
      h('span', { class: 'line' },
        h('span', { class: `grow preview${typing ? ' typing' : ''}` }, preview),
        chat.muted ? icon('mute') : null,
        chat.pinned ? icon('pin') : null,
        chat.unread ? h('span', { class: 'unread', 'aria-label': `${chat.unread} belum dibaca` }, chat.unread > 99 ? '99+' : String(chat.unread)) : null))));
  });

  const empty = { unread: 'Semua pesan sudah dibaca.', group: 'Belum ada grup.', all: 'Tidak ada chat yang cocok.' };
  $('chat-list').replaceChildren(...(rows.length ? rows : [h('li', { class: 'list-empty' }, empty[state.filter])]));
  if (focused) $('chat-list').querySelector(`[data-key="${focused}"]`)?.focus();
}

/* ---------- percakapan ---------- */

function openThread(key) {
  if (state.thread) state.drafts.set(state.thread.key, state.editing ? '' : $('message-input').value);
  state.thread = { key, messages: new Map(), after: 0, rev: 0, hasMore: false, delivered: 0, read: 0, loaded: false };
  clearContext();
  $('message-input').value = state.drafts.get(key) || '';
  grow();
  $('emoji-panel').hidden = true;
  $('jump-btn').hidden = true;
  $('empty-pane').hidden = true;
  $('thread').hidden = false;
  $('app').classList.add('open');
  grow();
  // Supaya tombol "kembali" di HP menutup chat, bukan keluar dari aplikasi.
  if (matchMedia('(max-width: 760px)').matches && !history.state?.chat) history.pushState({ chat: true }, '');
  $('messages').replaceChildren(h('p', { class: 'note' }, 'Memuat pesan...'));
  state.listSignature = '';
  renderSidebar();
  renderHeader();
  if (matchMedia('(min-width: 761px)').matches) $('message-input').focus();
  return sync().catch(() => {
    $('messages').replaceChildren(h('p', { class: 'note' }, 'Gagal memuat. Mencoba lagi otomatis.'));
  });
}

function closeThread() {
  if (state.thread) state.drafts.set(state.thread.key, state.editing ? '' : $('message-input').value);
  state.thread = null;
  $('thread').hidden = true;
  $('empty-pane').hidden = false;
  $('app').classList.remove('open');
  state.listSignature = '';
}

function renderHeader() {
  const chat = state.thread && state.chats.get(state.thread.key);
  if (!chat) return;
  setAvatar($('peer-avatar'), chat, 'small');
  $('peer-name').textContent = chat.name;
  let status;
  if (chat.typing?.length) {
    status = chat.type === 'dm' ? 'sedang mengetik...' : `${chat.typing.join(', ')} sedang mengetik...`;
  } else if (chat.type === 'dm') {
    const u = state.users.get(chat.peer);
    status = u.online ? 'online' : `terakhir dilihat ${dayLabel(u.last_seen).toLowerCase()} ${clock(u.last_seen)}`;
  } else if (chat.type === 'group') {
    status = chat.members.map((id) => (id === state.me.id ? 'Kamu' : state.users.get(id)?.username)).join(', ');
  } else {
    status = `${[...state.users.values()].filter((u) => u.online).length} orang online`;
  }
  $('peer-status').textContent = status;
}

const atBottom = () => {
  const box = $('messages');
  return box.scrollHeight - box.scrollTop - box.clientHeight < 90;
};
const toBottom = () => { $('messages').scrollTop = $('messages').scrollHeight; };

function applyThread(t, data) {
  const stick = !t.loaded || atBottom();
  const ticksChanged = t.delivered !== data.delivered || t.read !== data.read;
  t.delivered = data.delivered;
  t.read = data.read;
  t.rev = data.rev;
  if (data.has_more !== null) t.hasMore = data.has_more;

  const added = data.messages.filter((m) => !t.messages.has(m.id));
  for (const m of added) {
    t.messages.set(m.id, m);
    t.after = Math.max(t.after, m.id);
  }
  if (!t.loaded) {
    t.loaded = true;
    renderMessages();
  } else {
    for (const m of data.changed) updateMessage(m);
    if (added.length) {
      $('messages').querySelector('.note')?.remove();
      let prev = $('messages').querySelector('.msg:last-of-type');
      for (const m of added) {
        const last = prev && t.messages.get(Number(prev.dataset.id));
        if (!last || dayLabel(last.created_at) !== dayLabel(m.created_at)) $('messages').append(h('div', { class: 'day' }, dayLabel(m.created_at)));
        prev = messageNode(m);
        $('messages').append(prev);
      }
    }
    if (ticksChanged) {
      for (const m of t.messages.values()) if (m.sender_id === state.me.id) redraw(m.id);
    }
  }
  if (stick) toBottom();
  else if (added.length) $('jump-btn').hidden = false;
}

function renderMessages() {
  const t = state.thread;
  const list = [...t.messages.values()].sort((a, b) => a.id - b.id);
  const nodes = [];
  if (t.hasMore) nodes.push(h('button', { type: 'button', class: 'older', onclick: loadOlder }, 'Muat pesan sebelumnya'));
  let day = '';
  for (const m of list) {
    if (dayLabel(m.created_at) !== day) {
      day = dayLabel(m.created_at);
      nodes.push(h('div', { class: 'day' }, day));
    }
    nodes.push(messageNode(m));
  }
  if (!list.length) nodes.push(h('p', { class: 'note' }, 'Belum ada pesan. Tulis yang pertama.'));
  $('messages').replaceChildren(...nodes);
}

async function loadOlder() {
  const t = state.thread;
  const first = Math.min(...t.messages.keys());
  await attempt(async () => {
    const data = await api(`history?chat=${t.key}&before=${first}`);
    if (state.thread !== t) return;
    const box = $('messages');
    const fromBottom = box.scrollHeight - box.scrollTop;
    for (const m of data.messages) t.messages.set(m.id, m);
    t.hasMore = data.has_more;
    renderMessages();
    box.scrollTop = box.scrollHeight - fromBottom;
  });
}

function richText(text) {
  const parts = text.split(/(https?:\/\/[^\s<>"]+)/g);
  return h('span', { class: 'text' }, ...parts.map((part, i) =>
    (i % 2 ? h('a', { href: part, target: '_blank', rel: 'noopener noreferrer' }, part) : part)));
}

function messageNode(m) {
  const t = state.thread;
  const mine = m.sender_id === state.me.id;
  const chat = state.chats.get(t.key);
  const bubble = h('div', { class: 'bubble' });

  if (!mine && chat?.type !== 'dm') bubble.append(h('span', { class: 'sender' }, m.sender_name));
  if (m.deleted) {
    bubble.append(h('span', { class: 'gone' }, 'Pesan ini dihapus'));
  } else {
    if (m.forwarded) bubble.append(h('span', { class: 'tag' }, 'Diteruskan'));
    if (m.reply_to) {
      bubble.append(h('button', { type: 'button', class: 'quote', onclick: () => jumpTo(m.reply_to.id) },
        h('strong', {}, m.reply_to.sender_name), h('span', {}, m.reply_to.preview)));
    }
    if (m.file) {
      const url = `/api/attachments/${m.file.id}`;
      if (/^image\/(jpeg|png|webp|gif)$/.test(m.file.mime)) {
        bubble.append(h('button', {
          type: 'button', class: 'photo', 'aria-label': `Perbesar foto ${m.file.name}`,
          onclick: () => openDialog('Foto', [
            h('img', { src: url, alt: m.body || m.file.name }),
            h('a', { class: 'btn', href: url, download: m.file.name }, 'Unduh'),
          ], { cls: 'viewer' }),
        }, h('img', { src: url, alt: '', width: '280', height: '210', loading: 'lazy' })));
      } else {
        bubble.append(h('a', { class: 'doc', href: url, download: m.file.name },
          icon('file'), h('span', {}, m.file.name, h('small', {}, fileSize(m.file.size)))));
      }
    }
    if (m.body) bubble.append(richText(m.body));
  }

  const meta = h('span', { class: 'meta' });
  if (m.starred) meta.append(icon('star', 'star'));
  if (m.edited) meta.append(h('span', {}, 'diedit'));
  meta.append(h('time', {}, clock(m.created_at)));
  if (mine && !m.deleted) {
    const read = m.id <= t.read;
    const delivered = read || m.id <= t.delivered;
    const label = read ? 'Sudah dibaca' : delivered ? 'Sampai' : 'Terkirim';
    meta.append(h('span', { class: read ? 'read' : '', title: label, role: 'img', 'aria-label': label }, icon(delivered ? 'ticks' : 'tick')));
  }
  bubble.append(meta);

  if (m.reactions.length) {
    const names = m.reactions.map((r) => `${r.emoji} ${r.name}`).join(', ');
    const unique = [...new Set(m.reactions.map((r) => r.emoji))].join('');
    bubble.append(h('span', { class: 'reactions', title: names, role: 'img', 'aria-label': `Reaksi: ${names}` },
      m.reactions.length > 1 ? `${unique} ${m.reactions.length}` : unique));
  }

  return h('div', { class: `msg${mine ? ' mine' : ''}${m.reactions.length ? ' has-reactions' : ''}`, 'data-id': m.id },
    bubble,
    h('button', { type: 'button', class: 'icon-btn msg-menu', 'aria-label': `Opsi pesan ${clock(m.created_at)}`, onclick: () => messageMenu(m.id) }, icon('more')));
}

function redraw(id) {
  const old = $('messages').querySelector(`.msg[data-id="${id}"]`);
  const m = state.thread?.messages.get(id);
  if (old && m) old.replaceWith(messageNode(m));
}

function updateMessage(m) {
  if (!state.thread?.messages.has(m.id)) return;
  if (JSON.stringify(state.thread.messages.get(m.id)) === JSON.stringify(m)) return;
  state.thread.messages.set(m.id, m);
  redraw(m.id);
}

function jumpTo(id) {
  const node = $('messages').querySelector(`.msg[data-id="${id}"]`);
  if (!node) return toast('Pesan itu lebih lama. Tekan "Muat pesan sebelumnya".');
  node.scrollIntoView({ behavior: 'smooth', block: 'center' });
  node.classList.add('flash');
  setTimeout(() => node.classList.remove('flash'), 1400);
}

/* ---------- aksi pesan ---------- */

function messageMenu(id) {
  const t = state.thread;
  const m = t.messages.get(id);
  const mine = m.sender_id === state.me.id;
  const myReaction = m.reactions.find((r) => r.user_id === state.me.id)?.emoji;
  const editable = mine && !m.deleted && Date.now() - parseTime(m.created_at) < 15 * 60e3 && (m.body || m.file);

  const reactRow = m.deleted ? null : h('div', { class: 'react-row' }, ...REACTIONS.map((emoji) => h('button', {
    type: 'button', 'aria-label': `Reaksi ${emoji}`, 'aria-pressed': String(emoji === myReaction),
    onclick: () => {
      closeDialog();
      attempt(async () => {
        const data = await api(`messages/${id}/react`, { method: 'POST', body: { emoji: emoji === myReaction ? '' : emoji } });
        if (state.thread === t) updateMessage(data.message);
      });
    },
  }, emoji)));

  const remove = (scope) => attempt(async () => {
    await api(`messages/${id}?scope=${scope}`, { method: 'DELETE' });
    if (state.thread !== t) return;
    if (scope === 'me') {
      t.messages.delete(id);
      renderMessages();
    }
    await sync();
  });

  menuDialog('Opsi pesan', [
    !m.deleted && ['Balas', () => setReply(m)],
    !m.deleted && m.body && window.isSecureContext && ['Salin teks', () => attempt(async () => { await navigator.clipboard.writeText(m.body); toast('Teks disalin.'); })],
    !m.deleted && ['Teruskan', () => forwardDialog(m)],
    !m.deleted && [m.starred ? 'Hapus bintang' : 'Beri bintang', () => attempt(async () => {
      await api(`messages/${id}/star`, { method: 'POST', body: { on: !m.starred } });
      if (state.thread === t) updateMessage({ ...m, starred: !m.starred });
    })],
    editable && ['Edit', () => startEdit(m)],
    ['Hapus untuk saya', () => confirmDialog('Hapus untuk saya?', 'Pesan hanya hilang dari tampilan kamu.', 'Hapus', () => remove('me')), true],
    mine && !m.deleted && ['Hapus untuk semua orang', () => confirmDialog('Hapus untuk semua?', 'Isi pesan dan lampirannya dihapus dari server.', 'Hapus untuk semua', () => remove('all')), true],
  ], reactRow);
}

function setReply(m) {
  clearContext();
  state.reply = m;
  showContext(`Membalas ${m.sender_name}`, m.body || m.file?.name || '');
}

function startEdit(m) {
  clearContext();
  state.editing = { id: m.id, hasFile: Boolean(m.file) };
  showContext('Edit pesan', m.body || m.file?.name || '');
  $('message-input').value = m.body || '';
  grow();
}

function showContext(title, text) {
  $('context-title').textContent = title;
  $('context-text').textContent = text;
  $('context-bar').hidden = false;
  $('message-input').focus();
}

function clearContext() {
  if (state.editing) {
    $('message-input').value = '';
    grow();
  }
  state.reply = null;
  state.editing = null;
  $('context-bar').hidden = true;
}

function forwardDialog(m) {
  const boxes = visibleChatsAll().map((c) => h('input', { type: 'checkbox', value: c.key }));
  openDialog('Teruskan ke', [
    h('div', { class: 'pick' }, ...visibleChatsAll().map((c, i) => h('label', { class: 'check' }, boxes[i], avatar(c, 'small'), c.name))),
    h('button', {
      type: 'button', class: 'btn primary',
      onclick: () => attempt(async () => {
        const chats = boxes.filter((b) => b.checked).map((b) => b.value);
        await api(`messages/${m.id}/forward`, { method: 'POST', body: { chats } });
        closeDialog();
        toast('Pesan diteruskan.');
        await sync();
      }),
    }, 'Teruskan pesan'),
  ]);
}

const visibleChatsAll = () => [...state.chats.values()].sort((a, b) => (b.last?.id || 0) - (a.last?.id || 0) || a.name.localeCompare(b.name, 'id'));

/* ---------- menulis dan mengirim ---------- */

function grow() {
  const box = $('message-input');
  box.style.height = 'auto';
  if (box.value && box.scrollHeight) box.style.height = `${Math.min(box.scrollHeight + 2, 140)}px`;
  box.style.overflowY = box.scrollHeight + 2 > 140 ? 'auto' : 'hidden';
}

let sending = false;
async function submitMessage() {
  const t = state.thread;
  const input = $('message-input');
  const text = input.value.trim();
  if (!t || sending || (!text && !state.editing?.hasFile)) return;
  sending = true;
  const ok = await attempt(async () => {
    if (state.editing) {
      const data = await api(`messages/${state.editing.id}`, { method: 'PATCH', body: { body: text } });
      if (state.thread === t) updateMessage(data.message);
    } else {
      await api('messages', { method: 'POST', body: { chat: t.key, body: text, reply_to_id: state.reply?.id } });
    }
  });
  sending = false;
  if (!ok || state.thread !== t) return;
  state.editing = null;
  clearContext();
  // Jangan hapus teks yang diketik selama pengiriman.
  if (input.value.trim() === text) input.value = '';
  state.drafts.delete(t.key);
  grow();
  await sync().catch(() => {});
  toBottom();
}

/** Perkecil foto besar di browser supaya hemat jaringan. File lain dikirim apa adanya. */
async function shrink(file) {
  if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size < 500 * 1024) return file;
  try {
    const bitmap = await createImageBitmap(file);
    const scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
    const canvas = h('canvas');
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    const blob = await new Promise((ok) => canvas.toBlob(ok, 'image/jpeg', 0.82));
    return blob && blob.size < file.size ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
  } catch {
    return file;
  }
}

function fileDialog(file) {
  const t = state.thread;
  if (!t || !file) return;
  if (file.size > 20 * 1024 * 1024) return toast('Ukuran file maksimal 20 MB.');
  const caption = h('input', { type: 'text', maxlength: '4000', value: $('message-input').value.trim() });
  const replyId = state.reply?.id;
  const button = h('button', { type: 'submit', class: 'btn primary' }, 'Kirim file');
  openDialog('Kirim file', [
    h('p', {}, `${file.name} (${fileSize(file.size)}) ke ${state.chats.get(t.key).name}`),
    h('form', {
      onsubmit: async (e) => {
        e.preventDefault();
        button.disabled = true;
        button.textContent = 'Mengunggah...';
        const ok = await attempt(async () => {
          const ready = await shrink(file);
          const form = new FormData();
          form.append('file', ready, ready.name);
          const up = await api('attachments', { method: 'POST', form });
          await api('messages', { method: 'POST', body: { chat: t.key, body: caption.value.trim(), attachment_id: up.attachment_id, reply_to_id: replyId } });
        });
        button.disabled = false;
        button.textContent = 'Kirim file';
        if (!ok) return;
        closeDialog();
        if (state.thread !== t) return;
        clearContext();
        $('message-input').value = '';
        grow();
        await sync().catch(() => {});
        toBottom();
      },
    }, h('label', {}, 'Keterangan (boleh kosong)', caption), button),
  ]);
}

let lastTyping = 0;
function onType() {
  grow();
  if (!state.thread || state.editing || !$('message-input').value.trim() || Date.now() - lastTyping < 2500) return;
  lastTyping = Date.now();
  api('typing', { method: 'POST', body: { chat: state.thread.key } }).catch(() => {});
}

/* ---------- grup, profil, pencarian, menu ---------- */

function memberPicker(selected) {
  const users = [...state.users.values()].filter((u) => u.id !== state.me.id);
  const boxes = users.map((u) => h('input', { type: 'checkbox', value: String(u.id), checked: selected.includes(u.id) }));
  const node = h('div', { class: 'pick' }, ...(users.length
    ? users.map((u, i) => h('label', { class: 'check' }, boxes[i], avatar(u, 'small'), u.division ? `${u.username} (${u.division})` : u.username))
    : [h('p', { class: 'muted' }, 'Belum ada pengguna lain.')]));
  return { node, ids: () => boxes.filter((b) => b.checked).map((b) => Number(b.value)) };
}

function groupDialog(chat) {
  const name = h('input', { type: 'text', maxlength: '60', required: true, value: chat?.name || '' });
  const picker = memberPicker(chat?.members || []);
  const owner = !chat || chat.owner === state.me.id;
  openDialog(chat ? 'Info grup' : 'Grup baru', [
    h('form', {
      onsubmit: (e) => {
        e.preventDefault();
        attempt(async () => {
          const body = { name: name.value.trim(), members: picker.ids() };
          if (chat) {
            await api(`groups/${chat.key.slice(1)}`, { method: 'PATCH', body });
            closeDialog();
            await sync();
          } else {
            const data = await api('groups', { method: 'POST', body });
            closeDialog();
            await sync();
            await openThread(data.chat);
          }
        });
      },
    },
    h('label', {}, 'Nama grup', name),
    h('p', { class: 'muted small' }, owner ? 'Centang anggota grup.' : 'Kamu bisa menambah anggota. Mengeluarkan anggota hanya bisa oleh pembuat grup.'),
    picker.node,
    h('button', { type: 'submit', class: 'btn primary' }, chat ? 'Simpan perubahan' : 'Buat grup')),
    chat ? h('button', {
      type: 'button', class: 'btn danger',
      onclick: () => confirmDialog('Keluar dari grup?', `Kamu tidak akan menerima pesan dari ${chat.name} lagi.`, 'Keluar dari grup', () => attempt(async () => {
        await api(`groups/${chat.key.slice(1)}`, { method: 'PATCH', body: { leave: true } });
        closeThread();
        await sync();
      })),
    }, 'Keluar dari grup') : null,
  ]);
}

function profileDialog() {
  const me = state.users.get(state.me.id);
  const name = h('input', { type: 'text', minlength: '2', maxlength: '40', required: true, value: me.username });
  const division = h('input', { type: 'text', maxlength: '40', value: me.division || '' });
  const about = h('input', { type: 'text', maxlength: '140', value: me.about || '' });
  const file = h('input', {
    type: 'file', accept: 'image/jpeg,image/png,image/webp,image/gif', hidden: true,
    onchange: () => attempt(async () => {
      if (!file.files[0]) return;
      const ready = await shrink(file.files[0]);
      const form = new FormData();
      form.append('file', ready, ready.name);
      await api('avatar', { method: 'POST', form });
      await sync();
      profileDialog();
    }),
  });
  openDialog('Profil', [
    h('div', { class: 'dlg center' }, avatar(me, 'big'), h('button', { type: 'button', class: 'btn', onclick: () => file.click() }, 'Ganti foto'), file),
    h('form', {
      onsubmit: (e) => {
        e.preventDefault();
        attempt(async () => {
          await api('profile', { method: 'POST', body: { username: name.value.trim(), division: division.value.trim(), about: about.value.trim() } });
          closeDialog();
          await sync();
          toast('Profil disimpan.');
        });
      },
    },
    h('label', {}, 'Nama', name),
    h('label', {}, 'Divisi atau ruangan', division),
    h('label', {}, 'Info (misalnya: di gudang sampai jam 3)', about),
    h('button', { type: 'submit', class: 'btn primary' }, 'Simpan profil')),
  ]);
}

function userDialog(user) {
  openDialog('Info kontak', [h('div', { class: 'dlg center' },
    avatar(user, 'big'),
    h('h2', {}, user.username),
    h('p', { class: 'muted' }, user.division || 'Divisi belum diisi'),
    user.about ? h('p', {}, user.about) : null)]);
}

function resultList(messages, onPick) {
  if (!messages.length) return [h('p', { class: 'muted' }, 'Tidak ada pesan.')];
  return messages.map((m) => h('button', { type: 'button', class: 'result', onclick: () => onPick(m) },
    h('strong', {}, `${m.sender_name}, ${dayLabel(m.created_at)} ${clock(m.created_at)}`),
    h('span', {}, m.body || m.file?.name || '')));
}

function searchDialog() {
  const t = state.thread;
  const input = h('input', { type: 'search', 'aria-label': 'Kata yang dicari', placeholder: 'Minimal 2 huruf' });
  const out = h('div', { class: 'pick' });
  let timer;
  let latest = 0;
  input.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(() => attempt(async () => {
      const run = ++latest;
      const term = input.value.trim();
      if (term.length < 2) return out.replaceChildren();
      out.replaceChildren(h('p', { class: 'muted' }, 'Mencari...'));
      const data = await api(`search?chat=${t.key}&q=${encodeURIComponent(term)}`);
      if (run !== latest) return;
      out.replaceChildren(...resultList(data.messages, async (m) => {
        closeDialog();
        // Muat riwayat sampai pesan yang dicari muncul.
        while (state.thread === t && !t.messages.has(m.id) && t.hasMore) {
          const before = t.messages.size;
          await loadOlder();
          if (t.messages.size === before) break;
        }
        jumpTo(m.id);
      }));
    }), 300);
  });
  openDialog('Cari di chat ini', [input, out]);
  input.focus();
}

function starredDialog() {
  attempt(async () => {
    const data = await api('starred');
    openDialog('Pesan berbintang', [h('div', { class: 'pick' }, ...resultList(data.messages, async (m) => {
      closeDialog();
      await openThread(m.chat);
      jumpTo(m.id);
    }))]);
  });
}

function qrDialog() {
  attempt(async () => {
    const data = await api('qr');
    const qr = h('div', { class: 'qr', role: 'img', 'aria-label': `Kode QR menuju ${data.url}` });
    qr.innerHTML = data.svg; // SVG dibuat oleh server sendiri (qr.php)
    openDialog('Gabung dari HP', [h('div', { class: 'dlg center' },
      h('p', { class: 'muted' }, 'HP harus terhubung ke Wi-Fi yang sama, lalu scan.'), qr, h('code', {}, data.url))]);
  });
}

function mainMenu() {
  let sound = 'on';
  try { sound = localStorage.getItem('sound') || 'on'; } catch { /* abaikan */ }
  const root = document.documentElement;
  const dark = root.dataset.theme ? root.dataset.theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
  const save = (key, value) => { try { localStorage.setItem(key, value); } catch { /* hanya berlaku sesi ini */ } };

  menuDialog('Menu', [
    ['Profil', profileDialog],
    ['Grup baru', () => groupDialog()],
    ['Pesan berbintang', starredDialog],
    [dark ? 'Pakai mode terang' : 'Pakai mode gelap', () => { root.dataset.theme = dark ? 'light' : 'dark'; save('theme', root.dataset.theme); }],
    [sound === 'on' ? 'Matikan suara notifikasi' : 'Nyalakan suara notifikasi', () => save('sound', sound === 'on' ? 'off' : 'on')],
    // Notifikasi sistem hanya diizinkan browser di localhost atau HTTPS.
    window.isSecureContext && window.Notification?.permission === 'default' && ['Nyalakan notifikasi desktop', () => Notification.requestPermission()],
    [state.me.has_pin ? 'Ganti PIN' : 'Buat PIN', () => pinDialog(state.me.has_pin)],
    ['Keluar', logout, true],
  ]);
}

function chatMenu() {
  const chat = state.chats.get(state.thread.key);
  const pref = (body) => attempt(async () => {
    await api('chats', { method: 'POST', body: { chat: chat.key, ...body } });
    await sync();
  });
  menuDialog(chat.name, [
    chat.type === 'group' && ['Info dan anggota grup', () => groupDialog(chat)],
    chat.type === 'dm' && ['Info kontak', () => userDialog(state.users.get(chat.peer))],
    [chat.pinned ? 'Lepas pin' : 'Pin di atas', () => pref({ pinned: !chat.pinned })],
    [chat.muted ? 'Bunyikan lagi' : 'Bisukan', () => pref({ muted: !chat.muted })],
  ]);
}

/* ---------- pasang kejadian ---------- */

document.querySelectorAll('[data-mode]').forEach((b) => b.addEventListener('click', () => setAuthMode(b.dataset.mode)));

$('auth-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const form = e.currentTarget;
  const button = form.querySelector('[type="submit"]');
  button.disabled = true;
  $('auth-error').hidden = true;
  try {
    await api(authMode, { method: 'POST', body: Object.fromEntries(new FormData(form)) });
    await enterApp();
  } catch (err) {
    $('auth-error').textContent = err.status ? err.message : 'Tidak bisa terhubung ke server.';
    $('auth-error').hidden = false;
  }
  button.disabled = false;
});

document.querySelectorAll('[data-filter]').forEach((b) => b.addEventListener('click', () => {
  state.filter = b.dataset.filter;
  document.querySelectorAll('[data-filter]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
  state.listSignature = '';
  renderSidebar();
}));
$('search-input').addEventListener('input', () => { state.listSignature = ''; renderSidebar(); });
$('me-btn').addEventListener('click', profileDialog);
$('group-btn').addEventListener('click', () => groupDialog());
$('qr-btn').addEventListener('click', qrDialog);
$('menu-btn').addEventListener('click', mainMenu);
$('back-btn').addEventListener('click', () => (history.state?.chat ? history.back() : closeThread()));
addEventListener('popstate', () => { closeDialog(); if (state.thread) closeThread(); });
$('info-btn').addEventListener('click', () => {
  const chat = state.chats.get(state.thread.key);
  if (chat.type === 'group') groupDialog(chat);
  else if (chat.type === 'dm') userDialog(state.users.get(chat.peer));
  else chatMenu();
});
$('find-btn').addEventListener('click', searchDialog);
$('chat-menu-btn').addEventListener('click', chatMenu);
$('context-cancel').addEventListener('click', clearContext);
$('jump-btn').addEventListener('click', toBottom);
$('messages').addEventListener('scroll', () => { if (atBottom()) $('jump-btn').hidden = true; });
$('dialog').addEventListener('click', (e) => { if (e.target === $('dialog')) closeDialog(); });

$('composer').addEventListener('submit', (e) => { e.preventDefault(); submitMessage(); });
$('message-input').addEventListener('input', onType);
$('message-input').addEventListener('keydown', (e) => {
  // Di HP, Enter membuat baris baru; di komputer, Enter mengirim.
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && !matchMedia('(pointer: coarse)').matches) {
    e.preventDefault();
    submitMessage();
  }
});
$('message-input').addEventListener('paste', (e) => {
  const file = e.clipboardData?.files?.[0];
  if (file) { e.preventDefault(); fileDialog(file); }
});

$('emoji-panel').append(...EMOJI.map((emoji) => h('button', {
  type: 'button', 'aria-label': emoji,
  onclick: () => {
    const box = $('message-input');
    box.setRangeText(emoji, box.selectionStart, box.selectionEnd, 'end');
    onType();
  },
}, emoji)));
$('emoji-btn').addEventListener('click', () => {
  $('emoji-panel').hidden = !$('emoji-panel').hidden;
  $('emoji-btn').setAttribute('aria-expanded', String(!$('emoji-panel').hidden));
});
addEventListener('keydown', (e) => {
  if (e.key !== 'Escape' || $('dialog').open || !state.thread) return;
  if (!$('emoji-panel').hidden) $('emoji-panel').hidden = true;
  else if (!$('context-bar').hidden) clearContext();
});

$('attach-btn').addEventListener('click', () => $('file-input').click());
$('file-input').addEventListener('change', () => {
  const file = $('file-input').files[0];
  $('file-input').value = '';
  fileDialog(file);
});
for (const type of ['dragover', 'dragleave', 'drop']) {
  $('thread').addEventListener(type, (e) => {
    if (![...e.dataTransfer.types].includes('Files')) return;
    e.preventDefault();
    $('thread').classList.toggle('dragging', type === 'dragover');
    if (type === 'drop') fileDialog(e.dataTransfer.files[0]);
  });
}
document.addEventListener('visibilitychange', () => { if (!document.hidden && state.me) sync().catch(() => {}); });

(async function boot() {
  try {
    await enterApp();
  } catch (err) {
    if (err.status === 401) return showAuth();
    $('boot').replaceChildren(
      h('div', { class: 'dlg center' },
        h('p', {}, err.status ? err.message : 'Tidak bisa terhubung ke server.'),
        h('button', { type: 'button', class: 'btn primary', onclick: () => location.reload() }, 'Coba lagi')));
  }
})();