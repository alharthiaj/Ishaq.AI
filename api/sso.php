<?php
/*
 * Ishaq Vision – single sign-in with the shop app (app.ishaq.com.sa, Supabase).
 *
 * POST {token}            Supabase access token handed over by the shop app.
 *                         Verified with Supabase; the user's profile role must not be "pending".
 *                         Returns a Vision session (HMAC-signed, 30 days).
 * GET  ?check  + header X-Vision-Session   -> {ok, name, role}
 *
 * The HMAC secret is generated once and kept OUTSIDE the web root:
 *   /home/USER/ishaq-vision-sso.php
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const SB_URL = 'https://brbarjjkdbkwqcrrpbre.supabase.co';
const SB_KEY = 'sb_publishable_BmZNZ7rIIxnZNunJBdxhOw_ERnWhnxI'; // publishable key, public by design
const TTL = 30 * 24 * 3600;

function out(int $code, array $body): void { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/')); }

$home = preg_match('#^(/home/[^/]+)/#', __DIR__, $hm) ? $hm[1] : dirname(__DIR__, 5);
$secPath = $home . '/ishaq-vision-sso.php';
if (!is_file($secPath)) {
    $sec = bin2hex(random_bytes(32));
    if (@file_put_contents($secPath, "<?php return '" . $sec . "';\n", LOCK_EX) === false) out(500, ['error' => 'تعذر إنشاء مفتاح الجلسات.']);
    @chmod($secPath, 0600);
}
$secret = (string)(require $secPath);
if (strlen($secret) < 32) out(500, ['error' => 'مفتاح الجلسات غير صالح.']);

function sign(array $p, string $secret): string { $b = b64u(json_encode($p, JSON_UNESCAPED_UNICODE)); return $b . '.' . b64u(hash_hmac('sha256', $b, $secret, true)); }
function verify(string $tok, string $secret): ?array {
    if (!preg_match('/^[A-Za-z0-9_-]{10,2000}\.[A-Za-z0-9_-]{20,100}$/', $tok)) return null;
    [$b, $s] = explode('.', $tok, 2);
    if (!hash_equals(b64u(hash_hmac('sha256', $b, $secret, true)), $s)) return null;
    $p = json_decode(b64ud($b), true);
    if (!is_array($p) || ($p['exp'] ?? 0) < time()) return null;
    return $p;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $p = verify((string)($_SERVER['HTTP_X_VISION_SESSION'] ?? ''), $secret);
    if (!$p) out(401, ['ok' => false]);
    out(200, ['ok' => true, 'name' => $p['name'] ?? '', 'role' => $p['role'] ?? '', 'exp' => $p['exp']]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'طريقة غير مسموحة']);

/* rate limit: 30 sign-ins / hour / IP */
$ip = preg_replace('/[^0-9a-f:.]/i', '', $_SERVER['REMOTE_ADDR'] ?? 'x');
$rl = sys_get_temp_dir() . '/ishaq_vision_sso_' . md5($ip);
$now = time(); $hits = [];
if (is_file($rl)) $hits = array_filter(array_map('intval', explode(',', (string)file_get_contents($rl))), fn($t) => $t > $now - 3600);
if (count($hits) >= 30) out(429, ['error' => 'محاولات كثيرة. حاول بعد قليل.']);
$hits[] = $now; @file_put_contents($rl, implode(',', $hits));

$body = json_decode((string)file_get_contents('php://input', false, null, 0, 8192), true);
$token = is_array($body) ? (string)($body['token'] ?? '') : '';
if (!preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token) || strlen($token) > 4096) out(400, ['error' => 'رمز الدخول غير صالح.']);

function sb(string $path, string $token): array {
    $ch = curl_init(SB_URL . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['apikey: ' . SB_KEY, 'Authorization: Bearer ' . $token, 'Accept: application/json']]);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, is_string($res) ? json_decode($res, true) : null];
}
[$c1, $user] = sb('/auth/v1/user', $token);
if ($c1 !== 200 || !is_array($user) || empty($user['id'])) out(401, ['error' => 'انتهت صلاحية الدخول. افتح Vision من تطبيق الورشة مرة ثانية.']);
$uid = (string)$user['id'];
if (!preg_match('/^[0-9a-f-]{36}$/', $uid)) out(401, ['error' => 'حساب غير صالح.']);
[$c2, $rows] = sb('/rest/v1/profiles?select=role,name&id=eq.' . $uid, $token);
$prof = ($c2 === 200 && is_array($rows) && isset($rows[0])) ? $rows[0] : null;
$role = (string)($prof['role'] ?? 'pending');
if ($role === '' || $role === 'pending') out(403, ['error' => 'حسابك في تطبيق الورشة بانتظار موافقة المالك.']);

$name = mb_substr((string)($prof['name'] ?? ($user['email'] ?? '')), 0, 60);
$exp = time() + TTL;
out(200, ['ok' => true, 'session' => sign(['uid' => $uid, 'name' => $name, 'role' => $role, 'exp' => $exp], $secret), 'name' => $name, 'role' => $role, 'exp' => $exp]);
