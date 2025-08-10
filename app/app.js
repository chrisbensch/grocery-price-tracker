// Front-end app with inline rename, delete stores, duplicate products,
// drag-and-drop rows and columns, and CSV import/export with Brand.

let rowSortable = null;
let colSortable = null;

const state = {
  stores: [],            // [{id, name, position}]
  products: [],          // [{id, name, brand, position}]
  prices: new Map(),     // key `${productId}-${storeId}` -> number
  selectedProductId: null
};

const els = {
  headerRow: null,
  tableBody: null,
  status: null,
  addStoreForm: null,
  addProductForm: null,
  importCsvForm: null,
  csvFile: null,
  exportCsvBtn: null
};

document.addEventListener('DOMContentLoaded', () => {
  els.headerRow = document.getElementById('headerRow');
  els.tableBody = document.getElementById('tableBody');
  els.status = document.getElementById('status');
  els.addStoreForm = document.getElementById('addStoreForm');
  els.addProductForm = document.getElementById('addProductForm');
  els.importCsvForm = document.getElementById('importCsvForm');
  els.csvFile = document.getElementById('csvFile');
  els.exportCsvBtn = document.getElementById('exportCsvBtn');

  els.addStoreForm.addEventListener('submit', onAddStore);
  els.addProductForm.addEventListener('submit', onAddProduct);
  els.importCsvForm.addEventListener('submit', onImportCsv);
  els.exportCsvBtn.addEventListener('click', onExportCsv);

  init();
});

async function init() {
  try {
    const res = await fetch('api.php?action=init');
    if (!res.ok) throw new Error('Failed to load data');
    const data = await res.json();

    state.stores = data.stores || [];
    state.products = (data.products || []).slice();
    state.prices = new Map();
    (data.prices || []).forEach(p => {
      state.prices.set(key(p.product_id, p.store_id), Number(p.price));
    });

    renderTable();
    updateStatus();
  } catch (err) {
    console.error(err);
    els.status.textContent = 'Failed to load data from server.';
  }
}

function key(productId, storeId) { return `${productId}-${storeId}`; }

function sortByPositionThenId(a, b) {
  if (a.position !== b.position) return a.position - b.position;
  return a.id - b.id;
}

function renderTable() {
  state.products.sort(sortByPositionThenId);
  state.stores.sort(sortByPositionThenId);

  // Render store headers (after first sticky th)
  while (els.headerRow.children.length > 1) {
    els.headerRow.removeChild(els.headerRow.lastChild);
  }
  state.stores.forEach(store => {
    const th = document.createElement('th');
    th.className = 'store-header';
    th.dataset.storeId = store.id;

    const wrap = document.createElement('div');
    wrap.className = 'row-head';

    const handle = document.createElement('button');
    handle.type = 'button';
    handle.className = 'store-drag-handle';
    handle.title = 'Drag to reorder store';
    handle.setAttribute('aria-label', 'Drag to reorder store');
    handle.innerHTML = '<span class="dots">⋮⋮</span>';
    ['mousedown','touchstart','pointerdown'].forEach(ev => handle.addEventListener(ev, e => e.stopPropagation(), { passive: true }));

    const nameSpan = document.createElement('span');
    nameSpan.className = 'store-name';
    nameSpan.textContent = store.name;
    nameSpan.title = 'Click ✎ to rename';

    const actions = document.createElement('div');
    actions.className = 'store-actions';

    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.className = 'edit-btn';
    editBtn.title = 'Rename store';
    editBtn.textContent = '✎';
    editBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      startEditStore(th, store);
    });

    const delBtn = document.createElement('button');
    delBtn.type = 'button';
    delBtn.className = 'action-btn delete-btn';
    delBtn.title = 'Delete store';
    delBtn.textContent = '🗑';
    delBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      onDeleteStore(store.id, store.name);
    });

    actions.appendChild(editBtn);
    actions.appendChild(delBtn);

    wrap.appendChild(handle);
    wrap.appendChild(nameSpan);
    wrap.appendChild(actions);

    th.appendChild(wrap);
    els.headerRow.appendChild(th);
  });

  // Render body
  els.tableBody.innerHTML = '';
  state.products.forEach((product, idx) => {
    const tr = document.createElement('tr');
    tr.dataset.productId = product.id;
    if (state.selectedProductId === product.id) tr.classList.add('selected');

    // Product cell: handle + content (name/brand) + actions
    const tdName = document.createElement('td');
    tdName.className = 'sticky product-col';

    const headWrap = document.createElement('div');
    headWrap.className = 'row-head';

    const handle = document.createElement('button');
    handle.type = 'button';
    handle.className = 'drag-handle';
    handle.title = 'Drag to reorder product';
    handle.setAttribute('aria-label', 'Drag to reorder product');
    handle.innerHTML = '<span class="dots">⋮⋮</span>';
    ['mousedown','touchstart','pointerdown'].forEach(ev => handle.addEventListener(ev, e => e.stopPropagation(), { passive: true }));

    const content = document.createElement('div');
    content.className = 'row-content';

    const nameSpan = document.createElement('span');
    nameSpan.className = 'row-name';
    nameSpan.textContent = product.name;
    nameSpan.title = 'Click to rename';
    nameSpan.addEventListener('click', (e) => {
      e.stopPropagation();
      startEditProduct(tr, product);
    });

    const brandSpan = document.createElement('span');
    brandSpan.className = 'brand-line';
    brandSpan.textContent = product.brand ? `Brand/Type: ${product.brand}` : 'Brand/Type: —';
    brandSpan.title = 'Click to edit brand/type';
    brandSpan.addEventListener('click', (e) => {
      e.stopPropagation();
      startEditBrand(tr, product);
    });

    content.appendChild(nameSpan);
    content.appendChild(brandSpan);

    const actions = document.createElement('div');
    actions.className = 'row-actions';

    const upBtn = document.createElement('button');
    upBtn.type = 'button';
    upBtn.className = 'action-btn';
    upBtn.title = 'Move up';
    upBtn.textContent = '↑';
    upBtn.disabled = idx === 0;
    upBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      onMoveProduct(product.id, 'up');
    });

    const downBtn = document.createElement('button');
    downBtn.type = 'button';
    downBtn.className = 'action-btn';
    downBtn.title = 'Move down';
    downBtn.textContent = '↓';
    downBtn.disabled = idx === state.products.length - 1;
    downBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      onMoveProduct(product.id, 'down');
    });

    const dupBtn = document.createElement('button');
    dupBtn.type = 'button';
    dupBtn.className = 'action-btn';
    dupBtn.title = 'Duplicate product';
    dupBtn.textContent = 'Duplicate';
    dupBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      onDuplicateProduct(product.id);
    });

    const delBtn = document.createElement('button');
    delBtn.type = 'button';
    delBtn.className = 'action-btn delete-btn';
    delBtn.title = 'Delete product';
    delBtn.textContent = 'Delete';
    delBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      onDeleteProduct(product.id);
    });

    actions.appendChild(upBtn);
    actions.appendChild(downBtn);
    actions.appendChild(dupBtn);
    actions.appendChild(delBtn);

    headWrap.appendChild(handle);
    headWrap.appendChild(content);
    headWrap.appendChild(actions);
    tdName.appendChild(headWrap);
    tr.appendChild(tdName);

    // Price cells (in current store order)
    state.stores.forEach(store => {
      const td = document.createElement('td');
      const input = document.createElement('input');
      input.type = 'number';
      input.inputMode = 'decimal'; // better keypad on iOS
      input.min = '0';
      input.step = '0.01';
      input.placeholder = '';
      input.className = 'price-input';
      input.dataset.productId = product.id;
      input.dataset.storeId = store.id;

      const k = key(product.id, store.id);
      if (state.prices.has(k)) input.value = state.prices.get(k).toFixed(2);

      input.addEventListener('change', onPriceChange);
      input.addEventListener('focus', () => selectRow(product.id));
      td.appendChild(input);
      tr.appendChild(td);
    });

    tr.addEventListener('click', () => selectRow(product.id));
    els.tableBody.appendChild(tr);
  });

  ensureRowSortable();
  ensureColSortable();
  highlightBestForSelectedRow();
}

function ensureRowSortable() {
  if (rowSortable) return;
  if (typeof Sortable === 'undefined') {
    console.error('SortableJS not loaded');
    return;
  }
  rowSortable = new Sortable(els.tableBody, {
    handle: '.drag-handle',
    animation: 150,
    ghostClass: 'sortable-ghost',
    chosenClass: 'sortable-chosen',
    dragClass: 'sortable-drag',
    fallbackOnBody: true,
    forceFallback: true,
    swapThreshold: 0.65,
    onChoose: (evt) => {
      const tr = evt.item;
      const pid = Number(tr.dataset.productId);
      selectRow(pid);
    },
    onEnd: async () => {
      const rows = Array.from(els.tableBody.querySelectorAll('tr'));
      const newOrder = rows.map(r => Number(r.dataset.productId));
      const oldOrder = state.products.map(p => p.id);
      const changed = newOrder.length !== oldOrder.length || newOrder.some((id, i) => id !== oldOrder[i]);
      if (!changed) return;

      const prev = state.products.slice();
      try {
        await saveNewProductOrder(newOrder);
        state.products.forEach(p => { p.position = newOrder.indexOf(p.id) + 1; });
        renderTable();
      } catch (e) {
        console.error(e);
        state.products = prev;
        renderTable();
        alert('Could not save new product order.');
      }
    }
  });
}

function ensureColSortable() {
  if (colSortable) return;
  if (typeof Sortable === 'undefined') return;

  colSortable = new Sortable(els.headerRow, {
    handle: '.store-drag-handle',
    draggable: 'th.store-header',
    animation: 150,
    ghostClass: 'sortable-ghost',
    chosenClass: 'sortable-chosen',
    dragClass: 'sortable-drag',
    fallbackOnBody: true,
    forceFallback: true,
    swapThreshold: 0.65,
    onEnd: async () => {
      const ths = Array.from(els.headerRow.querySelectorAll('th.store-header'));
      const newOrder = ths.map(th => Number(th.dataset.storeId));
      const oldOrder = state.stores.map(s => s.id);
      const changed = newOrder.length !== oldOrder.length || newOrder.some((id, i) => id !== oldOrder[i]);
      if (!changed) return;

      const prev = state.stores.slice();
      try {
        await saveNewStoreOrder(newOrder);
        state.stores.forEach(s => { s.position = newOrder.indexOf(s.id) + 1; });
        renderTable();
      } catch (e) {
        console.error(e);
        state.stores = prev;
        renderTable();
        alert('Could not save new store order.');
      }
    }
  });
}

async function saveNewProductOrder(order) {
  const res = await fetch('api.php?action=reorder_products', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ order })
  });
  if (!res.ok) throw new Error('Failed to reorder products');
  return res.json();
}

async function saveNewStoreOrder(order) {
  const res = await fetch('api.php?action=reorder_stores', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ order })
  });
  if (!res.ok) throw new Error('Failed to reorder stores');
  return res.json();
}

function selectRow(productId) {
  state.selectedProductId = productId;
  document.querySelectorAll('#tableBody tr').forEach(tr => {
    tr.classList.toggle('selected', Number(tr.dataset.productId) === productId);
  });
  highlightBestForSelectedRow();
  updateStatus();
}

function computeBestForProduct(productId) {
  let min = Infinity;
  let winners = [];
  state.stores.forEach(store => {
    const k = key(productId, store.id);
    if (state.prices.has(k)) {
      const price = state.prices.get(k);
      if (price < min) {
        min = price;
        winners = [store.id];
      } else if (price === min) {
        winners.push(store.id);
      }
    }
  });
  if (min === Infinity) return { hasPrice: false, min: null, winners: [] };
  return { hasPrice: true, min, winners };
}

function highlightBestForSelectedRow() {
  document.querySelectorAll('#tableBody td .best').forEach(el => el.classList.remove('best'));
  const productId = state.selectedProductId;
  if (!productId) return;
  const { hasPrice, winners } = computeBestForProduct(productId);
  if (!hasPrice) return;
  const tr = document.querySelector(`#tableBody tr[data-product-id="${productId}"]`);
  if (!tr) return;
  const inputs = tr.querySelectorAll('input.price-input');
  inputs.forEach(inp => {
    const storeId = Number(inp.dataset.storeId);
    const k = key(productId, storeId);
    if (state.prices.has(k) && winners.includes(storeId)) inp.classList.add('best');
  });
}

function updateStatus() {
  if (!state.selectedProductId) {
    els.status.textContent = 'Select a product row to see the best price.';
    return;
  }
  const product = state.products.find(p => p.id === state.selectedProductId);
  if (!product) {
    els.status.textContent = 'Select a product row to see the best price.';
    return;
  }
  const { hasPrice, min, winners } = computeBestForProduct(state.selectedProductId);
  if (!hasPrice) {
    els.status.textContent = `${product.name}: no prices yet.`;
    return;
  }
  const storeNames = winners
    .map(id => (state.stores.find(s => s.id === id) || {}).name)
    .filter(Boolean)
    .join(', ');
  els.status.textContent = `Best price for ${product.name}: $${min.toFixed(2)} at ${storeNames}`;
}

async function onAddStore(e) {
  e.preventDefault();
  const form = e.currentTarget;
  const name = form.storeName.value.trim();
  if (!name) return;
  try {
    const res = await fetch('api.php?action=add_store', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ name })
    });
    if (!res.ok) throw new Error('Failed to add store');
    const data = await res.json();
    state.stores.push({ id: data.id, name: data.name, position: data.position });
    renderTable();
    form.reset();
  } catch (err) {
    console.error(err);
    alert('Could not add store. Maybe that name already exists?');
  }
}

async function onAddProduct(e) {
  e.preventDefault();
  const form = e.currentTarget;
  const name = form.productName.value.trim();
  const brand = (form.brandName.value || '').trim();
  if (!name) return;
  try {
    const res = await fetch('api.php?action=add_product', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ name, brand })
    });
    if (!res.ok) throw new Error('Failed to add product');
    const data = await res.json();
    state.products.push({ id: data.id, name: data.name, brand: data.brand || null, position: data.position });
    renderTable();
    form.reset();
  } catch (err) {
    console.error(err);
    alert('Could not add product.');
  }
}

async function onPriceChange(e) {
  const input = e.currentTarget;
  const productId = Number(input.dataset.productId);
  const storeId = Number(input.dataset.storeId);
  let priceStr = input.value.trim();
  const payload = { product_id: productId, store_id: storeId, price: null };
  if (priceStr !== '') {
    const num = Number(priceStr);
    if (Number.isNaN(num) || num < 0) {
      alert('Please enter a valid non-negative number.');
      input.value = '';
      return;
    }
    payload.price = Math.round(num * 100) / 100;
  }
  try {
    const res = await fetch('api.php?action=set_price', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    if (!res.ok) throw new Error('Failed to save price');
    const k = key(productId, storeId);
    if (payload.price === null) {
      state.prices.delete(k);
      input.value = '';
    } else {
      state.prices.set(k, payload.price);
      input.value = payload.price.toFixed(2);
    }
    if (state.selectedProductId === productId) {
      highlightBestForSelectedRow();
      updateStatus();
    }
  } catch (err) {
    console.error(err);
    alert('Could not save price.');
  }
}

async function onMoveProduct(productId, direction) {
  const idx = state.products.findIndex(p => p.id === productId);
  if (idx === -1) return;
  if (direction === 'up' && idx === 0) return;
  if (direction === 'down' && idx === state.products.length - 1) return;
  try {
    const res = await fetch('api.php?action=move_product', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ product_id: productId, direction })
    });
    if (!res.ok) throw new Error('Failed to move product');
    const swapWith = direction === 'up' ? idx - 1 : idx + 1;
    const a = state.products[idx];
    const b = state.products[swapWith];
    const tmpPos = a.position; a.position = b.position; b.position = tmpPos;
    state.products[idx] = b;
    state.products[swapWith] = a;
    renderTable();
  } catch (err) {
    console.error(err);
    alert('Could not reorder product.');
  }
}

async function onDuplicateProduct(productId) {
  try {
    const res = await fetch('api.php?action=duplicate_product', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ product_id: productId })
    });
    if (!res.ok) throw new Error('Failed to duplicate product');
    const dup = await res.json(); // {id, name, brand, position}
    state.products.push({ id: dup.id, name: dup.name, brand: dup.brand || null, position: dup.position });

    // Copy prices locally from original row (so you see them immediately)
    const stores = state.stores.map(s => s.id);
    stores.forEach(sid => {
      const kOld = key(productId, sid);
      if (state.prices.has(kOld)) {
        state.prices.set(key(dup.id, sid), state.prices.get(kOld));
      }
    });

    state.selectedProductId = dup.id;
    renderTable();
    updateStatus();
  } catch (err) {
    console.error(err);
    alert('Could not duplicate product.');
  }
}

async function onDeleteProduct(productId) {
  const product = state.products.find(p => p.id === productId);
  const name = product ? product.name : 'this product';
  if (!confirm(`Delete "${name}"? This will also remove its prices.`)) return;
  try {
    const res = await fetch('api.php?action=delete_product', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ product_id: productId })
    });
    if (!res.ok) throw new Error('Failed to delete product');
    state.products = state.products.filter(p => p.id !== productId);
    for (const k of Array.from(state.prices.keys())) {
      const [pid] = k.split('-');
      if (Number(pid) === productId) state.prices.delete(k);
    }
    if (state.selectedProductId === productId) state.selectedProductId = null;
    renderTable();
    updateStatus();
  } catch (err) {
    console.error(err);
    alert('Could not delete product.');
  }
}

// Stores
async function onDeleteStore(storeId, name) {
  if (!confirm(`Delete store "${name}"? This will remove its prices.`)) return;
  try {
    const res = await fetch('api.php?action=delete_store', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ store_id: storeId })
    });
    if (!res.ok) throw new Error('Failed to delete store');
    state.stores = state.stores.filter(s => s.id !== storeId);
    // Remove all prices for this store locally
    for (const k of Array.from(state.prices.keys())) {
      const sid = Number(k.split('-')[1]);
      if (sid === storeId) state.prices.delete(k);
    }
    renderTable();
    updateStatus();
  } catch (err) {
    console.error(err);
    alert('Could not delete store.');
  }
}

// Inline edit: product name
function startEditProduct(tr, product) {
  const nameEl = tr.querySelector('.row-name');
  if (!nameEl) return;
  const current = product.name;
  const input = document.createElement('input');
  input.type = 'text';
  input.className = 'inline-edit';
  input.value = current;
  nameEl.replaceWith(input);
  input.focus();
  input.select();

  const cancel = () => {
    input.replaceWith(Object.assign(document.createElement('span'), { className: 'row-name', textContent: current }));
    renderTable();
  };
  const save = async () => {
    const newName = input.value.trim();
    if (newName === '' || newName === current) { cancel(); return; }
    try {
      const res = await fetch('api.php?action=update_product', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ product_id: product.id, name: newName })
      });
      if (!res.ok) throw new Error('Rename failed');
      product.name = newName;
      renderTable();
    } catch (e) {
      console.error(e);
      alert('Could not rename product.');
      cancel();
    }
  };

  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); save(); }
    else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
  });
  input.addEventListener('blur', save);
}

// Inline edit: brand/type
function startEditBrand(tr, product) {
  const brandEl = tr.querySelector('.brand-line');
  if (!brandEl) return;
  const current = product.brand || '';
  const input = document.createElement('input');
  input.type = 'text';
  input.className = 'inline-edit';
  input.value = current;
  brandEl.replaceWith(input);
  input.focus();
  input.select();

  const cancel = () => {
    const span = document.createElement('span');
    span.className = 'brand-line';
    span.textContent = current ? `Brand/Type: ${current}` : 'Brand/Type: —';
    span.title = 'Click to edit brand/type';
    span.addEventListener('click', (e) => { e.stopPropagation(); startEditBrand(tr, product); });
    input.replaceWith(span);
  };
  const save = async () => {
    const newBrand = input.value.trim();
    if (newBrand === current) { cancel(); return; }
    try {
      const res = await fetch('api.php?action=update_product', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ product_id: product.id, brand: newBrand })
      });
      if (!res.ok) throw new Error('Brand update failed');
      product.brand = newBrand || null;
      renderTable();
    } catch (e) {
      console.error(e);
      alert('Could not update brand.');
      cancel();
    }
  };

  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); save(); }
    else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
  });
  input.addEventListener('blur', save);
}

// Inline edit: store
function startEditStore(th, store) {
  const nameEl = th.querySelector('.store-name');
  if (!nameEl) return;
  const current = store.name;
  const input = document.createElement('input');
  input.type = 'text';
  input.className = 'inline-edit';
  input.value = current;
  nameEl.replaceWith(input);
  input.focus();
  input.select();

  const cancel = () => {
    input.replaceWith(Object.assign(document.createElement('span'), { className: 'store-name', textContent: current }));
  };
  const save = async () => {
    const newName = input.value.trim();
    if (newName === '' || newName === current) { cancel(); return; }
    try {
      const res = await fetch('api.php?action=rename_store', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ store_id: store.id, name: newName })
      });
      if (!res.ok) throw new Error('Rename failed');
      store.name = newName;
      renderTable();
    } catch (e) {
      console.error(e);
      alert('Could not rename store (maybe duplicate name?).');
      cancel();
    }
  };

  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); save(); }
    else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
  });
  input.addEventListener('blur', save);
}

// CSV
function onExportCsv() {
  window.location.href = 'api.php?action=export_csv';
}

async function onImportCsv(e) {
  e.preventDefault();
  const file = els.csvFile.files[0];
  if (!file) { alert('Choose a CSV file first.'); return; }
  const formData = new FormData();
  formData.append('file', file);
  try {
    const res = await fetch('api.php?action=import_csv', {
      method: 'POST',
      body: formData
    });
    if (!res.ok) throw new Error('Import failed');
    const result = await res.json();
    alert(`Import complete.
Stores: +${result.created_stores} created
Products: +${result.created_products} created
Prices set: ${result.set_prices}
Prices cleared: ${result.cleared_prices}`);
    els.csvFile.value = '';
    await init(); // reload data
  } catch (err) {
    console.error(err);
    alert('Could not import CSV. Header should be: Product, Brand, Store1, Store2, ... (Brand is optional).');
  }
}
