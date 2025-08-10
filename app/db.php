<?php
// db.php - SQLite connection and schema initialization (with brand migration)

function db_path() {
    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir . DIRECTORY_SEPARATOR . 'groceries.sqlite';
}

function db() {
    static $db = null;
    if ($db !== null) return $db;

    $db = new SQLite3(db_path());
    $db->exec('PRAGMA foreign_keys = ON;');

    // Create tables if not present
    $db->exec('CREATE TABLE IF NOT EXISTS stores (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        position INTEGER NOT NULL DEFAULT 0
    );');

    $db->exec('CREATE TABLE IF NOT EXISTS products (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        position INTEGER NOT NULL DEFAULT 0
        -- brand column may be added via migration below
    );');

    $db->exec('CREATE TABLE IF NOT EXISTS prices (
        product_id INTEGER NOT NULL,
        store_id INTEGER NOT NULL,
        price REAL NOT NULL,
        PRIMARY KEY (product_id, store_id),
        FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
        FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
    );');

    // Migration: add brand column to products if missing
    $hasBrand = false;
    $res = $db->query("PRAGMA table_info(products);");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        if (strcasecmp($row['name'], 'brand') === 0) { $hasBrand = true; break; }
    }
    if (!$hasBrand) {
        $db->exec('ALTER TABLE products ADD COLUMN brand TEXT;');
    }

    return $db;
}

function json_input() {
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

function respond($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function error_response($message, $code = 400) {
    respond(['error' => $message], $code);
}
