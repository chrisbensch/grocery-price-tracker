<?php
require_once __DIR__ . '/db.php';

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

if ($action === 'init' && $method === 'GET') {
    $db = db();

    $stores = [];
    $res = $db->query('SELECT id, name, position FROM stores ORDER BY position ASC, id ASC;');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $stores[] = $row;

    $products = [];
    $res = $db->query('SELECT id, name, brand, position FROM products ORDER BY position ASC, id ASC;');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $row['brand'] = $row['brand'] ?? null;
        $products[] = $row;
    }

    $prices = [];
    $res = $db->query('SELECT product_id, store_id, price FROM prices;');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $prices[] = $row;

    respond([
        'stores' => $stores,
        'products' => $products,
        'prices' => $prices
    ]);
}

if ($action === 'add_store' && $method === 'POST') {
    $data = json_input();
    $name = trim($data['name'] ?? '');
    if ($name === '') error_response('Store name required');

    $db = db();
    $posRow = $db->querySingle('SELECT COALESCE(MAX(position),0)+1 FROM stores;');
    $position = (int)$posRow;

    $stmt = $db->prepare('INSERT INTO stores (name, position) VALUES (:name, :position);');
    $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    $stmt->bindValue(':position', $position, SQLITE3_INTEGER);
    $ok = @$stmt->execute();
    if (!$ok) error_response('Store name must be unique', 409);

    $id = $db->lastInsertRowID();
    respond(['id' => $id, 'name' => $name, 'position' => $position], 201);
}

if ($action === 'add_product' && $method === 'POST') {
    $data = json_input();
    $name = trim($data['name'] ?? '');
    $brand = trim($data['brand'] ?? '');
    if ($name === '') error_response('Product name required');

    $db = db();
    $posRow = $db->querySingle('SELECT COALESCE(MAX(position),0)+1 FROM products;');
    $position = (int)$posRow;

    $stmt = $db->prepare('INSERT INTO products (name, brand, position) VALUES (:name, :brand, :position);');
    $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    $stmt->bindValue(':brand', $brand !== '' ? $brand : null, SQLITE3_TEXT);
    $stmt->bindValue(':position', $position, SQLITE3_INTEGER);
    $ok = $stmt->execute();
    if (!$ok) error_response('Failed to add product', 500);

    $id = $db->lastInsertRowID();
    respond(['id' => $id, 'name' => $name, 'brand' => ($brand !== '' ? $brand : null), 'position' => $position], 201);
}

if ($action === 'set_price' && $method === 'POST') {
    $data = json_input();
    $product_id = isset($data['product_id']) ? (int)$data['product_id'] : 0;
    $store_id = isset($data['store_id']) ? (int)$data['store_id'] : 0;
    $price = $data['price'] ?? null;

    if ($product_id <= 0 || $store_id <= 0) error_response('Invalid product or store');

    $db = db();

    $exists = $db->querySingle('SELECT 1 FROM products WHERE id=' . $product_id);
    if ($exists !== 1) error_response('Product not found', 404);
    $exists = $db->querySingle('SELECT 1 FROM stores WHERE id=' . $store_id);
    if ($exists !== 1) error_response('Store not found', 404);

    if ($price === null || $price === '' || !is_numeric($price)) {
        $stmt = $db->prepare('DELETE FROM prices WHERE product_id = :pid AND store_id = :sid;');
        $stmt->bindValue(':pid', $product_id, SQLITE3_INTEGER);
        $stmt->bindValue(':sid', $store_id, SQLITE3_INTEGER);
        $stmt->execute();
        respond(['status' => 'deleted']);
    }

    $price = (float)$price;
    if ($price < 0) error_response('Price must be non-negative');

    $stmt = $db->prepare('INSERT INTO prices (product_id, store_id, price)
                          VALUES (:pid, :sid, :price)
                          ON CONFLICT(product_id, store_id) DO UPDATE SET price = excluded.price;');
    $stmt->bindValue(':pid', $product_id, SQLITE3_INTEGER);
    $stmt->bindValue(':sid', $store_id, SQLITE3_INTEGER);
    $stmt->bindValue(':price', $price, SQLITE3_FLOAT);
    $stmt->execute();

    respond(['status' => 'ok', 'price' => $price]);
}

if ($action === 'delete_product' && $method === 'POST') {
    $data = json_input();
    $product_id = isset($data['product_id']) ? (int)$data['product_id'] : 0;
    if ($product_id <= 0) error_response('Invalid product');

    $db = db();
    $exists = $db->querySingle('SELECT 1 FROM products WHERE id=' . $product_id);
    if ($exists !== 1) error_response('Product not found', 404);

    $stmt = $db->prepare('DELETE FROM products WHERE id = :pid;');
    $stmt->bindValue(':pid', $product_id, SQLITE3_INTEGER);
    $stmt->execute();
    respond(['status' => 'deleted']);
}

if ($action === 'duplicate_product' && $method === 'POST') {
    $data = json_input();
    $product_id = isset($data['product_id']) ? (int)$data['product_id'] : 0;
    if ($product_id <= 0) error_response('Invalid product');

    $db = db();
    $orig = $db->query('SELECT name, COALESCE(brand, "") AS brand FROM products WHERE id = ' . $product_id)->fetchArray(SQLITE3_ASSOC);
    if (!$orig) error_response('Product not found', 404);

    // Build unique name if needed: name (copy), name (copy 2), ...
    $baseName = $orig['name'];
    $brand = $orig['brand'];
    $newName = $baseName;
    $suffix = ' (copy)';
    $i = 1;
    while (true) {
      $stmt = $db->prepare('SELECT COUNT(*) FROM products WHERE name = :n AND COALESCE(brand,"") = :b;');
      $stmt->bindValue(':n', $newName, SQLITE3_TEXT);
      $stmt->bindValue(':b', $brand, SQLITE3_TEXT);
      $count = (int)$stmt->execute()->fetchArray()[0];
      if ($count === 0) break;
      $i++;
      $newName = $baseName . ' (copy ' . $i . ')';
    }

    $position = (int)$db->querySingle('SELECT COALESCE(MAX(position),0)+1 FROM products;');

    $db->exec('BEGIN;');
    $stmt = $db->prepare('INSERT INTO products (name, brand, position) VALUES (:name, :brand, :pos);');
    $stmt->bindValue(':name', $newName, SQLITE3_TEXT);
    $stmt->bindValue(':brand', $brand !== '' ? $brand : null, SQLITE3_TEXT);
    $stmt->bindValue(':pos', $position, SQLITE3_INTEGER);
    $stmt->execute();
    $newId = $db->lastInsertRowID();

    // Copy prices
    $cpy = $db->prepare('INSERT INTO prices (product_id, store_id, price)
                         SELECT :newId, store_id, price FROM prices WHERE product_id = :oldId;');
    $cpy->bindValue(':newId', $newId, SQLITE3_INTEGER);
    $cpy->bindValue(':oldId', $product_id, SQLITE3_INTEGER);
    $cpy->execute();
    $db->exec('COMMIT;');

    respond(['id' => (int)$newId, 'name' => $newName, 'brand' => ($brand !== '' ? $brand : null), 'position' => $position], 201);
}

if ($action === 'move_product' && $method === 'POST') {
    $data = json_input();
    $product_id = isset($data['product_id']) ? (int)$data['product_id'] : 0;
    $direction = strtolower(trim($data['direction'] ?? ''));
    if ($product_id <= 0 || !in_array($direction, ['up','down'], true)) {
        error_response('Invalid request');
    }

    $db = db();
    $stmt = $db->prepare('SELECT id, position FROM products WHERE id = :pid;');
    $stmt->bindValue(':pid', $product_id, SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row) error_response('Product not found', 404);

    $pos = (int)$row['position'];
    if ($direction === 'up') {
        $neighbor = $db->query('SELECT id, position FROM products WHERE position < ' . $pos . ' ORDER BY position DESC, id DESC LIMIT 1;')->fetchArray(SQLITE3_ASSOC);
    } else {
        $neighbor = $db->query('SELECT id, position FROM products WHERE position > ' . $pos . ' ORDER BY position ASC, id ASC LIMIT 1;')->fetchArray(SQLITE3_ASSOC);
    }

    if (!$neighbor) respond(['status' => 'edge']);

    $nid = (int)$neighbor['id'];
    $npos = (int)$neighbor['position'];

    $db->exec('BEGIN;');
    $u1 = $db->prepare('UPDATE products SET position = :p WHERE id = :id;');
    $u1->bindValue(':p', $npos, SQLITE3_INTEGER);
    $u1->bindValue(':id', $product_id, SQLITE3_INTEGER);
    $u1->execute();

    $u2 = $db->prepare('UPDATE products SET position = :p WHERE id = :id;');
    $u2->bindValue(':p', $pos, SQLITE3_INTEGER);
    $u2->bindValue(':id', $nid, SQLITE3_INTEGER);
    $u2->execute();
    $db->exec('COMMIT;');

    respond(['status' => 'ok']);
}

if ($action === 'reorder_products' && $method === 'POST') {
    $data = json_input();
    $order = $data['order'] ?? null;
    if (!is_array($order) || empty($order)) error_response('Invalid order');

    $clean = [];
    foreach ($order as $id) {
        $i = (int)$id;
        if ($i <= 0) error_response('Invalid product id in order');
        $clean[] = $i;
    }
    if (count($clean) !== count(array_unique($clean))) error_response('Duplicate ids in order');

    $db = db();
    $countDb = (int)$db->querySingle('SELECT COUNT(*) FROM products;');
    if ($countDb !== count($clean)) error_response('Order does not include all products');

    $db->exec('BEGIN;');
    $pos = 1;
    $stmt = $db->prepare('UPDATE products SET position = :pos WHERE id = :id;');
    foreach ($clean as $pid) {
        $stmt->bindValue(':pos', $pos, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $pid, SQLITE3_INTEGER);
        $stmt->execute();
        $pos++;
    }
    $db->exec('COMMIT;');

    respond(['status' => 'ok']);
}

/* rename store */
if ($action === 'rename_store' && $method === 'POST') {
    $data = json_input();
    $id = isset($data['store_id']) ? (int)$data['store_id'] : 0;
    $name = trim($data['name'] ?? '');
    if ($id <= 0 || $name === '') error_response('Invalid request');
    $db = db();
    $stmt = $db->prepare('UPDATE stores SET name = :name WHERE id = :id;');
    $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $ok = @$stmt->execute();
    if (!$ok) error_response('Store name must be unique', 409);
    respond(['status' => 'ok']);
}

/* delete store */
if ($action === 'delete_store' && $method === 'POST') {
    $data = json_input();
    $id = isset($data['store_id']) ? (int)$data['store_id'] : 0;
    if ($id <= 0) error_response('Invalid store');
    $db = db();
    $exists = $db->querySingle('SELECT 1 FROM stores WHERE id=' . $id);
    if ($exists !== 1) error_response('Store not found', 404);
    $stmt = $db->prepare('DELETE FROM stores WHERE id = :id;');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $stmt->execute();
    respond(['status' => 'deleted']);
}

/* update product (name and/or brand) */
if ($action === 'update_product' && $method === 'POST') {
    $data = json_input();
    $id = isset($data['product_id']) ? (int)$data['product_id'] : 0;
    $name = array_key_exists('name', $data) ? trim((string)$data['name']) : null;
    $brand = array_key_exists('brand', $data) ? trim((string)$data['brand']) : null;
    if ($id <= 0) error_response('Invalid product');

    if ($name === null && $brand === null) error_response('Nothing to update');

    $db = db();
    $sets = [];
    if ($name !== null) $sets[] = 'name = :name';
    if ($brand !== null) $sets[] = 'brand = :brand';
    $sql = 'UPDATE products SET ' . implode(', ', $sets) . ' WHERE id = :id;';
    $stmt = $db->prepare($sql);
    if ($name !== null) $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    if ($brand !== null) $stmt->bindValue(':brand', ($brand !== '' ? $brand : null), SQLITE3_TEXT);
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $stmt->execute();
    respond(['status' => 'ok']);
}

/* reorder stores */
if ($action === 'reorder_stores' && $method === 'POST') {
    $data = json_input();
    $order = $data['order'] ?? null;
    if (!is_array($order) || empty($order)) error_response('Invalid order');

    $clean = [];
    foreach ($order as $id) {
        $i = (int)$id;
        if ($i <= 0) error_response('Invalid store id in order');
        $clean[] = $i;
    }
    if (count($clean) !== count(array_unique($clean))) error_response('Duplicate ids in order');

    $db = db();
    $countDb = (int)$db->querySingle('SELECT COUNT(*) FROM stores;');
    if ($countDb !== count($clean)) error_response('Order does not include all stores');

    $db->exec('BEGIN;');
    $pos = 1;
    $stmt = $db->prepare('UPDATE stores SET position = :pos WHERE id = :id;');
    foreach ($clean as $sid) {
        $stmt->bindValue(':pos', $pos, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $sid, SQLITE3_INTEGER);
        $stmt->execute();
        $pos++;
    }
    $db->exec('COMMIT;');

    respond(['status' => 'ok']);
}

/* export CSV: Product, Brand, Store1, Store2, ... */
if ($action === 'export_csv' && $method === 'GET') {
    $db = db();

    $stores = [];
    $res = $db->query('SELECT id, name FROM stores ORDER BY position ASC, id ASC;');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $stores[] = $row;

    $products = [];
    $res = $db->query('SELECT id, name, brand FROM products ORDER BY position ASC, id ASC;');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $products[] = $row;

    $priceMap = [];
    $res = $db->query('SELECT product_id, store_id, price FROM prices;');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $priceMap[$row['product_id'] . '-' . $row['store_id']] = $row['price'];
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="grocery_prices.csv"');

    $out = fopen('php://output', 'w');
    $header = array_merge(['Product', 'Brand'], array_map(fn($s) => $s['name'], $stores));
    fputcsv($out, $header);

    foreach ($products as $p) {
        $row = [$p['name'], $p['brand'] ?? ''];
        foreach ($stores as $s) {
            $k = $p['id'] . '-' . $s['id'];
            if (isset($priceMap[$k])) {
                $row[] = number_format((float)$priceMap[$k], 2, '.', '');
            } else {
                $row[] = '';
            }
        }
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

/* import CSV: Product, Brand(optional), Store1, Store2, ... */
if ($action === 'import_csv' && $method === 'POST') {
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        error_response('No file uploaded', 400);
    }
    $tmp = $_FILES['file']['tmp_name'];

    $db = db();
    $fh = fopen($tmp, 'r');
    if (!$fh) error_response('Unable to read file', 400);

    $header = fgetcsv($fh);
    if ($header === false || count($header) < 1) error_response('Invalid CSV header', 400);

    // Normalize header
    $header = array_map(fn($v) => trim((string)$v), $header);
    $lower = array_map('strtolower', $header);
    $hasBrand = (isset($lower[1]) && in_array($lower[1], ['brand', 'type', 'variant'], true));
    $storeNames = array_slice($header, $hasBrand ? 2 : 1);

    // Ensure stores exist (create missing), then reorder stores to match CSV header
    $createdStores = 0;
    $storeIdByName = [];
    $res = $db->query('SELECT id, name FROM stores;');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $storeIdByName[$row['name']] = (int)$row['id'];
    }

    $db->exec('BEGIN;');

    foreach ($storeNames as $name) {
        if ($name === '') continue;
        if (!isset($storeIdByName[$name])) {
            $pos = (int)$db->querySingle('SELECT COALESCE(MAX(position),0)+1 FROM stores;');
            $stmt = $db->prepare('INSERT INTO stores (name, position) VALUES (:name, :pos)');
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            $stmt->bindValue(':pos', $pos, SQLITE3_INTEGER);
            @$stmt->execute();
            if ($db->lastErrorCode() === 19) {
                $sid = (int)$db->querySingle("SELECT id FROM stores WHERE name = '" . SQLite3::escapeString($name) . "';");
                $storeIdByName[$name] = $sid;
            } else {
                $storeIdByName[$name] = (int)$db->lastInsertRowID();
                $createdStores++;
            }
        }
    }

    // Reorder stores to CSV order (others appended)
    $cleanStoreIds = [];
    foreach ($storeNames as $name) {
        if ($name === '') continue;
        if (isset($storeIdByName[$name])) $cleanStoreIds[] = $storeIdByName[$name];
    }
    $res = $db->query('SELECT id FROM stores;');
    $allExisting = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $allExisting[] = (int)$row['id'];
    foreach ($allExisting as $sid) {
        if (!in_array($sid, $cleanStoreIds, true)) $cleanStoreIds[] = $sid;
    }
    $pos = 1;
    $stmt = $db->prepare('UPDATE stores SET position = :pos WHERE id = :id;');
    foreach ($cleanStoreIds as $sid) {
        $stmt->bindValue(':pos', $pos, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $sid, SQLITE3_INTEGER);
        $stmt->execute();
        $pos++;
    }

    // Prepare product map keyed by name + brand
    $productIdByKey = [];
    $res = $db->query('SELECT id, name, COALESCE(brand, "") AS brand FROM products;');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $k = strtolower($row['name']) . '||' . strtolower($row['brand']);
        $productIdByKey[$k] = (int)$row['id'];
    }

    $createdProducts = 0;
    $setPrices = 0;
    $clearedPrices = 0;

    $upsert = $db->prepare('INSERT INTO prices (product_id, store_id, price)
                            VALUES (:pid, :sid, :price)
                            ON CONFLICT(product_id, store_id) DO UPDATE SET price = excluded.price;');
    $del = $db->prepare('DELETE FROM prices WHERE product_id = :pid AND store_id = :sid;');

    $nextProdPos = (int)$db->querySingle('SELECT COALESCE(MAX(position),0)+1 FROM products;');

    while (($row = fgetcsv($fh)) !== false) {
        if (count($row) === 0) continue;
        $row = array_map(fn($v) => is_string($v) ? trim($v) : $v, $row);

        $pname = $row[0] ?? '';
        if ($pname === '') continue;

        $pbrand = $hasBrand ? ($row[1] ?? '') : '';
        $key = strtolower($pname) . '||' . strtolower($pbrand);

        if (!isset($productIdByKey[$key])) {
            $stmt = $db->prepare('INSERT INTO products (name, brand, position) VALUES (:name, :brand, :pos)');
            $stmt->bindValue(':name', $pname, SQLITE3_TEXT);
            $stmt->bindValue(':brand', ($pbrand !== '' ? $pbrand : null), SQLITE3_TEXT);
            $stmt->bindValue(':pos', $nextProdPos, SQLITE3_INTEGER);
            $stmt->execute();
            $pid = (int)$db->lastInsertRowID();
            $productIdByKey[$key] = $pid;
            $nextProdPos++;
            $createdProducts++;
        }
        $pid = $productIdByKey[$key];

        $startIdx = $hasBrand ? 2 : 1;
        for ($i = $startIdx; $i < count($row); $i++) {
            $sname = $storeNames[$i - $startIdx] ?? '';
            if ($sname === '' || !isset($storeIdByName[$sname])) continue;
            $sid = $storeIdByName[$sname];
            $cell = trim((string)$row[$i]);

            if ($cell === '') {
                $del->bindValue(':pid', $pid, SQLITE3_INTEGER);
                $del->bindValue(':sid', $sid, SQLITE3_INTEGER);
                $del->execute();
                $clearedPrices++;
                continue;
            }

            $norm = str_replace(['$', '€', '£', ' '], '', $cell);
            if (strpos($norm, ',') !== false && strpos($norm, '.') === false) {
                $norm = str_replace(',', '.', $norm);
            }
            if (!is_numeric($norm)) continue;
            $price = (float)$norm;
            if ($price < 0) continue;

            $upsert->bindValue(':pid', $pid, SQLITE3_INTEGER);
            $upsert->bindValue(':sid', $sid, SQLITE3_INTEGER);
            $upsert->bindValue(':price', $price, SQLITE3_FLOAT);
            $upsert->execute();
            $setPrices++;
        }
    }

    fclose($fh);
    $db->exec('COMMIT;');

    respond([
        'status' => 'ok',
        'created_stores' => $createdStores,
        'created_products' => $createdProducts,
        'set_prices' => $setPrices,
        'cleared_prices' => $clearedPrices
    ]);
}

error_response('Not found', 404);
