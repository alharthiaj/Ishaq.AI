<?php
/*
 * Ishaq Vision – damage analysis endpoint.
 * POST JSON {mode:"damage"|"vin", images:["data:image/jpeg;base64,...", ...]}
 * Header X-Ishaq-Pin: staff PIN.
 *
 * Secrets live OUTSIDE the web root in:
 *   /home/u658357739/ishaq-vision-config.php
 * which must return:
 *   <?php return ['anthropic_key' => 'sk-ant-...', 'pin' => '1234', 'model' => 'claude-sonnet-5-5'];
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function fail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

/* config lives in the account home: /home/USER/ishaq-vision-config.php */
$cfgPath = (preg_match('#^(/home/[^/]+)/#', __DIR__, $hm) ? $hm[1] : dirname(__DIR__, 5)) . '/ishaq-vision-config.php';
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['ok' => true, 'configured' => is_file($cfgPath)]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'طريقة غير مسموحة');

if (!is_file($cfgPath)) fail(503, 'خدمة التحليل غير مفعّلة بعد. أضف ملف الإعدادات ومفتاح Claude.');
$cfg = require $cfgPath;
$key = $cfg['anthropic_key'] ?? '';
$pin = (string)($cfg['pin'] ?? '');
$model = $cfg['model'] ?? 'claude-sonnet-5-5';
if ($key === '' || $pin === '') fail(503, 'ملف الإعدادات ناقص.');

$given = (string)($_SERVER['HTTP_X_ISHAQ_PIN'] ?? '');
if (!hash_equals($pin, $given)) { usleep(400000); fail(401, 'رمز الدخول غير صحيح.'); }

/* simple per-IP rate limit: 60 requests / hour */
$ip = preg_replace('/[^0-9a-f:.]/i', '', $_SERVER['REMOTE_ADDR'] ?? 'x');
$rl = sys_get_temp_dir() . '/ishaq_vision_rl_' . md5($ip);
$now = time(); $hits = [];
if (is_file($rl)) $hits = array_filter(array_map('intval', explode(',', (string)file_get_contents($rl))), fn($t) => $t > $now - 3600);
if (count($hits) >= 60) fail(429, 'تجاوزت حد التحليل لهذه الساعة. حاول لاحقاً.');
$hits[] = $now; @file_put_contents($rl, implode(',', $hits));

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 40 * 1024 * 1024) fail(413, 'حجم الطلب كبير جداً.');
$body = json_decode($raw, true);
if (!is_array($body)) fail(400, 'طلب غير صالح.');
$mode = ($body['mode'] ?? 'damage') === 'vin' ? 'vin' : 'damage';
$images = $body['images'] ?? [];
if (!is_array($images) || !$images || count($images) > 8) fail(400, 'أرسل من صورة إلى ٨ صور.');

$content = [];
foreach (array_values($images) as $i => $img) {
    if (!is_string($img) || !preg_match('#^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)$#', $img, $m)) fail(400, 'صيغة صورة غير مدعومة.');
    if (strlen($m[2]) > 6 * 1024 * 1024) fail(413, 'إحدى الصور كبيرة جداً.');
    $content[] = ['type' => 'text', 'text' => 'صورة رقم ' . $i];
    $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $m[1], 'data' => $m[2]]];
}

$panels = ['front_bumper','hood','windshield','roof','rear_glass','trunk','rear_bumper',
  'fl_fender','fr_fender','fl_door','fr_door','rl_door','rr_door','rl_quarter','rr_quarter',
  'headlight_l','headlight_r','taillight_l','taillight_r','mirror_l','mirror_r','unknown'];

if ($mode === 'vin') {
    $tool = [
        'name' => 'report_vin',
        'description' => 'Report the vehicle identification number read from the photo.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'vin' => ['type' => 'string', 'description' => '17-character VIN, uppercase, empty if unreadable'],
            'confidence' => ['type' => 'number'],
        ], 'required' => ['vin', 'confidence']],
    ];
    $prompt = 'اقرأ رقم الهيكل (VIN) المكوّن من ١٧ خانة في الصورة. لا تخمّن الخانات غير الواضحة؛ أعد نصاً فارغاً إذا لم يكن مقروءاً.';
} else {
    $damage = ['type' => 'object', 'properties' => [
        'kind' => ['type' => 'string', 'enum' => ['dent','scratch','crack','paint_chip','hail','other']],
        'panel' => ['type' => 'string', 'enum' => $panels],
        'severity' => ['type' => 'string', 'enum' => ['light','medium','heavy']],
        'size' => ['type' => 'string', 'enum' => ['small','medium','large']],
        'paint_intact' => ['type' => 'boolean', 'description' => 'true if the paint over the damage looks unbroken'],
        'pdr' => ['type' => 'string', 'enum' => ['possible','inspection','unlikely'], 'description' => 'paintless dent repair suitability'],
        'bbox' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 4, 'maxItems' => 4,
                   'description' => '[x0,y0,x1,y1] in 0-1000 normalized image coordinates'],
        'confidence' => ['type' => 'number', 'description' => '0-1'],
        'note' => ['type' => 'string', 'description' => 'short Arabic note for the technician'],
    ], 'required' => ['kind','panel','severity','size','paint_intact','pdr','bbox','confidence','note']];
    $tool = [
        'name' => 'report_damages',
        'description' => 'Report visible exterior body damage for each photo.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'images' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'index' => ['type' => 'integer'],
                'view' => ['type' => 'string', 'enum' => ['front','back','left','right','front_left','front_right','rear_left','rear_right','top','detail','interior','unclear']],
                'usable' => ['type' => 'boolean', 'description' => 'false if too dark, blurry, cropped or not a car'],
                'quality_note' => ['type' => 'string'],
                'damages' => ['type' => 'array', 'items' => $damage],
            ], 'required' => ['index','view','usable','damages']]],
            'summary' => ['type' => 'string', 'description' => 'Arabic summary, 2-3 sentences, Saudi workshop tone'],
        ], 'required' => ['images','summary']],
    ];
    $prompt = <<<TXT
أنت فاحص أضرار هيكل سيارات خبير في ورشة إسحاق لإصلاح الصدمات بدون رش (PDR) في الرياض.
افحص كل صورة وحدد الأضرار الظاهرة في الهيكل الخارجي فقط: الطعجات (dent)، الخدوش (scratch)، الكسور والشروخ (crack)، تقشر البوية (paint_chip)، نقرات البرد (hail)، أو غير ذلك.
قواعد:
- لا تعلّم انعكاسات الضوء أو الأوساخ أو خطوط التصميم الطبيعية كأضرار.
- لكل ضرر ارسم مربعاً محكماً حوله بإحداثيات 0-1000 نسبةً لعرض وارتفاع الصورة.
- حدد القطعة (panel) من منظور السائق (left = يسار السائق).
- pdr: possible إذا البوية سليمة والطعجة ناعمة وبعيدة عن الحواف؛ unlikely إذا البوية متشققة أو المعدن مشدود بحدة أو القطعة بلاستيك؛ وinspection إذا غير متأكد.
- إذا الصورة غير صالحة (مظلمة، مهزوزة، مقصوصة) اجعل usable=false واكتب السبب.
- كن دقيقاً ومتحفظاً؛ الأفضل أن تفوّت ضرراً غير واضح من أن تختلق ضرراً.
الملاحظات والملخص بالعربية بلهجة مهنية واضحة.
TXT;
}
$content[] = ['type' => 'text', 'text' => $prompt];

$payload = [
    'model' => $model,
    'max_tokens' => 4096,
    'tools' => [$tool],
    'tool_choice' => ['type' => 'tool', 'name' => $tool['name']],
    'messages' => [['role' => 'user', 'content' => $content]],
];

$ch = curl_init('https://api.anthropic.com/v1/messages');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 120,
    CURLOPT_HTTPHEADER => [
        'content-type: application/json',
        'x-api-key: ' . $key,
        'anthropic-version: 2023-06-01',
    ],
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
]);
$res = curl_exec($ch);
$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);

if ($res === false) fail(502, 'تعذر الاتصال بخدمة التحليل: ' . $err);
$data = json_decode((string)$res, true);
if ($status !== 200) {
    $msg = $data['error']['message'] ?? ('خطأ ' . $status);
    fail(502, 'خدمة التحليل رفضت الطلب: ' . $msg);
}
foreach (($data['content'] ?? []) as $block) {
    if (($block['type'] ?? '') === 'tool_use') {
        $out = $block['input'];
        $out['model'] = $data['model'] ?? $model;
        $out['usage'] = $data['usage'] ?? null;
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
fail(502, 'لم ترجع خدمة التحليل نتيجة صالحة.');
