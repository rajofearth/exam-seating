const byId = id => document.getElementById(id);
let toastTimer;
function toast(message, error = false) {
  const el = byId('status-msg');
  if (!el || !message) return;
  clearTimeout(toastTimer);
  el.textContent = message;
  el.classList.toggle('is-error', error);
  toastTimer = setTimeout(() => el.textContent = '', error ? 5500 : 2800);
}
async function send(payload, focus = false, quietToast = false) {
  const upload = payload instanceof FormData;
  const json = { 'Content-Type': 'application/json', 'X-Seating-Fragments': '1' };
  try {
    const response = await fetch('api.php', { method: 'POST', headers: upload ? {} : json, body: upload ? payload : JSON.stringify(payload) });
    const data = await response.json();
    if (data.deferred) return data;
    const active = document.activeElement;
    const review = byId('file-review');
    const reopen = review?.open;
    const reviewTop = review?.querySelector('.review-list').scrollTop;
    const reviewQuery = byId('review-search')?.value;
    const details = byId('report-details')?.open;
    const dialog = byId('hall-modal');
    const search = byId('hall-search')?.value, wing = byId('hall-wing')?.value;
    const classQuery = ['clear_all','select_plan_sheet'].includes(payload.action) ? '' : byId('class-search')?.value || '';
    if (!data.ok && dialog) {
      if (payload.action === 'halls_update') {
        const field = dialog.querySelector('input[data-index="'+payload.index+'"]');
        if (field) field.value = field.defaultValue;
      }
      return toast(data.toast,true);
    }
    const scroll = (['select_paper','set_mode','jump_to_class','set_hall_filter','focus_assignment'].includes(payload.action) ? [] : ['rail-slot','viewport-scroll','hall-scroll']).map(id => [id, byId(id)?.scrollTop]);
    for (const slot of ['header','rail','viewport','modal'])
      if (typeof data[slot] === 'string') byId(slot+'-slot').innerHTML = data[slot];
    if (reopen && byId('file-review')) {
      byId('file-review').showModal();
      if (reviewQuery) {
        byId('review-search').value = reviewQuery;
        byId('review-search').dispatchEvent(new Event('input', {bubbles:true}));
      }
      byId('file-review').querySelector('.review-list').scrollTop = reviewTop;
    }
    if (['set_mode','jump_to_class','clear_all'].includes(payload.action)) switchPane(false);
    if (details && byId('report-details')) byId('report-details').open = true;
    setupRailSearch(classQuery);
    if (['select_paper','jump_to_class','set_mode','select_plan_sheet','clear_all'].includes(payload.action)) {
      byId('rail-slot').scrollTop = 0;
      if (byId('viewport-scroll')) byId('viewport-scroll').scrollTop = 0;
    }
    if (data.modal != null) {
      setupHalls(payload.action === 'halls_add' ? payload.name : search, payload.action === 'halls_add' ? '' : wing);
      if (dialog && !byId('hall-modal')) document.querySelector('[data-open="1"]')?.focus();
    }
    for (const [id,top] of scroll) if (top && byId(id)) byId(id).scrollTop = top;
    if (focus && !active.isConnected && active.matches('input,select')) {
      const attrs = [...active.attributes].filter(a => a.name.startsWith('data-'));
      const selector = attrs.map(a => '['+a.name+'="'+CSS.escape(a.value)+'"]').join('');
      const next = !selector ? null : document.querySelector(active.tagName+selector);
      next?.focus();
      if (next && active.selectionStart != null) next.setSelectionRange(active.selectionStart,active.selectionEnd);
    }
    if (!quietToast) toast(data.toast, !data.ok);
    return data;
  } catch {
    if (!quietToast) toast(upload ? 'Upload failed — check file size (max 5.0 MB) and format.' : 'Request failed', true);
    return { ok: false, toast: 'Request failed' };
  }
}
let importing = false;
async function upload(files, action = 'upload_pdfs') {
  if (importing || !files?.length) return;
  importing = true;
  const shell = document.querySelector('.app-shell');
  shell.inert = true;
  try {
    await importBatches(files, action);
  } finally {
    importing = false;
    shell.inert = false;
    if (byId('file-review') && !byId('file-review').open) byId('file-review').showModal();
  }
}
async function importBatches(files, action) {
  if (!files?.length) return;
  const validFiles = [], skipped = [];
  for (const file of files) {
    if (file.size > 5242880) skipped.push(file.name);
    else validFiles.push(file);
  }
  if (!validFiles.length && action === 'upload_plan') return toast('Choose a plan under 5 MB.', true);
  // Leave room for multipart headers below PHP's default POST and file limits.
  const batches = [[]];
  let bytes = 0;
  for (const file of validFiles) {
    if (batches.at(-1).length >= 15 || bytes + file.size > 7 * 1024 * 1024) {
      batches.push([]);
      bytes = 0;
    }
    batches.at(-1).push(file);
    bytes += file.size;
  }
  const totals = {added:0, students:0, duplicates:0, repaired:0, failed:0};
  let done = 0;
  for (const batch of batches) {
    const form = new FormData(); form.set('action', action);
    form.set('fileCount', batch.length);
    if (!done) for (const name of skipped) form.append('oversize[]', name);
    for (const file of batch) form.append('files[]', file);
    if (batches.length === 1) {
      toast(action === 'upload_plan' ? 'Reading plan...' : 'Importing files...');
      return send(form);
    }
    if (done + batch.length < validFiles.length) form.set('deferRender', '1');
    toast('Importing '+validFiles.length+' files · '+done+' complete');
    const result = await send(form, false, true);
    if (!result?.ok) {
      if (done && !result?.rail) await send({action:'refresh'}, false, true);
      return toast(done+' of '+validFiles.length+' files processed. '+(result?.toast || 'Import failed.')+' Retry the selection. Already loaded files are skipped.', true);
    }
    for (const key in totals) totals[key] += result.stats[key];
    done += batch.length;
  }
  const {added, students, duplicates, repaired} = totals;
  const summary = [];
  if (added) summary.push('Loaded '+added+(action === 'upload_pdfs' ? ' PDFs' : ' files')+' ('+students+' students).');
  if (repaired) summary.push('Updated headers in '+repaired+' PDFs.');
  if (duplicates) summary.push('Skipped '+duplicates+(duplicates === 1 ? ' duplicate.' : ' duplicates.'));
  if (totals.failed) summary.push('Could not import '+totals.failed+' files.');
  toast(summary.join(' '), totals.failed > 0);
}
async function download(button) {
  const label = button.querySelector('.export-label'), original = label.textContent;
  button.disabled = true;
  label.textContent = 'Preparing Excel...';
  try {
    const response = await fetch('api.php?action=export&kind='+encodeURIComponent(button.dataset.kind));
    if (!response.ok || !response.headers.get('Content-Type')?.includes('spreadsheetml')) throw new Error();
    const link = document.createElement('a');
    link.href = URL.createObjectURL(await response.blob());
    link.download = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || 'Seating.xlsx';
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href),60000);
  } catch {
    toast('Excel export failed. Check the selected classes and try again.',true);
  } finally {
    label.textContent = original;
    button.disabled = false;
  }
}
function setupHalls(search='', wing='') {
  const open = !!byId('hall-modal');
  document.querySelector('.mobile-view').inert = open;
  for (const id of ['header-slot','rail-slot','viewport-slot']) byId(id).inert = open;
  if (!open) return;
  const input = byId('hall-search'), building = byId('hall-wing');
  input.value = search;
  building.value = wing;
  input.oninput = building.onchange = () => {
    const query = input.value.trim().toLowerCase();
    let count = 0, benches = 0;
    for (const row of document.querySelectorAll('.dir-table tbody tr')) {
      row.hidden = (building.value && building.value !== row.dataset.wing) || !row.textContent.toLowerCase().includes(query);
      if (!row.hidden) { count++; benches += +row.querySelector('input').value; }
    }
    byId('no-halls').hidden = !!count;
    byId('hall-count').textContent = count+' '+(count===1?'hall':'halls')+' / '+benches+' benches shown';
  };
  byId('new-hall').onclick = e => {
    const form = byId('hall-add-form');
    form.hidden = !form.hidden;
    e.currentTarget.textContent = form.hidden ? 'Add hall' : 'Cancel';
    e.currentTarget.setAttribute('aria-expanded',String(!form.hidden));
    if (!form.hidden) {
      if (building.value) form.elements.wing.value = building.value;
      form.elements.name.focus();
    }
  };
  input.oninput();
  if (!matchMedia("(pointer: coarse)").matches) input.focus();
}
function setupRailSearch(initial = '') {
  const input = byId('class-search');
  if (!input) return;
  input.value = initial;
  const apply = () => {
    const q = input.value.trim().toLowerCase();
    let shown = 0;
    for (const row of document.querySelectorAll('#rail-slot [data-search]')) {
      const match = !q || (row.dataset.search || '').includes(q);
      row.hidden = !match;
      if (match) shown++;
    }
    for (const group of document.querySelectorAll('#rail-slot .class-group')) {
      group.hidden = !group.querySelector('[data-search]:not([hidden])');
    }
    const empty = byId('class-search-empty');
    if (empty) empty.hidden = !q || shown > 0;
  };
  input.oninput = apply;
  if (initial) apply();
}
setupHalls();
setupRailSearch();
function switchPane(preview) {
  document.body.classList.toggle('previewing',preview);
  for (const button of document.querySelectorAll('.mobile-view button'))
    button.setAttribute('aria-pressed',String((button.getAttribute('aria-controls')==='viewport-slot')===preview));
}
document.querySelector('.mobile-view').onclick = e => {
  if (e.target.matches('button')) switchPane(e.target.getAttribute('aria-controls')==='viewport-slot');
};
const closeModal = () => send({ action:'toggle_hall_modal', open:false });
document.onkeydown = e => e.key === 'Escape' && byId('hall-modal') && closeModal();
document.onclick = ({target}) => {
  if (target.id === 'hall-modal') return closeModal();
  const el = target.closest('[data-action],[data-trigger-upload]');
  if (!el || el.matches('input,select,:disabled')) return;
  const {triggerUpload, action} = el.dataset;
  if (el.matches('.is-active, [aria-pressed="true"], .paper-item-all.is-selected')) return;
  if (action === 'apply_plan') el.disabled = true;
  if (action === 'review_files') return byId('file-review').showModal();
  if (action === 'close_review') return byId('file-review').close();
  if (action === 'halls_remove' && !confirm(el.getAttribute('aria-label')+' from Halls?')) return;
  if (action === 'halls_reset' && !confirm('Restore the 39 default halls? This replaces custom halls and bench counts.')) return;
  if (action === 'clear_all' && !confirm('Clear all uploaded files and seat assignments? Your hall directory will stay.')) return;
  if (triggerUpload) return byId(triggerUpload).click();
  if (action === 'print') return window.print();
  if (action === 'export') return download(el);
  if (action === 'load_samples') toast('Loading 3 sample PDFs...');
  send({...el.dataset}).finally(() => { if (action === 'apply_plan' && el.isConnected) el.disabled = false; });
};
document.onchange = ({target: el}) => {
  if (el.matches('.review-choice')) {
    const {class:cls,code,name} = el.selectedOptions[0].dataset;
    if (!code) return el.form.reset();
    if (cls) el.form.elements.className.value = cls;
    el.form.elements.courseCode.value = code;
    el.form.elements.courseName.value = name;
    return;
  }
  const {action,paperMeta,jumboMeta,id} = el.dataset;
  const value = el.type === 'checkbox' ? el.checked : el.value;
  if (action === 'halls_update' && !el.reportValidity()) return;
  if (el.type === 'file') {
    if (el.id === 'pdf-folder-input') {
      const pdfs = Array.from(el.files).filter(file => /\.pdf$/i.test(file.name));
      if (pdfs.length) upload(pdfs);
      else toast('No PDFs found in this folder.', true);
    } else {
      upload(el.files, el.id === 'plan-upload-input' ? 'upload_plan' : el.id === 'jumbo-upload-input' ? 'upload_jumbo' : 'upload_pdfs');
    }
    el.value = '';
  } else if (paperMeta || jumboMeta) send({action:paperMeta?'update_paper_meta':'update_jumbo_meta',field:paperMeta||jumboMeta,id,value},true);
  else if (action) send({...el.dataset, [el.name]:value}, el.type === 'number');
};
document.addEventListener('input', ({target}) => {
  if (target.id !== 'review-search') return;
  const query = target.value.trim().toLowerCase();
  let shown = 0;
  for (const row of byId('file-review').querySelectorAll('.review-item')) {
    const text = [row.querySelector('strong').textContent,...Array.from(row.querySelectorAll('input'),el=>el.value)].join(' ');
    row.hidden = !text.toLowerCase().includes(query);
    if (!row.hidden) shown++;
  }
  byId('review-empty').hidden = shown > 0;
});
document.onsubmit = e => {
  if (e.target.matches('.review-item')) {
    e.preventDefault();
    return send({action:'correct_header',id:e.target.dataset.paper,...Object.fromEntries(new FormData(e.target))});
  }
  if (e.target.id !== 'hall-add-form') return;
  e.preventDefault();
  const fields = Object.fromEntries(new FormData(e.target));
  send({...fields, action:'halls_add', capacity:+fields.capacity || 40});
};
for (const type of ['dragover','dragleave','drop']) document.addEventListener(type,e => {
  const zone = e.target.closest('#pdf-dropzone');
  if (!zone) return;
  e.preventDefault();
  zone.classList.toggle('is-dragover',type === 'dragover');
  if (type === 'drop') upload(e.dataTransfer.files);
});
