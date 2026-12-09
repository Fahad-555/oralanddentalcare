<?php
// Oral & Dental Care — booking endpoint (FREE: PHP + MySQL on the same hosting).
// POST JSON: {name, phone, service, date, time, email, dob, notes,
//              patient_type, visits, source}
// Saves the patient (upsert by phone) + appointment, then mirrors to
// Google Sheets via the Apps Script webhook — the webhook script also
// emails the clinic (GmailApp), so no PHP mail() is used here.
// Returns JSON: {"ok":true,"appointment_id":N,"patient_id":N} or {"ok":false,...}
//
// v2 fixes (2026-12-06 live test): output buffering guarantees clean JSON even
// if config.php carries a BOM or a warning leaks; the Sheet webhook uses cURL
// with redirect-following (Apps Script exec URLs 302-redirect); a 60-second
// duplicate guard stops double-clicks creating duplicate appointments.
//
// v3 fix (2026-12-06, diagnosed 21:32 PKT): REMOVED the @mail() call.
// PHP's mail() is disabled/undefined on this HostingGram server — calling it
// is a fatal Error that @ cannot suppress, and it killed the request right
// after the DB insert (error_log: "Call to undefined function mail()",
// book.php line 127, exactly at the test booking's time). The booking was
// saved but the webhook never ran and no success JSON was returned, so the
// form never showed "All Set!". The Apps Script sends the clinic email now.
//
// v4 hardening (2026-12-08, security + speed fix):
// - CORS locked from '*' to https://oralanddentalcare.pk only.
// - POSTs whose Origin/Referer (when present) is not the clinic site are
//   rejected, so other websites cannot submit bookings from their pages.
// - Per-IP rate limiting: max 5 bookings/hour and 20/day per client IP.
//   File-based store in the system temp dir; FAIL-OPEN on any storage
//   error, so a storage problem can never block a legit booking.
//   Client IP is read Cloudflare-aware (CF-Connecting-IP, then the first
//   X-Forwarded-For entry, then REMOTE_ADDR) — behind Cloudflare every
//   visitor would otherwise share one IP and hit the limit together.
// - Stricter validation: email must be a real email address when given;
//   appt_date must be YYYY-MM-DD, a real calendar date, and no more than
//   1 year ahead; dob, when given, must be a real YYYY-MM-DD date.
// - Security headers on every JSON response. PDO prepared statements,
//   the 60s duplicate guard, the Apps Script webhook mirror and the exact
//   success/error JSON shape are unchanged.
ob_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);

define('ODC_SITE_HOST', 'oralanddentalcare.pk');
define('ODC_SITE_ORIGIN', 'https://oralanddentalcare.pk');
define('ODC_RATE_HOUR_MAX', 5);
define('ODC_RATE_DAY_MAX', 20);

function odc_security_headers() {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Content-Security-Policy: default-src \'none\'; frame-ancestors \'none\'');
    header('Cache-Control: no-store');
}

function respond($data, $code = 200) {
    if (ob_get_level() > 0) { ob_clean(); }
    odc_security_headers();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function odc_client_ip() {
    // Cloudflare sets the real visitor IP here; trust it only as an
    // identifier for rate limiting, never for authentication.
    $candidates = [];
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $candidates[] = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $candidates[] = trim($parts[0]);
    }
    if (!empty($_SERVER['REMOTE_ADDR'])) {
        $candidates[] = trim($_SERVER['REMOTE_ADDR']);
    }
    foreach ($candidates as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP)) { return $ip; }
    }
    return 'unknown';
}

function odc_origin_host($url) {
    if ($url === '' || $url === null) { return null; }
    $host = parse_url((string)$url, PHP_URL_HOST);
    return $host === null ? null : strtolower($host);
}

function odc_is_site_host($host) {
    return $host === ODC_SITE_HOST || $host === ('www.' . ODC_SITE_HOST);
}

// Rate limit: max 5/hour and 20/day per client IP. File store in the
// system temp dir. Any failure (unwritable dir, corrupt file, lock
// problem) FAILS OPEN — the booking is allowed and the error is logged.
function odc_rate_limit_ok($ip) {
    try {
        $dir = sys_get_temp_dir();
        if ($dir === '' || $dir === false || !is_dir($dir) || !is_writable($dir)) {
            return true;
        }
        $file = $dir . DIRECTORY_SEPARATOR . 'odc_rate_' . hash('sha256', $ip) . '.json';
        $now = time();
        $hour_start = $now - 3600;
        $day_start = $now - 86400;
        $data = ['hour' => [], 'day' => []];
        $fp = @fopen($file, 'c+');
        if ($fp === false) { return true; }
        if (!@flock($fp, LOCK_EX)) { @fclose($fp); return true; }
        $raw = @stream_get_contents($fp);
        if ($raw !== false && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) { $data = array_merge($data, $decoded); }
        }
        $data['hour'] = array_values(array_filter(
            (array)$data['hour'],
            function ($t) use ($hour_start) { return is_numeric($t) && (int)$t >= $hour_start; }
        ));
        $data['day'] = array_values(array_filter(
            (array)$data['day'],
            function ($t) use ($day_start) { return is_numeric($t) && (int)$t >= $day_start; }
        ));
        $ok = count($data['hour']) < ODC_RATE_HOUR_MAX
           && count($data['day']) < ODC_RATE_DAY_MAX;
        if ($ok) {
            $data['hour'][] = $now;
            $data['day'][] = $now;
            @ftruncate($fp, 0);
            @rewind($fp);
            @fwrite($fp, json_encode($data));
        }
        @flock($fp, LOCK_UN);
        @fclose($fp);
        return $ok;
    } catch (Throwable $e) {
        error_log('book.php rate-limit fail-open: ' . $e->getMessage());
        return true;
    }
}

// --- CORS: this site only (was: Access-Control-Allow-Origin: *) ---
$req_origin = isset($_SERVER['HTTP_ORIGIN']) ? trim((string)$_SERVER['HTTP_ORIGIN']) : '';
if ($req_origin === ODC_SITE_ORIGIN || $req_origin === 'https://www.' . ODC_SITE_HOST) {
    header('Access-Control-Allow-Origin: ' . $req_origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { respond(null, 204); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'POST only'], 405);
}

// --- Origin / Referer check: reject cross-site submissions ---
// Browsers always send Origin on a fetch POST. If both headers are
// absent (curl, bots, old clients) we allow the request — the rate
// limit and validation below still apply.
$origin_host = odc_origin_host($req_origin);
$referer_host = odc_origin_host(
    isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : null
);
if (($origin_host !== null && !odc_is_site_host($origin_host))
    || ($referer_host !== null && !odc_is_site_host($referer_host))) {
    respond(['ok' => false, 'error' => 'Forbidden'], 403);
}

// --- Rate limit (before any DB work) ---
if (!odc_rate_limit_ok(odc_client_ip())) {
    respond(['ok' => false, 'error' => 'Too many bookings, please try again later'], 429);
}

$config = require __DIR__ . '/config.php';
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { $data = $_POST; }

function field($d, $k) {
    $v = isset($d[$k]) ? trim((string)$d[$k]) : '';
    return mb_substr($v, 0, 500);
}

function valid_ymd($s) {
    if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) { return false; }
    $p = explode('-', $s);
    return checkdate((int)$p[1], (int)$p[2], (int)$p[0]);
}

$name    = field($data, 'name');
$phone   = field($data, 'phone');
$service = field($data, 'service');
if ($name === '' || mb_strlen($name) < 2) {
    respond(['ok' => false, 'error' => 'Name required'], 400);
}
$digits = preg_replace('/\D/', '', $phone);
if (strlen($digits) < 7 || strlen($digits) > 15) {
    respond(['ok' => false, 'error' => 'Valid phone required'], 400);
}
if ($service === '') { $service = 'Not specified'; }
$date  = field($data, 'date') ?: null;
$time  = field($data, 'time') ?: null;
$email = field($data, 'email');
$notes = field($data, 'notes') ?: null;
if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    respond(['ok' => false, 'error' => 'Valid email required'], 400);
}
if ($date !== null) {
    if (!valid_ymd($date)) {
        respond(['ok' => false, 'error' => 'Valid date required'], 400);
    }
    $max_date = date('Y-m-d', strtotime('+1 year'));
    if ($date > $max_date) {
        respond(['ok' => false, 'error' => 'Date too far ahead'], 400);
    }
}
$dob = field($data, 'dob') ?: null;
if ($dob !== null && !valid_ymd($dob)) {
    respond(['ok' => false, 'error' => 'Valid date of birth required'], 400);
}

try {
    $pdo = new PDO(
        'mysql:host=' . $config['db_host'] . ';dbname=' . $config['db_name'] . ';charset=utf8mb4',
        $config['db_user'],
        $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );

    // Patient record: one row per phone number.
    $stmt = $pdo->prepare('SELECT id, name, email FROM patients WHERE phone = ?');
    $stmt->execute([$phone]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($patient) {
        $patient_id = (int)$patient['id'];
        $pdo->prepare('UPDATE patients SET name = ?, email = COALESCE(NULLIF(?, \'\'), email) WHERE id = ?')
            ->execute([$name, $email, $patient_id]);
    } else {
        $pdo->prepare('INSERT INTO patients (name, phone, email) VALUES (?, ?, ?)')
            ->execute([$name, $phone, $email !== '' ? $email : null]);
        $patient_id = (int)$pdo->lastInsertId();
    }

    // Duplicate guard: an identical booking from the same patient within
    // 60 seconds (double-click / retry with no feedback) returns the
    // original appointment instead of inserting a second row.
    $stmt = $pdo->prepare(
        'SELECT id FROM appointments
          WHERE patient_id = ? AND service = ? AND COALESCE(notes, \'\') = COALESCE(?, \'\')
            AND created_at >= NOW() - INTERVAL 60 SECOND
          ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$patient_id, $service, $notes]);
    $dup = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($dup) {
        respond(['ok' => true, 'appointment_id' => (int)$dup['id'], 'patient_id' => $patient_id, 'duplicate' => true]);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO appointments (patient_id, service, appt_date, appt_time, patient_type, email, dob, notes, visits, source, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'Pending\')'
    );
    $stmt->execute([
        $patient_id,
        $service,
        $date,
        $time,
        (field($data, 'patient_type') === 'Returning') ? 'Returning' : 'New',
        $email !== '' ? $email : null,
        $dob,
        $notes,
        field($data, 'visits') ?: null,
        field($data, 'source') ?: 'Website',
    ]);
    $appointment_id = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    error_log('book.php DB error: ' . $e->getMessage());
    respond(['ok' => false, 'error' => 'Database unavailable'], 500);
}

// Email is sent by the Apps Script webhook (GmailApp) — NOT by PHP mail().
// PHP's mail() is disabled/undefined on this hosting: calling it is a fatal
// Error that @ cannot suppress, and it killed the request right after the DB
// insert (no webhook, no success JSON). The webhook below handles the email.

// Mirror to Google Sheets (free Apps Script webhook). Best effort only.
// Apps Script exec URLs 302-redirect, so use cURL with redirect-following;
// fall back to file_get_contents when cURL is unavailable.
if (!empty($config['sheet_webhook'])) {
    $payload = json_encode([
        'appointment_id' => $appointment_id, 'patient_id' => $patient_id,
        'name' => $name, 'phone' => $phone, 'service' => $service,
        'date' => $date, 'time' => $time,
        'patient_type' => field($data, 'patient_type') ?: 'New',
        'email' => $email, 'notes' => $notes,
    ]);
    try {
        if (function_exists('curl_init')) {
            $ch = curl_init($config['sheet_webhook']);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_CONNECTTIMEOUT => 4,
            ]);
            curl_exec($ch);
            curl_close($ch);
        } else {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $payload, 'timeout' => 5, 'ignore_errors' => true,
            ]]);
            @file_get_contents($config['sheet_webhook'], false, $ctx);
        }
    } catch (Throwable $e) { /* ignore — booking is already saved */ }
}

respond(['ok' => true, 'appointment_id' => $appointment_id, 'patient_id' => $patient_id]);
