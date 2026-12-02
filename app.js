'use strict';
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
let csrf = '';
let categories = [];
let expPage = 1;

/* ---------- helpers ---------- */
async function api(path, { method = 'GET', data } = {}) {
  const opts = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
  if (method !== 'GET') {
    opts.headers['Content-Type'] = 'application/json';
    opts.headers['X-CSRF-Token'] = csrf;
  }
  if (data) opts.body = JSON.stringify(data);
  let res, json;
  try {
    res = await fetch('api/' + path, opts);
    json = await res.json();
  } catch {
    throw { message: 'Could not reach the server. Please try again.', fields: {} };
  }
  if (json.csrf) csrf = json.csrf;
  if (!res.ok || !json.ok) {
    if (res.status === 401 && path !== 'auth.php?action=login') showAuth();
    throw { message: json.error || 'Request failed.', fields: json.fields || {}, status: res.status };
  }
  return json;
}

function el(tag, attrs = {}, ...kids) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'class') e.className = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else e.setAttribute(k, v);
  }
  kids.flat().forEach(c => e.append(c instanceof Node ? c : String(c)));
  return e;
}

const money = n => Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const thisMonth = () => new Date().toISOString().slice(0, 7);
const today = () => new Date().toISOString().slice(0, 10);

function toast(text) {
  const t = $('#toast');
  t.textContent = text;
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 2500);
}

function showError(form, err) {
  const box = $('.msg', form) || form;
  const f = Object.values(err.fields || {});
  box.textContent = f.length ? f.join(' ') : (err.message || 'Something went wrong.');
}
const clearError = form => { const b = $('.msg', form); if (b) b.textContent = ''; };
const formData = form => Object.fromEntries(new FormData(form).entries());

/* ---------- auth ---------- */
function showAuth() {
  $('#app-view').classList.add('hidden');
  $('#auth-view').classList.remove('hidden');
}
function showApp(user) {
  $('#auth-view').classList.add('hidden');
  $('#app-view').classList.remove('hidden');
  $('#who').textContent = user.username;
  $('#dash-month').value = $('#f-month').value = $('#bud-month').value = thisMonth();
  $('#expense-form [name=expense_date]').value = today();
  $('#budget-form [name=month]').value = thisMonth();
  loadCategories().then(() => { loadDashboard(); });
}

$$('[data-auth]').forEach(b => b.addEventListener('click', () => {
  $$('[data-auth]').forEach(x => x.classList.toggle('active', x === b));
  $('#login-form').classList.toggle('hidden', b.dataset.auth !== 'login');
  $('#register-form').classList.toggle('hidden', b.dataset.auth !== 'register');
}));

$('#login-form').addEventListener('submit', async e => {
  e.preventDefault(); clearError(e.target);
  try { const r = await api('auth.php?action=login', { method: 'POST', data: formData(e.target) }); e.target.reset(); showApp(r.user); }
  catch (err) { showError(e.target, err); }
});
$('#register-form').addEventListener('submit', async e => {
  e.preventDefault(); clearError(e.target);
  try { const r = await api('auth.php?action=register', { method: 'POST', data: formData(e.target) }); e.target.reset(); showApp(r.user); }
  catch (err) { showError(e.target, err); }
});
$('#logout').addEventListener('click', async () => {
  try { await api('auth.php?action=logout', { method: 'POST' }); } catch {}
  showAuth();
});

/* ---------- tabs ---------- */
$$('[data-tab]').forEach(b => b.addEventListener('click', () => {
  $$('[data-tab]').forEach(x => x.classList.toggle('active', x === b));
  ['dash', 'expenses', 'budgets', 'categories'].forEach(t =>
    $('#tab-' + t).classList.toggle('hidden', t !== b.dataset.tab));
  ({ dash: loadDashboard, expenses: loadExpenses, budgets: loadBudgets, categories: renderCategories })[b.dataset.tab]();
}));

/* ---------- categories ---------- */
async function loadCategories() {
  const r = await api('categories.php');
  categories = r.data;
  $$('.cat-select').forEach(s => {
    const keep = s.value;
    s.replaceChildren(...categories.map(c => el('option', { value: c.id }, c.name)));
    if (keep) s.value = keep;
  });
  const f = $('#f-cat');
  f.replaceChildren(el('option', { value: '' }, 'All'), ...categories.map(c => el('option', { value: c.id }, c.name)));
}

function renderCategories() {
  loadCategories().then(() => {
    $('#cat-body').replaceChildren(...categories.map(c => el('tr', {},
      el('td', {}, c.name),
      el('td', { class: 'num' }, c.expense_count),
      el('td', { class: 'num' },
        el('button', { onclick: () => renameCategory(c) }, 'Rename'), ' ',
        el('button', { class: 'danger', onclick: () => deleteCategory(c) }, 'Delete')))));
  });
}
$('#category-form').addEventListener('submit', async e => {
  e.preventDefault(); $('#cat-msg').textContent = '';
  try { await api('categories.php', { method: 'POST', data: formData(e.target) }); e.target.reset(); toast('Category added'); renderCategories(); }
  catch (err) { $('#cat-msg').textContent = Object.values(err.fields || {}).join(' ') || err.message; }
});
async function renameCategory(c) {
  const name = prompt('New name', c.name);
  if (name === null) return;
  try { await api('categories.php?id=' + c.id, { method: 'PUT', data: { name } }); toast('Renamed'); renderCategories(); }
  catch (err) { toast(Object.values(err.fields || {}).join(' ') || err.message); }
}
async function deleteCategory(c) {
  if (!confirm(`Delete category "${c.name}"?`)) return;
  try { await api('categories.php?id=' + c.id, { method: 'DELETE' }); toast('Deleted'); renderCategories(); }
  catch (err) { toast(err.message); }
}

/* ---------- dashboard ---------- */
async function loadDashboard() {
  const month = $('#dash-month').value || thisMonth();
  try {
    const r = await api('summary.php?month=' + encodeURIComponent(month));
    $('#st-spent').textContent = money(r.total_spent);
    $('#st-budget').textContent = money(r.total_budget);
    $('#st-left').textContent = money(r.total_budget - r.total_spent);
    $('#dash-list').replaceChildren(...r.categories.map(c => {
      const pct = c.budget ? Math.min(100, (c.spent / c.budget) * 100) : 0;
      const bar = el('div', { class: 'bar' + (c.over ? ' over' : '') }, el('span', { style: `width:${pct}%` }));
      const label = c.budget === null ? `${money(c.spent)} (no budget)` : `${money(c.spent)} / ${money(c.budget)}`;
      return el('div', {},
        el('div', { class: 'dash-row' }, el('span', {}, c.category),
          el('span', { class: c.over ? 'over-text' : '' }, label + (c.over ? ' ⚠ over budget' : ''))),
        bar);
    }));
  } catch (err) { toast(err.message); }
}
$('#dash-month').addEventListener('change', loadDashboard);

/* ---------- expenses ---------- */
async function loadExpenses() {
  const p = new URLSearchParams({ page: expPage });
  if ($('#f-month').value) p.set('month', $('#f-month').value);
  if ($('#f-cat').value) p.set('category_id', $('#f-cat').value);
  if ($('#f-q').value.trim()) p.set('q', $('#f-q').value.trim());
  try {
    const r = await api('expenses.php?' + p);
    $('#exp-body').replaceChildren(...(r.data.length ? r.data.map(x => el('tr', {},
      el('td', {}, x.expense_date), el('td', {}, x.category), el('td', {}, x.description),
      el('td', { class: 'num' }, money(x.amount)),
      el('td', { class: 'num' },
        el('button', { onclick: () => editExpense(x) }, 'Edit'), ' ',
        el('button', { class: 'danger', onclick: () => deleteExpense(x.id) }, 'Delete'))))
      : [el('tr', {}, el('td', { colspan: 5 }, 'No expenses found.'))]));
    $('#page-info').textContent = `Page ${r.page} of ${r.pages} (${r.total})`;
    $('#prev').disabled = r.page <= 1;
    $('#next').disabled = r.page >= r.pages;
  } catch (err) { toast(err.message); }
}
['f-month', 'f-cat'].forEach(id => $('#' + id).addEventListener('change', () => { expPage = 1; loadExpenses(); }));
let qTimer; $('#f-q').addEventListener('input', () => { clearTimeout(qTimer); qTimer = setTimeout(() => { expPage = 1; loadExpenses(); }, 300); });
$('#prev').addEventListener('click', () => { expPage--; loadExpenses(); });
$('#next').addEventListener('click', () => { expPage++; loadExpenses(); });

function resetExpenseForm() {
  const f = $('#expense-form'); f.reset(); f.id.value = '';
  f.expense_date.value = today();
  $('#exp-title').textContent = 'Add expense';
  $('#exp-cancel').classList.add('hidden'); clearError(f);
}
function editExpense(x) {
  const f = $('#expense-form');
  f.id.value = x.id; f.category_id.value = x.category_id; f.amount.value = x.amount;
  f.expense_date.value = x.expense_date; f.description.value = x.description;
  $('#exp-title').textContent = 'Edit expense';
  $('#exp-cancel').classList.remove('hidden');
  scrollTo({ top: 0, behavior: 'smooth' });
}
$('#exp-cancel').addEventListener('click', resetExpenseForm);
$('#expense-form').addEventListener('submit', async e => {
  e.preventDefault(); clearError(e.target);
  const d = formData(e.target), id = d.id; delete d.id;
  try {
    await api('expenses.php' + (id ? '?id=' + id : ''), { method: id ? 'PUT' : 'POST', data: d });
    toast(id ? 'Expense updated' : 'Expense added');
    resetExpenseForm(); loadExpenses();
  } catch (err) { showError(e.target, err); }
});
async function deleteExpense(id) {
  if (!confirm('Delete this expense?')) return;
  try { await api('expenses.php?id=' + id, { method: 'DELETE' }); toast('Deleted'); loadExpenses(); }
  catch (err) { toast(err.message); }
}

/* ---------- budgets ---------- */
async function loadBudgets() {
  const month = $('#bud-month').value || thisMonth();
  try {
    const r = await api('budgets.php?month=' + encodeURIComponent(month));
    $('#bud-body').replaceChildren(...(r.data.length ? r.data.map(b => el('tr', {},
      el('td', {}, b.category), el('td', { class: 'num' }, money(b.amount)),
      el('td', { class: 'num' },
        el('button', { onclick: () => editBudget(b) }, 'Edit'), ' ',
        el('button', { class: 'danger', onclick: () => deleteBudget(b.id) }, 'Delete'))))
      : [el('tr', {}, el('td', { colspan: 3 }, 'No budgets for this month.'))]));
  } catch (err) { toast(err.message); }
}
$('#bud-month').addEventListener('change', loadBudgets);

function resetBudgetForm() {
  const f = $('#budget-form'); f.reset(); f.id.value = '';
  f.month.value = $('#bud-month').value || thisMonth();
  $('#bud-title').textContent = 'Set budget';
  $('#bud-cancel').classList.add('hidden'); clearError(f);
}
function editBudget(b) {
  const f = $('#budget-form');
  f.id.value = b.id; f.category_id.value = b.category_id; f.month.value = b.month; f.amount.value = b.amount;
  $('#bud-title').textContent = 'Edit budget';
  $('#bud-cancel').classList.remove('hidden');
  scrollTo({ top: 0, behavior: 'smooth' });
}
$('#bud-cancel').addEventListener('click', resetBudgetForm);
$('#budget-form').addEventListener('submit', async e => {
  e.preventDefault(); clearError(e.target);
  const d = formData(e.target), id = d.id; delete d.id;
  try {
    await api('budgets.php' + (id ? '?id=' + id : ''), { method: id ? 'PUT' : 'POST', data: d });
    toast(id ? 'Budget updated' : 'Budget saved');
    $('#bud-month').value = d.month;
    resetBudgetForm(); loadBudgets();
  } catch (err) { showError(e.target, err); }
});
async function deleteBudget(id) {
  if (!confirm('Delete this budget?')) return;
  try { await api('budgets.php?id=' + id, { method: 'DELETE' }); toast('Deleted'); loadBudgets(); }
  catch (err) { toast(err.message); }
}

/* ---------- init ---------- */
(async function init() {
  try {
    const r = await api('auth.php?action=me');
    r.user ? showApp(r.user) : showAuth();
  } catch { showAuth(); }
})();