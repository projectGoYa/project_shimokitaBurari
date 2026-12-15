const BeyApp = (() => {
  let isBusy = false;
  let heartbeatTimer = null;

  function getTabId() {
    let id = sessionStorage.getItem('bey_tab_id');
    if (!id) {
      id = 'tab_' + Math.random().toString(36).slice(2, 10) + '_' + Date.now();
      sessionStorage.setItem('bey_tab_id', id);
    }
    return id;
  }

  function ensureLockOverlay() {
    let el = document.getElementById('bey-busy-overlay');
    if (!el) {
      el = document.createElement('div');
      el.id = 'bey-busy-overlay';
      el.className = 'fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs';
      el.innerHTML = `
        <div class="bg-white rounded-xl shadow-xl px-6 py-5 max-w-sm w-full mx-4 text-center border border-slate-200">
          <div class="animate-spin h-8 w-8 border-4 border-blue-600 border-t-transparent rounded-full mx-auto mb-3"></div>
          <p id="bey-busy-msg" class="font-bold text-slate-800 text-base">CSV保存・通信処理中...</p>
          <p class="text-xs text-slate-500 mt-1">データ競合防止のため、完了まで画面操作・ポップアップ表示を一時ロックしています</p>
        </div>
      `;
      document.body.appendChild(el);
    }
    return el;
  }

  function ensureConfirmModal() {
    let modal = document.getElementById('bey-confirm-modal');
    if (!modal) {
      modal = document.createElement('div');
      modal.id = 'bey-confirm-modal';
      modal.className = 'fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/80 backdrop-blur-xs p-4';
      modal.innerHTML = `
        <div class="bg-slate-900 border border-slate-700 rounded-2xl max-w-md w-full p-4 sm:p-6 space-y-4 shadow-2xl">
          <div id="bey-confirm-badge" class="inline-block px-2.5 py-0.5 rounded bg-rose-500/20 text-rose-300 text-xs font-bold">
            操作確認
          </div>
          <h3 id="bey-confirm-title" class="text-lg sm:text-xl font-black text-white">本当に削除しますか？</h3>
          <p id="bey-confirm-message" class="text-sm text-slate-300 whitespace-pre-line"></p>
          <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 sm:gap-3 pt-2">
            <button id="bey-confirm-cancel" type="button" class="w-full sm:w-auto px-4 py-2.5 sm:py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-sm font-bold text-slate-200">
              キャンセル
            </button>
            <button id="bey-confirm-ok" type="button" class="w-full sm:w-auto px-4 py-2.5 sm:py-2 rounded-xl bg-rose-600 hover:bg-rose-500 text-sm font-bold text-white">
              削除する
            </button>
          </div>
        </div>
      `;
      document.body.appendChild(modal);
    }
    return modal;
  }

  function confirmAction(options = {}) {
    if (!canOpenPopup()) {
      return Promise.resolve(false);
    }
    const {
      title = '削除の確認',
      message = 'このデータを削除しますか？',
      okText = '削除する',
      cancelText = 'キャンセル',
      badgeText = '削除確認',
      danger = true
    } = options;

    return new Promise((resolve) => {
      const modal = ensureConfirmModal();
      const titleEl = document.getElementById('bey-confirm-title');
      const msgEl = document.getElementById('bey-confirm-message');
      const badgeEl = document.getElementById('bey-confirm-badge');
      const okBtn = document.getElementById('bey-confirm-ok');
      const cancelBtn = document.getElementById('bey-confirm-cancel');

      titleEl.textContent = title;
      msgEl.textContent = message;
      badgeEl.textContent = badgeText;
      okBtn.textContent = okText;
      cancelBtn.textContent = cancelText;

      okBtn.className = danger
        ? 'w-full sm:w-auto px-4 py-2.5 sm:py-2 rounded-xl bg-rose-600 hover:bg-rose-500 text-sm font-bold text-white'
        : 'w-full sm:w-auto px-4 py-2.5 sm:py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-sm font-bold text-white';

      const cleanup = (result) => {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        okBtn.removeEventListener('click', onOk);
        cancelBtn.removeEventListener('click', onCancel);
        modal.removeEventListener('click', onBackdrop);
        resolve(result);
      };

      const onOk = () => cleanup(true);
      const onCancel = () => cleanup(false);
      const onBackdrop = (e) => {
        if (e.target === modal) cleanup(false);
      };

      okBtn.addEventListener('click', onOk);
      cancelBtn.addEventListener('click', onCancel);
      modal.addEventListener('click', onBackdrop);

      modal.classList.remove('hidden');
      modal.classList.add('flex');
      okBtn.focus();
    });
  }

  function setBusy(busy, message = 'CSV保存・通信処理中...') {
    isBusy = busy;
    const overlay = ensureLockOverlay();
    const msgEl = document.getElementById('bey-busy-msg');
    if (msgEl) msgEl.textContent = message;
    if (busy) {
      overlay.classList.remove('hidden');
      overlay.classList.add('flex');
    } else {
      overlay.classList.add('hidden');
      overlay.classList.remove('flex');
    }
  }

  function canOpenPopup() {
    return !isBusy;
  }

  async function apiRequest(url, options = {}, config = {}) {
    const {
      lockUi = true,
      busyMessage = 'CSV処理中...',
      retries = 2
    } = config;

    if (lockUi && isBusy) {
      throw new Error('現在別の通信・保存処理が進行中です。完了までお待ちください。');
    }

    if (lockUi) setBusy(true, busyMessage);
    let lastError = null;

    try {
      for (let attempt = 0; attempt <= retries; attempt++) {
        try {
          const res = await fetch(url, {
            headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
            ...options
          });
          const data = await res.json();
          if (!res.ok || !data.ok) {
            const err = new Error(data.error || `HTTPエラー (${res.status})`);
            err.payload = data;
            err.status = res.status;
            throw err;
          }
          return data;
        } catch (err) {
          lastError = err;
          if (err.status && err.status >= 400 && err.status < 500) {
            throw err;
          }
          if (attempt < retries) {
            await new Promise(r => setTimeout(r, 200 * (attempt + 1)));
          }
        }
      }
      throw lastError;
    } finally {
      if (lockUi) setBusy(false);
    }
  }

  async function initScreenLock(screenName, onBlocked) {
    const tabId = getTabId();
    const sendLock = async (action = 'acquire', force = false) => {
      const res = await fetch('../api/session_lock.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action, screen: screenName, tab_id: tabId, force })
      });
      return { status: res.status, data: await res.json() };
    };

    const first = await sendLock('acquire', false);
    if (!first.data.ok && first.data.locked_by_other) {
      if (onBlocked) {
        onBlocked(first.data, async () => {
          const forced = await sendLock('acquire', true);
          if (forced.data.ok) {
            startHeartbeat(sendLock);
          }
          return forced.data;
        });
      }
      return first.data;
    }

    startHeartbeat(sendLock);
    window.addEventListener('beforeunload', () => {
      navigator.sendBeacon('../api/session_lock.php', JSON.stringify({
        action: 'release',
        screen: screenName,
        tab_id: tabId
      }));
    });
    return first.data;
  }

  function startHeartbeat(sendLockFn) {
    if (heartbeatTimer) clearInterval(heartbeatTimer);
    heartbeatTimer = setInterval(() => {
      sendLockFn('acquire', false).catch(() => {});
    }, 5000);
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  const openDetailKeysByContainer = new WeakMap();

  function syncOpenDetailKeys(container, type) {
    let store = openDetailKeysByContainer.get(container);
    if (!store) {
      store = new Set();
      openDetailKeysByContainer.set(container, store);
    }

    const currentDetails = container.querySelectorAll('details[data-detail-key]');
    if (currentDetails.length > 0) {
      const prefix = `${type}:`;
      for (const key of Array.from(store)) {
        if (key.startsWith(prefix)) {
          store.delete(key);
        }
      }
      currentDetails.forEach((el) => {
        if (el.open && el.dataset.detailKey) {
          store.add(el.dataset.detailKey);
        }
      });
    }

    return store;
  }

  function renderRankingGroups(container, groups, unitLabel, type, options = {}) {
    if (!container) return;
    const {
      maxRank = null,
      openOnMultiple = false,
      hideWhenSingle = true,
      preserveOpenDetails = false,
      forceOpenDetails = null
    } = options || {};

    const openDetailKeys = preserveOpenDetails
      ? syncOpenDetailKeys(container, type)
      : new Set();

    let filteredGroups = Array.isArray(groups) ? groups : [];
    if (typeof maxRank === 'number' && maxRank > 0) {
      filteredGroups = filteredGroups.filter(g => Number(g.rank) <= maxRank);
    }

    if (filteredGroups.length === 0) {
      if (preserveOpenDetails) {
        const store = openDetailKeysByContainer.get(container);
        if (store) {
          const prefix = `${type}:`;
          for (const key of Array.from(store)) {
            if (key.startsWith(prefix)) store.delete(key);
          }
        }
      }
      container.innerHTML = `<div class="text-center text-slate-400 py-8 text-sm">記録がまだありません</div>`;
      return;
    }

    const parseTs = (val) => {
      if (!val) return null;
      const str = String(val).trim();
      if (!str) return null;
      const ts = Date.parse(str);
      return Number.isNaN(ts) ? null : ts;
    };

    const getItemSortKey = (it, idx) => {
      const ts = (type === 'shoot_power')
        ? (parseTs(it.completed_at) ?? parseTs(it.updated_at) ?? parseTs(it.started_at))
        : (parseTs(it.recorded_at) ?? parseTs(it.updated_at));
      const idStr = String((type === 'shoot_power' ? it.entry_id : it.record_id) || '');
      const idMatch = idStr.match(/(\d+)$/);
      const idNum = idMatch ? parseInt(idMatch[1], 10) : -1;
      return {
        ts: ts ?? -Infinity,
        idNum,
        idStr,
        idx
      };
    };

    container.innerHTML = filteredGroups.map((g) => {
      const rankBadgeColor =
        g.rank === 1 ? 'bg-amber-400 text-slate-950' :
        g.rank === 2 ? 'bg-slate-300 text-slate-900' :
        g.rank === 3 ? 'bg-amber-700 text-white' : 'bg-slate-700 text-white';

      const items = Array.isArray(g.items) ? g.items : [];
      const itemCount = items.length > 0 ? items.length : Number(g.count || 0);
      const hasMultipleDetails = itemCount >= 2;

      // 一番更新が新しい人を1人だけ選出して順位の横に表示（複数連結は絶対にしない）
      const decorated = items.map((it, idx) => ({ it, k: getItemSortKey(it, idx) }));
      decorated.sort((a, b) => {
        if (a.k.ts !== b.k.ts) return b.k.ts - a.k.ts;
        if (a.k.idNum !== b.k.idNum) return b.k.idNum - a.k.idNum;
        if (a.k.idStr !== b.k.idStr) return b.k.idStr.localeCompare(a.k.idStr);
        return b.k.idx - a.k.idx;
      });
      const sortedItems = decorated.map(d => d.it);

      const formatItemDateTime = (it) => {
        if (!it) return '';
        const raw = (type === 'shoot_power')
          ? (it.completed_at || it.updated_at || it.started_at || '')
          : (it.recorded_at || it.updated_at || '');
        const str = String(raw || '').trim();
        if (!str) return '';
        const d = new Date(str);
        if (Number.isNaN(d.getTime())) return str;
        const pad2 = (n) => String(n).padStart(2, '0');
        return `${d.getFullYear()}/${pad2(d.getMonth() + 1)}/${pad2(d.getDate())} ${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`;
      };

      const leadItem = sortedItems.length > 0 ? sortedItems[0] : null;
      const leadDateTimeStr = leadItem ? formatItemDateTime(leadItem) : '';
      const primaryNames = leadItem
        ? `
          <div class="font-bold text-white break-words">[No.${escapeHtml(leadItem.entry_number)}] ${escapeHtml(leadItem.participant_name)}</div>
          ${leadDateTimeStr ? `<div class="text-[11px] font-mono text-slate-400 mt-0.5">${escapeHtml(leadDateTimeStr)}</div>` : ''}
        `
        : '';

      const tiedBadge = g.is_tied
        ? `<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] sm:text-xs font-bold bg-rose-500/20 text-rose-300 border border-rose-500/40">同率${g.rank}位（${itemCount}名・最新1名表示）</span>`
        : '';

      const detailRows = sortedItems.map(it => {
        const subInfo = type === 'shoot_power'
          ? `1回目: ${it.shot1_value || '-'} / 2回目: ${it.shot2_value || '-'} / 3回目: ${it.shot3_value || '-'} (${escapeHtml(it.completed_at || it.updated_at || '')})`
          : `記録日時: ${escapeHtml(it.recorded_at || it.updated_at || '')}`;
        return `
          <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-1 text-xs py-1.5 px-2.5 sm:px-3 bg-slate-900/70 rounded border border-slate-700/70">
            <div>
              <span class="text-sky-400 font-mono font-bold mr-2">No.${escapeHtml(it.entry_number)}</span>
              <span class="text-slate-100 font-semibold">${escapeHtml(it.participant_name)}</span>
            </div>
            <div class="text-slate-400 text-[11px] sm:text-xs break-words">${subInfo}</div>
          </div>
        `;
      }).join('');

      const detailKey = `${type}:rank:${g.rank}`;
      const isPreservedOpen = preserveOpenDetails && openDetailKeys.has(detailKey);
      const shouldShowDetails = !hideWhenSingle || hasMultipleDetails;
      const shouldOpen = shouldShowDetails && (
        typeof forceOpenDetails === 'boolean'
          ? forceOpenDetails
          : (isPreservedOpen || (openOnMultiple && hasMultipleDetails))
      );
      const openAttr = shouldOpen ? ' open' : '';

      const detailsHtml = shouldShowDetails ? `
          <details class="mt-2.5 group" data-detail-key="${escapeHtml(detailKey)}"${openAttr}>
            <summary class="cursor-pointer text-xs text-sky-300 hover:text-sky-200 select-none flex items-center gap-1">
              <span>詳細内訳（${itemCount}名）</span>
            </summary>
            <div class="mt-2 space-y-1.5">
              ${detailRows}
            </div>
          </details>
      ` : '';

      return `
        <div class="bg-slate-800/90 border ${g.is_tied ? 'border-rose-500/50' : 'border-slate-700'} rounded-xl p-3 sm:p-3.5 shadow-sm min-w-0">
          <div class="flex items-start sm:items-center justify-between gap-2 sm:gap-3 min-w-0">
            <div class="flex items-start sm:items-center min-w-0 flex-1">
              <span class="w-9 h-9 sm:w-10 sm:h-10 rounded-lg ${rankBadgeColor} font-black text-base sm:text-lg flex items-center justify-center shrink-0">
                ${g.rank}位
              </span>
              <div class="ml-2.5 sm:ml-3 min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-1.5 min-w-0">
                  <div class="break-words text-sm sm:text-base leading-snug">${primaryNames}</div>
                  ${tiedBadge}
                </div>
              </div>
            </div>
            <div class="text-right shrink-0">
              <span class="text-xl sm:text-2xl font-black text-amber-300 font-mono">${escapeHtml(g.score)}</span>
              <span class="text-[11px] sm:text-xs text-slate-300 ml-0.5 sm:ml-1">${escapeHtml(unitLabel)}</span>
            </div>
          </div>
          ${detailsHtml}
        </div>
      `;
    }).join('');
  }

  return {
    apiRequest,
    initScreenLock,
    confirmAction,
    canOpenPopup,
    escapeHtml,
    renderRankingGroups,
    setBusy
  };
})();
