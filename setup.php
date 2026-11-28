<?php
/* One-time setup: saves the Claude API key and staff PIN outside the web root, then locks itself. */
declare(strict_types=1);
header('X-Robots-Tag: noindex');
$home = preg_match('#^(/home/[^/]+)/#', __DIR__, $m) ? $m[1] : dirname(__DIR__, 4);
$cfg = $home . '/ishaq-vision-config.php';
$done = is_file($cfg);
$msg = ''; $ok = false;
if (!$done && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $key = trim((string)($_POST['key'] ?? ''));
    $pin = strtr(trim((string)($_POST['pin'] ?? '')), ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', $key)) $msg = 'المفتاح غير صحيح. لازم يبدأ بـ sk-ant-';
    elseif (!preg_match('/^[0-9]{4,8}$/', $pin)) $msg = 'الرمز لازم يكون من ٤ إلى ٨ أرقام.';
    else {
        $php = "<?php\nreturn " . var_export(['anthropic_key' => $key, 'pin' => $pin, 'model' => 'claude-sonnet-5-5'], true) . ";\n";
        if (@file_put_contents($cfg, $php, LOCK_EX) !== false) { @chmod($cfg, 0600); $ok = true; $done = true; }
        else $msg = 'تعذر حفظ الإعدادات على السيرفر.';
    }
}
?><!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>تفعيل التحليل · إسحاق Vision</title>
<style>
body{margin:0;background:#f2f3f3;color:#1f2223;font:16px/1.6 system-ui,"Segoe UI",Tahoma,sans-serif;display:grid;place-items:center;min-height:100vh;padding:16px}
.c{background:#fff;border:1px solid #dfe2e1;border-radius:16px;padding:28px;max-width:440px;width:100%;box-shadow:0 4px 16px rgba(0,0,0,.06)}
h1{font-size:22px;margin:0 0 6px}p{color:#5d6362;margin:0 0 18px}
label{display:block;font-weight:600;font-size:14px;margin:14px 0 6px}
input{width:100%;box-sizing:border-box;border:1px solid #dfe2e1;border-radius:10px;padding:12px;font:inherit;direction:ltr}
button{margin-top:20px;width:100%;background:#b8232a;color:#fff;border:0;border-radius:10px;padding:13px;font:inherit;font-weight:700;cursor:pointer}
.err{background:#f8e6e7;color:#b8232a;border-radius:10px;padding:10px 12px;margin-bottom:10px}
.ok{background:#e3f2ea;color:#2f8f5b;border-radius:10px;padding:12px}
a{color:#b8232a;font-weight:700}
</style></head><body><div class="c">
<?php if ($ok): ?>
  <h1>تم التفعيل ✓</h1><div class="ok">حفظنا المفتاح والرمز. الحين افتح التطبيق، ومن الإعدادات اكتب نفس الرمز.</div>
  <p style="margin-top:16px"><a href="./">افتح إسحاق Vision</a></p>
<?php elseif ($done): ?>
  <h1>التحليل مفعّل</h1><p>الإعدادات محفوظة من قبل، وهذي الصفحة مقفلة.</p><a href="./">افتح إسحاق Vision</a>
<?php else: ?>
  <h1>تفعيل التحليل بالذكاء الاصطناعي</h1><p>خطوة وحدة وتنحفظ. الصفحة تنقفل بعدها.</p>
  <?php if ($msg): ?><div class="err"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <form method="post" autocomplete="off">
    <label for="key">مفتاح Claude (يبدأ بـ sk-ant-)</label><input id="key" name="key" type="password" required>
    <label for="pin">رمز الموظفين (٤ إلى ٨ أرقام)</label><input id="pin" name="pin" inputmode="numeric" required>
    <button type="submit">حفظ وتفعيل</button>
  </form>
<?php endif; ?>
</div></body></html>
