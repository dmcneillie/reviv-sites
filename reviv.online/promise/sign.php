<?php
// reviv NDA — signature store endpoint.
// One central, append-only record of everyone who has signed the NDA page.
//
//   GET  sign.php  -> JSON array of { "name": ..., "date": ..., "sig": ... }
//   POST sign.php  -> JSON body { "name": ..., "date": ..., "sig": ... }
//                     appends one entry and returns the full updated list.
//
// Dependency-free. Entries live in a JSON-lines file whose first line is a
// PHP guard, so if the file is ever requested directly it exits instead of
// dumping its contents. (The names and signatures are shown publicly on the
// NDA page itself by design; the guard just keeps the raw file tidy.)
//
// If the app layout allows it, $DATA_FILE can be pointed outside the web
// root; the default keeps it beside this script.

$DATA_FILE = __DIR__ . '/signatures-data.php';
$GUARD = "<?php http_response_code(403); exit('Forbidden'); ?>";
$MAX_SIG_BYTES = 200 * 1024;   // cap on the base64 signature string
$MAX_NAME_LEN = 80;
$MAX_DATE_LEN = 60;
$MAX_ENTRIES = 1000;

header('Content-Type: application/json');
header('Cache-Control: no-store');

function read_entries($file, $guard) {
    if (!file_exists($file)) return array();
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) return array();
    $out = array();
    foreach ($lines as $line) {
        if ($line === $guard) continue;
        $e = json_decode($line, true);
        if (is_array($e) && isset($e['name']) && isset($e['date']) && isset($e['sig'])) {
            $row = array('name' => $e['name'], 'date' => $e['date'], 'sig' => $e['sig']);
            if (isset($e['base']) && is_numeric($e['base']) && $e['base'] > 0 && $e['base'] <= 1) {
                $row['base'] = round((float)$e['base'], 3);
            }
            if (isset($e['x']) && is_numeric($e['x']) && $e['x'] >= 0 && $e['x'] <= 1) {
                $row['x'] = round((float)$e['x'], 3);
            }
            if (isset($e['y']) && is_numeric($e['y']) && $e['y'] >= 0 && $e['y'] <= 1) {
                $row['y'] = round((float)$e['y'], 3);
            }
            if (!empty($e['locked'])) {
                $row['locked'] = true;
            }
            $out[] = $row;
        }
    }
    return $out;
}

function fail($code, $msg) {
    http_response_code($code);
    echo json_encode(array('error' => $msg));
    exit;
}

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'GET') {
    echo json_encode(read_entries($DATA_FILE, $GUARD));
    exit;
}

if ($method !== 'POST') {
    fail(405, 'Method not allowed.');
}

// ---- POST: validate, then append under an exclusive lock ----
$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > $MAX_SIG_BYTES + 4096) {
    fail(413, 'Request too large.');
}
$in = json_decode($raw, true);
if (!is_array($in)) fail(400, 'Invalid JSON.');

$name = isset($in['name']) ? trim((string)$in['name']) : '';
$date = isset($in['date']) ? trim((string)$in['date']) : '';
$sig  = isset($in['sig'])  ? (string)$in['sig'] : '';

$name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
$date = preg_replace('/[\x00-\x1F\x7F]/u', '', $date);

if ($name === '' || strlen($name) > $MAX_NAME_LEN) fail(422, 'Name missing or too long.');
if ($date === '' || strlen($date) > $MAX_DATE_LEN) fail(422, 'Date missing or too long.');
if (strpos($sig, 'data:image/png;base64,') !== 0 && strpos($sig, 'data:image/jpeg;base64,') !== 0) {
    fail(422, 'Signature must be a PNG or JPEG data URL.');
}
if (strlen($sig) > $MAX_SIG_BYTES) fail(413, 'Signature image too large.');

$entry = array('name' => $name, 'date' => $date, 'sig' => $sig);
if (isset($in['base']) && is_numeric($in['base']) && $in['base'] > 0 && $in['base'] <= 1) {
    $entry['base'] = round((float)$in['base'], 3);
}
if (isset($in['x']) && is_numeric($in['x']) && $in['x'] >= 0 && $in['x'] <= 1) {
    $entry['x'] = round((float)$in['x'], 3);
}
if (isset($in['y']) && is_numeric($in['y']) && $in['y'] >= 0 && $in['y'] <= 1) {
    $entry['y'] = round((float)$in['y'], 3);
}
if (!empty($in['locked'])) {
    $entry['locked'] = true;
}

$fh = fopen($DATA_FILE, 'c+');
if ($fh === false) fail(500, 'Store is not writable.');
if (!flock($fh, LOCK_EX)) { fclose($fh); fail(500, 'Could not lock the store.'); }

$entries = read_entries($DATA_FILE, $GUARD);

// The same signature (same name, date and image) posted again is an update —
// its signer dragged it to a new spot on the page — so it replaces the old
// entry in place instead of duplicating or being skipped.
$match = -1;
foreach ($entries as $i => $e) {
    if ($e['name'] === $entry['name'] && $e['date'] === $entry['date'] && $e['sig'] === $entry['sig']) {
        $match = $i; break;
    }
}

if ($match >= 0) {
    if (!empty($entries[$match]['locked'])) {
        // Locked: the signer set this signature's place for good. Its
        // position never changes again — ignore the update entirely.
    } else {
        $entries[$match] = $entry;
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, $GUARD . "\n");
        foreach ($entries as $e) {
            fwrite($fh, json_encode($e) . "\n");
        }
    }
} else {
    if (count($entries) >= $MAX_ENTRIES) {
        flock($fh, LOCK_UN); fclose($fh);
        fail(409, 'The circle is full.');
    }
    fseek($fh, 0, SEEK_END);
    if (ftell($fh) === 0) fwrite($fh, $GUARD . "\n");
    fwrite($fh, json_encode($entry) . "\n");
    $entries[] = $entry;
}
fflush($fh);
flock($fh, LOCK_UN);
fclose($fh);

http_response_code(201);
echo json_encode($entries);
