/* ============================================================================
   LEXO — Controlador de Cliente
   Temporizador sincronizado con el servidor, polling adaptativo,
   sonido Web Audio, QR SVG real y tarjeta compartible en Canvas.
   ============================================================================ */

(() => {
  'use strict';

  // --- 0. PWA: Service Worker e instalación controlada por el navegador ---
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
  }

  const installButton = document.getElementById('install-app');
  const installStatus = document.getElementById('install-status');
  const standaloneQuery = window.matchMedia('(display-mode: standalone)');
  const isAlreadyInstalled = () =>
    standaloneQuery.matches ||
    window.matchMedia('(display-mode: minimal-ui)').matches ||
    window.matchMedia('(display-mode: window-controls-overlay)').matches ||
    window.navigator.standalone === true;
  const supportsWebInstall = typeof Navigator.prototype.install === 'function';
  let deferredInstallPrompt;

  if (installButton) {
    if (isAlreadyInstalled()) {
      installButton.hidden = true;
    } else if (supportsWebInstall) {
      installButton.hidden = false;
    }

    standaloneQuery.addEventListener?.('change', (e) => {
      if (e.matches) installButton.hidden = true;
    });

    window.addEventListener('beforeinstallprompt', (event) => {
      event.preventDefault();
      if (isAlreadyInstalled()) {
        installButton.hidden = true;
        return;
      }
      deferredInstallPrompt = event;
      if (!supportsWebInstall) {
        installButton.hidden = false;
      }
    });

    window.addEventListener('appinstalled', () => {
      deferredInstallPrompt = undefined;
      installButton.hidden = true;
      if (installStatus) installStatus.textContent = 'LEXO fue instalada en tu dispositivo.';
    });

    installButton.addEventListener('click', async () => {
      if (installButton.getAttribute('aria-disabled') === 'true') return;
      installButton.setAttribute('aria-disabled', 'true');

      try {
        if (supportsWebInstall) {
          await navigator.install();
          if (installStatus) installStatus.textContent = 'LEXO fue instalada o abierta.';
          installButton.hidden = true;
        } else if (deferredInstallPrompt) {
          const promptEvent = deferredInstallPrompt;
          deferredInstallPrompt = undefined;
          await promptEvent.prompt();
          const { outcome } = await promptEvent.userChoice;
          if (installStatus) {
            installStatus.textContent = outcome === 'accepted'
              ? 'LEXO fue instalada en tu dispositivo.'
              : 'Instalación cancelada.';
          }
          if (!deferredInstallPrompt) {
            installButton.hidden = true;
          }
        }
      } catch (error) {
        if (installStatus) {
          installStatus.textContent = error?.name === 'AbortError'
            ? 'Instalación cancelada.'
            : 'No se pudo iniciar la instalación.';
        }
      } finally {
        installButton.removeAttribute('aria-disabled');
      }
    });
  }

  // --- 1. Control de tema (dark-mode-toggle guidance) ---
  const themeRadios = document.querySelectorAll('input[name="lexo-color-scheme"]');
  const metaScheme = document.querySelector('meta[name="color-scheme"]');

  const syncThemeUI = (val) => {
    themeRadios.forEach((r) => {
      r.checked = r.value === val;
    });
  };

  const applyThemeChoice = (choice) => {
    const valid = choice === 'light' || choice === 'dark' ? choice : 'light dark';
    if (metaScheme) metaScheme.content = valid;
    try {
      if (valid === 'light dark') {
        localStorage.removeItem('color-scheme');
      } else {
        localStorage.setItem('color-scheme', valid);
      }
    } catch (_) {}
    syncThemeUI(valid);
  };

  let initialTheme = 'light dark';
  try {
    const saved = localStorage.getItem('color-scheme');
    if (saved === 'light' || saved === 'dark') initialTheme = saved;
  } catch (_) {}
  syncThemeUI(initialTheme);

  themeRadios.forEach((radio) => {
    radio.addEventListener('change', (e) => {
      if (e.target.checked) applyThemeChoice(e.target.value);
    });
  });

  window.addEventListener('storage', (e) => {
    if (e.key === 'color-scheme') {
      const next = e.newValue === 'light' || e.newValue === 'dark' ? e.newValue : 'light dark';
      if (metaScheme) metaScheme.content = next;
      syncThemeUI(next);
    }
  });

  // --- 2. Fallback light-dismiss para <dialog closedby="any"> en Safari ---
  if (!('closedBy' in HTMLDialogElement.prototype)) {
    const outside = (e, dialog) => {
      const r = dialog.getBoundingClientRect();
      return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
    };
    document.querySelectorAll('dialog[closedby="any"]').forEach((dialog) => {
      let pressedOutside = false;
      dialog.addEventListener('pointerdown', (e) => {
        pressedOutside = outside(e, dialog);
      });
      dialog.addEventListener('pointerup', (e) => {
        if (pressedOutside && outside(e, dialog)) dialog.close();
      });
    });
  }

  // Botones declarativos de apertura/cierre por si commandfor no está disponible
  document.querySelectorAll('[data-open-dialog]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const targetId = btn.getAttribute('data-open-dialog');
      const target = document.getElementById(targetId);
      if (targetId === 'create-room-dialog') {
        const guestNick = document.getElementById('guest-name')?.value?.trim() || '';
        const modalNick = document.getElementById('create-guest-name');
        const roomName = document.getElementById('room-name');
        if (modalNick && guestNick && !modalNick.value.trim()) {
          modalNick.value = guestNick;
        }
        if (roomName && guestNick && (roomName.value === 'Sala LEXO' || roomName.value === '')) {
          roomName.value = `Sala de ${guestNick}`;
        }
      }
      if (target && typeof target.showModal === 'function' && !target.open) {
        target.showModal();
      }
    });
  });
  document.querySelectorAll('[data-close-dialog]').forEach((btn) => {
    btn.addEventListener('click', () => {
      btn.closest('dialog')?.close();
    });
  });

  document.querySelectorAll('dialog[data-auto-open="true"]').forEach((dialog) => {
    if (typeof dialog.showModal === 'function' && !dialog.open) {
      dialog.showModal();
    }
  });

  // --- 3. Sincronización ARIA de validación tras interacción ---
  const flaggedFields = new WeakSet();
  const syncAriaField = (el) => {
    if (!el.matches?.('input, select, textarea')) return;
    let invalid = false;
    try {
      invalid = el.matches(':user-invalid');
    } catch (_) {
      invalid = el.classList.contains('user-invalid-fallback');
    }
    const errorId = el.dataset.error;
    if (invalid) {
      el.setAttribute('aria-invalid', 'true');
      if (errorId) {
        const ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter((i) => i && i !== errorId);
        ids.push(errorId);
        el.setAttribute('aria-describedby', ids.join(' '));
      }
      flaggedFields.add(el);
    } else if (flaggedFields.has(el) || el.getAttribute('aria-invalid') !== 'true') {
      el.setAttribute('aria-invalid', 'false');
      if (errorId) {
        const ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter((i) => i && i !== errorId);
        if (ids.length) el.setAttribute('aria-describedby', ids.join(' '));
        else el.removeAttribute('aria-describedby');
      }
      flaggedFields.delete(el);
    }
  };
  document.querySelectorAll('input, select, textarea').forEach(syncAriaField);
  document.addEventListener('blur', (e) => syncAriaField(e.target), true);
  document.addEventListener('input', (e) => {
    if (e.target.hasAttribute?.('aria-invalid')) syncAriaField(e.target);
  });

  // --- 4. Audio táctil opcional (Web Audio API sin archivos MP3) ---
  const soundToggle = document.getElementById('lexo-sound-toggle');
  let soundEnabled = true;
  try {
    soundEnabled = localStorage.getItem('lexo-sound') !== 'off';
  } catch (_) {}
  if (soundToggle) {
    soundToggle.checked = soundEnabled;
    soundToggle.addEventListener('change', () => {
      soundEnabled = soundToggle.checked;
      try {
        localStorage.setItem('lexo-sound', soundEnabled ? 'on' : 'off');
      } catch (_) {}
    });
  }

  const vibrate = (pattern) => {
    try {
      navigator.vibrate?.(pattern);
    } catch (_) {}
  };

  let audioCtx = null;
  const playTone = (type, secLeft = 10) => {
    if (!soundEnabled) return;
    try {
      const Ctx = window.AudioContext || window.webkitAudioContext;
      if (!Ctx) return;
      if (!audioCtx) audioCtx = new Ctx();
      if (audioCtx.state === 'suspended') audioCtx.resume();

      const now = audioCtx.currentTime;
      const osc = audioCtx.createOscillator();
      const gain = audioCtx.createGain();
      osc.connect(gain);
      gain.connect(audioCtx.destination);

      if (type === 'timeup') {
        // Chicharra / campana doble al llegar a 00:00
        [440, 330].forEach((freq, i) => {
          const o = audioCtx.createOscillator();
          const g = audioCtx.createGain();
          o.type = 'square';
          o.connect(g);
          g.connect(audioCtx.destination);
          o.frequency.setValueAtTime(freq, now + i * 0.16);
          g.gain.setValueAtTime(0.11, now + i * 0.16);
          g.gain.exponentialRampToValueAtTime(0.001, now + i * 0.16 + 0.24);
          o.start(now + i * 0.16);
          o.stop(now + i * 0.16 + 0.25);
        });
      } else if (type === 'tick') {
        osc.type = 'sine';
        const freq = secLeft <= 3 ? 1046.5 : 880;
        osc.frequency.setValueAtTime(freq, now);
        gain.gain.setValueAtTime(0.14, now);
        gain.gain.exponentialRampToValueAtTime(0.001, now + 0.08);
        osc.start(now);
        osc.stop(now + 0.09);
      } else if (type === 'pop') {
        osc.type = 'triangle';
        osc.frequency.setValueAtTime(520, now);
        osc.frequency.exponentialRampToValueAtTime(780, now + 0.08);
        gain.gain.setValueAtTime(0.12, now);
        gain.gain.exponentialRampToValueAtTime(0.001, now + 0.11);
        osc.start(now);
        osc.stop(now + 0.12);
      } else if (type === 'err') {
        osc.type = 'sawtooth';
        osc.frequency.setValueAtTime(210, now);
        osc.frequency.linearRampToValueAtTime(150, now + 0.14);
        gain.gain.setValueAtTime(0.08, now);
        gain.gain.exponentialRampToValueAtTime(0.001, now + 0.15);
        osc.start(now);
        osc.stop(now + 0.16);
      } else if (type === 'win') {
        [523.25, 659.25, 783.99].forEach((freq, idx) => {
          const o = audioCtx.createOscillator();
          const g = audioCtx.createGain();
          o.type = 'triangle';
          o.connect(g);
          g.connect(audioCtx.destination);
          o.frequency.setValueAtTime(freq, now + idx * 0.08);
          g.gain.setValueAtTime(0.11, now + idx * 0.08);
          g.gain.exponentialRampToValueAtTime(0.001, now + idx * 0.08 + 0.25);
          o.start(now + idx * 0.08);
          o.stop(now + idx * 0.08 + 0.26);
        });
      }
    } catch (_) {}
  };

  // --- 5. Generador de código QR SVG ligero (Byte mode, Versión 2-4 ECC-L) ---
  // Genera un QR real escaneable por cámara para unir mesas presenciales en 2 segundos.
  const renderQrSvg = (container, text) => {
    if (!container) return;
    const modules = generateQrMatrix(text);
    const size = modules.length;
    let d = '';
    for (let r = 0; r < size; r++) {
      for (let c = 0; c < size; c++) {
        if (modules[r][c]) {
          d += `M${c},${r}h1v1h-1z`;
        }
      }
    }
    container.innerHTML = `<svg viewBox="-2 -2 ${size + 4} ${size + 4}" shape-rendering="crispEdges" role="img" aria-label="Código QR de la sala"><rect x="-2" y="-2" width="${size + 4}" height="${size + 4}" fill="#ffffff"/><path d="${d}" fill="#1E1B2E"/></svg>`;
  };

  // Implementación compacta de QR Code (ECC-L, Byte mode, versiones 1-6)
  function generateQrMatrix(text) {
    const bytes = Array.from(new TextEncoder().encode(text));
    // Capacidad ECC-L Byte mode: v1=17, v2=32, v3=53, v4=78, v5=106, v6=134
    const caps = [0, 17, 32, 53, 78, 106, 134];
    const totalCodewords = [0, 26, 44, 70, 100, 134, 172];
    const ecCodewords = [0, 7, 10, 15, 20, 26, 18]; // v6 uses 2 blocks of 18 (simplified 1 block up to v5, let's support v1-v5!)
    let ver = 1;
    for (let v = 1; v <= 5; v++) {
      if (bytes.length <= caps[v]) { ver = v; break; }
      ver = 5;
    }
    const dataCap = totalCodewords[ver] - ecCodewords[ver];
    const bits = [];
    const pushBits = (val, len) => {
      for (let i = len - 1; i >= 0; i--) bits.push((val >> i) & 1);
    };
    pushBits(0b0100, 4); // Byte mode
    pushBits(bytes.length, 8);
    bytes.forEach((b) => pushBits(b, 8));
    const maxDataBits = dataCap * 8;
    for (let i = 0; i < 4 && bits.length < maxDataBits; i++) bits.push(0);
    while (bits.length % 8 !== 0) bits.push(0);
    const padBytes = [0xec, 0x11];
    let padIdx = 0;
    while (bits.length < maxDataBits) {
      pushBits(padBytes[padIdx % 2], 8);
      padIdx++;
    }
    const dataWords = [];
    for (let i = 0; i < bits.length; i += 8) {
      let w = 0;
      for (let j = 0; j < 8; j++) w = (w << 1) | bits[i + j];
      dataWords.push(w);
    }

    // GF(256) Reed-Solomon
    const gfExp = new Array(512);
    const gfLog = new Array(256);
    let x = 1;
    for (let i = 0; i < 255; i++) {
      gfExp[i] = x;
      gfLog[x] = i;
      x <<= 1;
      if (x & 0x100) x ^= 0x11d;
    }
    for (let i = 255; i < 512; i++) gfExp[i] = gfExp[i - 255];
    const gfMul = (a, b) => (a === 0 || b === 0 ? 0 : gfExp[gfLog[a] + gfLog[b]]);

    const ecLen = ecCodewords[ver];
    let gen = [1];
    for (let i = 0; i < ecLen; i++) {
      const next = new Array(gen.length + 1).fill(0);
      const factor = gfExp[i];
      for (let j = 0; j < gen.length; j++) {
        next[j] ^= gen[j];
        next[j + 1] ^= gfMul(gen[j], factor);
      }
      gen = next;
    }
    const msg = dataWords.concat(new Array(ecLen).fill(0));
    for (let i = 0; i < dataWords.length; i++) {
      const coef = msg[i];
      if (coef !== 0) {
        for (let j = 0; j < gen.length; j++) {
          msg[i + j] ^= gfMul(gen[j], coef);
        }
      }
    }
    const allWords = dataWords.concat(msg.slice(dataWords.length));

    // Construir matriz
    const n = ver * 4 + 17;
    const mat = Array.from({ length: n }, () => new Array(n).fill(null));
    const fixed = Array.from({ length: n }, () => new Array(n).fill(false));

    const setMod = (r, c, val, isFixed = true) => {
      if (r < 0 || r >= n || c < 0 || c >= n) return;
      mat[r][c] = val ? 1 : 0;
      if (isFixed) fixed[r][c] = true;
    };

    const drawFinder = (r0, c0) => {
      for (let r = -1; r <= 7; r++) {
        for (let c = -1; c <= 7; c++) {
          const rr = r0 + r, cc = c0 + c;
          if (rr < 0 || rr >= n || cc < 0 || cc >= n) continue;
          const inOuter = r >= 0 && r <= 6 && c >= 0 && c <= 6;
          const onBorder = r === 0 || r === 6 || c === 0 || c === 6;
          const inCore = r >= 2 && r <= 4 && c >= 2 && c <= 4;
          setMod(rr, cc, inOuter && (onBorder || inCore));
        }
      }
    };

    drawFinder(0, 0);
    drawFinder(0, n - 7);
    drawFinder(n - 7, 0);

    // Alignment pattern para v2..v5
    if (ver >= 2) {
      const alignPos = [0, 0, 18, 22, 26, 30][ver];
      for (let r = -2; r <= 2; r++) {
        for (let c = -2; c <= 2; c++) {
          const on = Math.abs(r) === 2 || Math.abs(c) === 2 || (r === 0 && c === 0);
          setMod(alignPos + r, alignPos + c, on);
        }
      }
    }

    // Timing patterns
    for (let i = 8; i < n - 8; i++) {
      if (!fixed[6][i]) setMod(6, i, i % 2 === 0);
      if (!fixed[i][6]) setMod(i, 6, i % 2 === 0);
    }
    setMod(n - 8, 8, 1);

    // Reservar format info
    for (let i = 0; i < 9; i++) {
      if (!fixed[8][i]) setMod(8, i, 0);
      if (!fixed[i][8]) setMod(i, 8, 0);
    }
    for (let i = 0; i < 8; i++) {
      if (!fixed[8][n - 1 - i]) setMod(8, n - 1 - i, 0);
      if (!fixed[n - 1 - i][8]) setMod(n - 1 - i, 8, 0);
    }

    // Colocar bits en zigzag
    const allBits = [];
    allWords.forEach((w) => {
      for (let b = 7; b >= 0; b--) allBits.push((w >> b) & 1);
    });
    let bitIdx = 0;
    let up = true;
    for (let col = n - 1; col > 0; col -= 2) {
      if (col === 6) col--;
      for (let i = 0; i < n; i++) {
        const r = up ? n - 1 - i : i;
        for (let dc = 0; dc < 2; dc++) {
          const c = col - dc;
          if (!fixed[r][c]) {
            const bit = bitIdx < allBits.length ? allBits[bitIdx++] : 0;
            // Máscara 0: (r + c) % 2 === 0
            const masked = bit ^ ((r + c) % 2 === 0 ? 1 : 0);
            mat[r][c] = masked;
          }
        }
      }
      up = !up;
    }

    // Format string ECC-L (01) + Mask 0 (000) -> BCH = 111011111000100
    const fmt = '111011111000100'.split('').map(Number);
    const fCoords1 = [[8,0],[8,1],[8,2],[8,3],[8,4],[8,5],[8,7],[8,8],[7,8],[5,8],[4,8],[3,8],[2,8],[1,8],[0,8]];
    const fCoords2 = [[n-1,8],[n-2,8],[n-3,8],[n-4,8],[n-5,8],[n-6,8],[n-7,8],[8,n-8],[8,n-7],[8,n-6],[8,n-5],[8,n-4],[8,n-3],[8,n-2],[8,n-1]];
    for (let i = 0; i < 15; i++) {
      mat[fCoords1[i][0]][fCoords1[i][1]] = fmt[i];
      mat[fCoords2[i][0]][fCoords2[i][1]] = fmt[i];
    }
    return mat;
  }

  // --- 5b. Modo práctica (toggle letras de dados) e Historial detallado en Perfil ---
  const practiceDiceMode = document.getElementById('practice-dice-mode');
  const practiceDiceWrap = document.getElementById('practice-dice-wrap');
  const practiceDiceInput = document.getElementById('practice-dice-letters');
  if (practiceDiceMode && practiceDiceWrap) {
    practiceDiceMode.addEventListener('change', () => {
      const enabled = practiceDiceMode.value === '1' || practiceDiceMode.value === '2';
      practiceDiceWrap.hidden = !enabled;
      if (practiceDiceInput) practiceDiceInput.required = enabled;
    });
  }

  document.querySelectorAll('[data-match-detail]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const matchId = btn.getAttribute('data-match-detail');
      const dialog = document.getElementById('history-detail-dialog');
      const body = document.getElementById('history-detail-body');
      if (!dialog || !body) return;
      body.innerHTML = 'Cargando...';
      dialog.showModal();
      try {
        const res = await fetch(`/api/match/detail?match_id=${encodeURIComponent(matchId)}`);
        const json = await res.json();
        if (!json.ok || !json.words?.length) {
          body.innerHTML = '<p class="lx-hint">No registraste palabras en esta partida.</p>';
          return;
        }
        body.innerHTML = `<div class="lx-word-chips">${json.words.map((w) => {
          const rej = w.validation_status === 'rejected';
          return `<span class="lx-word-chip ${rej ? 'is-rejected' : ''}">${String(w.original_text).replace(/[&<>"']/g, '')} <span class="lx-word-pts">${rej ? '✕' : `+${Number(w.points_awarded)}`}</span></span>`;
        }).join('')}</div>`;
      } catch (_) {
        body.innerHTML = '<p class="lx-hint">No se pudo cargar el detalle.</p>';
      }
    });
  });

  // --- 6. Controlador en vivo de Sala / Partida / Podio ---
  const roomApp = document.getElementById('lexo-room-app');
  if (!roomApp) return;

  const state = window.__LEXO_INITIAL_STATE__;
  const csrf = window.__LEXO_CSRF__ || '';
  const roomCode = state.room.code;

  let currentState = state;
  let serverOffsetMs = state.server_now_ms - Date.now();
  let timerFrame = null;
  let pollTimeout = null;
  let lastViewKey = '';
  let lastResultDigest = '';
  let celebratingRoundId = null;

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));

  const apiPost = async (url, payload) => {
    const res = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrf,
      },
      body: JSON.stringify(payload),
    });
    return res.json();
  };

  const apiPostForm = async (url, formData) => {
    const res = await fetch(url, {
      method: 'POST',
      headers: {
        'X-CSRF-Token': csrf,
      },
      body: formData,
    });
    return res.json();
  };

  const pendingPhotos = { start: null, next: null };

  const promptDiceLetters = (minLen = 3) => new Promise((resolve) => {
    let dlg = document.getElementById('dice-letters-dialog');
    if (!dlg) {
      dlg = document.createElement('dialog');
      dlg.id = 'dice-letters-dialog';
      dlg.setAttribute('closedby', 'any');
      dlg.innerHTML = `
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;">
          <h1 style="margin:0;font-size:1.2rem;font-weight:900;">🎲 Letras de los dados</h1>
          <button type="button" class="lx-btn-icon" data-close-dice-dlg aria-label="Cerrar">✕</button>
        </div>
        <p class="lx-hint" style="margin:0 0 12px;">Ingresá las letras que salieron en Lexo3D para validar las palabras de esta ronda.</p>
        <form id="dice-letters-modal-form" style="display:flex;flex-direction:column;gap:12px;" autocomplete="off">
          <input id="modal-dice-letters" type="text" maxlength="30" placeholder="Ej: A E L O R S T" class="lx-input lx-input-code" autocapitalize="characters" autocomplete="off" required>
          <div id="modal-dice-error" class="lx-hint" style="color:var(--lx-crimson);font-weight:800;"></div>
          <button type="submit" class="lx-btn lx-btn-coral lx-btn-lg lx-btn-block">🚀 Confirmar e iniciar</button>
        </form>
      `;
      document.body.appendChild(dlg);
      dlg.querySelector('[data-close-dice-dlg]')?.addEventListener('click', () => dlg.close());
    }
    const form = document.getElementById('dice-letters-modal-form');
    const input = document.getElementById('modal-dice-letters');
    const errEl = document.getElementById('modal-dice-error');
    if (!dlg || !form || !input) {
      resolve(null);
      return;
    }

    input.value = '';
    if (errEl) errEl.textContent = '';

    const cleanup = () => {
      form.removeEventListener('submit', onSubmit);
      dlg.removeEventListener('close', onClose);
    };

    const onSubmit = (ev) => {
      ev.preventDefault();
      const raw = input.value.trim();
      const lettersOnly = raw.replace(/[^a-zA-ZñÑáéíóúÁÉÍÓÚüÜ]/g, '');
      if (lettersOnly.length < minLen) {
        if (errEl) errEl.textContent = `Ingresá al menos ${minLen} letras.`;
        playTone('err');
        input.focus();
        return;
      }
      cleanup();
      dlg.close();
      resolve(raw);
    };

    const onClose = () => {
      cleanup();
      resolve(null);
    };

    form.addEventListener('submit', onSubmit);
    dlg.addEventListener('close', onClose);
    dlg.showModal();
    setTimeout(() => input.focus(), 50);
  });

  const compressImageToBlob = (file, maxDim = 1000, quality = 0.8) => new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => {
      const img = new Image();
      img.onload = () => {
        let w = img.width;
        let h = img.height;
        if (w > maxDim || h > maxDim) {
          if (w >= h) {
            h = Math.round((h * maxDim) / w);
            w = maxDim;
          } else {
            w = Math.round((w * maxDim) / h);
            h = maxDim;
          }
        }
        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(img, 0, 0, w, h);
        canvas.toBlob((blob) => {
          if (blob) resolve(blob);
          else reject(new Error('No se pudo procesar la foto.'));
        }, 'image/jpeg', quality);
      };
      img.onerror = () => reject(new Error('Archivo de imagen inválido.'));
      img.src = reader.result;
    };
    reader.onerror = () => reject(new Error('No se pudo leer la imagen.'));
    reader.readAsDataURL(file);
  });

  const bindDicePhotoPicker = (inputId, previewId, msgId, key) => {
    pendingPhotos[key] = null;
    const input = document.getElementById(inputId);
    const preview = document.getElementById(previewId);
    const msg = document.getElementById(msgId);
    if (!input) return;

    input.addEventListener('change', async () => {
      const file = input.files && input.files[0];
      if (!file) {
        pendingPhotos[key] = null;
        if (preview) { preview.src = ''; preview.style.display = 'none'; }
        return;
      }
      if (msg) msg.innerHTML = '<span class="lx-hint">Procesando foto...</span>';
      try {
        const blob = await compressImageToBlob(file);
        pendingPhotos[key] = blob;
        if (preview) {
          preview.src = URL.createObjectURL(blob);
          preview.style.display = 'block';
        }
        if (msg) msg.innerHTML = '<span style="color:var(--lx-emerald);font-weight:800;">✓ Foto lista para compartir con la sala</span>';
      } catch (err) {
        pendingPhotos[key] = null;
        if (msg) msg.innerHTML = `<span style="color:var(--lx-crimson);font-weight:800;">${esc(err.message)}</span>`;
      }
    });
  };

  const renderAvatar = (p, extraClass = '') => {
    const initial = esc((p.display_name || '?').trim().charAt(0).toUpperCase());
    if (p.avatar_url) {
      return `<span class="lx-avatar ${extraClass}"><img src="${esc(p.avatar_url)}" alt="${esc(p.display_name)}" referrerpolicy="no-referrer"></span>`;
    }
    return `<span class="lx-avatar ${extraClass}" style="background:${esc(p.avatar_color || '#FF5A36')}">${initial}</span>`;
  };

  const getViewKey = (s) => {
    if (s.room.status === 'waiting') return 'lobby';
    if (s.match && s.match.status === 'finished') return `match-done-${s.match.id}`;
    if (s.round && s.round.status === 'active') return `round-active-${s.round.id}`;
    if (s.round && s.round.status === 'finished') return `round-done-${s.round.id}`;
    return 'lobby';
  };

  const renderRoomUI = (s, forceRender = false) => {
    const viewKey = getViewKey(s);
    const shouldRebuild = forceRender || viewKey !== lastViewKey;

    if (!shouldRebuild) {
      // Actualización ligera sin destruir el input o el foco durante la ronda
      if (viewKey === 'lobby') {
        updateLobbyPlayers(s);
      } else if (viewKey.startsWith('round-active-')) {
        updateLiveCounters(s);
      } else if (viewKey.startsWith('round-done-')) {
        const digest = JSON.stringify(s.round_results || []);
        if (digest !== lastResultDigest) {
          lastResultDigest = digest;
          renderRoundResultsView(s);
        }
      } else if (viewKey.startsWith('match-done-')) {
        const digest = JSON.stringify([s.match_standings || [], s.match_rounds_words || []]);
        if (digest !== lastResultDigest) {
          lastResultDigest = digest;
          renderMatchFinalView(s);
        }
      }
      return;
    }

    lastViewKey = viewKey;
    lastResultDigest = viewKey.startsWith('round-done-')
      ? JSON.stringify(s.round_results || [])
      : viewKey.startsWith('match-done-')
        ? JSON.stringify([s.match_standings || [], s.match_rounds_words || []])
        : '';
    clearInterval(timerFrame);

    if (viewKey === 'lobby') {
      renderLobbyView(s);
    } else if (viewKey.startsWith('round-active-')) {
      renderRoundActiveView(s);
    } else if (viewKey.startsWith('round-done-')) {
      renderRoundResultsView(s);
      if (celebratingRoundId !== s.round?.id) {
        celebratingRoundId = s.round?.id;
        playTone('win');
      }
    } else if (viewKey.startsWith('match-done-')) {
      renderMatchFinalView(s);
      playTone('win');
    }
  };

  const renderLobbyView = (s) => {
    const r = s.room;
    const shareUrl = `${window.location.origin}/join?code=${encodeURIComponent(r.code)}`;
    const params = new URLSearchParams(window.location.search);
    const initialInvitee = (params.get('invitado') || '').trim();
    const initialInviteeSent = params.get('invitado_ok') === '1';
    const scoringLabel = r.scoring_mode === 'length' ? '📏 Por longitud' : '🔢 Por cantidad';
    const validLabel = r.validation_mode === 'dictionary' ? '📖 Diccionario ES' : '🎲 Mesa libre';

    roomApp.innerHTML = `
      <div class="lx-room-grid">
        <div class="lx-card" style="display:flex;flex-direction:column;gap:16px;">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;">
            <div>
              <span class="lx-chip">Sala privada</span>
              <h1 style="margin:8px 0 4px;font-size:1.5rem;font-weight:900;">${esc(r.name)}</h1>
              <div class="lx-hint">Anfitrión: <strong>${esc(r.host_name)}</strong></div>
            </div>
            <span class="lx-chip lx-chip-green tabular-nums" id="lobby-count">${s.players.length}/${r.max_players}</span>
          </div>

          <div class="lx-card-soft" style="display:flex;align-items:center;justify-content:space-between;gap:14px;">
            <div>
              <div class="lx-hint" style="text-transform:uppercase;font-weight:800;">Código de sala</div>
              <div style="font-size:1.9rem;font-weight:900;letter-spacing:0.12em;color:var(--lx-amber);" class="tabular-nums">${esc(r.code)}</div>
              <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;">
                <button type="button" id="btn-copy-code" class="lx-btn lx-btn-cream lx-btn-sm">📋 Copiar enlace</button>
              </div>
            </div>
            <div class="lx-qr-box" id="lobby-qr"></div>
          </div>

          <div class="lx-card-soft" style="display:flex;flex-direction:column;gap:10px;">
            <label for="invitee-name-input" class="lx-label" style="margin:0;">💌 Invitación directa a una persona</label>
            <input id="invitee-name-input" type="text" list="lexo-users-datalist" maxlength="32" value="${esc(initialInvitee)}" placeholder="Apodo en la app (ej: Sofía)" class="lx-input" autocomplete="off">
            <div style="display:flex;flex-wrap:wrap;gap:8px;">
              <button type="button" id="btn-invite-app" class="lx-btn lx-btn-indigo lx-btn-sm">🔔 Invitar en la app</button>
              <button type="button" id="btn-invite-wa" class="lx-btn lx-btn-emerald lx-btn-sm">💬 WhatsApp</button>
              <button type="button" id="btn-invite-share" class="lx-btn lx-btn-cream lx-btn-sm">📲 Compartir</button>
            </div>
            <div id="invitee-feedback" class="lx-hint" style="font-weight:800;">${initialInviteeSent && initialInvitee ? `<span style="color:var(--lx-emerald);">✓ ¡Invitación enviada! A ${esc(initialInvitee)} le aparecerá un popup en la app.</span>` : ''}</div>
          </div>

          <div style="display:flex;flex-wrap:wrap;gap:8px;">
            <span class="lx-chip">🔄 ${r.round_count} rondas</span>
            <span class="lx-chip">⏱️ ${r.round_duration_seconds} seg</span>
            <span class="lx-chip">${scoringLabel}</span>
            <span class="lx-chip">${validLabel}</span>
            <span class="lx-chip">🔡 Mín. ${r.min_word_length} letras</span>
            <span class="lx-chip">${Number(r.sound_enabled ?? 1) === 1 ? '🔊 Con sonido (10s)' : '🔇 Sin sonido'}</span>
            ${r.theme_topic ? `<span class="lx-chip lx-chip-gold">🎯 Tema: ${esc(r.theme_topic)}</span>` : ''}
            ${Number(r.dice_control_enabled ?? 0) === 1 ? `<span class="lx-chip">${Number(r.show_dice_letters ?? 0) === 1 ? '👁️ Control + letras en pantalla' : '🛡️ Control de dados'}</span>` : ''}
            ${Number(r.remote_photo_mode ?? 0) === 1 ? `<span class="lx-chip lx-chip-green">📸 A distancia (con foto)</span>` : ''}
            ${Number(r.unique_words_mode ?? 0) === 1 ? `<span class="lx-chip">✨ Palabras únicas</span>` : ''}
          </div>
        </div>

        <div class="lx-card" style="display:flex;flex-direction:column;justify-content:space-between;gap:16px;">
          <div>
            <h2 style="margin:0 0 12px;font-size:1.1rem;font-weight:900;">Jugadores en la sala</h2>
            <div id="lobby-players-list" style="display:flex;flex-direction:column;gap:10px;"></div>
          </div>

          <div style="display:flex;flex-direction:column;gap:10px;">
            ${s.is_host && Number(r.dice_control_enabled ?? 0) === 1 ? `
              <div class="lx-field">
                <label for="host-dice-letters" class="lx-label">🎲 Letras que salieron en Lexo3D (solo vos las ves)</label>
                <input id="host-dice-letters" type="text" maxlength="30" placeholder="Ej: A E L O R S T" class="lx-input lx-input-code" autocomplete="off">
              </div>
            ` : ''}
            ${s.is_host && Number(r.remote_photo_mode ?? 0) === 1 ? `
              <div class="lx-card-soft" style="display:flex;flex-direction:column;gap:8px;">
                <label for="host-dice-photo" class="lx-label">📸 Foto de los dados de la mesa (para jugadores a distancia)</label>
                <input id="host-dice-photo" type="file" accept="image/*" capture="environment" class="lx-input" style="padding:8px;">
                <img id="host-dice-photo-preview" src="" alt="Vista previa de los dados" style="display:none;width:100%;max-height:180px;object-fit:contain;border-radius:12px;border:2px solid var(--lx-border);background:#111827;">
              </div>
            ` : ''}
            <div id="lobby-host-msg" class="lx-hint" style="text-align:center;"></div>
            ${s.is_host
              ? `<button type="button" id="btn-start-match" class="lx-btn lx-btn-coral lx-btn-lg lx-btn-block">🚀 Comenzar partida</button>`
              : `<div class="lx-card-soft" style="text-align:center;font-weight:800;">Esperando a que ${esc(r.host_name)} inicie la partida...</div>`
            }
          </div>
        </div>
      </div>
    `;

    renderQrSvg(document.getElementById('lobby-qr'), shareUrl);
    updateLobbyPlayers(s);
    if (s.is_host && Number(r.remote_photo_mode ?? 0) === 1) {
      bindDicePhotoPicker('host-dice-photo', 'host-dice-photo-preview', 'lobby-host-msg', 'start');
    }

    const buildInviteMessage = () => {
      const target = (document.getElementById('invitee-name-input')?.value || '').trim();
      const greet = target ? `¡Hola ${target}! ` : '';
      return `${greet}${r.host_name} te invita a jugar una partida de LEXO3D en la sala "${r.name}" (código ${r.code}). Entrá directo acá: ${shareUrl}`;
    };

    document.getElementById('btn-copy-code')?.addEventListener('click', (e) => {
      navigator.clipboard?.writeText(shareUrl);
      const btn = e.currentTarget;
      btn.textContent = '✓ ¡Enlace copiado!';
      setTimeout(() => { btn.textContent = '📋 Copiar enlace'; }, 1400);
    });

    document.getElementById('btn-invite-app')?.addEventListener('click', async (e) => {
      const target = (document.getElementById('invitee-name-input')?.value || '').trim();
      const fb = document.getElementById('invitee-feedback');
      if (!target) {
        if (fb) fb.innerHTML = '<span style="color:var(--lx-crimson);">Escribí o elegí el apodo de la persona primero.</span>';
        return;
      }
      const btn = e.currentTarget;
      btn.disabled = true;
      const res = await apiPost('/api/room/invite', { code: roomCode, target });
      btn.disabled = false;
      if (res.ok) {
        if (fb) fb.innerHTML = `<span style="color:var(--lx-emerald);">✓ ¡Invitación enviada! A ${esc(res.invitation.to_display_name)} le aparecerá un popup en su pantalla.</span>`;
        playTone('ok');
      } else {
        if (fb) fb.innerHTML = `<span style="color:var(--lx-crimson);">${esc(res.error || 'No se pudo enviar.')}</span>`;
        playTone('err');
      }
    });

    document.getElementById('btn-invite-wa')?.addEventListener('click', () => {
      const msg = buildInviteMessage();
      window.open(`https://wa.me/?text=${encodeURIComponent(msg)}`, '_blank', 'noopener');
    });

    document.getElementById('btn-invite-share')?.addEventListener('click', async (e) => {
      const msg = buildInviteMessage();
      if (navigator.share) {
        try {
          await navigator.share({ title: `Invitación a ${r.name} · LEXO3D`, text: msg, url: shareUrl });
          return;
        } catch (_) {
          // Si cancela el diálogo nativo, no hace falta copiar
          return;
        }
      }
      navigator.clipboard?.writeText(msg);
      const btn = e.currentTarget;
      btn.textContent = '✓ ¡Invitación copiada!';
      setTimeout(() => { btn.textContent = '📲 Compartir invitación'; }, 1600);
    });

    document.getElementById('btn-start-match')?.addEventListener('click', async (e) => {
      const btn = e.currentTarget;
      const inputEl = document.getElementById('host-dice-letters');
      let diceLetters = (inputEl?.value || '').trim();
      const needsDice = Number(r.dice_control_enabled ?? 0) === 1;
      const minLen = Number(r.min_word_length || 3);

      if (needsDice && diceLetters.replace(/[^a-zA-ZñÑáéíóúÁÉÍÓÚüÜ]/g, '').length < minLen) {
        const entered = await promptDiceLetters(minLen);
        if (!entered) return;
        diceLetters = entered;
        if (inputEl) inputEl.value = entered;
      }

      const needsPhoto = Number(r.remote_photo_mode ?? 0) === 1;
      if (needsPhoto && !pendingPhotos.start) {
        document.getElementById('lobby-host-msg').innerHTML = `<span style="color:var(--lx-crimson);font-weight:800;">Sacá o elegí una foto de los dados antes de comenzar.</span>`;
        playTone('err');
        return;
      }

      btn.disabled = true;
      let res;
      if (pendingPhotos.start) {
        const fd = new FormData();
        fd.append('code', roomCode);
        fd.append('dice_letters', diceLetters);
        fd.append('dice_photo', pendingPhotos.start, 'dados.jpg');
        res = await apiPostForm('/api/room/start', fd);
      } else {
        res = await apiPost('/api/room/start', { code: roomCode, dice_letters: diceLetters });
      }
      if (!res.ok) {
        document.getElementById('lobby-host-msg').innerHTML = `<span style="color:var(--lx-crimson);font-weight:800;">${esc(res.error)}</span>`;
        btn.disabled = false;
        playTone('err');
      } else {
        pendingPhotos.start = null;
        await pollState(true);
      }
    });
  };

  const updateLobbyPlayers = (s) => {
    const list = document.getElementById('lobby-players-list');
    const count = document.getElementById('lobby-count');
    if (count) count.textContent = `${s.players.length}/${s.room.max_players}`;
    if (!list) return;

    list.innerHTML = s.players.map((p) => {
      const onlineDot = p.connection_state === 'online'
        ? `<span style="color:var(--lx-emerald);font-weight:800;font-size:0.78rem;">● En línea</span>`
        : `<span style="color:var(--lx-muted);font-weight:800;font-size:0.78rem;">○ Reconectando</span>`;
      const hostBadge = Number(p.is_host) === 1
        ? `<span class="lx-chip lx-chip-gold" style="padding:2px 8px;font-size:0.68rem;">ANFITRIÓN</span>`
        : '';
      return `
        <div class="lx-card-soft" style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px;">
          <div style="display:flex;align-items:center;gap:10px;">
            ${renderAvatar(p)}
            <div>
              <div style="font-weight:900;font-size:0.95rem;display:flex;align-items:center;gap:6px;">
                ${esc(p.display_name)} ${hostBadge}
              </div>
              <div class="lx-hint">${Number(p.stars_total)} ★ · ${Number(p.experience_total)} XP</div>
            </div>
          </div>
          ${onlineDot}
        </div>
      `;
    }).join('');

    const startBtn = document.getElementById('btn-start-match');
    const msg = document.getElementById('lobby-host-msg');
    if (startBtn && msg) {
      if (s.players.length < 2) {
        startBtn.disabled = true;
        msg.textContent = 'Esperando al menos 2 jugadores en la sala para comenzar.';
      } else {
        startBtn.disabled = false;
        msg.textContent = '¡Sala lista! Ya pueden comenzar la partida con Lexo3D.';
      }
    }
  };

  const renderRoundActiveView = (s) => {
    const r = s.room;
    const m = s.match;
    const round = s.round;
    const isPractice = Number(r.max_players) === 1;
    const totalWords = s.my_words.length;
    const totalPts = s.my_words.reduce((acc, w) => acc + Number(w.points_awarded || 0), 0);

    roomApp.innerHTML = `
      <div style="max-width:680px;margin:0 auto;display:flex;flex-direction:column;gap:14px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
          <span class="lx-chip">${isPractice ? '🎯 Práctica individual' : `Ronda ${round.round_number} de ${m.round_count_snapshot}`}</span>
          ${m.theme_topic_snapshot ? `<span class="lx-chip lx-chip-gold">🎯 Tema: ${esc(m.theme_topic_snapshot)}</span>` : ''}
          ${round.has_dice_control ? `<span class="lx-chip">🛡️ Control de dados</span>` : ''}
          ${isPractice ? '' : '<div id="live-rivals" style="display:flex;align-items:center;gap:6px;"></div>'}
          <span class="lx-chip tabular-nums" id="live-score-chip">${totalWords} palabras · ${totalPts} pts</span>
        </div>

        <div class="lx-card lx-timer-box">
          <div class="lx-hint" style="text-transform:uppercase;font-weight:800;margin-bottom:6px;">${isPractice ? 'Practicá con Lexo3D' : 'Formá palabras con Lexo 3D'}</div>
          <div id="live-timer" class="lx-timer-value tabular-nums">--:--</div>
          <div class="lx-progress-track" style="margin-top:12px;">
            <div id="live-timer-bar" class="lx-progress-fill" style="width:100%;"></div>
          </div>
        </div>

        ${round.dice_letters ? `
          <div class="lx-card" style="padding:12px;text-align:center;">
            <div class="lx-hint" style="font-weight:800;text-transform:uppercase;margin-bottom:8px;">🎲 Letras de esta ronda</div>
            <div class="lx-dice-rack">
              ${Array.from(String(round.dice_letters)).map((ch) => `<span class="lx-die-tile">${esc(ch)}</span>`).join('')}
            </div>
          </div>
        ` : ''}

        ${round.dice_photo_url ? `
          <div class="lx-card" style="padding:12px;text-align:center;">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
              <span class="lx-hint" style="font-weight:800;text-transform:uppercase;">📸 Dados de la mesa</span>
              <button type="button" class="lx-btn lx-btn-cream lx-btn-sm" data-zoom-photo="${esc(round.dice_photo_url)}">🔍 Ampliar</button>
            </div>
            <img src="${esc(round.dice_photo_url)}" alt="Foto de los dados de la ronda" data-zoom-photo="${esc(round.dice_photo_url)}" style="width:100%;max-height:240px;object-fit:contain;border-radius:12px;cursor:zoom-in;background:#111827;">
          </div>
        ` : ''}

        <div class="lx-card" style="padding:16px;">
          <form id="word-submit-form" style="display:flex;gap:10px;" autocomplete="off">
            <input
              id="word-input"
              type="text"
              inputmode="text"
              autocapitalize="characters"
              autocomplete="off"
              autocorrect="off"
              spellcheck="false"
              placeholder="Escribí una palabra y presioná Enter..."
              aria-label="Escribir palabra"
              class="lx-input"
              style="font-size:1.15rem;font-weight:900;text-transform:uppercase;letter-spacing:0.06em;"
            />
            <button type="submit" class="lx-btn lx-btn-coral" style="padding:0 22px;font-size:1.3rem;" aria-label="Agregar palabra">↵</button>
          </form>
          <div id="word-feedback" aria-live="polite" style="min-height:22px;margin-top:8px;font-size:0.85rem;font-weight:800;"></div>
        </div>

        <div class="lx-card" style="display:flex;flex-direction:column;gap:10px;">
          <div style="display:flex;justify-content:space-between;align-items:center;">
            <span class="lx-hint" style="text-transform:uppercase;font-weight:800;">Tus palabras registradas</span>
            ${isPractice ? '' : '<span class="lx-hint">🔒 Ocultas a rivales hasta el cierre</span>'}
          </div>
          <div id="my-words-list" class="lx-word-chips"></div>
        </div>
      </div>
    `;

    updateLiveCounters(s);
    renderMyWordsChips(s.my_words);
    document.querySelectorAll('[data-zoom-photo]').forEach((el) => {
      el.addEventListener('click', () => {
        const url = el.getAttribute('data-zoom-photo');
        const zoomImg = document.getElementById('photo-zoom-img');
        const zoomDlg = document.getElementById('photo-zoom-dialog');
        if (zoomImg && url) zoomImg.src = url;
        zoomDlg?.showModal?.();
      });
    });

    const input = document.getElementById('word-input');
    const form = document.getElementById('word-submit-form');
    const feedback = document.getElementById('word-feedback');

    setTimeout(() => input?.focus(), 60);

    let submitting = false;
    form?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!input || submitting) return;
      const raw = input.value.trim();
      if (!raw) return;

      submitting = true;
      const res = await apiPost('/api/round/word', {
        round_id: round.id,
        word: raw,
      });
      submitting = false;

      if (res.ok) {
        currentState.my_words.unshift(res.word);
        renderMyWordsChips(currentState.my_words, true);
        updateLiveCounters(currentState);
        feedback.style.color = 'var(--lx-emerald)';
        feedback.textContent = `✓ "${res.word.original_text}" sumó +${res.word.points_awarded} pts`;
        input.value = '';
        input.focus();
        playTone('pop');
        vibrate(25);
      } else {
        form.classList.remove('lx-animate-shake');
        void form.offsetWidth;
        form.classList.add('lx-animate-shake');
        feedback.style.color = 'var(--lx-crimson)';
        feedback.textContent = `✕ ${res.error}`;
        input.select();
        input.focus();
        playTone('err');
        vibrate([45, 35, 45]);
      }
    });

    const totalDurationMs = Number(m.round_duration_snapshot) * 1000;
    const endsAtMs = Number(round.ends_at_ms);
    const roomSoundEnabled = Number(r.sound_enabled ?? 1) === 1;
    let lastTickSec = null;

    const tick = () => {
      const nowServer = Date.now() + serverOffsetMs;
      const remMs = Math.max(0, endsAtMs - nowServer);
      const sec = Math.ceil(remMs / 1000);
      const mm = String(Math.floor(sec / 60)).padStart(2, '0');
      const ss = String(sec % 60).padStart(2, '0');

      const timerEl = document.getElementById('live-timer');
      const timerBox = timerEl?.closest('.lx-timer-box');
      const barEl = document.getElementById('live-timer-bar');
      if (timerEl && barEl) {
        timerEl.textContent = `${mm}:${ss}`;
        const pct = Math.max(0, Math.min(100, (remMs / totalDurationMs) * 100));
        barEl.style.width = `${pct}%`;

        timerEl.classList.remove('is-warning', 'is-urgent');
        timerBox?.classList.remove('is-urgent');
        if (sec <= 10) {
          timerEl.classList.add('is-urgent');
          timerBox?.classList.add('is-urgent');
          barEl.style.background = '#EF4444';
          if (roomSoundEnabled && sec >= 1 && sec !== lastTickSec) {
            lastTickSec = sec;
            playTone('tick', sec);
          }
        } else if (sec <= 20) {
          timerEl.classList.add('is-warning');
          barEl.style.background = '#F59E0B';
        } else {
          barEl.style.background = 'var(--lx-indigo)';
        }
      }

      if (remMs <= 0) {
        clearInterval(timerFrame);
        if (roomSoundEnabled) playTone('timeup');
        vibrate([120, 60, 180]);
        if (feedback) {
          feedback.style.color = 'var(--lx-indigo)';
          feedback.textContent = '⏱️ ¡Tiempo! Calculando resultados de la ronda...';
        }
        setTimeout(() => pollState(true), 350);
      }
    };

    tick();
    timerFrame = setInterval(tick, 200);
  };

  const updateLiveCounters = (s) => {
    const rivalsEl = document.getElementById('live-rivals');
    if (rivalsEl && Number(s.room.max_players) !== 1) {
      if (s.round && typeof s.round.lexito_live_words === 'number') {
        const lvl = s.round.lexito_level_label ? ` (${esc(s.round.lexito_level_label)})` : '';
        rivalsEl.innerHTML = `<span class="lx-chip lx-chip-gold tabular-nums">🤖 Lexito${lvl} · ${s.round.lexito_live_words} pal.</span>`;
      } else {
        rivalsEl.innerHTML = s.players.map((p) => {
          const opacity = p.connection_state === 'online' ? '1' : '0.45';
          return `<span title="${esc(p.display_name)}" style="opacity:${opacity};">${renderAvatar(p, 'lx-avatar-sm')}</span>`;
        }).join('');
      }
    }
    const chip = document.getElementById('live-score-chip');
    if (chip && s.my_words) {
      const pts = s.my_words.reduce((acc, w) => acc + Number(w.points_awarded || 0), 0);
      chip.textContent = `${s.my_words.length} palabras · ${pts} pts`;
    }
  };

  const renderMyWordsChips = (words, animateFirst = false) => {
    const list = document.getElementById('my-words-list');
    if (!list) return;
    if (!words.length) {
      list.innerHTML = `<span class="lx-hint">Todavía no registraste palabras en esta ronda. ¡Arrancá ya!</span>`;
      return;
    }
    list.innerHTML = words.map((w, idx) => `
      <span class="lx-word-chip ${animateFirst && idx === 0 ? 'lx-animate-pop' : ''}">
        ${esc(w.original_text)}
        <span class="lx-word-pts">+${Number(w.points_awarded)}</span>
      </span>
    `).join('');
  };

  const renderRoundResultsView = (s) => {
    const round = s.round;
    const m = s.match;
    const results = s.round_results || [];
    const myId = Number(window.__LEXO_USER_ID__);

    // Encontrar la palabra más larga de la ronda
    let gem = null;
    results.forEach((r) => {
      (r.words || []).forEach((w) => {
        if (w.validation_status === 'valid' && (!gem || Number(w.letter_count) > Number(gem.letter_count))) {
          gem = { ...w, player: r.display_name };
        }
      });
    });

    roomApp.innerHTML = `
      <div style="max-width:780px;margin:0 auto;display:flex;flex-direction:column;gap:16px;">
        <div class="lx-card" style="text-align:center;">
          <span class="lx-chip lx-chip-gold">Ronda ${round.round_number} de ${m.round_count_snapshot} finalizada</span>
          ${round.lexito_level_label ? `<span class="lx-chip" style="margin-left:6px;">🤖 Lexito: ${esc(round.lexito_level_label)}</span>` : ''}
          <h1 style="margin:8px 0 4px;font-size:1.6rem;font-weight:900;">Resultados de la ronda</h1>
          ${gem ? `<p class="lx-hint" style="margin:0;">🏅 Joya de la ronda: <strong>"${esc(gem.original_text)}"</strong> (${gem.letter_count} letras) por ${esc(gem.player)}</p>` : ''}
        </div>

        <div id="round-results-cards" style="display:flex;flex-direction:column;gap:12px;">
          ${results.map((r) => {
            const winTag = Number(r.is_winner) === 1 ? `<span class="lx-chip lx-chip-gold">👑 Ganador de ronda</span>` : '';
            const isOpponent = Number(r.user_id) !== myId;
            const wordsHtml = (r.words || []).map((w) => {
              const rej = w.validation_status === 'rejected';
              const rivalVotes = Number(w.rival_votes || 0);
              const reqVotes = Number(w.required_votes || 1);
              const is2p = Boolean(w.is_2p_claim);
              const iVoted = Array.isArray(w.reject_voter_ids) && w.reject_voter_ids.map(Number).includes(myId);
              const disputed = !rej && rivalVotes > 0;
              const cls = rej ? 'is-rejected' : (disputed ? 'is-disputed' : '');

              if (isOpponent) {
                let badge = `+${w.points_awarded}`;
                let title = 'Tocá para reclamar si usó letras que no estaban en los dados';
                if (rej) {
                  badge = '✕';
                  title = iVoted ? 'Tocá para retirar tu voto de rechazo' : 'Palabra rechazada';
                } else if (disputed) {
                  badge = is2p ? '⚠️ Reclamada' : `⚠️ ${rivalVotes}/${reqVotes}`;
                  title = iVoted ? 'Tocá para retirar tu reclamo' : 'Tocá para apoyar el rechazo';
                }
                return `<button type="button" data-toggle-word="${w.id}" data-round-id="${round.id}" title="${esc(title)}" class="lx-word-chip ${cls}" style="cursor:pointer;">
                  ${esc(w.original_text)} <span class="lx-word-pts">${badge}</span>
                </button>`;
              }

              if (disputed) {
                return `<button type="button" data-toggle-word="${w.id}" data-round-id="${round.id}" title="Reclamada: tocá para aceptar que es incorrecta" class="lx-word-chip is-disputed" style="cursor:pointer;">
                  ${esc(w.original_text)} <span class="lx-word-pts">⚠️ Aceptar rechazo</span>
                </button>`;
              }
              if (rej && w.author_accepted) {
                return `<button type="button" data-toggle-word="${w.id}" data-round-id="${round.id}" title="Tocá para deshacer tu aceptación" class="lx-word-chip is-rejected" style="cursor:pointer;">
                  ${esc(w.original_text)} <span class="lx-word-pts">✕</span>
                </button>`;
              }
              return `<span class="lx-word-chip ${cls}">${esc(w.original_text)} <span class="lx-word-pts">${rej ? '✕' : `+${w.points_awarded}`}</span></span>`;
            }).join('');

            return `
              <div class="lx-card" style="${Number(r.is_winner) === 1 ? 'border-color:var(--lx-amber);' : ''}">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:10px;">
                  <div style="display:flex;align-items:center;gap:10px;">
                    <span style="font-size:1.2rem;font-weight:900;width:28px;">${r.position}º</span>
                    ${renderAvatar(r)}
                    <div>
                      <div style="font-weight:900;">${esc(r.display_name)} ${winTag}</div>
                      <div class="lx-hint">${r.valid_word_count} palabras válidas</div>
                    </div>
                  </div>
                  <div style="font-size:1.35rem;font-weight:900;color:var(--lx-indigo);" class="tabular-nums">${r.competitive_points} pts</div>
                </div>
                <div class="lx-word-chips">${wordsHtml || '<span class="lx-hint">Sin palabras registradas.</span>'}</div>
              </div>
            `;
          }).join('')}
        </div>

        <div class="lx-hint" style="text-align:center;">💡 Tocá una palabra rival para reclamarla. Con 2 jugadores la confirma el autor; con 3 o más se anula por mayoría.</div>

        <div style="display:flex;flex-direction:column;gap:10px;">
          ${s.is_host && Number(m.dice_control_snapshot ?? 0) === 1 ? `
            <div class="lx-field">
              <label for="next-round-dice-letters" class="lx-label">🎲 Letras de los dados para la Ronda ${Number(round.round_number) + 1}</label>
              <input id="next-round-dice-letters" type="text" maxlength="30" placeholder="Ej: A E L O R S T" class="lx-input lx-input-code" autocomplete="off">
            </div>
          ` : ''}
          ${s.is_host && Number(m.remote_photo_snapshot ?? 0) === 1 ? `
            <div class="lx-card-soft" style="display:flex;flex-direction:column;gap:8px;">
              <label for="next-round-dice-photo" class="lx-label">📸 Nueva foto de los dados para la Ronda ${Number(round.round_number) + 1}</label>
              <input id="next-round-dice-photo" type="file" accept="image/*" capture="environment" class="lx-input" style="padding:8px;">
              <img id="next-round-dice-photo-preview" src="" alt="Vista previa de los dados" style="display:none;width:100%;max-height:180px;object-fit:contain;border-radius:12px;border:2px solid var(--lx-border);background:#111827;">
            </div>
          ` : ''}
          <div id="round-next-msg" class="lx-hint" style="text-align:center;"></div>
          ${s.is_host
            ? `<button type="button" id="btn-next-round" class="lx-btn lx-btn-coral lx-btn-lg lx-btn-block">⚡ Iniciar Ronda ${Number(round.round_number) + 1}</button>`
            : `<div class="lx-card-soft" style="text-align:center;font-weight:800;">Esperando al anfitrión para iniciar la Ronda ${Number(round.round_number) + 1}...</div>`
          }
        </div>
      </div>
    `;

    attachRoundResultListeners(round.id);
  };

  const attachToggleWordListeners = () => {
    document.querySelectorAll('[data-toggle-word]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const wordId = Number(btn.getAttribute('data-toggle-word'));
        const roundId = Number(btn.getAttribute('data-round-id'));
        btn.disabled = true;
        const res = await apiPost('/api/round/toggle-word', { round_id: roundId, word_id: wordId });
        if (res.ok) {
          await pollState(true, true);
        } else {
          btn.disabled = false;
        }
      });
    });
  };

  const attachRoundResultListeners = (roundId) => {
    attachToggleWordListeners();
    if (currentState?.is_host && Number(currentState?.match?.remote_photo_snapshot ?? 0) === 1) {
      bindDicePhotoPicker('next-round-dice-photo', 'next-round-dice-photo-preview', 'round-next-msg', 'next');
    }

    document.getElementById('btn-next-round')?.addEventListener('click', async (e) => {
      const btn = e.currentTarget;
      const inputEl = document.getElementById('next-round-dice-letters');
      let diceLetters = (inputEl?.value || '').trim();
      const needsDice = Number(currentState?.match?.dice_control_snapshot ?? 0) === 1;
      const minLen = Number(currentState?.match?.min_word_length_snapshot || 3);

      if (needsDice && diceLetters.replace(/[^a-zA-ZñÑáéíóúÁÉÍÓÚüÜ]/g, '').length < minLen) {
        const entered = await promptDiceLetters(minLen);
        if (!entered) return;
        diceLetters = entered;
        if (inputEl) inputEl.value = entered;
      }

      const needsPhoto = Number(currentState?.match?.remote_photo_snapshot ?? 0) === 1;
      if (needsPhoto && !pendingPhotos.next) {
        const msg = document.getElementById('round-next-msg');
        if (msg) msg.innerHTML = `<span style="color:var(--lx-crimson);font-weight:800;">Sacá o elegí una foto de los dados para la nueva ronda.</span>`;
        playTone('err');
        return;
      }

      btn.disabled = true;
      let res;
      if (pendingPhotos.next) {
        const fd = new FormData();
        fd.append('match_id', String(currentState.match.id));
        fd.append('dice_letters', diceLetters);
        fd.append('dice_photo', pendingPhotos.next, 'dados.jpg');
        res = await apiPostForm('/api/round/next', fd);
      } else {
        res = await apiPost('/api/round/next', { match_id: currentState.match.id, dice_letters: diceLetters });
      }
      if (res.ok) {
        pendingPhotos.next = null;
        await pollState(true);
      } else {
        const msg = document.getElementById('round-next-msg');
        if (msg) msg.innerHTML = `<span style="color:var(--lx-crimson);font-weight:800;">${esc(res.error || 'No se pudo iniciar la ronda.')}</span>`;
        btn.disabled = false;
      }
    });
  };

  const renderMatchFinalView = (s) => {
    const standings = s.match_standings || [];
    const m = s.match;
    const isPractice = Number(s.room.max_players) === 1;

    if (isPractice) {
      const me = standings[0] || { valid_word_count: 0, competitive_points: 0, experience_earned: 5 };
      const words = s.my_words || [];
      let longest = null;
      words.forEach((w) => {
        if (!longest || Number(w.letter_count) > Number(longest.letter_count)) longest = w;
      });

      roomApp.innerHTML = `
        <div style="max-width:680px;margin:0 auto;display:flex;flex-direction:column;gap:16px;">
          <div class="lx-card" style="text-align:center;">
            <span class="lx-chip lx-chip-gold">¡PRÁCTICA COMPLETADA!</span>
            <h1 style="margin:8px 0 4px;font-size:1.75rem;font-weight:900;">Resumen de entrenamiento</h1>
            <div class="lx-hint">${Number(m.round_duration_snapshot)} seg · ${m.scoring_mode_snapshot === 'length' ? 'Por longitud' : 'Por cantidad'}</div>
          </div>

          <div class="lx-card" style="display:flex;justify-content:space-around;text-align:center;flex-wrap:wrap;gap:12px;">
            <div><div class="lx-stat-num tabular-nums">${me.valid_word_count}</div><div class="lx-stat-label">Palabras</div></div>
            <div><div class="lx-stat-num tabular-nums" style="color:var(--lx-amber);">${me.competitive_points}</div><div class="lx-stat-label">Puntos</div></div>
            <div><div class="lx-stat-num tabular-nums" style="color:var(--lx-emerald);">+${me.experience_earned} XP</div><div class="lx-stat-label">Entrenamiento</div></div>
          </div>

          ${longest ? `
            <div class="lx-card-soft" style="text-align:center;font-weight:800;">
              🏅 Tu mejor palabra: <strong>"${esc(longest.original_text)}"</strong> (${longest.letter_count} letras)
            </div>
          ` : ''}

          <div class="lx-card">
            <h2 style="margin:0 0 10px;font-size:1rem;font-weight:900;">Tus palabras (${words.length})</h2>
            <div class="lx-word-chips">
              ${words.length ? words.map((w) => `<span class="lx-word-chip">${esc(w.original_text)} <span class="lx-word-pts">+${w.points_awarded}</span></span>`).join('') : '<span class="lx-hint">No registraste palabras en esta práctica.</span>'}
            </div>
          </div>

          <form action="/practice/start" method="post" style="display:flex;flex-direction:column;gap:10px;">
            <input type="hidden" name="csrf_token" value="${esc(csrf)}">
            <input type="hidden" name="round_duration_seconds" value="${Number(m.round_duration_snapshot)}">
            <input type="hidden" name="scoring_mode" value="${esc(m.scoring_mode_snapshot)}">
            <input type="hidden" name="validation_mode" value="${esc(m.validation_mode_snapshot)}">
            <input type="hidden" name="min_word_length" value="${Number(m.min_word_length_snapshot)}">
            <input type="hidden" name="sound_enabled" value="${Number(s.room.sound_enabled ?? 1)}">
            <button type="submit" class="lx-btn lx-btn-coral lx-btn-lg lx-btn-block">🔄 Practicar otra vez</button>
            <a href="/" class="lx-btn lx-btn-cream lx-btn-block">🏠 Volver al inicio</a>
          </form>
        </div>
      `;
      return;
    }

    const p1 = standings[0];
    const p2 = standings[1];
    const p3 = standings[2];
    const unlocked = s.unlocked_achievements || [];

    const myStanding = standings.find((st) => Number(st.user_id) === Number(window.__LEXO_USER_ID__));

    roomApp.innerHTML = `
      <div style="max-width:740px;margin:0 auto;display:flex;flex-direction:column;gap:16px;">
        <div class="lx-card" style="text-align:center;">
          <span class="lx-chip lx-chip-gold">¡PARTIDA FINALIZADA!</span>
          <h1 style="margin:8px 0 4px;font-size:1.75rem;font-weight:900;">Podio de la Sala</h1>
          <div class="lx-hint">${esc(s.room.name)} · ${m.round_count_snapshot} rondas</div>

          <div class="lx-podium">
            <div class="lx-podium-col">
              ${p2 ? `${renderAvatar(p2)}<div style="font-weight:900;font-size:0.9rem;margin-top:4px;">${esc(p2.display_name)}</div><div class="lx-hint">${p2.rounds_won}R · ${p2.competitive_points} pts</div>` : '<div class="lx-hint">—</div>'}
              <div class="lx-podium-step lx-podium-2" style="margin-top:8px;">2º</div>
            </div>
            <div class="lx-podium-col">
              ${p1 ? `<div style="font-size:1.5rem;line-height:1;">👑</div>${renderAvatar(p1, 'lx-avatar-lg')}<div style="font-weight:900;font-size:1rem;margin-top:4px;">${esc(p1.display_name)}</div><div style="font-size:0.82rem;font-weight:800;color:var(--lx-coral);">${p1.rounds_won}R · ${p1.competitive_points} pts</div>` : ''}
              <div class="lx-podium-step lx-podium-1" style="margin-top:8px;">1º <span style="font-size:0.75rem;">+1 ★</span></div>
            </div>
            <div class="lx-podium-col">
              ${p3 ? `${renderAvatar(p3)}<div style="font-weight:900;font-size:0.9rem;margin-top:4px;">${esc(p3.display_name)}</div><div class="lx-hint">${p3.rounds_won}R · ${p3.competitive_points} pts</div>` : '<div class="lx-hint">—</div>'}
              <div class="lx-podium-step lx-podium-3" style="margin-top:8px;">3º</div>
            </div>
          </div>
        </div>

        ${myStanding ? `
          <div class="lx-card" style="display:flex;justify-content:space-around;text-align:center;flex-wrap:wrap;gap:12px;">
            <div><div class="lx-stat-num" style="color:var(--lx-indigo);">${myStanding.final_position}º</div><div class="lx-stat-label">Tu puesto</div></div>
            <div><div class="lx-stat-num">${myStanding.valid_word_count}</div><div class="lx-stat-label">Palabras válidas</div></div>
            <div><div class="lx-stat-num" style="color:var(--lx-emerald);">+${myStanding.experience_earned} XP</div><div class="lx-stat-label">Experiencia</div></div>
            <div><div class="lx-stat-num" style="color:var(--lx-amber);">+${myStanding.stars_earned} ★</div><div class="lx-stat-label">Estrellas</div></div>
          </div>
        ` : ''}

        ${unlocked.length ? `
          <div class="lx-card">
            <h2 style="margin:0 0 10px;font-size:1rem;font-weight:900;">🎖️ Nuevos logros desbloqueados</h2>
            <div style="display:flex;flex-wrap:wrap;gap:10px;">
              ${unlocked.map((a) => `
                <div class="lx-card-soft" style="display:flex;align-items:center;gap:10px;">
                  <span style="font-size:1.5rem;">${esc(a.icon)}</span>
                  <div>
                    <div style="font-weight:900;font-size:0.9rem;">${esc(a.name)}</div>
                    <div class="lx-hint">+${a.reward_experience} XP · +${a.reward_stars} ★</div>
                  </div>
                </div>
              `).join('')}
            </div>
          </div>
        ` : ''}

        <div class="lx-card">
          <h2 style="margin:0 0 10px;font-size:1rem;font-weight:900;">Tabla completa</h2>
          <div class="lx-table-wrap">
            <table class="lx-table">
              <thead><tr><th>#</th><th>Jugador</th><th>Rondas</th><th>Palabras</th><th>Puntos</th></tr></thead>
              <tbody>
                ${standings.map((st) => `
                  <tr>
                    <td>${st.final_position}º</td>
                    <td><div style="display:flex;align-items:center;gap:8px;">${renderAvatar(st, 'lx-avatar-sm')} ${esc(st.display_name)}</div></td>
                    <td class="tabular-nums">${st.rounds_won}</td>
                    <td class="tabular-nums">${st.valid_word_count}</td>
                    <td class="tabular-nums">${st.competitive_points}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>

        ${(s.match_rounds_words || []).length ? `
          <div class="lx-card" style="display:flex;flex-direction:column;gap:14px;">
            <div>
              <h2 style="margin:0 0 4px;font-size:1rem;font-weight:900;">📝 Palabras por participante</h2>
              <p class="lx-hint" style="margin:0;">Si un contrario usó letras que no estaban en los dados, tocá su palabra para rechazarla.</p>
            </div>
            ${(s.match_rounds_words || []).map((rd) => `
              <div style="display:flex;flex-direction:column;gap:10px;">
                ${(s.match_rounds_words.length > 1) ? `<div class="lx-chip" style="align-self:flex-start;">Ronda ${rd.round_number}</div>` : ''}
                ${rd.players.map((p) => {
                  const isOpponent = Number(p.user_id) !== Number(window.__LEXO_USER_ID__);
                  const chips = (p.words || []).map((w) => {
                    const rej = w.validation_status === 'rejected';
                    if (isOpponent) {
                      return `<button type="button" data-toggle-word="${w.id}" data-round-id="${rd.round_id}" title="${rej ? 'Tocá para restaurar palabra' : 'Tocá para rechazar si usó letras que no estaban en los dados'}" class="lx-word-chip ${rej ? 'is-rejected' : ''}" style="cursor:pointer;">
                        ${esc(w.original_text)} <span class="lx-word-pts">${rej ? '✕' : `+${w.points_awarded}`}</span>
                      </button>`;
                    }
                    return `<span class="lx-word-chip ${rej ? 'is-rejected' : ''}">${esc(w.original_text)} <span class="lx-word-pts">${rej ? '✕' : `+${w.points_awarded}`}</span></span>`;
                  }).join('');
                  return `
                    <div class="lx-card-soft" style="display:flex;flex-direction:column;gap:8px;">
                      <div style="display:flex;align-items:center;gap:8px;font-weight:900;font-size:0.92rem;">
                        ${renderAvatar(p, 'lx-avatar-sm')}
                        <span>${esc(p.display_name)}</span>
                        <span class="lx-hint">(${p.words.filter((w) => w.validation_status === 'valid').length} válidas)</span>
                      </div>
                      <div class="lx-word-chips">${chips || '<span class="lx-hint">Sin palabras registradas.</span>'}</div>
                    </div>
                  `;
                }).join('')}
              </div>
            `).join('')}
          </div>
        ` : ''}

        <div style="display:flex;flex-direction:column;gap:10px;">
          ${s.is_host
            ? `<button type="button" id="btn-rematch" class="lx-btn lx-btn-coral lx-btn-lg lx-btn-block">🔥 Revancha en esta sala</button>`
            : `<div class="lx-card-soft" style="text-align:center;font-weight:800;">El anfitrión puede abrir una revancha en esta misma sala.</div>`
          }
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
            <button type="button" id="btn-share-card" class="lx-btn lx-btn-amber">📤 Compartir resultado</button>
            <a href="/" class="lx-btn lx-btn-cream">🏠 Volver al inicio</a>
          </div>
        </div>
      </div>
    `;

    attachToggleWordListeners();

    document.getElementById('btn-rematch')?.addEventListener('click', async (e) => {
      e.currentTarget.disabled = true;
      const res = await apiPost('/api/room/rematch', { code: roomCode });
      if (res.ok) await pollState(true);
      else e.currentTarget.disabled = false;
    });

    document.getElementById('btn-share-card')?.addEventListener('click', () => openShareCardModal(s));
  };

  // --- 7. Generador de Tarjeta Viral Compartible en Canvas ---
  const openShareCardModal = (s) => {
    const dialog = document.getElementById('share-dialog');
    const canvas = document.getElementById('share-canvas');
    if (!dialog || !canvas) return;

    const ctx = canvas.getContext('2d');
    const W = canvas.width;
    const H = canvas.height;

    // Fondo índigo arcade con fichas decorativas
    ctx.fillStyle = '#141226';
    ctx.fillRect(0, 0, W, H);

    ctx.fillStyle = '#FF5A36';
    ctx.beginPath();
    ctx.roundRect(40, 44, 58, 58, 14);
    ctx.fill();
    ctx.fillStyle = '#FFFFFF';
    ctx.font = '900 34px system-ui, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText('L', 69, 85);

    ctx.textAlign = 'left';
    ctx.font = '900 34px system-ui, sans-serif';
    ctx.fillText('LEXO', 112, 85);

    ctx.fillStyle = '#ABA5C9';
    ctx.font = '700 20px system-ui, sans-serif';
    ctx.fillText(`${s.room.name} · ${s.room.code}`, 42, 136);

    ctx.fillStyle = '#FFB800';
    ctx.font = '900 32px system-ui, sans-serif';
    ctx.fillText('PODIO DE LA SALA', 42, 195);

    const standings = (s.match_standings || []).slice(0, 5);
    standings.forEach((st, i) => {
      const y = 230 + i * 76;
      ctx.fillStyle = i === 0 ? '#2A234E' : '#1F1C38';
      ctx.beginPath();
      ctx.roundRect(42, y, W - 84, 62, 16);
      ctx.fill();

      if (i === 0) {
        ctx.strokeStyle = '#FFB800';
        ctx.lineWidth = 3;
        ctx.stroke();
      }

      ctx.fillStyle = i === 0 ? '#FFB800' : '#FFFFFF';
      ctx.font = '900 24px system-ui, sans-serif';
      ctx.fillText(`${st.final_position}º  ${st.display_name}`, 64, y + 39);

      ctx.textAlign = 'right';
      ctx.fillStyle = '#10B981';
      ctx.fillText(`${st.competitive_points} pts`, W - 64, y + 39);
      ctx.textAlign = 'left';
    });

    ctx.fillStyle = '#ABA5C9';
    ctx.font = '700 18px system-ui, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText('El desafío de las palabras · Lexo 3D', W / 2, H - 36);

    const dlBtn = document.getElementById('btn-download-share');
    if (dlBtn) {
      dlBtn.href = canvas.toDataURL('image/png');
      dlBtn.download = `lexo-${s.room.code}.png`;
    }

    dialog.showModal();
  };

  // --- 8. Loop de Polling Adaptativo ---
  const nextIntervalMs = (s) => {
    if (s.round && s.round.status === 'active') return 3000;
    return 2500;
  };

  const pollState = async (immediate = false, forceRender = false) => {
    clearTimeout(pollTimeout);
    try {
      const res = await fetch(`/api/room/state?code=${encodeURIComponent(roomCode)}`, {
        cache: 'no-store',
      });
      const json = await res.json();
      if (json.ok && json.data) {
        serverOffsetMs = json.data.server_now_ms - Date.now();
        currentState = json.data;
        renderRoomUI(currentState, forceRender);
      }
    } catch (_) {}

    pollTimeout = setTimeout(() => pollState(false), nextIntervalMs(currentState));
  };

  renderRoomUI(currentState, true);
  pollTimeout = setTimeout(() => pollState(false), nextIntervalMs(currentState));
})();

// --- 9. Invitaciones en vivo (datalist de jugadores + popup entrante en cualquier pantalla) ---
(() => {
  const userId = window.__LEXO_USER_ID__;
  const csrf = window.__LEXO_CSRF__ || '';
  if (!userId) return;

  const datalist = document.getElementById('lexo-users-datalist');
  if (datalist) {
    fetch('/api/users/search', { cache: 'no-store' })
      .then((r) => r.json())
      .then((json) => {
        if (!json.ok || !Array.isArray(json.users)) return;
        datalist.innerHTML = json.users
          .map((u) => `<option value="${String(u.display_name || '').replace(/"/g, '&quot;')}"></option>`)
          .join('');
      })
      .catch(() => {});
  }

  const dlg = document.getElementById('incoming-invite-dialog');
  const bodyEl = document.getElementById('incoming-invite-body');
  const acceptBtn = document.getElementById('btn-accept-invite');
  const declineBtn = document.getElementById('btn-decline-invite');
  if (!dlg || !bodyEl || !acceptBtn || !declineBtn) return;

  let activeInvite = null;
  let shownInviteId = 0;

  const currentRoomCode = window.__LEXO_INITIAL_STATE__?.room?.code || '';

  const respondInvite = async (action) => {
    if (!activeInvite) return;
    const invId = activeInvite.id;
    acceptBtn.disabled = true;
    declineBtn.disabled = true;
    try {
      const res = await fetch('/api/invitations/respond', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ invitation_id: invId, action }),
      });
      const json = await res.json();
      if (action === 'accept' && json.ok && json.room_code) {
        window.location.href = `/sala?code=${encodeURIComponent(json.room_code)}`;
        return;
      }
    } catch (_) {}
    acceptBtn.disabled = false;
    declineBtn.disabled = false;
    activeInvite = null;
    if (dlg.open) dlg.close();
  };

  acceptBtn.addEventListener('click', () => respondInvite('accept'));
  declineBtn.addEventListener('click', () => respondInvite('decline'));

  const pollInvites = async () => {
    if (document.visibilityState !== 'hidden' && !dlg.open) {
      try {
        const res = await fetch('/api/invitations/pending', { cache: 'no-store' });
        const json = await res.json();
        if (json.ok && Array.isArray(json.invitations) && json.invitations.length > 0) {
          const inv = json.invitations[0];
          if (inv.room_code !== currentRoomCode && Number(inv.id) !== shownInviteId) {
            shownInviteId = Number(inv.id);
            activeInvite = inv;
            bodyEl.innerHTML = `<strong>${String(inv.from_name || '').replace(/[<>&]/g, '')}</strong> te invitó a la sala <strong>"${String(inv.room_name || '').replace(/[<>&]/g, '')}"</strong> (código <strong>${String(inv.room_code || '')}</strong> · ${inv.round_count} rondas).`;
            dlg.showModal();
          }
        }
      } catch (_) {}
    }
    setTimeout(pollInvites, 4000);
  };

  setTimeout(pollInvites, 1500);
})();
