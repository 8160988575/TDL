<?php
declare(strict_types=1);
session_start();

/*
 * The Divine Lands — Land Opportunity Formatter
 * Single-file Core PHP utility. No database or third-party libraries required.
 * Save as land_opportunity_formatter.php and open it through your PHP server.
 */

function e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function clean(string $value, int $max = 500): string {
    $value = trim($value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    return mb_substr($value, 0, $max);
}
function validMapUrl(string $url): bool {
    if ($url === '') return true;
    if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    return $scheme === 'https' && (
        $host === 'maps.app.goo.gl' ||
        $host === 'google.com' || $host === 'www.google.com' ||
        $host === 'maps.google.com' || $host === 'google.co.in' ||
        $host === 'www.google.co.in' || $host === 'maps.google.co.in'
    );
}

/**
 * Resolve a Google Maps short link on the PHP server, then return a direct,
 * cross-platform Google Maps URL. If Google does not expose coordinates in
 * the resolved URL, preserve the resolved Google Maps URL. Never redirect the
 * client through this website.
 */
function normalizeGoogleMapsUrl(string $url): string {
    $url = trim($url);
    if ($url === '' || !validMapUrl($url)) return $url;

    $resolved = $url;
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));

    // Short links need resolving; standard Google Maps URLs can be used as-is.
    if ($host === 'maps.app.goo.gl' && function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; TheDivineLandsMapFormatter/1.0)',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        curl_exec($ch);
        $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        $finalHost = strtolower((string)parse_url($finalUrl, PHP_URL_HOST));
        $allowedFinalHost = in_array($finalHost, [
            'google.com', 'www.google.com', 'maps.google.com',
            'google.co.in', 'www.google.co.in', 'maps.google.co.in',
            'maps.app.goo.gl'
        ], true);
        if ($finalUrl !== '' && filter_var($finalUrl, FILTER_VALIDATE_URL) && $allowedFinalHost) {
            $resolved = $finalUrl;
        }
    }

    // Extract coordinates from common Google Maps URL patterns.
    $patterns = [
        '/@(-?\d{1,3}\.\d+),\s*(-?\d{1,3}\.\d+)/',
        '/!3d(-?\d{1,3}\.\d+)!4d(-?\d{1,3}\.\d+)/',
        '/[?&](?:q|query|destination|center)=(-?\d{1,3}\.\d+)(?:%2C|,)(-?\d{1,3}\.\d+)/i',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $resolved, $m)) {
            $lat = (float)$m[1];
            $lng = (float)$m[2];
            if ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) {
                return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($m[1] . ',' . $m[2]);
            }
        }
    }

    // The resolved URL is already a direct Google URL, not a Divine Lands redirect.
    return $resolved;
}

$defaults = [
    'location' => 'Ognaj, Ahmedabad',
    'map_url' => 'https://maps.app.goo.gl/whuNTbKgpuL4WHBy7',
    'image_url' => '',
    'area' => '6620',
    'area_unit' => 'SQ. YD.',
    'tp' => '54',
    'fp' => '',
    'opportunity' => 'JV Opportunity',
    'price' => '',
    'fsi' => '',
    'zone' => '',
    'road_width' => '',
    'remarks' => '',
    'contact' => '',
    'company' => 'THE DIVINE LANDS',
    'tagline' => 'Land Opportunities | Ahmedabad & Gandhinagar'
];

$data = $defaults;
$errors = [];
$message = '';
$submitted = ($_SERVER['REQUEST_METHOD'] === 'POST');

if ($submitted) {
    foreach ($defaults as $key => $default) {
        $data[$key] = clean((string)($_POST[$key] ?? $default), $key === 'remarks' ? 1500 : 300);
    }
    $allowedUnits = ['SQ. YD.', 'SQ. FT.', 'ACRE', 'HECTARE', 'VIGHAS'];
    if (!in_array($data['area_unit'], $allowedUnits, true)) $data['area_unit'] = 'SQ. YD.';
    $allowedTypes = ['JV Opportunity', 'Outright Sale', 'Joint Development', 'Farmhouse Land', 'Residential Land', 'Commercial Land', 'Industrial Land', 'Investment Opportunity', 'Other'];
    if (!in_array($data['opportunity'], $allowedTypes, true)) $data['opportunity'] = 'Other';

    if ($data['location'] === '') $errors[] = 'Location is required.';
    if ($data['area'] === '') $errors[] = 'Land area is required.';
    if ($data['map_url'] !== '' && !validMapUrl($data['map_url'])) {
        $errors[] = 'Enter a valid HTTPS Google Maps link (maps.app.goo.gl or google.com/maps), or leave it blank.';
    }
    if ($data['map_url'] !== '' && validMapUrl($data['map_url'])) {
        $data['map_url'] = normalizeGoogleMapsUrl($data['map_url']);
    }
    if ($data['image_url'] !== '' && (!filter_var($data['image_url'], FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($data['image_url'], PHP_URL_SCHEME)), ['https','http'], true))) {
        $errors[] = 'Property image must be a valid HTTP or HTTPS image URL, or left blank.';
    }
    if ($data['area'] !== '' && !preg_match('/^[0-9,.\s]+$/', $data['area'])) {
        $errors[] = 'Land area should contain only numbers, commas, spaces, or a decimal point.';
    }

    if (!$errors) {
        $lines = [];
        $lines[] = "📍 " . strtoupper($data['location']);
        $lines[] = "━━━━━━━━━━━━━━━━━━";
        $lines[] = "🏡 LAND OPPORTUNITY";
        $lines[] = "📐 Land Area: " . $data['area'] . ' ' . $data['area_unit'];
        if ($data['tp'] !== '') $lines[] = "🗺️ TP No.: " . $data['tp'];
        if ($data['fp'] !== '') $lines[] = "📌 FP No.: " . $data['fp'];
        $lines[] = "🤝 Opportunity: " . $data['opportunity'];
        if ($data['price'] !== '') $lines[] = "💰 Price / Expectation: " . $data['price'];
        if ($data['fsi'] !== '') $lines[] = "🏗️ FSI: " . $data['fsi'];
        if ($data['zone'] !== '') $lines[] = "📋 Zone: " . $data['zone'];
        if ($data['road_width'] !== '') $lines[] = "🛣️ Road Width: " . $data['road_width'];
        if ($data['remarks'] !== '') {
            $lines[] = "";
            $lines[] = "📝 Key Details:";
            $lines[] = $data['remarks'];
        }
        if ($data['map_url'] !== '') {
            $lines[] = "";
            $lines[] = "📍 Google Maps Location:";
            $lines[] = $data['map_url'];
        }
        $lines[] = "";
        $lines[] = "━━━━━━━━━━━━━━━━━━";
        $lines[] = $data['company'];
        if ($data['tagline'] !== '') $lines[] = $data['tagline'];
        if ($data['contact'] !== '') $lines[] = "Contact: " . $data['contact'];
        $message = implode("\n", $lines);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Land Opportunity Formatter | The Divine Lands</title>
<style>
:root{--ink:#17233b;--muted:#778197;--line:#e5e8ef;--paper:#f3f5f9;--white:#fff;--navy:#101c33;--navy2:#1d3153;--gold:#c5a15c;--gold-light:#f6efdf;--green:#14764a;--shadow:0 16px 42px rgba(20,32,55,.075);--radius:20px}
*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;background:radial-gradient(ellipse at 12% 0%,rgba(197,161,92,.10),transparent 32%),linear-gradient(180deg,#f7f8fb 0%,#eef1f7 100%);color:var(--ink);font:15px/1.55 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;min-height:100vh}
.wrap{max-width:1320px;margin:0 auto;padding:30px 22px 48px}.top{position:relative;overflow:hidden;background:linear-gradient(120deg,#101a2e 0%,#1b2e4e 56%,#2c4163 100%);color:#fff;border:1px solid rgba(255,255,255,.12);border-radius:25px;padding:34px 38px;display:flex;justify-content:space-between;align-items:center;gap:24px;box-shadow:0 24px 55px rgba(15,28,49,.18)}.top:before{content:"";position:absolute;width:360px;height:360px;border:1px solid rgba(226,194,125,.17);border-radius:50%;right:70px;top:-235px;box-shadow:0 0 0 28px rgba(226,194,125,.035),0 0 0 58px rgba(226,194,125,.025)}.top:after{content:"";position:absolute;width:230px;height:230px;border:1px solid rgba(226,194,125,.13);border-radius:50%;right:-75px;bottom:-165px}.topcopy,.topmark{position:relative;z-index:1}.brand{font-size:11px;letter-spacing:.24em;color:#e7c985;font-weight:850;display:flex;align-items:center;gap:10px}.brand:before{content:"";height:2px;width:24px;background:var(--gold);display:inline-block}.top h1{font-size:clamp(26px,3.2vw,39px);letter-spacing:-.035em;margin:12px 0 8px;line-height:1.12;font-weight:760}.top p{margin:0;color:#d5ddec;font-size:14px;max-width:560px}.topmark{width:82px;height:82px;flex:0 0 82px;border:1px solid rgba(226,194,125,.55);border-radius:24px;display:grid;place-items:center;color:#e7c985;background:rgba(255,255,255,.045);font-size:32px;transform:rotate(0deg)}.topmark:after{content:"DL";position:absolute;font-size:13px;letter-spacing:.15em;font-weight:900;color:#fff;transform:translateY(1px)}
.layout{display:grid;grid-template-columns:minmax(0,1.08fr) minmax(360px,.92fr);gap:22px;margin-top:24px;align-items:start}.panel{background:rgba(255,255,255,.96);border:1px solid rgba(222,227,237,.95);border-radius:var(--radius);padding:27px;box-shadow:var(--shadow)}.panel h2{margin:0;font-size:20px;letter-spacing:-.02em;font-weight:760}.sub{color:var(--muted);font-size:13px;margin:5px 0 22px}.section{font-size:10px;font-weight:900;letter-spacing:.15em;color:#9a783b;text-transform:uppercase;margin:26px 0 13px;display:flex;align-items:center;gap:11px}.section:after{content:"";height:1px;background:linear-gradient(90deg,#e7dcc4,transparent);flex:1}.section:first-of-type{margin-top:0}.fields{display:grid;grid-template-columns:1fr 1fr;gap:15px}.field{min-width:0}.field.full{grid-column:1/-1}label{display:block;font-weight:750;font-size:12px;margin-bottom:7px;color:#344057;letter-spacing:.005em}input,select,textarea{width:100%;border:1px solid #dfe4ed;border-radius:11px;background:#fbfcfe;padding:12px 13px;font:inherit;font-size:13px;color:var(--ink);outline:none;transition:border .18s,box-shadow .18s,background .18s,transform .18s}input:hover,select:hover,textarea:hover{border-color:#c5cddd;background:#fff}input:focus,select:focus,textarea:focus{border-color:#a88a4d;background:#fff;box-shadow:0 0 0 4px rgba(197,161,92,.13)}textarea{resize:vertical;min-height:98px}.hint{font-size:11px;color:var(--muted);margin-top:7px}.actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:22px}.btn{border:1px solid transparent;border-radius:11px;padding:12px 17px;font:inherit;font-size:12px;font-weight:850;cursor:pointer;text-decoration:none;display:inline-flex;justify-content:center;align-items:center;gap:8px;transition:transform .18s,box-shadow .18s,background .18s;letter-spacing:.01em}.btn:hover{transform:translateY(-1px);box-shadow:0 7px 16px rgba(22,35,59,.12)}.btn:active{transform:translateY(0)}.primary{background:linear-gradient(135deg,#172642,#243b60);color:#fff;box-shadow:0 5px 12px rgba(23,38,66,.12)}.primary:hover{background:linear-gradient(135deg,#203657,#2d4a73)}.secondary{background:#f3f5f9;color:#344057;border-color:#e4e8ef}.gold{background:linear-gradient(135deg,#f7f0e1,#efe0bd);color:#72551e;border-color:#ead8ad}.preview{position:sticky;top:16px;border-top:3px solid var(--gold)}.previewhead{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:17px}.live{font-size:9px;letter-spacing:.09em;font-weight:900;color:var(--green);background:#e7f6ed;padding:7px 10px;border-radius:30px;white-space:nowrap}.message{white-space:pre-wrap;overflow-wrap:anywhere;background:linear-gradient(180deg,#fbfcfe,#f5f7fb);border:1px solid #e3e8f1;border-radius:14px;padding:21px;min-height:310px;font:13px/1.85 ui-monospace,SFMono-Regular,Consolas,monospace;color:#202b40;box-shadow:inset 0 1px 2px rgba(20,32,55,.025)}.errors{background:#fff1f0;border:1px solid #ffc9c5;color:#9c2820;padding:13px 16px;border-radius:12px;margin:17px 0}.errors ul{margin:6px 0 0;padding-left:20px}.foot{text-align:center;color:#8a93a3;font-size:11px;margin-top:24px}.foot:before{content:"◆";color:var(--gold);font-size:8px;margin-right:8px}.preview .actions .btn{flex:1}.preview .hint{background:#f8f9fc;border-radius:9px;padding:9px 11px;line-height:1.5}.field input::placeholder,.field textarea::placeholder{color:#a0a8b7}

.property-art{overflow:hidden;border:1px solid #d9d0bd;border-radius:16px;background:#fff;box-shadow:0 16px 35px rgba(12,24,43,.13);color:#18253d}
.art-cover{min-height:260px;padding:20px 22px 18px;color:#fff;background-color:#111d32;background-image:radial-gradient(circle at 85% 22%,rgba(205,173,111,.26),transparent 24%),linear-gradient(125deg,#101a2d 0%,#1d3150 62%,#334665 100%);background-position:center;background-size:cover;display:flex;flex-direction:column;position:relative}
.art-cover:after{content:"";position:absolute;right:-60px;top:50px;width:240px;height:240px;border:1px solid rgba(225,197,139,.24);border-radius:50%;box-shadow:0 0 0 24px rgba(225,197,139,.035),0 0 0 52px rgba(225,197,139,.025);pointer-events:none}
.art-topline{display:flex;align-items:center;gap:9px;position:relative;z-index:1}.art-monogram{width:31px;height:31px;border:1px solid #d6b977;color:#e6ca8d;display:grid;place-items:center;font-size:10px;letter-spacing:.08em;font-weight:900}.art-brand{font-size:9px;font-weight:900;letter-spacing:.14em;max-width:45%;overflow-wrap:anywhere}.art-index{margin-left:auto;color:#d6c49d;font-size:8px;letter-spacing:.12em}.art-kicker{font-size:8px;letter-spacing:.24em;color:#d9bd7f;font-weight:800;margin-top:38px;position:relative;z-index:1}.art-location{font-size:clamp(23px,3vw,34px);line-height:1.04;font-weight:850;letter-spacing:-.04em;margin-top:8px;max-width:92%;overflow-wrap:anywhere;position:relative;z-index:1}.art-type{font-size:9px;letter-spacing:.17em;color:#e6d6b4;font-weight:800;margin-top:11px;position:relative;z-index:1}.art-rule{height:1px;width:44px;background:#d4b66f;margin-top:17px;position:relative;z-index:1}.art-description{font-size:10px;color:#dce2ed;margin-top:10px;max-width:260px;position:relative;z-index:1}.art-bottom{display:flex;justify-content:space-between;gap:10px;font-size:7px;letter-spacing:.12em;color:#c8d0dd;margin-top:auto;padding-top:22px;position:relative;z-index:1}.art-body{padding:21px 22px 13px}.art-area{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid #e9e4d9;padding-bottom:17px}.art-label{display:block;font-size:8px;letter-spacing:.16em;color:#987943;font-weight:900}.art-number{font-size:37px;line-height:1.05;font-weight:850;letter-spacing:-.05em;margin-top:5px;color:#16233a}.art-unit{font-size:9px;letter-spacing:.15em;font-weight:800;color:#6c7688;margin-top:4px}.art-area-mark{border-left:1px solid #e5dece;padding-left:15px;color:#b49a62;font-size:9px;line-height:1.6;letter-spacing:.13em;font-weight:900;text-align:right}.art-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 16px}.art-fact{padding:12px 0 10px;border-bottom:1px solid #edf0f4;min-width:0}.art-fact span{display:block;font-size:7px;letter-spacing:.13em;color:#7e8796;font-weight:850}.art-fact strong{display:block;font-size:12px;line-height:1.4;color:#202d44;margin-top:4px;overflow-wrap:anywhere}.art-remarks{padding:14px 0 4px}.art-remarks p{white-space:normal;font-size:10px;line-height:1.6;color:#515d70;margin:6px 0 0;overflow-wrap:anywhere}.art-footer{display:flex;justify-content:space-between;align-items:center;gap:12px;border-top:1px solid #e8e2d5;margin-top:16px;padding-top:14px}.art-footer strong,.art-footer small{display:block;overflow-wrap:anywhere}.art-footer strong{font-size:10px;letter-spacing:.06em;margin-top:4px}.art-footer small{font-size:8px;color:#6d7788;margin-top:3px}.art-map{flex-shrink:0;text-decoration:none;background:#172641;color:#fff;padding:10px 11px;border-radius:5px;font-size:8px;font-weight:900;letter-spacing:.08em}.art-map span{color:#e5c47f;margin-left:5px}.art-disclaimer{border-top:1px solid #f0f1f4;margin-top:14px;padding-top:9px;font-size:7px;color:#9299a5;letter-spacing:.02em}.message-label{font-size:9px;letter-spacing:.16em;color:#9a783b;font-weight:900;margin:22px 0 8px}.art-actions .btn{flex:1}.message{min-height:170px;font-size:11px;line-height:1.7}
@media print{
 @page{size:A4;margin:12mm}
 body{background:#fff!important}.wrap{max-width:none;padding:0}.top,.layout>section:first-child,.previewhead,.art-actions,.message-label,.message,#status,.foot,.errors{display:none!important}.layout{display:block;margin:0}.preview{display:block;position:static;border:0!important;box-shadow:none!important;padding:0!important;margin:0!important}.property-art{width:100%;max-width:150mm;margin:0 auto;border-radius:0;box-shadow:none;break-inside:avoid}.art-cover{min-height:78mm;-webkit-print-color-adjust:exact;print-color-adjust:exact}.art-body{padding:10mm}.art-number{font-size:38pt}.art-location{font-size:27pt}.art-cover,.art-body,.art-map{-webkit-print-color-adjust:exact;print-color-adjust:exact}
}

@media(max-width:900px){.layout{grid-template-columns:1fr}.preview{position:static}.top{padding:28px}.topmark{width:70px;height:70px;flex-basis:70px}}@media(max-width:560px){.wrap{padding:13px 10px 28px}.fields{grid-template-columns:1fr}.field.full{grid-column:auto}.panel{padding:18px;border-radius:16px}.top{padding:24px 20px;border-radius:18px}.top h1{font-size:27px}.top p{font-size:13px}.topmark{display:none}.actions .btn{flex:1}.message{font-size:12px;padding:15px;min-height:250px}.previewhead{align-items:flex-start}.live{margin-top:3px}.sub{margin-bottom:18px}}
</style>
</head>
<body>
<div class="wrap">
<header class="top">
  <div class="topcopy"><div class="brand">THE DIVINE LANDS</div><h1>Land Opportunity Formatter</h1><p>Create polished, consistent property messages ready for WhatsApp.</p></div>
  <div class="topmark" aria-hidden="true">◆</div>
</header>

<?php if ($errors): ?>
<div class="errors"><strong>Please check the following:</strong><ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="layout">
<section class="panel">
<h2>Property details</h2>
<p class="sub">Fill only the details you know. Optional fields are left out of the final message.</p>
<form method="post" action="">
  <div class="section">Location & identification</div>
  <div class="fields">
    <div class="field full"><label for="location">Location / Area *</label><input id="location" name="location" required maxlength="300" placeholder="e.g. Ognaj, Ahmedabad" value="<?= e($data['location']) ?>"></div>
    <div class="field full"><label for="map_url">Google Maps link</label><input id="map_url" name="map_url" type="url" placeholder="https://maps.app.goo.gl/..." value="<?= e($data['map_url']) ?>"><div class="hint">Paste a Google Maps short link or full link. On Generate, the formatter tries to convert short links into a direct Google Maps URL. The final WhatsApp link goes to Google Maps—not this website.</div></div>
    <div class="field full"><label for="image_url">Property / Site Image URL (optional)</label><input id="image_url" name="image_url" type="url" placeholder="Paste a direct image URL" value="<?= e($data['image_url']) ?>"><div class="hint">A real site photo makes the property sheet even more distinctive. Leave blank for the luxury designed background.</div></div>
    <div class="field"><label for="tp">TP Number</label><input id="tp" name="tp" maxlength="100" placeholder="e.g. 54" value="<?= e($data['tp']) ?>"></div>
    <div class="field"><label for="fp">FP Number</label><input id="fp" name="fp" maxlength="100" placeholder="e.g. 12" value="<?= e($data['fp']) ?>"></div>
  </div>

  <div class="section">Land & opportunity</div>
  <div class="fields">
    <div class="field"><label for="area">Land Area *</label><input id="area" name="area" required maxlength="50" placeholder="e.g. 6620" value="<?= e($data['area']) ?>"></div>
    <div class="field"><label for="area_unit">Area Unit</label><select id="area_unit" name="area_unit"><?php foreach (['SQ. YD.','SQ. FT.','ACRE','HECTARE','VIGHAS'] as $unit): ?><option value="<?= e($unit) ?>" <?= $data['area_unit']===$unit?'selected':'' ?>><?= e($unit) ?></option><?php endforeach; ?></select></div>
    <div class="field full"><label for="opportunity">Opportunity Type</label><select id="opportunity" name="opportunity"><?php foreach (['JV Opportunity','Outright Sale','Joint Development','Farmhouse Land','Residential Land','Commercial Land','Industrial Land','Investment Opportunity','Other'] as $type): ?><option value="<?= e($type) ?>" <?= $data['opportunity']===$type?'selected':'' ?>><?= e($type) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="price">Price / Expectation</label><input id="price" name="price" maxlength="300" placeholder="e.g. ₹___ / sq. yd." value="<?= e($data['price']) ?>"></div>
    <div class="field"><label for="fsi">FSI</label><input id="fsi" name="fsi" maxlength="100" placeholder="e.g. 2.7 (if verified)" value="<?= e($data['fsi']) ?>"></div>
    <div class="field"><label for="zone">Zone</label><input id="zone" name="zone" maxlength="100" placeholder="e.g. R1 / R2" value="<?= e($data['zone']) ?>"></div>
    <div class="field"><label for="road_width">Road Width</label><input id="road_width" name="road_width" maxlength="100" placeholder="e.g. 30 m" value="<?= e($data['road_width']) ?>"></div>
    <div class="field full"><label for="remarks">Key Details / Remarks</label><textarea id="remarks" name="remarks" maxlength="1500" placeholder="Add verified details, terms, nearby landmarks, or requirements..."><?= e($data['remarks']) ?></textarea></div>
  </div>

  <div class="section">Branding & contact</div>
  <div class="fields">
    <div class="field"><label for="company">Company Name</label><input id="company" name="company" maxlength="300" value="<?= e($data['company']) ?>"></div>
    <div class="field"><label for="contact">Contact Details</label><input id="contact" name="contact" maxlength="300" placeholder="Phone / email (optional)" value="<?= e($data['contact']) ?>"></div>
    <div class="field full"><label for="tagline">Tagline</label><input id="tagline" name="tagline" maxlength="300" value="<?= e($data['tagline']) ?>"></div>
  </div>
  <div class="actions"><button class="btn primary" type="submit">✦ Generate Message</button><a class="btn secondary" href="<?= e(strtok($_SERVER['REQUEST_URI'] ?? 'land_opportunity_formatter.php', '?')) ?>">Reset</a></div>
</form>
</section>

<section class="panel preview">
<div class="previewhead"><div><h2>Client-ready presentation</h2><p class="sub" style="margin:4px 0 0">A branded opportunity sheet plus a WhatsApp message.</p></div><span class="live">LIVE PREVIEW</span></div>

<article class="property-art" id="propertyArt">
  <div class="art-cover"<?php if ($data['image_url'] !== ''): ?> style="background-image:linear-gradient(90deg,rgba(8,18,35,.94) 0%,rgba(8,18,35,.72) 55%,rgba(8,18,35,.25) 100%),url('<?= e($data['image_url']) ?>')"<?php endif; ?>>
    <div class="art-topline"><span class="art-monogram">DL</span><span class="art-brand"><?= e($data['company']) ?></span><span class="art-index">LAND BRIEF / 01</span></div>
    <div class="art-kicker">CURATED LAND OPPORTUNITY</div>
    <div class="art-location"><?= e(strtoupper($data['location'] ?: 'LAND LOCATION')) ?></div>
    <div class="art-type"><?= e(strtoupper($data['opportunity'])) ?></div>
    <div class="art-rule"></div>
    <div class="art-description">A strategic land opportunity presented by The Divine Lands.</div>
    <div class="art-bottom"><span>AHMEDABAD · GUJARAT</span><span>PRIVATE CLIENT BRIEF</span></div>
  </div>
  <div class="art-body">
    <div class="art-area"><div><span class="art-label">LAND PARCEL</span><div class="art-number"><?= e($data['area'] ?: '—') ?></div><div class="art-unit"><?= e($data['area_unit']) ?></div></div><div class="art-area-mark">LAND<br>ASSET</div></div>
    <div class="art-facts">
      <?php if ($data['tp'] !== ''): ?><div class="art-fact"><span>TP NUMBER</span><strong><?= e($data['tp']) ?></strong></div><?php endif; ?>
      <?php if ($data['fp'] !== ''): ?><div class="art-fact"><span>FP NUMBER</span><strong><?= e($data['fp']) ?></strong></div><?php endif; ?>
      <?php if ($data['fsi'] !== ''): ?><div class="art-fact"><span>FSI</span><strong><?= e($data['fsi']) ?></strong></div><?php endif; ?>
      <?php if ($data['zone'] !== ''): ?><div class="art-fact"><span>ZONE</span><strong><?= e($data['zone']) ?></strong></div><?php endif; ?>
      <?php if ($data['road_width'] !== ''): ?><div class="art-fact"><span>ROAD WIDTH</span><strong><?= e($data['road_width']) ?></strong></div><?php endif; ?>
      <?php if ($data['price'] !== ''): ?><div class="art-fact"><span>EXPECTATION</span><strong><?= e($data['price']) ?></strong></div><?php endif; ?>
    </div>
    <?php if ($data['remarks'] !== ''): ?><div class="art-remarks"><span class="art-label">OPPORTUNITY NOTES</span><p><?= nl2br(e($data['remarks'])) ?></p></div><?php endif; ?>
    <div class="art-footer">
      <div><span class="art-label">PRESENTED BY</span><strong><?= e($data['company']) ?></strong><small><?= e($data['tagline']) ?></small><?php if ($data['contact'] !== ''): ?><small><?= e($data['contact']) ?></small><?php endif; ?></div>
      <?php if ($data['map_url'] !== ''): ?><a class="art-map" href="<?= e($data['map_url']) ?>" target="_blank" rel="noopener">VIEW LOCATION <span>↗</span></a><?php endif; ?>
    </div>
    <div class="art-disclaimer">Property details are subject to verification and due diligence.</div>
  </div>
</article>

<div class="actions art-actions">
  <button class="btn primary" type="button" id="printBtn">▣ Save / Print Property Sheet</button>
  <button class="btn secondary" type="button" id="copyBtn">Copy WhatsApp Text</button>
  <button class="btn gold" type="button" id="whatsappBtn">↗ Open WhatsApp</button>
</div>
<div class="message-label">WHATSAPP MESSAGE</div>
<div id="message" class="message"><?= $message !== '' ? e($message) : e("📍 OGNAJ, AHMEDABAD\n━━━━━━━━━━━━━━━━━━\n🏡 LAND OPPORTUNITY\n📐 Land Area: 6620 SQ. YD.\n🗺️ TP No.: 54\n🤝 Opportunity: JV Opportunity\n\n📍 Google Maps Location:\nhttps://maps.app.goo.gl/whuNTbKgpuL4WHBy7\n\n━━━━━━━━━━━━━━━━━━\nTHE DIVINE LANDS\nLand Opportunities | Ahmedabad & Gandhinagar") ?></div>
<p class="hint" id="status" role="status" aria-live="polite">Your property sheet updates after you click Generate Message.</p>
</section>
</div>
<div class="foot">Keep property details accurate and verified before sharing. Optional fields are omitted when left blank.</div>
</div>
<script>
const messageEl = document.getElementById('message');
const statusEl = document.getElementById('status');
document.getElementById('printBtn').addEventListener('click', () => window.print());
document.getElementById('copyBtn').addEventListener('click', async () => {
  const text = messageEl.innerText;
  try {
    await navigator.clipboard.writeText(text);
    statusEl.textContent = 'Message copied. You can now paste it into WhatsApp.';
  } catch (err) {
    const area = document.createElement('textarea');
    area.value = text; document.body.appendChild(area); area.select();
    const ok = document.execCommand('copy'); area.remove();
    statusEl.textContent = ok ? 'Message copied. You can now paste it into WhatsApp.' : 'Copy was blocked by your browser. Select the preview text and copy it manually.';
  }
});
document.getElementById('whatsappBtn').addEventListener('click', () => {
  const url = 'https://wa.me/?text=' + encodeURIComponent(messageEl.innerText);
  window.open(url, '_blank', 'noopener,noreferrer');
});
</script>
</body>
</html>
