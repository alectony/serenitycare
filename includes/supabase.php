<?php
// Some PHP builds (incl. minimal serverless ones) ship without the mbstring extension.
if (!function_exists('mb_substr')) {
    function mb_substr($string, $start, $length = null, $encoding = null) {
        return $length === null ? substr((string) $string, $start) : substr((string) $string, $start, $length);
    }
}

function load_env($path) {
    if (!file_exists($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        list($name, $value) = explode('=', $line, 2);
        $name = trim($name);
        $value = trim(trim($value), '"\'');
        if (!array_key_exists($name, $_ENV)) {
            $_ENV[$name] = $value;
            putenv("$name=$value");
        }
    }
}

load_env(__DIR__ . '/../.env');

function get_supabase_config() {
    $url = getenv('SUPABASE_URL') ?: ($_ENV['SUPABASE_URL'] ?? '');
    $key = getenv('SUPABASE_ANON_KEY') ?: ($_ENV['SUPABASE_ANON_KEY'] ?? '');

    if ($url === '' || $key === '') {
        http_response_code(500);
        exit('Server error: SUPABASE_URL or SUPABASE_ANON_KEY is not set.');
    }
    return ['url' => rtrim(trim($url), '/'), 'anon_key' => trim($key)];
}

/**
 * One cURL helper for everything. Returns ['status' => int, 'data' => mixed, 'curl_error' => string]
 */
function sb_http($method, $endpoint, array $headers, $body = null) {
    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    // accept both ['apikey: x'] and ['apikey' => 'x'] styles
    $normalized = [];
    foreach ($headers as $k => $v) {
        $normalized[] = is_string($k) ? $k . ': ' . $v : $v;
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $normalized);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_NOSIGNAL, 1);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $data = json_decode((string) $response, true);
    return ['status' => $status, 'data' => $data ?? $response, 'curl_error' => $err];
}

function sb_login($email, $password) {
    $c = get_supabase_config();
    $r = sb_http('POST', $c['url'] . '/auth/v1/token?grant_type=password', [
        'Content-Type: application/json',
        'apikey: ' . $c['anon_key'],
    ], ['email' => $email, 'password' => $password]);

    if ($r['status'] === 200 && is_array($r['data'])) {
        return $r['data'];
    }
    if ($r['curl_error'] !== '' || $r['status'] === 0) {
        return ['error' => 'network', 'message' => 'Could not reach the server. Please try again.'];
    }
    return ['error' => 'auth', 'message' => 'Invalid email or password.'];
}

function sb_register($email, $password, $fullName = '', array $extra = []) {
    $c = get_supabase_config();
    $r = sb_http('POST', $c['url'] . '/auth/v1/signup', [
        'Content-Type: application/json',
        'apikey: ' . $c['anon_key'],
    ], ['email' => $email, 'password' => $password, 'data' => array_merge(['full_name' => $fullName], $extra)]);

    if ($r['status'] === 200 || $r['status'] === 201) {
        return is_array($r['data']) ? $r['data'] : [];
    }
    if ($r['curl_error'] !== '' || $r['status'] === 0) {
        return ['error' => 'Could not reach the server. Please try again.'];
    }
    $msg = is_array($r['data']) ? ($r['data']['msg'] ?? $r['data']['error_description'] ?? 'Registration failed') : 'Registration failed';
    return ['error' => $msg];
}

/** Returns the auth user for a token, or null if the token is invalid/expired. */
function sb_get_user($token) {
    // Old home-made "otp_<id>_..." tokens were never verified, so anyone who knew a user id
    // could forge one. They are no longer accepted; OTP logins now get a real Supabase session.
    if (is_string($token) && str_starts_with($token, 'otp_')) {
        return null;
    }
    $c = get_supabase_config();
    $r = sb_http('GET', $c['url'] . '/auth/v1/user', [
        'apikey: ' . $c['anon_key'],
        'Authorization: Bearer ' . $token,
    ]);
    return ($r['status'] === 200 && is_array($r['data'])) ? $r['data'] : null;
}

/**
 * REST call to a Supabase table. Using the user's token means RLS is enforced.
 * Always returns ['status' => int, 'data' => mixed].
 */
function sb_request($method, $table, $query = '', $body = null, $userToken = null, $prefer = 'return=representation') {
    $c = get_supabase_config();
    $endpoint = $c['url'] . '/rest/v1/' . $table . ($query !== '' ? '?' . $query : '');

    $authHeader = ($userToken && !str_starts_with($userToken, 'otp_'))
        ? 'Authorization: Bearer ' . $userToken
        : 'Authorization: Bearer ' . $c['anon_key'];

    $r = sb_http($method, $endpoint, [
        'apikey: ' . $c['anon_key'],
        'Content-Type: application/json',
        'Prefer: ' . $prefer,
        $authHeader,
    ], $body);

    return ['status' => $r['status'], 'data' => $r['data']];
}

function sb_service_key() {
    return trim((string) (getenv('SUPABASE_SERVICE_ROLE_KEY') ?: ($_ENV['SUPABASE_SERVICE_ROLE_KEY'] ?? '')));
}

/**
 * Server-side only REST call using service_role key (falls back to anon key if unset).
 * Intended for trusted server-side operations such as public application submissions.
 */
function sb_service_request($method, $table, $query = '', $body = null, $prefer = 'return=minimal') {
    $serviceKey = sb_service_key();
    if ($serviceKey === '') {
        return sb_request($method, $table, $query, $body, null, $prefer);
    }
    $c = get_supabase_config();
    $endpoint = $c['url'] . '/rest/v1/' . $table . ($query !== '' ? '?' . $query : '');
    $r = sb_http($method, $endpoint, [
        'apikey: ' . $serviceKey,
        'Authorization: Bearer ' . $serviceKey,
        'Content-Type: application/json',
        'Prefer: ' . $prefer,
    ], $body);

    return ['status' => $r['status'], 'data' => $r['data']];
}

/**
 * Server-side only: create/update a profiles row with the service_role key.
 * Bypasses RLS, so call it only after our own checks (e.g. a valid invite code).
 * Returns false if SUPABASE_SERVICE_ROLE_KEY is not set or the write failed.
 */
function sb_service_upsert_profile($userId, array $fields) {
    $key = sb_service_key();
    if ($key === '') {
        return false;
    }
    if (isset($fields['role']) && !in_array($fields['role'], ['patient', 'counselor', 'admin'], true)) {
        return false;
    }
    $c = get_supabase_config();
    $r = sb_http('POST', $c['url'] . '/rest/v1/profiles?on_conflict=id', [
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
        'Prefer: resolution=merge-duplicates,return=representation',
    ], array_merge(['id' => $userId], $fields));
    $ok = $r['status'] >= 200 && $r['status'] < 300 && !empty($r['data']);
    if (!$ok) {
        error_log('sb_service_upsert_profile failed: HTTP ' . $r['status'] . ' ' . substr(json_encode($r['data']), 0, 300));
    }
    return $ok;
}

/** Server-side only: read a profile's role with the service_role key (used to double-check a role change). */
function sb_service_get_role($userId) {
    $key = sb_service_key();
    if ($key === '') {
        return null;
    }
    $c = get_supabase_config();
    $r = sb_http('GET', $c['url'] . '/rest/v1/profiles?select=role&id=eq.' . urlencode($userId), [
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
    ]);
    return ($r['status'] === 200 && !empty($r['data'][0]['role'])) ? $r['data'][0]['role'] : null;
}

/** Server-side only: create a confirmed auth user (admin "Add user"). Returns ['id' => ...] or ['error' => ...]. */
function sb_service_create_user($email, $password, $fullName, array $meta = []) {
    $key = sb_service_key();
    if ($key === '') {
        return ['error' => 'SUPABASE_SERVICE_ROLE_KEY is not set on the server.'];
    }
    $c = get_supabase_config();
    $r = sb_http('POST', $c['url'] . '/auth/v1/admin/users', [
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
    ], [
        'email' => $email,
        'password' => $password,
        'email_confirm' => true,
        'user_metadata' => array_merge(['full_name' => $fullName], $meta),
    ]);
    if ($r['status'] >= 200 && $r['status'] < 300 && !empty($r['data']['id'])) {
        return ['id' => $r['data']['id']];
    }
    $msg = is_array($r['data']) ? ($r['data']['msg'] ?? $r['data']['message'] ?? $r['data']['error_description'] ?? 'Could not create the account.') : 'Could not create the account.';
    return ['error' => $msg];
}

/** Server-side only: block (or unblock) sign-in for an auth user. Best effort. */
function sb_service_set_ban($userId, $banned) {
    $key = sb_service_key();
    if ($key === '') {
        return false;
    }
    $c = get_supabase_config();
    $r = sb_http('PUT', $c['url'] . '/auth/v1/admin/users/' . urlencode($userId), [
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
    ], ['ban_duration' => $banned ? '876000h' : 'none']);
    return $r['status'] >= 200 && $r['status'] < 300;
}

/**
 * Send a 6-digit OTP to the user's email via Supabase Auth
 */
function sb_send_otp($email) {
    $c = get_supabase_config();
    return sb_http('POST', $c['url'] . '/auth/v1/otp', [
        'Content-Type: application/json',
        'apikey: ' . $c['anon_key'],
    ], [
        'email' => $email,
        'create_user' => false,
    ]);
}

/**
 * Verify an email OTP code or recovery token via Supabase Auth
 */
function sb_verify_otp($email, $token, $type = 'email') {
    $c = get_supabase_config();
    return sb_http('POST', $c['url'] . '/auth/v1/verify', [
        'Content-Type: application/json',
        'apikey: ' . $c['anon_key'],
    ], [
        'type' => $type,
        'email' => $email,
        'token' => $token,
    ]);
}

/**
 * Request password recovery email via Supabase Auth
 */
function sb_recover_password($email) {
    $c = get_supabase_config();
    return sb_http('POST', $c['url'] . '/auth/v1/recover', [
        'Content-Type: application/json',
        'apikey: ' . $c['anon_key'],
    ], [
        'email' => $email,
    ]);
}

/**
 * Update authenticated user's password
 */
function sb_update_password($token, $newPassword) {
    $c = get_supabase_config();
    $r = sb_http('PUT', $c['url'] . '/auth/v1/user', [
        'Content-Type: application/json',
        'apikey: ' . $c['anon_key'],
        'Authorization: Bearer ' . $token,
    ], [
        'password' => $newPassword,
    ]);
    return $r['status'] === 200;
}

/**
 * Server-side only: after OUR OTP check passed, start a REAL Supabase session for that user
 * (same kind of token as a password login). Returns the session array or ['error' => ...].
 */
function sb_service_create_session($email) {
    $key = sb_service_key();
    if ($key === '') {
        return ['error' => 'SUPABASE_SERVICE_ROLE_KEY is not set on the server.'];
    }
    $c = get_supabase_config();
    $g = sb_http('POST', $c['url'] . '/auth/v1/admin/generate_link', [
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
    ], ['type' => 'magiclink', 'email' => $email]);
    $hash = is_array($g['data']) ? ($g['data']['hashed_token'] ?? ($g['data']['properties']['hashed_token'] ?? '')) : '';
    if ($g['status'] !== 200 || $hash === '') {
        error_log('sb_service_create_session generate_link failed: HTTP ' . $g['status'] . ' ' . substr(json_encode($g['data']), 0, 300));
        return ['error' => 'Could not start your session. Please try again.'];
    }
    foreach (['magiclink', 'email'] as $type) {
        $v = sb_http('POST', $c['url'] . '/auth/v1/verify', [
            'apikey: ' . $c['anon_key'],
            'Content-Type: application/json',
        ], ['type' => $type, 'token_hash' => $hash]);
        if ($v['status'] === 200 && is_array($v['data']) && !empty($v['data']['access_token'])) {
            return $v['data'];
        }
    }
    error_log('sb_service_create_session verify failed');
    return ['error' => 'Could not start your session. Please try again.'];
}
?>
```[cite: 19]

---

### 2. Full Code: `includes/audit.php`

```php
<?php
// Audit trail + system settings helpers (shared by every role).
require_once __DIR__ . '/supabase.php';

/** Append one audit entry about the signed-in user. Failures never break the page. */
function audit_log($token, $actorId, $actorName, $action, $targetType = '', $targetId = '', $detail = '') {
    if (!$token || !$actorId) {
        return false;
    }
    $r = sb_request('POST', 'audit_logs', '', [
        'actor_id'    => $actorId,
        'actor_name'  => mb_substr((string) $actorName, 0, 120),
        'action'      => $action,
        'target_type' => $targetType !== '' ? $targetType : null,
        'target_id'   => $targetId !== '' ? (string) $targetId : null,
        'detail'      => $detail !== '' ? mb_substr((string) $detail, 0, 500) : null,
    ], $token, 'return=minimal');
    return $r['status'] >= 200 && $r['status'] < 300;
}

/** Shortcut when you already have the $me array from require_role(). */
function audit_from($me, $action, $targetType = '', $targetId = '', $detail = '') {
    return audit_log($me['token'], $me['user']['id'], $me['profile']['full_name'] ?? '', $action, $targetType, $targetId, $detail);
}

function settings_defaults() {
    return [
        'office_open'         => '08:00',
        'office_close'        => '17:00',
        'working_days'        => 'Monday,Tuesday,Wednesday,Thursday,Friday',
        'session_minutes'     => '50',
        'booking_window_days' => '60',
        'idle_timeout'        => '30',
        'require_2fa'         => '0',
        'email_notifications' => '1',
        'sms_reminders'       => '0',
        'audit_retention'     => '90',
        'patient_reg_mode'    => 'open',
        'default_theme'       => 'system',
        'buffer_minutes'      => '15',
        'max_daily_sessions'  => '6',
        'auto_share_dx'       => '0',
        'emergency_banner'    => '1',
        'gmail_smtp_host'     => 'smtp.gmail.com',
        'gmail_smtp_user'     => '',
        'gmail_smtp_pass'     => '',
        'otp_auth_mode'       => 'hybrid', // 'supabase', 'gmail', or 'hybrid'
    ];
}

function get_settings($token) {
    $s = settings_defaults();
    $r = sb_request('GET', 'system_settings', 'select=key,value', null, $token);
    if ($r['status'] === 200 && is_array($r['data'])) {
        foreach ($r['data'] as $row) {
            $s[$row['key']] = (string) $row['value'];
        }
    }
    return $s;
}

function settings_days($settings) {
    return array_values(array_filter(array_map('trim', explode(',', (string) ($settings['working_days'] ?? '')))));
}

/**
 * Creates an in-app notification for a user.
 */
function create_notification($userId, $title, $message, $type = 'system', $token = null) {
    if (!$userId) return false;
    $payload = [
        'user_id'    => $userId,
        'title'      => mb_substr((string) $title, 0, 150),
        'message'    => mb_substr((string) $message, 0, 500),
        'type'       => $type,
        'is_read'    => false,
        'created_at' => date('c'),
    ];
    $res = $token
        ? sb_request('POST', 'notifications', '', $payload, $token, 'return=minimal')
        : sb_service_request('POST', 'notifications', '', $payload, 'return=minimal');

    // Also persist in local notifications backup
    // Vercel serverless has read-only filesystem — use /tmp instead
    $dir = (isset($_SERVER['VERCEL']) || (!is_dir(__DIR__ . '/data') && !@mkdir(__DIR__ . '/data', 0755, true)))
        ? '/tmp' : __DIR__ . '/data';
    $file = $dir . '/sc_notifications.json';
    $notifs = file_exists($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
    $notifs[] = [
        'id'         => bin2hex(random_bytes(8)),
        'user_id'    => $userId,
        'title'      => $title,
        'message'    => $message,
        'type'       => $type,
        'is_read'    => false,
        'created_at' => date('c'),
    ];
    if (count($notifs) > 200) {
        $notifs = array_slice($notifs, -200);
    }
    @file_put_contents($file, json_encode($notifs, JSON_PRETTY_PRINT));

    return ($res['status'] >= 200 && $res['status'] < 300);
}

/**
 * Returns count of unread notifications for a user.
 */
function get_unread_notification_count($userId, $token) {
    if (!$userId) return 0;
    $r = sb_request('GET', 'notifications', 'select=id&user_id=eq.' . urlencode($userId) . '&is_read=eq.false', null, $token);
    if ($r['status'] === 200 && is_array($r['data'])) {
        return count($r['data']);
    }
    // Check local fallback
    $file = (isset($_SERVER['VERCEL']) || !is_dir(__DIR__ . '/data')) ? '/tmp/sc_notifications.json' : __DIR__ . '/data/sc_notifications.json';
    if (file_exists($file)) {
        $notifs = json_decode(file_get_contents($file), true) ?: [];
        $count = 0;
        foreach ($notifs as $n) {
            if ($n['user_id'] === $userId && empty($n['is_read'])) {
                $count++;
            }
        }
        return $count;
    }
    return 0;
}

/**
 * Generate a clean, unique Google Meet link for online appointments.
 */
function generate_google_meet_link($seed = '') {
    $chars = 'abcdefghijklmnopqrstuvwxyz';
    $p1 = ''; for ($i = 0; $i < 3; $i++) { $p1 .= $chars[random_int(0, 25)]; }
    $p2 = ''; for ($i = 0; $i < 4; $i++) { $p2 .= $chars[random_int(0, 25)]; }
    $p3 = ''; for ($i = 0; $i < 3; $i++) { $p3 .= $chars[random_int(0, 25)]; }
    return 'https://meet.google.com/' . $p1 . '-' . $p2 . '-' . $p3;
}
```[cite: 18]