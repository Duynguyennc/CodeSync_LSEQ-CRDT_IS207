/**
 * CodeSync Collaborative Editor Client
 * Ket hop CodeMirror 5 + Browser LSEQ CRDT Engine + WebSocket Relay + Snapshot AJAX
 */
(function () {
  'use strict';

  const cfg = window.CODESYNC_EDITOR_CONFIG;
  if (!cfg || !window.CodeSyncCRDT) return;

  const { CRDTEngine, computeDiff } = window.CodeSyncCRDT;
  const siteId = cfg.displayName + '#' + Math.floor(100 + Math.random() * 900);
  const engine = new CRDTEngine(siteId, 4);
  engine.loadBaseSnapshot(cfg.initialCode || '');

  // Network / Offline simulation states
  let ws = null;
  let relayConnected = false;
  let isOfflineMode = false;
  let networkDelayMs = 0;
  let lastRelaySeq = 0;
  let pendingOutgoing = [];
  let isApplyingProgrammatic = false;
  let lastSyncedText = engine.getText();
  const packetLogs = [];

  // UI elements
  const textareaEl = document.getElementById('codeEditorArea');
  const statusBadgeEl = document.getElementById('wsStatusBadge');
  const pendingBadgeEl = document.getElementById('pendingOpsBadge');
  const presenceListEl = document.getElementById('onlineMembersList');
  const offlineToggleEl = document.getElementById('toggleOfflineBtn');
  const delaySelectEl = document.getElementById('networkDelaySelect');
  const saveSnapshotBtn = document.getElementById('saveSnapshotBtn');
  const snapshotLabelInput = document.getElementById('snapshotLabelInput');
  const snapshotListEl = document.getElementById('snapshotListContainer');
  const atomCountEl = document.getElementById('crdtAtomCount');
  const tombstoneCountEl = document.getElementById('crdtTombstoneCount');
  const atomTableBodyEl = document.getElementById('crdtAtomTableBody');
  const packetLogEl = document.getElementById('crdtPacketLog');
  const toastContainerEl = document.getElementById('editorToastArea');

  // Initialize CodeMirror 5 (with graceful fallback to plain textarea)
  let cm = null;
  if (window.CodeMirror && textareaEl) {
    cm = window.CodeMirror.fromTextArea(textareaEl, {
      mode: cfg.codemirrorMode || 'python',
      theme: 'material-darker',
      lineNumbers: true,
      indentUnit: 4,
      tabSize: 4,
      lineWrapping: true,
      readOnly: cfg.canEdit ? false : 'nocursor',
    });
    cm.setValue(lastSyncedText);
  } else if (textareaEl) {
    textareaEl.value = lastSyncedText;
    if (!cfg.canEdit) textareaEl.readOnly = true;
  }

  function getEditorText() {
    return cm ? cm.getValue() : textareaEl.value;
  }

  function setEditorTextPreservingCursor(newText, opInfo) {
    isApplyingProgrammatic = true;
    if (cm) {
      const prevCursor = cm.getCursor();
      let cursorIndex = cm.indexFromPos(prevCursor);
      const scrollInfo = cm.getScrollInfo();

      if (opInfo && opInfo.applied) {
        if (opInfo.action === 'insert' && opInfo.visible_index <= cursorIndex) {
          cursorIndex += 1;
        } else if (opInfo.action === 'delete' && opInfo.visible_index < cursorIndex) {
          cursorIndex = Math.max(0, cursorIndex - 1);
        }
      }

      cm.setValue(newText);
      const safeIndex = Math.min(cursorIndex, newText.length);
      cm.setCursor(cm.posFromIndex(safeIndex));
      cm.scrollTo(scrollInfo.left, scrollInfo.top);
    } else if (textareaEl) {
      let start = textareaEl.selectionStart || 0;
      if (opInfo && opInfo.applied) {
        if (opInfo.action === 'insert' && opInfo.visible_index <= start) {
          start += 1;
        } else if (opInfo.action === 'delete' && opInfo.visible_index < start) {
          start = Math.max(0, start - 1);
        }
      }
      textareaEl.value = newText;
      textareaEl.setSelectionRange(start, start);
    }
    lastSyncedText = newText;
    isApplyingProgrammatic = false;
  }

  function showToast(msg, type = 'info') {
    if (!toastContainerEl) return;
    const div = document.createElement('div');
    div.className = `alert alert-${type} alert-dismissible fade show py-2 px-3 small mb-2 shadow-sm`;
    div.innerHTML = `${escapeHtml(msg)}<button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>`;
    toastContainerEl.appendChild(div);
    setTimeout(() => div.remove(), 4000);
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function addLog(direction, summary, payload) {
    packetLogs.unshift({
      time: new Date().toLocaleTimeString('vi-VN'),
      direction,
      summary,
      payload,
    });
    if (packetLogs.length > 40) packetLogs.pop();
    renderInspector();
  }

  function updateConnectionUI() {
    if (statusBadgeEl) {
      if (isOfflineMode) {
        statusBadgeEl.className = 'badge bg-warning text-dark';
        statusBadgeEl.innerHTML = '<i class="bi bi-wifi-off me-1"></i>Đang giả lập Offline';
      } else if (relayConnected) {
        statusBadgeEl.className = 'badge bg-success';
        statusBadgeEl.innerHTML = '<i class="bi bi-broadcast me-1"></i>Đã kết nối Real-time';
      } else {
        statusBadgeEl.className = 'badge bg-danger';
        statusBadgeEl.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>Mất kết nối Relay';
      }
    }
    if (pendingBadgeEl) {
      pendingBadgeEl.textContent = pendingOutgoing.length;
      pendingBadgeEl.classList.toggle('d-none', pendingOutgoing.length === 0);
    }
  }

  function renderPresence(members) {
    if (!presenceListEl) return;
    if (!members || !members.length) {
      presenceListEl.innerHTML = '<span class="text-muted small">Chưa có ai trực tuyến</span>';
      return;
    }
    presenceListEl.innerHTML = members
      .map((m) => {
        const badgeColor =
          m.permission === 'owner'
            ? 'primary'
            : m.permission === 'editor'
            ? 'success'
            : 'secondary';
        return `<span class="badge rounded-pill text-bg-${badgeColor} me-1 mb-1">
          <i class="bi bi-person-fill me-1"></i>${escapeHtml(m.name)} (${escapeHtml(m.permission)})
        </span>`;
      })
      .join('');
  }

  function renderInspector() {
    const atoms = engine.getDebugState();
    const tombstones = atoms.filter((a) => a.is_deleted).length;
    if (atomCountEl) atomCountEl.textContent = String(atoms.length);
    if (tombstoneCountEl) tombstoneCountEl.textContent = String(tombstones);

    if (atomTableBodyEl) {
      const slice = atoms.slice(-30);
      atomTableBodyEl.innerHTML = slice
        .map(
          (a) => `<tr class="${a.is_deleted ? 'text-decoration-line-through text-danger opacity-75' : ''}">
            <td><code>[${a.pos.join(',')}]</code></td>
            <td><code>${escapeHtml(a.value === '\n' ? '\\n' : a.value === ' ' ? '␣' : a.value)}</code></td>
            <td>${escapeHtml(a.site_id)}#${a.clock}</td>
            <td>${a.is_deleted ? 'Tombstone' : 'Live'}</td>
          </tr>`
        )
        .join('');
    }

    if (packetLogEl) {
      packetLogEl.innerHTML = packetLogs
        .slice(0, 15)
        .map((l) => {
          const badge =
            l.direction === 'OUT'
              ? 'primary'
              : l.direction === 'IN'
              ? 'success'
              : 'secondary';
          return `<div class="border-bottom border-secondary-subtle py-1 small">
            <span class="badge text-bg-${badge} me-1">${l.direction}</span>
            <span class="text-muted">[${l.time}]</span>
            <span>${escapeHtml(l.summary)}</span>
          </div>`;
        })
        .join('');
    }
  }

  function sendOpToRelay(op) {
    const dispatch = () => {
      if (isOfflineMode || !ws || ws.readyState !== WebSocket.OPEN) {
        pendingOutgoing.push(op);
        updateConnectionUI();
        addLog('SYS', `Đang Offline -> Xếp hàng chờ (${pendingOutgoing.length} gói)`, op);
        return;
      }
      ws.send(JSON.stringify(op));
      const detail = op.action === 'insert' ? op.atom.value : `clock=${op.target.clock}`;
      addLog('OUT', `Gửi ${op.action.toUpperCase()} (${JSON.stringify(detail)})`, op);
    };

    if (networkDelayMs > 0) {
      setTimeout(dispatch, networkDelayMs);
    } else {
      dispatch();
    }
  }

  function flushPendingOps() {
    if (!pendingOutgoing.length || isOfflineMode || !ws || ws.readyState !== WebSocket.OPEN) {
      return;
    }
    const queue = pendingOutgoing.slice();
    pendingOutgoing = [];
    queue.forEach((op) => {
      ws.send(JSON.stringify(op));
      addLog('OUT', `[Reconnect Flush] Đẩy gói ${op.action.toUpperCase()}`, op);
    });
    updateConnectionUI();
  }

  function handleLocalChange() {
    if (isApplyingProgrammatic || !cfg.canEdit) return;
    const currentText = getEditorText();
    if (currentText === lastSyncedText) return;

    const diff = computeDiff(lastSyncedText, currentText);
    const generatedOps = [];

    for (let i = 0; i < diff.deleteCount; i++) {
      const op = engine.localDelete(diff.index);
      if (op) generatedOps.push(op);
    }
    for (let i = 0; i < diff.insertText.length; i++) {
      const op = engine.localInsert(diff.insertText[i], diff.index + i);
      generatedOps.push(op);
    }

    lastSyncedText = engine.getText();
    renderInspector();
    generatedOps.forEach(sendOpToRelay);
  }

  if (cm) {
    cm.on('change', handleLocalChange);
  } else if (textareaEl) {
    textareaEl.addEventListener('input', handleLocalChange);
  }

  function connectWebSocket() {
    if (isOfflineMode) return;
    try {
      ws = new WebSocket(`${cfg.relayWsUrl}?token=${encodeURIComponent(cfg.wsToken)}`);
    } catch (err) {
      relayConnected = false;
      updateConnectionUI();
      setTimeout(connectWebSocket, 2500);
      return;
    }

    ws.onopen = () => {
      relayConnected = true;
      updateConnectionUI();
      addLog('SYS', `Đã kết nối Relay phòng ${cfg.roomCode}`, null);
      ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: lastRelaySeq }));
    };

    ws.onmessage = (evt) => {
      let data;
      try {
        data = JSON.parse(evt.data);
      } catch (_) {
        return;
      }

      if (data.relay_cmd === 'presence') {
        renderPresence(data.members || []);
        return;
      }

      if (data.relay_cmd === 'ack') {
        if (Number(data.relay_seq) > lastRelaySeq) {
          lastRelaySeq = Number(data.relay_seq);
        }
        return;
      }

      if (data.relay_cmd === 'error') {
        showToast(data.message || 'Thao tác bị từ chối bởi Relay.', 'danger');
        return;
      }

      if (data.relay_cmd === 'sync_batch') {
        if (!data.initialized && cfg.canEdit && (cfg.initialCode || '').length > 0) {
          ws.send(JSON.stringify({ relay_cmd: 'init_snapshot', text: cfg.initialCode }));
        } else if (data.initialized && lastRelaySeq === 0) {
          engine.loadBaseSnapshot(data.base_snapshot || '');
        }

        const packets = data.packets || [];
        packets.forEach((raw) => {
          const op = typeof raw === 'string' ? JSON.parse(raw) : raw;
          const res = engine.applyRemoteOpWithInfo(op);
          if (res.applied) {
            addLog('IN', `[Sync] Nạp ${op.action.toUpperCase()} từ ${op.client_id}`, op);
          }
        });
        lastRelaySeq = Math.max(lastRelaySeq, Number(data.current_offset || 0));
        setEditorTextPreservingCursor(engine.getText(), null);
        renderInspector();
        flushPendingOps();
        return;
      }

      if (data.relay_cmd === 'base_reset') {
        engine.loadBaseSnapshot(data.base_snapshot || '');
        lastRelaySeq = 0;
        setEditorTextPreservingCursor(engine.getText(), null);
        renderInspector();
        showToast(`${data.actor || 'Thành viên'} đã khôi phục Snapshot mới.`, 'info');
        return;
      }

      if (data.payload) {
        if (Number(data.relay_seq) > lastRelaySeq) {
          lastRelaySeq = Number(data.relay_seq);
        }
        const op = data.payload;
        const res = engine.applyRemoteOpWithInfo(op);
        if (res.applied) {
          setEditorTextPreservingCursor(engine.getText(), res);
          addLog('IN', `Nhận ${op.action.toUpperCase()} từ ${op.client_id}`, op);
        }
      }
    };

    ws.onclose = () => {
      relayConnected = false;
      updateConnectionUI();
      if (!isOfflineMode) {
        addLog('SYS', 'Mất kết nối Relay, thử kết nối lại sau 2.5s...', null);
        setTimeout(connectWebSocket, 2500);
      }
    };
  }

  // Toggle offline simulation button
  if (offlineToggleEl) {
    offlineToggleEl.addEventListener('click', () => {
      isOfflineMode = !isOfflineMode;
      offlineToggleEl.classList.toggle('btn-warning', isOfflineMode);
      offlineToggleEl.classList.toggle('btn-outline-warning', !isOfflineMode);
      offlineToggleEl.innerHTML = isOfflineMode
        ? '<i class="bi bi-wifi me-1"></i>Kết nối lại mạng'
        : '<i class="bi bi-wifi-off me-1"></i>Giả lập Ngắt mạng';

      if (isOfflineMode) {
        if (ws) ws.close();
        relayConnected = false;
        addLog('SYS', 'Đã bật chế độ Offline cục bộ (gói tin được xếp hàng chờ)', null);
      } else {
        addLog('SYS', 'Đang kết nối lại Relay và đồng bộ...', null);
        connectWebSocket();
      }
      updateConnectionUI();
    });
  }

  if (delaySelectEl) {
    delaySelectEl.addEventListener('change', () => {
      networkDelayMs = Number(delaySelectEl.value || 0);
      addLog('SYS', `Độ trễ mạng giả lập: ${networkDelayMs} ms`, null);
    });
  }

  // Save snapshot via AJAX
  if (saveSnapshotBtn) {
    saveSnapshotBtn.addEventListener('click', async () => {
      const label = snapshotLabelInput ? snapshotLabelInput.value.trim() : '';
      saveSnapshotBtn.disabled = true;
      try {
        const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/snapshots`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': cfg.csrfToken,
          },
          body: JSON.stringify({
            version_label: label,
            content: getEditorText(),
          }),
        });
        const data = await resp.json();
        if (data.ok) {
          showToast(data.message, 'success');
          if (snapshotLabelInput) snapshotLabelInput.value = '';
          refreshSnapshotsList();
        } else {
          showToast(data.message || 'Không thể lưu Snapshot.', 'danger');
        }
      } catch (e) {
        showToast('Lỗi kết nối máy chủ khi lưu Snapshot.', 'danger');
      } finally {
        saveSnapshotBtn.disabled = false;
      }
    });
  }

  async function refreshSnapshotsList() {
    if (!snapshotListEl) return;
    try {
      const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/snapshots`);
      const data = await resp.json();
      if (!data.ok) return;
      if (!data.snapshots.length) {
        snapshotListEl.innerHTML = '<div class="text-muted small">Chưa có Snapshot nào.</div>';
        return;
      }
      snapshotListEl.innerHTML = data.snapshots
        .map(
          (s) => `<div class="border rounded p-2 mb-2 bg-body-tertiary">
            <div class="d-flex justify-content-between align-items-start gap-2">
              <div>
                <div class="fw-semibold small">${escapeHtml(s.version_label)}</div>
                <div class="text-muted" style="font-size:11px;">${escapeHtml(s.author_name)} • ${s.char_count} ký tự • ${escapeHtml(s.created_at)}</div>
              </div>
              <div class="btn-group btn-group-sm">
                <a class="btn btn-outline-secondary" target="_blank" href="${cfg.baseUrl}rooms/${encodeURIComponent(cfg.roomCode)}/print?snapshot_id=${s.id}" title="In phiên bản này"><i class="bi bi-printer"></i></a>
                ${
                  cfg.canEdit
                    ? `<button class="btn btn-outline-primary btn-restore-snap" data-id="${s.id}" title="Khôi phục"><i class="bi bi-arrow-counterclockwise"></i></button>`
                    : ''
                }
              </div>
            </div>
          </div>`
        )
        .join('');
    } catch (_) {}
  }

  if (snapshotListEl) {
    snapshotListEl.addEventListener('click', async (ev) => {
      const btn = ev.target.closest('.btn-restore-snap');
      if (!btn) return;
      const snapId = btn.getAttribute('data-id');
      if (!confirm('Khôi phục mã nguồn về phiên bản Snapshot này cho cả phòng?')) return;
      try {
        const resp = await fetch(`${cfg.apiBase}/snapshots/${snapId}`);
        const data = await resp.json();
        if (!data.ok || !data.snapshot) {
          showToast(data.message || 'Không tải được Snapshot.', 'danger');
          return;
        }
        const content = data.snapshot.content || '';
        if (ws && ws.readyState === WebSocket.OPEN) {
          ws.send(JSON.stringify({ relay_cmd: 'reset_snapshot', text: content }));
        } else {
          engine.loadBaseSnapshot(content);
          setEditorTextPreservingCursor(engine.getText(), null);
        }
      } catch (_) {
        showToast('Lỗi khi khôi phục Snapshot.', 'danger');
      }
    });
  }

  // Copy room link / code helpers
  const copyLinkBtn = document.getElementById('copyRoomLinkBtn');
  if (copyLinkBtn) {
    copyLinkBtn.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(window.location.href);
        showToast('Đã sao chép đường dẫn phòng!', 'success');
      } catch (_) {}
    });
  }

  renderInspector();
  updateConnectionUI();
  connectWebSocket();
})();
