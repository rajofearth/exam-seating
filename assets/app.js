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
async function send(payload, focus = false, skipped = []) {
  const upload = payload instanceof FormData;
  const json = { 'Content-Type': 'application/json', 'X-Seating-Fragments': '1' };
  try {
    const response = await fetch('api.php', { method: 'POST', headers: upload ? {} : json, body: upload ? payload : JSON.stringify(payload) });
    const data = await response.json();
    const active = document.activeElement;
    const details = byId('report-details')?.open;
    const scroll = (['select_paper','set_mode','jump_to_class','set_hall_filter','focus_assignment'].includes(payload.action) ? [] : ['rail-slot','viewport-scroll','hall-scroll']).map(id => [id, byId(id)?.scrollTop]);
    for (const slot of ['header','rail','viewport','modal'])
      if (typeof data[slot] === 'string') byId(slot+'-slot').innerHTML = data[slot];
    if (details && byId('report-details')) byId('report-details').open = true;
    for (const [id,top] of scroll) if (top && byId(id)) byId(id).scrollTop = top;
    if (focus && !active.isConnected && active.matches('input,select')) {
      const attrs = [...active.attributes].filter(a => a.name.startsWith('data-'));
      const selector = attrs.map(a => '['+a.name+'="'+CSS.escape(a.value)+'"]').join('');
      const next = !selector ? null : document.querySelector(active.tagName+selector);
      next?.focus();
      if (next && active.selectionStart != null) next.setSelectionRange(active.selectionStart,active.selectionEnd);
    }
    if (skipped.length && data.ok) toast('Skipped (>5 MB): '+skipped.join(', ')+'. '+(data.toast || ''), true);
    else toast(data.toast, !data.ok);
  } catch {
    toast(upload ? 'Upload failed — check file size (max 5.0 MB) and format.' : 'Request failed', true);
  }
}
function upload(files, action = 'upload_pdfs') {
  if (!files?.length) return;
  const form = new FormData(), skipped = [];
  form.set('action', action);
  for (const file of files) {
    if (file.size > 5242880) skipped.push(file.name+' ('+(file.size/1048576).toFixed(1)+' MB)');
    else form.append('files[]', file);
  }
  if (!form.has('files[]')) return toast('File too large: '+skipped.join(', ')+' — max is 5.0 MB.', true);
  toast(action === 'upload_plan' ? 'Reading plan...' : 'Importing files...');
  send(form,false,skipped);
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
const closeModal = () => send({ action:'toggle_hall_modal', open:false });
document.onkeydown = e => e.key === 'Escape' && byId('hall-modal') && closeModal();
document.onclick = ({target}) => {
  if (target.id === 'hall-modal') return closeModal();
  const el = target.closest('[data-action],[data-trigger-upload]');
  if (!el || el.matches('input,select,:disabled')) return;
  const {triggerUpload, action} = el.dataset;
  if (el.matches('.is-active, [aria-pressed="true"], .paper-item-all.is-selected')) return;
  if (action === 'apply_plan') el.disabled = true;
  if (action === 'clear_all' && !confirm('Clear all uploaded files and seat assignments? Your hall directory will stay.')) return;
  if (triggerUpload) return byId(triggerUpload).click();
  if (action === 'print') return window.print();
  if (action === 'export') return download(el);
  if (action === 'load_samples') toast('Loading 3 sample PDFs...');
  send({...el.dataset}).finally(() => { if (action === 'apply_plan' && el.isConnected) el.disabled = false; });
};
document.onchange = ({target: el}) => {
  const {action,paperMeta,jumboMeta,id} = el.dataset;
  const value = el.type === 'checkbox' ? el.checked : el.value;
  if (el.type === 'file') {
    upload(el.files, el.id === 'plan-upload-input' ? 'upload_plan' : el.id === 'jumbo-upload-input' ? 'upload_jumbo' : 'upload_pdfs');
    el.value = '';
  } else if (paperMeta || jumboMeta) send({action:paperMeta?'update_paper_meta':'update_jumbo_meta',field:paperMeta||jumboMeta,id,value},true);
  else if (action) send({...el.dataset, [el.name]:value}, el.type === 'number');
};
document.onsubmit = e => {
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
