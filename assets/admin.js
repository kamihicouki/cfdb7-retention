(() => {
  'use strict';
  const form = document.querySelector('.cfdb7-editor');
  if (!form) return;
  const controls = form.querySelector('.cfdb7-tools');
  const search = form.querySelector('#cfdb7-search');
  const buttons = Array.from(form.querySelectorAll('[data-cfdb7-filter]'));
  const rows = Array.from(form.querySelectorAll('[data-cfdb7-state]'));
  const empty = form.querySelector('#cfdb7-empty');
  const days = form.querySelector('#retention-days');
  const summary = form.querySelector('#cfdb7-review-summary');
  const confirm = form.querySelector('[name=confirm_cleanup]');
  let filter = 'all';
  const normalize = v => v.normalize('NFKC').trim().toLowerCase();
  function updateRows() {
    const q = normalize(search.value);
    let visible = 0;
    for (const row of rows) {
      const name = row.querySelector('th').textContent;
      const id = row.querySelector('input').value;
      const match = filter === 'all' || row.dataset.cfdb7State === filter;
      row.hidden = !(match && normalize(name + ' ' + id).includes(q));
      if (!row.hidden) visible++;
    }
    empty.hidden = visible !== 0;
  }
  function updateSummary() {
    const selected = rows.filter(row => row.querySelector('input').checked);
    const candidates = selected.filter(row => row.dataset.cfdb7Approved === '1').length;
    const hold = selected.length - candidates;
    const stopped = form.querySelector('[name=cleanup_mode]:checked').value === 'stop';
    days.disabled = stopped;
    days.required = !stopped;
    const duration = stopped ? 0 : (days.validity.valid ? Number(days.value) : null);
    summary.textContent = '選択 ' + selected.length + '件 / 削除候補 ' + candidates + '件 / 保留 ' + hold + '件。'
      + (duration === null ? ' 保持日数は整数で入力してください。'
        : duration === 0 ? ' 自動削除は停止します。' : ' 削除まで ' + duration + '日です。');
    confirm.required = duration > 0 && candidates > 0;
  }
  for (const button of buttons) {
    button.addEventListener('click', () => {
      filter = button.dataset.cfdb7Filter;
      for (const other of buttons) other.setAttribute('aria-pressed', String(other === button));
      updateRows();
    });
  }
  search.addEventListener('input', updateRows);
  form.addEventListener('change', updateSummary);
  days.addEventListener('input', updateSummary);
  controls.hidden = false;
  updateRows();
  updateSummary();
})();
