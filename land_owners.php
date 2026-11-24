<?php
/* =========================================================
   THE DIVINE LANDS — LAND INFORMATION
   Separate database page for owner/survey research.
   Does NOT use or modify available_lands.
   ========================================================= */

session_start();

$con = @mysqli_connect('localhost', 'root', '', 'tdl');
if (!$con) {
    die('Database connection failed: ' . htmlspecialchars(mysqli_connect_error(), ENT_QUOTES, 'UTF-8'));
}
mysqli_set_charset($con, 'utf8mb4');

/* Automatically prepare the page's own table. No manual SQL setup required. */
$createTable = "CREATE TABLE IF NOT EXISTS land_information (
    id INT NOT NULL AUTO_INCREMENT,
    area_name VARCHAR(150) NOT NULL,
    road_name VARCHAR(200) NOT NULL,
    owner_name VARCHAR(200) NOT NULL,
    survey_number VARCHAR(100) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    location_address TEXT DEFAULT NULL,
    latitude DECIMAL(10,7) DEFAULT NULL,
    longitude DECIMAL(10,7) DEFAULT NULL,
    available_for_sale TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_land_area (area_name),
    KEY idx_land_road (road_name),
    KEY idx_land_sale (available_for_sale)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
if (!mysqli_query($con, $createTable)) {
    die('Could not prepare Land Information storage: ' . htmlspecialchars(mysqli_error($con), ENT_QUOTES, 'UTF-8'));
}

function e($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['land_information_csrf'])) {
    $_SESSION['land_information_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['land_information_csrf'];

function verify_csrf() {
    if (empty($_POST['csrf']) || !hash_equals($_SESSION['land_information_csrf'], (string)$_POST['csrf'])) {
        die('Invalid request.');
    }
}

function redirect_page() {
    header('Location: land_owners.php');
    exit;
}

/* Save new record / update existing record */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_land'])) {
    verify_csrf();

    $id = (int)($_POST['id'] ?? 0);
    $area = trim($_POST['area_name'] ?? '');
    $road = trim($_POST['road_name'] ?? '');
    $owner = trim($_POST['owner_name'] ?? '');
    $survey = trim($_POST['survey_number'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $address = trim($_POST['location_address'] ?? '');
    $latitude = trim($_POST['latitude'] ?? '');
    $longitude = trim($_POST['longitude'] ?? '');
    $available = isset($_POST['available_for_sale']) ? 1 : 0;

    if ($area === '' || $road === '' || $owner === '') {
        die('Area name, road name and owner name are required.');
    }

    $lat = ($latitude === '') ? null : (float)$latitude;
    $lng = ($longitude === '') ? null : (float)$longitude;

    if ($id > 0) {
        $sql = "UPDATE land_information
                SET area_name=?, road_name=?, owner_name=?, survey_number=?,
                    description=?, location_address=?, latitude=?, longitude=?,
                    available_for_sale=?
                WHERE id=? LIMIT 1";
        $st = mysqli_prepare($con, $sql);
        if (!$st) die('Update prepare failed: ' . e(mysqli_error($con)));
        mysqli_stmt_bind_param($st, 'ssssssddii', $area, $road, $owner, $survey, $description, $address, $lat, $lng, $available, $id);
    } else {
        $sql = "INSERT INTO land_information
                (area_name, road_name, owner_name, survey_number, description,
                 location_address, latitude, longitude, available_for_sale)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $st = mysqli_prepare($con, $sql);
        if (!$st) die('Insert prepare failed: ' . e(mysqli_error($con)));
        mysqli_stmt_bind_param($st, 'ssssssddi', $area, $road, $owner, $survey, $description, $address, $lat, $lng, $available);
    }

    if (!mysqli_stmt_execute($st)) {
        die('Save failed: ' . e(mysqli_stmt_error($st)));
    }
    mysqli_stmt_close($st);
    redirect_page();
}

/* Delete record */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_land'])) {
    verify_csrf();
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
        $st = mysqli_prepare($con, "DELETE FROM land_information WHERE id=? LIMIT 1");
        if (!$st) die('Delete prepare failed: ' . e(mysqli_error($con)));
        mysqli_stmt_bind_param($st, 'i', $id);
        mysqli_stmt_execute($st);
        mysqli_stmt_close($st);
    }
    redirect_page();
}

/* Edit record */
$edit_id = (int)($_GET['edit'] ?? 0);
$editing = null;
if ($edit_id > 0) {
    $st = mysqli_prepare($con, "SELECT * FROM land_information WHERE id=? LIMIT 1");
    if (!$st) die('Edit query failed: ' . e(mysqli_error($con)));
    mysqli_stmt_bind_param($st, 'i', $edit_id);
    mysqli_stmt_execute($st);
    mysqli_stmt_bind_result($st, $rid, $rarea, $rroad, $rowner, $rsurvey, $rdesc, $raddress, $rlat, $rlng, $ravail, $rcreated, $rupdated);
    if (mysqli_stmt_fetch($st)) {
        $editing = [
            'id'=>$rid, 'area_name'=>$rarea, 'road_name'=>$rroad, 'owner_name'=>$rowner,
            'survey_number'=>$rsurvey, 'description'=>$rdesc, 'location_address'=>$raddress,
            'latitude'=>$rlat, 'longitude'=>$rlng, 'available_for_sale'=>$ravail
        ];
    }
    mysqli_stmt_close($st);
}

/* Filters */
$search = trim($_GET['search'] ?? '');
$area_filter = trim($_GET['area'] ?? '');
$road_filter = trim($_GET['road'] ?? '');
$sale_filter = (string)($_GET['sale'] ?? '');

$sql = "SELECT id, area_name, road_name, owner_name, survey_number, description,
               location_address, latitude, longitude, available_for_sale
        FROM land_information";
$where = [];
$params = [];
$types = '';

if ($search !== '') {
    $where[] = "(area_name LIKE ? OR road_name LIKE ? OR owner_name LIKE ?
                OR survey_number LIKE ? OR description LIKE ? OR location_address LIKE ?)";
    $like = '%' . $search . '%';
    for ($i=0; $i<6; $i++) $params[] = $like;
    $types .= 'ssssss';
}
if ($area_filter !== '') {
    $where[] = "area_name=?";
    $params[] = $area_filter;
    $types .= 's';
}
if ($road_filter !== '') {
    $where[] = "road_name=?";
    $params[] = $road_filter;
    $types .= 's';
}
if ($sale_filter === '1' || $sale_filter === '0') {
    $where[] = "available_for_sale=?";
    $params[] = (int)$sale_filter;
    $types .= 'i';
}
if ($where) $sql .= " WHERE " . implode(" AND ", $where);
$sql .= " ORDER BY area_name ASC, road_name ASC, owner_name ASC";

$st = mysqli_prepare($con, $sql);
if (!$st) die('List query failed: ' . e(mysqli_error($con)));
if ($params) {
    $bind = [$st, $types];
    foreach ($params as $k => $v) $bind[] = &$params[$k];
    call_user_func_array('mysqli_stmt_bind_param', $bind);
}
mysqli_stmt_execute($st);
mysqli_stmt_bind_result($st, $id, $area, $road, $owner, $survey, $description, $address, $lat, $lng, $available);
$rows = [];
while (mysqli_stmt_fetch($st)) {
    $rows[] = [
        'id'=>$id, 'area_name'=>$area, 'road_name'=>$road, 'owner_name'=>$owner,
        'survey_number'=>$survey, 'description'=>$description, 'location_address'=>$address,
        'latitude'=>$lat, 'longitude'=>$lng, 'available_for_sale'=>$available
    ];
}
mysqli_stmt_close($st);

/* Dropdown values */
$areas = [];
$res = mysqli_query($con, "SELECT DISTINCT area_name FROM land_information WHERE TRIM(area_name)<>'' ORDER BY area_name");
if ($res) while ($r = mysqli_fetch_assoc($res)) $areas[] = $r['area_name'];

$roads = [];
$res = mysqli_query($con, "SELECT DISTINCT road_name FROM land_information WHERE TRIM(road_name)<>'' ORDER BY road_name");
if ($res) while ($r = mysqli_fetch_assoc($res)) $roads[] = $r['road_name'];

$f = [
    'id'=>$editing['id'] ?? '',
    'area_name'=>$editing['area_name'] ?? '',
    'road_name'=>$editing['road_name'] ?? '',
    'owner_name'=>$editing['owner_name'] ?? '',
    'survey_number'=>$editing['survey_number'] ?? '',
    'description'=>$editing['description'] ?? '',
    'location_address'=>$editing['location_address'] ?? '',
    'latitude'=>$editing['latitude'] ?? '',
    'longitude'=>$editing['longitude'] ?? '',
    'available_for_sale'=>$editing['available_for_sale'] ?? 1
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>The Divine Lands | Land Information</title>
<style>
*{box-sizing:border-box}
:root{--navy:#061a31;--navy2:#0c3152;--blue:#347cad;--gold:#e4b45b;--green:#159653;--red:#c93742;--ink:#14283d;--muted:#77899a;--line:#dfe7ee;--bg:#f3f6f9}
body{margin:0;background:radial-gradient(circle at 0 0,rgba(228,180,91,.09),transparent 25%),radial-gradient(circle at 100% 10%,rgba(52,124,173,.08),transparent 28%),var(--bg);color:var(--ink);font-family:Inter,"Segoe UI",Arial,sans-serif;-webkit-font-smoothing:antialiased}
.page{width:min(1250px,calc(100% - 34px));margin:auto;padding:23px 0 45px}
.hero{position:relative;overflow:hidden;padding:27px 30px;border-radius:22px;color:#fff;background:radial-gradient(circle at 73% 30%,rgba(68,132,181,.23),transparent 29%),linear-gradient(125deg,#04172d,#092744 58%,#113f64);box-shadow:0 18px 48px rgba(5,27,48,.16)}
.brand-small{color:var(--gold);font-size:10px;font-weight:900;letter-spacing:2.5px;margin-bottom:6px}
.hero h1{margin:0;font-size:30px;letter-spacing:-.7px}.hero p{margin:7px 0 0;color:#aec1d2;font-size:13px}
.hero-link{position:absolute;right:25px;top:25px;padding:10px 14px;border:1px solid rgba(255,255,255,.18);border-radius:999px;color:#eaf1f7;background:rgba(255,255,255,.07);text-decoration:none;font-size:11px;font-weight:800}
.toolbar,.form-card{margin-top:20px;padding:17px;border:1px solid var(--line);border-radius:16px;background:#fff;box-shadow:0 10px 30px rgba(15,40,65,.06)}
.toolbar-top,.form-head,.results{display:flex;justify-content:space-between;align-items:center;gap:12px}
.toolbar-title h2,.form-head h2,.results h2{margin:0;font-size:18px}.toolbar-title p,.results p{margin:4px 0 0;color:var(--muted);font-size:11px}
.add,.save{height:41px;padding:0 16px;border:0;border-radius:9px;background:linear-gradient(135deg,#147e45,#1ca45c);color:#fff;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:850;cursor:pointer}
.filters{display:grid;grid-template-columns:2fr 1fr 1fr 150px 80px;gap:9px;margin-top:14px}
.input,.select,.textarea{width:100%;padding:0 11px;border:1px solid #d7e0e8;border-radius:9px;outline:0;background:#fafcfd;color:#203348;font:12px Inter,"Segoe UI",Arial,sans-serif}
.input,.select{height:42px}.textarea{min-height:100px;padding:11px;resize:vertical;line-height:1.5}
.input:focus,.select:focus,.textarea:focus{border-color:#4b8cbd;box-shadow:0 0 0 4px rgba(52,124,173,.08);background:#fff}
.filter{height:42px;border:0;border-radius:9px;background:linear-gradient(135deg,#092846,#1d638f);color:#fff;font-size:11px;font-weight:850;cursor:pointer}
.clear{height:42px;display:flex;align-items:center;justify-content:center;border:1px solid #dce4eb;border-radius:9px;background:#f6f8fa;color:#5c7287;text-decoration:none;font-size:10px;font-weight:850}
.form-head{margin-bottom:16px}.close{color:#5b7286;text-decoration:none;font-size:11px;font-weight:850}
.form-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}
.field label{display:block;margin:0 0 6px 2px;color:#50677b;font-size:10px;font-weight:900;letter-spacing:.8px;text-transform:uppercase}
.field.full{grid-column:1/-1}.sale-check{display:flex;align-items:center;gap:9px;min-height:42px;padding:0 12px;border:1px solid #cfe8d8;border-radius:9px;background:#f2fbf5;color:#167743;font-size:12px;font-weight:800}.sale-check input{width:16px;height:16px;accent-color:#159653}
.help{margin-top:5px;color:#8997a5;font-size:10px}.actions{display:flex;gap:9px;margin-top:16px}.cancel{height:41px;padding:0 16px;border:1px solid #dce4eb;border-radius:9px;background:#f6f8fa;color:#5c7287;text-decoration:none;display:inline-flex;align-items:center;font-size:11px;font-weight:850}
.results{margin:22px 2px 11px;align-items:end}.count{padding:7px 11px;border:1px solid #dce5ec;border-radius:999px;background:#fff;color:#5e7488;font-size:11px;font-weight:850}
.list{display:flex;flex-direction:column;gap:9px}
.land{display:grid;grid-template-columns:minmax(150px,1fr) minmax(130px,.8fr) minmax(160px,1fr) minmax(120px,.8fr) minmax(150px,1fr) auto;gap:0;align-items:stretch;overflow:hidden;border:1px solid var(--line);border-radius:13px;background:#fff;box-shadow:0 4px 16px rgba(15,40,65,.04)}
.cell{min-width:0;padding:13px;border-right:1px solid #edf1f4}.label{margin-bottom:5px;color:#9a702c;font-size:9px;font-weight:900;letter-spacing:.9px;text-transform:uppercase}.value{color:#1b3045;font-size:12px;font-weight:750;line-height:1.45;overflow-wrap:anywhere}.sub{margin-top:5px;color:#718397;font-size:11px;line-height:1.45;overflow-wrap:anywhere}.location-link{display:block;width:fit-content;max-width:100%;margin-top:6px;color:#176b9d;font-size:11px;font-weight:800;line-height:1.45;text-decoration:none;overflow-wrap:anywhere}.location-link:hover{text-decoration:underline;color:#0b456b}.location-link span{white-space:nowrap}.location-coords{display:block;width:fit-content;margin-top:5px;color:#72869a;font-size:10px;font-weight:700;text-decoration:none}.location-coords:hover{color:#176b9d;text-decoration:underline}
.status{display:inline-flex;padding:5px 8px;border:1px solid #c4e8d1;border-radius:7px;background:#effaf4;color:#157a43;font-size:9px;font-weight:900}.status.no{border-color:#e5d9d9;background:#fbf4f4;color:#a34a4a}
.row-actions{display:flex;flex-direction:column;justify-content:center;gap:6px;padding:10px}
.edit,.del,.map{height:29px;padding:0 10px;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;font-size:10px;font-weight:850;white-space:nowrap}
.edit{background:#eef5fa;color:#2d668d}.del{border:1px solid #f0ced1;background:#fff6f7;color:#b52d37;cursor:pointer}.map{margin-top:6px;background:#edf5fb;color:#216b9d}
.empty{padding:45px;text-align:center;border:1px solid var(--line);border-radius:14px;background:#fff;color:#8492a0}.footer{margin-top:22px;text-align:center;color:#8996a4;font-size:10px}

.area-list{display:flex;flex-direction:column;gap:13px}
.area-group{overflow:hidden;border:1px solid #d8e2ea;border-radius:16px;background:#fff;box-shadow:0 7px 22px rgba(15,40,65,.055)}
.area-summary{display:flex;align-items:center;gap:13px;padding:16px 18px;cursor:pointer;list-style:none;background:linear-gradient(110deg,#071d35,#103d60);color:#fff}
.area-summary::-webkit-details-marker,.road-summary::-webkit-details-marker{display:none}
.cluster-icon{width:38px;height:38px;display:grid;place-items:center;border:1px solid rgba(228,180,91,.45);border-radius:11px;background:rgba(228,180,91,.12);color:#f0c66f;font-size:23px}
.cluster-heading,.road-heading{display:flex;flex-direction:column;gap:3px;min-width:0}
.cluster-heading strong{font-size:15px;letter-spacing:.1px}.cluster-heading small{color:#b7c9d8;font-size:10px}
.cluster-count{margin-left:auto;padding:7px 10px;border:1px solid rgba(255,255,255,.18);border-radius:999px;background:rgba(255,255,255,.08);color:#f1d08b;font-size:10px;font-weight:850;white-space:nowrap}
.chevron{color:#e6bd6d;font-size:19px;transition:transform .18s ease}.area-group>details:not([open])>.area-summary .chevron,.road-group:not([open])>.road-summary .chevron{transform:rotate(-90deg)}
.road-list{padding:12px 14px 14px;background:#f5f8fa;display:flex;flex-direction:column;gap:10px}
.road-group{overflow:hidden;border:1px solid #e0e8ee;border-radius:12px;background:#fff}
.road-summary{display:flex;align-items:center;gap:10px;padding:12px 14px;cursor:pointer;list-style:none;background:#fff}
.road-icon{width:28px;height:28px;display:grid;place-items:center;border-radius:8px;background:#edf4f9;color:#286d9a;font-size:17px;font-weight:900}
.road-heading strong{color:#17334b;font-size:12px}.road-heading small{color:#8796a4;font-size:10px}.road-summary .chevron{margin-left:auto;color:#7890a3}
.road-group>.list{padding:0 10px 10px;background:#fff;gap:8px}
.road-group .land{grid-template-columns:minmax(130px,1fr) minmax(110px,.8fr) minmax(140px,.9fr) minmax(180px,1.5fr) auto;border-color:#e8edf1;border-radius:10px;box-shadow:none}
.road-group .cell{padding:11px;border-color:#edf1f4}
@media(max-width:900px){.road-group .land{grid-template-columns:repeat(2,minmax(0,1fr))}.road-group .row-actions{grid-column:1/-1}}
@media(max-width:600px){.area-summary{padding:13px;gap:9px}.cluster-count{font-size:9px;padding:6px 8px}.cluster-heading strong{font-size:13px}.road-list{padding:9px}.road-group .land{grid-template-columns:1fr}.road-group .row-actions{grid-column:auto}}
@media(max-width:900px){.filters{grid-template-columns:repeat(2,minmax(0,1fr))}.filters .input:first-child{grid-column:1/-1}.land{grid-template-columns:repeat(2,minmax(0,1fr))}.cell{border-bottom:1px solid #edf1f4}.row-actions{flex-direction:row;grid-column:1/-1;justify-content:flex-end}}
@media(max-width:600px){.page{width:calc(100% - 18px);padding-top:10px}.hero{padding:22px 18px}.hero h1{font-size:25px}.hero-link{position:static;display:inline-flex;margin-top:14px}.toolbar,.form-card{padding:13px}.toolbar-top{align-items:flex-start;flex-direction:column}.add{width:100%}.filters,.form-grid{grid-template-columns:1fr}.filters .input:first-child{grid-column:auto}.field.full{grid-column:auto}.results{align-items:flex-start;flex-direction:column}.land{grid-template-columns:1fr}.cell{border-right:0}.row-actions{grid-column:auto;justify-content:flex-start}.actions{flex-direction:column}.save,.cancel{width:100%}}
</style>
</head>
<body>
<div class="page">
    <section class="hero">
        <div class="brand-small">THE DIVINE LANDS</div>
        <h1>Land Information</h1>
        <p>Area-wise and road-wise owner &amp; survey number records</p>
        <a class="hero-link" href="index.php"> ALL </a>
    </section>

    <section class="toolbar">
        <div class="toolbar-top">
            <div class="toolbar-title">
                <h2>Land Records</h2>
                <p>This is your area research database, separate from broker-provided available lands.</p>
            </div>
            <a class="add" href="land_owners.php?add=1">＋ Add Land Record</a>
        </div>
        <form method="get">
            <div class="filters">
                <input class="input" name="search" value="<?= e($search) ?>" placeholder="Search owner, survey number, area, road...">
                <select class="select" name="area">
                    <option value="">All Areas</option>
                    <?php foreach ($areas as $a): ?><option value="<?= e($a) ?>" <?= $area_filter===$a?'selected':'' ?>><?= e($a) ?></option><?php endforeach; ?>
                </select>
                <select class="select" name="road">
                    <option value="">All Roads</option>
                    <?php foreach ($roads as $r): ?><option value="<?= e($r) ?>" <?= $road_filter===$r?'selected':'' ?>><?= e($r) ?></option><?php endforeach; ?>
                </select>
                <select class="select" name="sale">
                    <option value="">All Sale Status</option>
                    <option value="1" <?= $sale_filter==='1'?'selected':'' ?>>Available for Sale</option>
                    <option value="0" <?= $sale_filter==='0'?'selected':'' ?>>Not Available</option>
                </select>
                <button class="filter" type="submit">Search</button>
            </div>
            <div style="margin-top:9px"><a class="clear" style="width:80px" href="land_owners.php">Clear</a></div>
        </form>
    </section>

    <?php if (isset($_GET['add']) || $editing): ?>
    <section class="form-card">
        <div class="form-head">
            <h2><?= $editing ? 'Edit Land Record' : 'Add Land Record' ?></h2>
            <a class="close" href="land_owners.php">Close ×</a>
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="save_land" value="1">
            <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><?php endif; ?>
            <div class="form-grid">
                <div class="field">
                    <label>Area Name *</label>
                    <input class="input" name="area_name" list="areaNames" required value="<?= e($f['area_name']) ?>" placeholder="e.g. Naroda">
                    <datalist id="areaNames"><?php foreach ($areas as $a): ?><option value="<?= e($a) ?>"><?php endforeach; ?></datalist>
                </div>
                <div class="field">
                    <label>Road Name *</label>
                    <input class="input" name="road_name" list="roadNames" required value="<?= e($f['road_name']) ?>" placeholder="e.g. Naroda Road">
                    <datalist id="roadNames"><?php foreach ($roads as $r): ?><option value="<?= e($r) ?>"><?php endforeach; ?></datalist>
                </div>
                <div class="field">
                    <label>Owner Name *</label>
                    <input class="input" name="owner_name" required value="<?= e($f['owner_name']) ?>" placeholder="Land owner name">
                </div>
                <div class="field">
                    <label>Survey Number</label>
                    <input class="input" name="survey_number" value="<?= e($f['survey_number']) ?>" placeholder="e.g. 125/1">
                </div>
                <div class="field">
                    <label>Location / Address</label>
                    <input class="input" name="location_address" value="<?= e($f['location_address']) ?>" placeholder="Village, landmark or address">
                </div>
                <div class="field">
                    <label>Availability</label>
                    <label class="sale-check"><input type="checkbox" name="available_for_sale" value="1" <?= (int)$f['available_for_sale']===1?'checked':'' ?>> Available for Sale</label>
                </div>
                <div class="field">
                    <label>Latitude</label>
                    <input class="input" type="number" step="any" name="latitude" value="<?= e($f['latitude']) ?>" placeholder="e.g. 23.0722">
                </div>
                <div class="field">
                    <label>Longitude</label>
                    <input class="input" type="number" step="any" name="longitude" value="<?= e($f['longitude']) ?>" placeholder="e.g. 72.5200">
                </div>
                <div class="field">
                    <label>Map Pin</label>
                    <div class="help" style="margin-top:0">Enter latitude and longitude to create an exact Google Maps pin.</div>
                </div>
                <div class="field full">
                    <label>Description</label>
                    <textarea class="textarea" name="description" placeholder="Land details, owner information, survey notes..."><?= e($f['description']) ?></textarea>
                </div>
            </div>
            <div class="actions">
                <button class="save" type="submit"><?= $editing ? '✓ Update Record' : '＋ Save Record' ?></button>
                <a class="cancel" href="land_owners.php">Cancel</a>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <div class="results">
        <div><h2>Owner &amp; Survey Records</h2><p>Each row is one land / survey record.</p></div>
        <div class="count"><?= count($rows) ?> Record<?= count($rows)===1?'':'s' ?></div>
    </div>

    <?php if ($rows): ?>
    <?php
        /* Build the visible hierarchy: Area > Road > Land records. */
        $groupedLands = [];
        foreach ($rows as $landRow) {
            $areaKey = trim($landRow['area_name']);
            $roadKey = trim($landRow['road_name']);
            if (!isset($groupedLands[$areaKey])) $groupedLands[$areaKey] = [];
            if (!isset($groupedLands[$areaKey][$roadKey])) $groupedLands[$areaKey][$roadKey] = [];
            $groupedLands[$areaKey][$roadKey][] = $landRow;
        }
    ?>
    <div class="area-list">
        <?php foreach ($groupedLands as $areaName => $roadGroups): ?>
        <?php $areaRecordCount = array_sum(array_map('count', $roadGroups)); ?>
        <section class="area-group">
            <details open>
                <summary class="area-summary">
                    <span class="cluster-icon">⌖</span>
                    <span class="cluster-heading"><strong><?= e($areaName) ?></strong><small><?= count($roadGroups) ?> Road<?= count($roadGroups)===1?'':'s' ?></small></span>
                    <span class="cluster-count"><?= $areaRecordCount ?> Land Record<?= $areaRecordCount===1?'':'s' ?></span>
                    <span class="chevron">⌄</span>
                </summary>
                <div class="road-list">
                    <?php foreach ($roadGroups as $roadName => $roadLands): ?>
                    <details class="road-group" open>
                        <summary class="road-summary">
                            <span class="road-icon">↳</span>
                            <span class="road-heading"><strong><?= e($roadName) ?></strong><small><?= count($roadLands) ?> Record<?= count($roadLands)===1?'':'s' ?></small></span>
                            <span class="chevron">⌄</span>
                        </summary>
                        <div class="list">
                            <?php foreach ($roadLands as $land): ?>
                            <?php
                                $hasCoords = $land['latitude'] !== null && $land['longitude'] !== null && $land['latitude'] !== '' && $land['longitude'] !== '';
                                $mapUrl = $hasCoords
                                    ? 'https://www.google.com/maps?q='.rawurlencode($land['latitude'].','.$land['longitude'])
                                    : (!empty($land['location_address']) ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($land['location_address']) : '');
                            ?>
                            <article class="land">
                                <div class="cell">
                                    <div class="label">Owner Name</div>
                                    <div class="value"><?= e($land['owner_name']) ?></div>
                                </div>
                                <div class="cell">
                                    <div class="label">Survey Number</div>
                                    <div class="value"><?= e($land['survey_number']) ?: '—' ?></div>
                                </div>
                                <div class="cell">
                                    <div class="label">Sale Status</div>
                                    <span class="status <?= (int)$land['available_for_sale']===1?'':'no' ?>"><?= (int)$land['available_for_sale']===1?'Available for Sale':'Not Available' ?></span>
                                    <?php if ($mapUrl): ?><a class="map" href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer">📍 Open Map</a><?php endif; ?>
                                </div>
                                <div class="cell">
                                    <div class="label">Description / Location</div>
                                    <div class="sub"><?= trim((string)$land['description']) !== '' ? nl2br(e($land['description'])) : '—' ?></div>
                                    <?php if (!empty($land['location_address'])): ?>
                                        <?php if ($mapUrl): ?>
                                            <a class="location-link" href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer">📍 <?= e($land['location_address']) ?> <span>↗</span></a>
                                        <?php else: ?>
                                            <div class="sub">📍 <?= e($land['location_address']) ?></div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($hasCoords): ?>
                                        <a class="location-coords" href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer"><?= e($land['latitude']) ?>, <?= e($land['longitude']) ?> · Open exact pin ↗</a>
                                    <?php endif; ?>
                                </div>
                                <div class="row-actions">
                                    <a class="edit" href="land_owners.php?edit=<?= (int)$land['id'] ?>">Edit</a>
                                    <form method="post" onsubmit="return confirm('Delete this land record?');">
                                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="id" value="<?= (int)$land['id'] ?>">
                                        <button class="del" type="submit" name="delete_land" value="1">Delete</button>
                                    </form>
                                </div>
                            </article>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <?php endforeach; ?>
                </div>
            </details>
        </section>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty"><h3>No land records found</h3><p>Add a record or change your filters.</p></div>
    <?php endif; ?>

    <div class="footer">The Divine Lands • Land Information</div>
</div>
</body>
</html>
