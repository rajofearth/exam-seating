(function () {
  const headerSlot = document.getElementById('header-slot');
  const railSlot = document.getElementById('rail-slot');
  const viewportSlot = document.getElementById('viewport-slot');
  const modalSlot = document.getElementById('modal-slot');
  const pdfInput = document.getElementById('pdf-upload-input');
  const jumboInput = document.getElementById('jumbo-upload-input');

  const MAX_FILE_BYTES = 5 * 1024 * 1024; // 5 MB
  let toastTimer = null;

  function fmtMb(bytes) {
    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
  }

  function showToast(msg, isError = false) {
    const el = document.getElementById('status-msg');
    if (!el || !msg) return;
    el.textContent = msg;
    el.classList.toggle('is-error', isError);
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
      const cur = document.getElementById('status-msg');
      if (cur && cur.textContent === msg) {
        cur.textContent = '';
        cur.classList.remove('is-error');
      }
    }, isError ? 5500 : 2800);
  }

  function applyResponse(data, preserveFocus = false) {
    if (!data) return;
    const active = document.activeElement;
    const focusInfo =
      preserveFocus && active && (active.tagName === 'INPUT' || active.tagName === 'SELECT')
        ? {
            paperMeta: active.dataset.paperMeta || null,
            jumboMeta: active.dataset.jumboMeta || null,
            action: active.dataset.action || null,
            id: active.dataset.id || null,
            index: active.dataset.index || null,
            selStart: active.selectionStart,
            selEnd: active.selectionEnd,
          }
        : null;

    const railScroll = railSlot ? railSlot.scrollTop : 0;
    const vpScrollEl = document.getElementById('viewport-scroll');
    const vpScroll = vpScrollEl ? vpScrollEl.scrollTop : 0;

    if (typeof data.header === 'string') headerSlot.innerHTML = data.header;
    if (typeof data.rail === 'string') railSlot.innerHTML = data.rail;
    if (typeof data.viewport === 'string') viewportSlot.innerHTML = data.viewport;
    if (typeof data.modal === 'string') modalSlot.innerHTML = data.modal;

    if (railSlot) railSlot.scrollTop = railScroll;
    const newVpScrollEl = document.getElementById('viewport-scroll');
    if (newVpScrollEl) newVpScrollEl.scrollTop = vpScroll;

    if (focusInfo) {
      let selector = null;
      if (focusInfo.paperMeta) {
        selector = `[data-paper-meta="${focusInfo.paperMeta}"]`;
      } else if (focusInfo.jumboMeta) {
        selector = `[data-jumbo-meta="${focusInfo.jumboMeta}"]`;
      } else if (focusInfo.action === 'set_assignment_count' && focusInfo.id) {
        selector = `[data-action="set_assignment_count"][data-id="${focusInfo.id}"]`;
      } else if (focusInfo.action === 'halls_update' && focusInfo.index !== null) {
        selector = `[data-action="halls_update"][data-index="${focusInfo.index}"]`;
      }
      if (selector) {
        const nextEl = document.querySelector(selector);
        if (nextEl) {
          nextEl.focus();
          if (typeof focusInfo.selStart === 'number' && typeof nextEl.setSelectionRange === 'function') {
            try {
              nextEl.setSelectionRange(focusInfo.selStart, focusInfo.selEnd);
            } catch (_) {
              // ignore non-text inputs
            }
          }
        }
      }
    }

    if (data.toast) {
      showToast(data.toast, data.ok === false);
    }
  }

  async function postJson(payload, preserveFocus = false) {
    try {
      const res = await fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      applyResponse(data, preserveFocus);
    } catch (err) {
      showToast('Request failed');
    }
  }

  async function uploadFiles(action, files) {
    if (!files || files.length === 0) return;
    const valid = [];
    const rejected = [];
    for (const file of files) {
      if (file.size > MAX_FILE_BYTES) {
        rejected.push(`${file.name} (${fmtMb(file.size)})`);
      } else {
        valid.push(file);
      }
    }
    if (rejected.length > 0 && valid.length === 0) {
      showToast(`File too large: ${rejected.join(', ')} — max is 5.0 MB.`, true);
      return;
    }
    showToast(action === 'upload_pdfs' ? 'Reading PDF...' : 'Importing files...');
    const fd = new FormData();
    fd.append('action', action);
    for (const file of valid) {
      fd.append('files[]', file);
    }
    try {
      const res = await fetch('api.php', { method: 'POST', body: fd });
      const data = await res.json();
      if (rejected.length > 0 && data.ok !== false) {
        data.toast = `Skipped (>5 MB): ${rejected.join(', ')}. ${data.toast || ''}`.trim();
        data.ok = false;
      }
      applyResponse(data);
    } catch (err) {
      showToast('Upload failed — check file size (max 5.0 MB) and format.', true);
    }
  }

  // File input change listeners
  if (pdfInput) {
    pdfInput.addEventListener('change', () => {
      uploadFiles('upload_pdfs', pdfInput.files);
      pdfInput.value = '';
    });
  }
  if (jumboInput) {
    jumboInput.addEventListener('change', () => {
      uploadFiles('upload_jumbo', jumboInput.files);
      jumboInput.value = '';
    });
  }

  // Delegated click handler
  document.addEventListener('click', (e) => {
    const uploadTrigger = e.target.closest('[data-trigger-upload]');
    if (uploadTrigger) {
      const targetId = uploadTrigger.dataset.triggerUpload;
      const input = document.getElementById(targetId);
      if (input) input.click();
      return;
    }

    const el = e.target.closest('[data-action]');
    if (!el || el.disabled) return;
    if (el.tagName === 'INPUT' || el.tagName === 'SELECT') return;

    const action = el.dataset.action;

    // Prevent parent click actions when hitting nested buttons
    if (['delete_paper', 'toggle_assignment_side', 'step_assignment', 'remove_assignment'].includes(action)) {
      e.stopPropagation();
    }

    switch (action) {
      case 'print':
        window.print();
        return;

      case 'export': {
        const kind = el.dataset.kind || 'class';
        const labelEl = el.querySelector('.export-label');
        const svgEl = el.querySelector('svg');
        const origLabel = labelEl ? labelEl.textContent : '';
        const origSvg = svgEl ? svgEl.outerHTML : '';
        if (labelEl) labelEl.textContent = 'Building...';
        window.location.href = `api.php?action=export&kind=${encodeURIComponent(kind)}`;
        setTimeout(() => {
          if (labelEl) labelEl.textContent = 'Downloaded';
          if (svgEl) {
            svgEl.outerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';
          }
        }, 450);
        setTimeout(() => {
          const curLabel = el.querySelector('.export-label');
          const curSvg = el.querySelector('svg');
          if (curLabel && curLabel.textContent === 'Downloaded') {
            curLabel.textContent = origLabel;
            if (curSvg && origSvg) curSvg.outerHTML = origSvg;
          }
        }, 2050);
        return;
      }

      case 'set_mode':
        postJson({ action: 'set_mode', mode: el.dataset.mode });
        return;

      case 'set_perspective':
        postJson({ action: 'set_perspective', perspective: el.dataset.perspective });
        return;

      case 'set_hall_filter':
        postJson({ action: 'set_hall_filter', filter: el.dataset.filter });
        return;

      case 'focus_room':
        postJson({ action: 'focus_room', hall: el.dataset.hall });
        return;

      case 'focus_assignment':
        postJson({ action: 'focus_assignment', id: el.dataset.id });
        return;

      case 'select_paper':
        postJson({ action: 'select_paper', id: el.dataset.id });
        return;

      case 'jump_to_class':
        postJson({ action: 'jump_to_class', id: el.dataset.id });
        return;

      case 'toggle_meta':
        postJson({ action: 'toggle_meta' });
        return;

      case 'toggle_hall_modal':
        postJson({ action: 'toggle_hall_modal', open: el.dataset.open === '1' });
        return;

      case 'set_pick_side':
        postJson({ action: 'set_pick_side', side: el.dataset.side });
        return;

      case 'load_samples':
        showToast('Loading 3 sample PDFs...');
        postJson({ action: 'load_samples' });
        return;

      case 'delete_paper':
        postJson({ action: 'delete_paper', id: el.dataset.id });
        return;

      case 'clear_all':
        postJson({ action: 'clear_all' });
        return;

      case 'auto_assign_all':
        postJson({ action: 'auto_assign_all', preserve: el.dataset.preserve === '1' });
        return;

      case 'add_hall':
        postJson({ action: 'add_hall' });
        return;

      case 'auto_fill_single':
        postJson({ action: 'auto_fill_single' });
        return;

      case 'step_assignment':
        postJson({
          action: 'step_assignment',
          id: el.dataset.id,
          delta: parseInt(el.dataset.delta || '0', 10),
        });
        return;

      case 'toggle_assignment_side':
        postJson({ action: 'toggle_assignment_side', id: el.dataset.id });
        return;

      case 'remove_assignment':
        postJson({ action: 'remove_assignment', id: el.dataset.id });
        return;

      case 'halls_remove':
        postJson({ action: 'halls_remove', index: parseInt(el.dataset.index || '-1', 10) });
        return;

      case 'halls_reset':
        postJson({ action: 'halls_reset' });
        return;
    }
  });

  // Delegated change handler (selects, checkboxes, number inputs)
  document.addEventListener('change', (e) => {
    const t = e.target;

    if (t.dataset.action === 'set_pick_hall') {
      postJson({ action: 'set_pick_hall', hallName: t.value });
      return;
    }
    if (t.dataset.action === 'toggle_jumbo_include') {
      postJson({ action: 'toggle_jumbo_include', id: t.dataset.id, checked: t.checked });
      return;
    }
    if (t.dataset.action === 'set_assignment_count') {
      postJson({
        action: 'set_assignment_count',
        id: t.dataset.id,
        count: parseInt(t.value || '0', 10),
      }, true);
      return;
    }
    if (t.dataset.action === 'halls_update') {
      postJson({
        action: 'halls_update',
        index: parseInt(t.dataset.index || '-1', 10),
        capacity: parseInt(t.value || '1', 10),
      }, true);
      return;
    }
    if (t.dataset.paperMeta) {
      postJson({
        action: 'update_paper_meta',
        id: t.dataset.id,
        field: t.dataset.paperMeta,
        value: t.value,
      }, true);
      return;
    }
    if (t.dataset.jumboMeta) {
      const value = t.type === 'checkbox' ? t.checked : t.value;
      postJson({
        action: 'update_jumbo_meta',
        field: t.dataset.jumboMeta,
        value,
      }, true);
    }
  });

  // Modal add-room form submit
  document.addEventListener('submit', (e) => {
    if (e.target && e.target.id === 'hall-add-form') {
      e.preventDefault();
      const fd = new FormData(e.target);
      postJson({
        action: 'halls_add',
        name: String(fd.get('name') || '').trim(),
        wing: String(fd.get('wing') || 'Main'),
        capacity: parseInt(String(fd.get('capacity') || '40'), 10),
      });
    }
  });

  // Close room modal on Escape or backdrop click
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && document.getElementById('hall-modal')) {
      postJson({ action: 'toggle_hall_modal', open: false });
    }
  });
  document.addEventListener('click', (e) => {
    if (e.target && e.target.id === 'hall-modal') {
      postJson({ action: 'toggle_hall_modal', open: false });
    }
  });

  // Drag-and-drop PDF upload onto dropzone
  document.addEventListener('dragover', (e) => {
    const dz = e.target.closest('#pdf-dropzone');
    if (dz) {
      e.preventDefault();
      dz.classList.add('is-dragover');
    }
  });
  document.addEventListener('dragleave', (e) => {
    const dz = e.target.closest('#pdf-dropzone');
    if (dz) dz.classList.remove('is-dragover');
  });
  document.addEventListener('drop', (e) => {
    const dz = e.target.closest('#pdf-dropzone');
    if (dz) {
      e.preventDefault();
      dz.classList.remove('is-dragover');
      if (e.dataTransfer && e.dataTransfer.files) {
        uploadFiles('upload_pdfs', e.dataTransfer.files);
      }
    }
  });
})();
