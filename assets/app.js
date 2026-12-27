(() => {
  const byId = id => document.getElementById(id);
  let toastTimer;

  function toast(message, error = false) {
    const el = byId('status-msg');
    if (!el || !message) return;
    clearTimeout(toastTimer);
    el.textContent = message;
    el.classList.toggle('is-error', error);
    toastTimer = setTimeout(() => {
      el.textContent = '';
      el.classList.remove('is-error');
    }, error ? 5500 : 2800);
  }

  function render(data, preserveFocus) {
    const active = document.activeElement;
    const rail = byId('rail-slot').scrollTop;
    const scroll = byId('viewport-scroll')?.scrollTop ?? 0;
    for (const slot of ['header', 'rail', 'viewport', 'modal']) {
      if (typeof data[slot] === 'string') byId(slot + '-slot').innerHTML = data[slot];
    }
    byId('rail-slot').scrollTop = rail;
    if (byId('viewport-scroll')) byId('viewport-scroll').scrollTop = scroll;
    if (preserveFocus && active.matches('input,select') && !active.isConnected) {
      const attrs = [...active.attributes].filter(a => a.name.startsWith('data-'));
      const selector = attrs.map(a => `[${a.name}="${CSS.escape(a.value)}"]`).join('');
      const next = selector && document.querySelector(active.tagName + selector);
      if (next) {
        next.focus();
        if (active.selectionStart != null) next.setSelectionRange(active.selectionStart, active.selectionEnd);
      }
    }
    toast(data.toast, data.ok === false);
  }

  async function send(payload, focus = false, skipped = []) {
    const upload = payload instanceof FormData;
    const headers = upload ? {} : { 'Content-Type': 'application/json', 'X-Seating-Fragments': '1' };
    try {
      const body = upload ? payload : JSON.stringify(payload);
      const response = await fetch('api.php', { method: 'POST', headers, body });
      const data = await response.json();
      if (skipped.length && data.ok) {
        data.toast = `Skipped (>5 MB): ${skipped.join(', ')}. ${data.toast || ''}`.trim();
        data.ok = false;
      }
      render(data, focus);
    } catch {
      toast(upload ? 'Upload failed — check file size (max 5.0 MB) and format.' : 'Request failed', true);
    }
  }

  function upload(action, files) {
    if (!files?.length) return;
    const form = new FormData();
    const skipped = [];
    form.set('action', action);
    for (const file of files) {
      if (file.size > 5 * 1048576) skipped.push(`${file.name} (${(file.size / 1048576).toFixed(1)} MB)`);
      else form.append('files[]', file);
    }
    if (!form.has('files[]')) return toast(`File too large: ${skipped.join(', ')} — max is 5.0 MB.`, true);
    toast(action === 'upload_pdfs' ? 'Reading PDF...' : 'Importing files...');
    send(form, false, skipped);
  }

  function download(button) {
    const label = button.querySelector('.export-label');
    const icon = button.querySelector('svg');
    const original = button.innerHTML;
    label.textContent = 'Building...';
    location.href = 'api.php?action=export&kind=' + encodeURIComponent(button.dataset.kind || 'class');
    setTimeout(() => {
      label.textContent = 'Downloaded';
      icon?.setAttribute('stroke-width', '2.4');
      if (icon) icon.innerHTML = '<polyline points="20 6 9 17 4 12"/>';
    }, 450);
    setTimeout(() => { button.innerHTML = original; }, 2050);
  }

  const closeModal = () => send({ action: 'toggle_hall_modal', open: false });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && byId('hall-modal')) closeModal();
  });
  document.addEventListener('click', ({ target }) => {
    if (target.id === 'hall-modal') return closeModal();
    const trigger = target.closest('[data-trigger-upload]');
    if (trigger) return byId(trigger.dataset.triggerUpload)?.click();
    const el = target.closest('[data-action]');
    if (!el || el.matches('input,select,:disabled')) return;
    const data = { ...el.dataset };
    if (data.action === 'print') return window.print();
    if (data.action === 'export') return download(el);
    if (data.action === 'load_samples') toast('Loading 3 sample PDFs...');
    for (const key of ['open', 'preserve']) {
      if (key in data) data[key] = data[key] === '1';
    }
    send(data);
  });

  document.addEventListener('change', ({ target: el }) => {
    const { action, paperMeta, jumboMeta, id, index } = el.dataset;
    const value = el.type === 'checkbox' ? el.checked : el.value;
    if (el.type === 'file') {
      upload(el.id === 'pdf-upload-input' ? 'upload_pdfs' : 'upload_jumbo', el.files);
      el.value = '';
    } else if (paperMeta || jumboMeta) {
      send({ action: paperMeta ? 'update_paper_meta' : 'update_jumbo_meta', field: paperMeta || jumboMeta, id, value }, true);
    } else if (action === 'set_pick_hall') send({ action, hallName: value });
    else if (action === 'toggle_jumbo_include') send({ action, id, checked: value });
    else if (action === 'set_assignment_count') send({ action, id, count: +value }, true);
    else if (action === 'halls_update') send({ action, index, capacity: +value || 1 }, true);
  });
  document.addEventListener('submit', e => {
    if (e.target.id !== 'hall-add-form') return;
    e.preventDefault();
    const fields = Object.fromEntries(new FormData(e.target));
    send({ ...fields, action: 'halls_add', capacity: +fields.capacity || 40 });
  });
  for (const type of ['dragover', 'dragleave', 'drop']) {
    document.addEventListener(type, e => {
      const zone = e.target.closest('#pdf-dropzone');
      if (!zone) return;
      e.preventDefault();
      zone.classList.toggle('is-dragover', type === 'dragover');
      if (type === 'drop') upload('upload_pdfs', e.dataTransfer.files);
    });
  }
})();
