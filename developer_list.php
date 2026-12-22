<?php
/* =========================================================
   THE DIVINE LANDS - DEVELOPER DIRECTORY
   Simple single-file Core PHP + MySQL page
   Database: tdl
   ========================================================= */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$con = @mysqli_connect('localhost', 'root', '', 'tdl');
if (!$con) {
    die('Database connection failed: ' . htmlspecialchars(mysqli_connect_error(), ENT_QUOTES, 'UTF-8'));
}
mysqli_set_charset($con, 'utf8mb4');

// Add future status choices here; the same list drives validation and dropdowns.
$developerStatuses = [ 'new' => 'New','open' => 'Open', 'close' => 'Close', 'hold' => 'Hold'];

/* Create only this page's own tables. Existing tables are not changed. */
$createAreas = "CREATE TABLE IF NOT EXISTS tdl_developer_areas (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    area_name VARCHAR(150) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$createEntries = "CREATE TABLE IF NOT EXISTS tdl_developer_entries (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    area_id INT UNSIGNED NOT NULL,
    person_name VARCHAR(180) NOT NULL,
    schemes VARCHAR(255) NOT NULL DEFAULT '',
    notes TEXT NULL,
    group_id INT NULL DEFAULT NULL,
    grade CHAR(1) NOT NULL DEFAULT '',
    status VARCHAR(40) NOT NULL DEFAULT 'new',
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_area_order (area_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

if (!mysqli_query($con, $createAreas) || !mysqli_query($con, $createEntries)) {
    die('Unable to create Developer Directory tables: ' . htmlspecialchars(mysqli_error($con), ENT_QUOTES, 'UTF-8'));
}

/* Safe upgrades for an already-created Developer Directory table. */
$entryColumns = [];
$columnResult = mysqli_query($con, 'SHOW COLUMNS FROM tdl_developer_entries');
while ($column = mysqli_fetch_assoc($columnResult)) $entryColumns[$column['Field']] = true;
if (!isset($entryColumns['group_id']) && !mysqli_query($con, 'ALTER TABLE tdl_developer_entries ADD COLUMN group_id INT NULL DEFAULT NULL AFTER notes')) die('Unable to add group field: ' . htmlspecialchars(mysqli_error($con), ENT_QUOTES, 'UTF-8'));
if (!isset($entryColumns['grade']) && !mysqli_query($con, "ALTER TABLE tdl_developer_entries ADD COLUMN grade CHAR(1) NOT NULL DEFAULT '' AFTER group_id")) die('Unable to add grade field: ' . htmlspecialchars(mysqli_error($con), ENT_QUOTES, 'UTF-8'));
if (!isset($entryColumns['status']) && !mysqli_query($con, "ALTER TABLE tdl_developer_entries ADD COLUMN status VARCHAR(40) NOT NULL DEFAULT 'new' AFTER grade")) die('Unable to add status field: ' . htmlspecialchars(mysqli_error($con), ENT_QUOTES, 'UTF-8'));

function tdlResponse($data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function tdlPostText($key) {
    return trim((string)($_POST[$key] ?? ''));
}

/* AJAX actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = tdlPostText('action');

    if ($action === 'add_area') {
        $name = tdlPostText('area_name');
        if ($name === '') tdlResponse(['ok'=>false, 'error'=>'Enter an area name.'], 400);
        $orderResult = mysqli_query($con, 'SELECT COALESCE(MAX(sort_order), -1) + 1 AS next_order FROM tdl_developer_areas');
        $orderRow = $orderResult ? mysqli_fetch_assoc($orderResult) : ['next_order'=>0];
        $nextOrder = (int)($orderRow['next_order'] ?? 0);
        $stmt = mysqli_prepare($con, 'INSERT INTO tdl_developer_areas (area_name, sort_order) VALUES (?, ?)');
        if (!$stmt) tdlResponse(['ok'=>false, 'error'=>mysqli_error($con)], 500);
        mysqli_stmt_bind_param($stmt, 'si', $name, $nextOrder);
        $ok = mysqli_stmt_execute($stmt); $err = mysqli_stmt_error($stmt); mysqli_stmt_close($stmt);
        if (!$ok) tdlResponse(['ok'=>false, 'error'=>$err], 500);
        tdlResponse(['ok'=>true, 'message'=>'Area added.']);
    }

    if ($action === 'rename_area') {
        $id = (int)($_POST['id'] ?? 0); $name = tdlPostText('area_name');
        if ($id < 1 || $name === '') tdlResponse(['ok'=>false, 'error'=>'Enter a valid area name.'], 400);
        $stmt = mysqli_prepare($con, 'UPDATE tdl_developer_areas SET area_name=? WHERE id=?');
        mysqli_stmt_bind_param($stmt, 'si', $name, $id);
        $ok = mysqli_stmt_execute($stmt); $err = mysqli_stmt_error($stmt); mysqli_stmt_close($stmt);
        if (!$ok) tdlResponse(['ok'=>false, 'error'=>$err], 500);
        tdlResponse(['ok'=>true, 'message'=>'Area renamed.']);
    }

    if ($action === 'delete_area') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id < 1) tdlResponse(['ok'=>false, 'error'=>'Invalid area.'], 400);
        mysqli_begin_transaction($con);
        $s1 = mysqli_prepare($con, 'DELETE FROM tdl_developer_entries WHERE area_id=?');
        $s2 = mysqli_prepare($con, 'DELETE FROM tdl_developer_areas WHERE id=?');
        if (!$s1 || !$s2) { mysqli_rollback($con); tdlResponse(['ok'=>false, 'error'=>mysqli_error($con)], 500); }
        mysqli_stmt_bind_param($s1, 'i', $id); $ok1 = mysqli_stmt_execute($s1); mysqli_stmt_close($s1);
        mysqli_stmt_bind_param($s2, 'i', $id); $ok2 = mysqli_stmt_execute($s2); mysqli_stmt_close($s2);
        if (!$ok1 || !$ok2) { mysqli_rollback($con); tdlResponse(['ok'=>false, 'error'=>mysqli_error($con)], 500); }
        mysqli_commit($con);
        tdlResponse(['ok'=>true, 'message'=>'Area and its entries deleted.']);
    }

    if ($action === 'add_entry') {
        $areaId = (int)($_POST['area_id'] ?? 0);
        $name = tdlPostText('person_name'); $schemes = tdlPostText('schemes'); $notes = tdlPostText('notes');
        $groupId = (int)($_POST['group_id'] ?? 0); $grade = strtoupper(tdlPostText('grade')); $status = strtolower(tdlPostText('status') ?: 'new');
        if (!array_key_exists($status, $developerStatuses)) tdlResponse(['ok'=>false, 'error'=>'Select a valid status.'], 400);
        if (!in_array($grade, ['', 'A', 'B', 'C', 'D'], true)) tdlResponse(['ok'=>false, 'error'=>'Select a valid grade.'], 400);
        if ($groupId > 0) { $g = mysqli_prepare($con, 'SELECT grp_id FROM data WHERE grp_id=? LIMIT 1'); mysqli_stmt_bind_param($g, 'i', $groupId); mysqli_stmt_execute($g); $validGroup = mysqli_fetch_assoc(mysqli_stmt_get_result($g)); mysqli_stmt_close($g); if (!$validGroup) tdlResponse(['ok'=>false, 'error'=>'Selected group was not found.'], 404); }
        if ($areaId < 1 || $name === '') tdlResponse(['ok'=>false, 'error'=>'Enter the name.'], 400);
        $check = mysqli_prepare($con, 'SELECT id FROM tdl_developer_areas WHERE id=? LIMIT 1');
        mysqli_stmt_bind_param($check, 'i', $areaId); mysqli_stmt_execute($check);
        $exists = mysqli_fetch_assoc(mysqli_stmt_get_result($check)); mysqli_stmt_close($check);
        if (!$exists) tdlResponse(['ok'=>false, 'error'=>'Area not found.'], 404);
        $stmt = mysqli_prepare($con, 'INSERT INTO tdl_developer_entries (area_id, person_name, schemes, notes, group_id, grade, status, sort_order) SELECT ?, ?, ?, ?, NULLIF(?,0), ?, ?, COALESCE(MAX(sort_order), -1) + 1 FROM tdl_developer_entries WHERE area_id=?');
        if (!$stmt) tdlResponse(['ok'=>false, 'error'=>mysqli_error($con)], 500);
        mysqli_stmt_bind_param($stmt, 'isssissi', $areaId, $name, $schemes, $notes, $groupId, $grade, $status, $areaId);
        $ok = mysqli_stmt_execute($stmt); $err = mysqli_stmt_error($stmt); mysqli_stmt_close($stmt);
        if (!$ok) tdlResponse(['ok'=>false, 'error'=>$err], 500);
        tdlResponse(['ok'=>true, 'message'=>'Entry added.']);
    }

    if ($action === 'update_entry') {
        $id = (int)($_POST['id'] ?? 0); $name = tdlPostText('person_name');
        $schemes = tdlPostText('schemes'); $notes = tdlPostText('notes');
        $groupId = (int)($_POST['group_id'] ?? 0); $grade = strtoupper(tdlPostText('grade')); $status = strtolower(tdlPostText('status') ?: 'open');
        if (!array_key_exists($status, $developerStatuses)) tdlResponse(['ok'=>false, 'error'=>'Select a valid status.'], 400);
        if (!in_array($grade, ['', 'A', 'B', 'C', 'D'], true)) tdlResponse(['ok'=>false, 'error'=>'Select a valid grade.'], 400);
        if ($groupId > 0) { $g = mysqli_prepare($con, 'SELECT grp_id FROM data WHERE grp_id=? LIMIT 1'); mysqli_stmt_bind_param($g, 'i', $groupId); mysqli_stmt_execute($g); $validGroup = mysqli_fetch_assoc(mysqli_stmt_get_result($g)); mysqli_stmt_close($g); if (!$validGroup) tdlResponse(['ok'=>false, 'error'=>'Selected group was not found.'], 404); }
        if ($id < 1 || $name === '') tdlResponse(['ok'=>false, 'error'=>'Name is required.'], 400);
        $stmt = mysqli_prepare($con, 'UPDATE tdl_developer_entries SET person_name=?, schemes=?, notes=?, group_id=NULLIF(?,0), grade=?, status=? WHERE id=?');
        mysqli_stmt_bind_param($stmt, 'sssissi', $name, $schemes, $notes, $groupId, $grade, $status, $id);
        $ok = mysqli_stmt_execute($stmt); $err = mysqli_stmt_error($stmt); mysqli_stmt_close($stmt);
        if (!$ok) tdlResponse(['ok'=>false, 'error'=>$err], 500);
        tdlResponse(['ok'=>true, 'message'=>'Entry updated.']);
    }

    if ($action === 'delete_entry') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id < 1) tdlResponse(['ok'=>false, 'error'=>'Invalid entry.'], 400);
        $stmt = mysqli_prepare($con, 'DELETE FROM tdl_developer_entries WHERE id=?');
        mysqli_stmt_bind_param($stmt, 'i', $id);
        $ok = mysqli_stmt_execute($stmt); $err = mysqli_stmt_error($stmt); mysqli_stmt_close($stmt);
        if (!$ok) tdlResponse(['ok'=>false, 'error'=>$err], 500);
        tdlResponse(['ok'=>true, 'message'=>'Entry deleted.']);
    }

    if ($action === 'reorder_areas' || $action === 'reorder_entries') {
        $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
        if (!is_array($ids)) tdlResponse(['ok'=>false, 'error'=>'Invalid order.'], 400);
        $table = ($action === 'reorder_areas') ? 'tdl_developer_areas' : 'tdl_developer_entries';
        $areaId = (int)($_POST['area_id'] ?? 0);
        $stmt = mysqli_prepare($con, "UPDATE {$table} SET sort_order=? WHERE id=?" . ($action === 'reorder_entries' ? ' AND area_id=?' : ''));
        if (!$stmt) tdlResponse(['ok'=>false, 'error'=>mysqli_error($con)], 500);
        foreach (array_values($ids) as $position => $rawId) {
            $id = (int)$rawId;
            if ($id < 1) continue;
            if ($action === 'reorder_entries') mysqli_stmt_bind_param($stmt, 'iii', $position, $id, $areaId);
            else mysqli_stmt_bind_param($stmt, 'ii', $position, $id);
            if (!mysqli_stmt_execute($stmt)) { $err = mysqli_stmt_error($stmt); mysqli_stmt_close($stmt); tdlResponse(['ok'=>false, 'error'=>$err], 500); }
        }
        mysqli_stmt_close($stmt);
        tdlResponse(['ok'=>true]);
    }

    tdlResponse(['ok'=>false, 'error'=>'Unknown action.'], 400);
}

function tdlEscape($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$areas = [];
$areaResult = mysqli_query($con, 'SELECT id, area_name FROM tdl_developer_areas ORDER BY sort_order ASC, id ASC');
while ($area = mysqli_fetch_assoc($areaResult)) {
    $area['entries'] = [];
    $areas[(int)$area['id']] = $area;
}

if (!empty($areas)) {
    $entryResult = mysqli_query($con, 'SELECT id, area_id, person_name, schemes, notes, group_id, grade, status FROM tdl_developer_entries ORDER BY area_id ASC, sort_order ASC, id ASC');
    while ($entry = mysqli_fetch_assoc($entryResult)) {
        $aid = (int)$entry['area_id'];
        if (isset($areas[$aid])) $areas[$aid]['entries'][] = $entry;
    }
}

$developerGroups = [];
$groupResult = mysqli_query($con, "SELECT grp_id, MAX(company_name) AS company_name, MAX(scheme_name) AS scheme_name, MAX(area) AS area FROM data WHERE grp_id IS NOT NULL GROUP BY grp_id ORDER BY company_name ASC, scheme_name ASC");
if ($groupResult) {
    while ($g = mysqli_fetch_assoc($groupResult)) {
        $label = trim((string)$g['company_name']);
        if (trim((string)$g['scheme_name']) !== '') $label .= ' - ' . trim((string)$g['scheme_name']);
        if (trim((string)$g['area']) !== '') $label .= ' (' . trim((string)$g['area']) . ')';
        $developerGroups[] = ['id'=>(int)$g['grp_id'], 'label'=>$label . ' [Group ' . (int)$g['grp_id'] . ']'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Developer Directory | The Divine Lands</title>
<link rel="icon" type="image/png" href="logo.png">
<style>
*{box-sizing:border-box}
body{margin:0;background:#f3f5f9;color:#17243a;font-family:Arial,Helvetica,sans-serif}
.page{max-width:1180px;margin:0 auto;padding:28px 18px 50px}
.top{display:flex;justify-content:space-between;align-items:center;gap:15px;margin-bottom:22px;flex-wrap:wrap}
h1{font-size:25px;margin:0;color:#142642}
.sub{font-size:13px;color:#718096;margin-top:6px}
.add-area{display:flex;gap:8px;align-items:center}
input,textarea{font:inherit;border:1px solid #d8deea;border-radius:8px;padding:10px 11px;background:#fff;color:#17243a;min-width:0}
input:focus,textarea:focus{outline:none;border-color:#5679b4;box-shadow:0 0 0 3px #5679b41c}
button{font:inherit;border:0;border-radius:8px;padding:10px 14px;cursor:pointer;font-weight:600}
.primary{background:#18375f;color:#fff}.primary:hover{background:#244b7b}
.light{background:#edf1f7;color:#29415f}.danger{background:#fff0f0;color:#a83232}
.area-list{display:flex;flex-direction:column;gap:14px}
.area-card{background:#fff;border:1px solid #e1e6ef;border-radius:12px;box-shadow:0 3px 12px #1c31500a;overflow:hidden}
.area-head{display:flex;align-items:center;gap:10px;padding:14px 16px;background:#f9fafc;border-bottom:1px solid #e9edf3}
.drag{cursor:grab;color:#8794a8;font-size:19px;user-select:none;padding:0 3px}.drag:active{cursor:grabbing}
.area-title{font-size:16px;font-weight:700;flex:1;color:#18375f}
.area-actions{display:flex;gap:6px}
.small{font-size:12px;padding:7px 10px}
.entry-wrap{padding:12px 14px 14px}
.entry-table{width:100%;border-collapse:collapse;table-layout:fixed}
.entry-table th{text-align:left;color:#758198;font-size:11px;text-transform:uppercase;letter-spacing:.5px;padding:8px;border-bottom:1px solid #e9edf3}
.entry-table td{padding:10px 8px;border-bottom:1px solid #f0f2f6;font-size:13px;vertical-align:middle;overflow-wrap:anywhere}
.group-open-link{color:#2468b4;text-decoration:none;font-weight:600}.group-open-link:hover{text-decoration:underline;color:#174b89}
.entry-table tr:last-child td{border-bottom:0}
.entry-table th:first-child,.entry-table td:first-child{width:34px}
.entry-table th:nth-child(2){width:15%}.entry-table th:nth-child(3){width:17%}.entry-table th:nth-child(4){width:20%}.entry-table th:nth-child(5){width:22%}.entry-table th:nth-child(6){width:55px}.entry-table th:nth-last-child(2){width:75px}.entry-table th:last-child{width:100px}
.entry-row{cursor:default}.entry-row.dragging,.area-card.dragging{opacity:.45}
.entry-row.drag-over td{border-top:2px solid #5477ae}
.add-entry{display:grid;grid-template-columns:1fr 1.15fr 1.4fr 1.1fr 65px 85px 90px auto;gap:7px;margin-top:12px;padding-top:12px;border-top:1px solid #edf0f5}
.add-entry input,.add-entry select{width:100%;font-size:12px;padding:9px}.add-entry input[type=hidden]{display:none}.add-entry select{border:1px solid #d8deea;border-radius:8px;background:#fff;color:#17243a}
.empty{padding:13px 8px;color:#8994a5;font-size:13px}
.note{color:#68758a;white-space:pre-wrap}
.modal-backdrop{display:none;position:fixed;inset:0;background:#101b2dcc;z-index:50;align-items:center;justify-content:center;padding:16px}.modal-backdrop.open{display:flex}.edit-modal{background:#fff;width:min(560px,100%);border-radius:13px;padding:20px;box-shadow:0 18px 60px #0003}.edit-modal h2{margin:0 0 16px;color:#18375f;font-size:19px}.modal-fields{display:grid;grid-template-columns:1fr 1fr;gap:11px}.modal-fields label{font-size:12px;color:#617087;font-weight:700;display:flex;flex-direction:column;gap:5px}.modal-fields input,.modal-fields textarea,.modal-fields select{width:100%;font-size:13px}.modal-fields .wide{grid-column:1/-1}.modal-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:16px}.grade-chip{display:inline-block;background:#edf1f7;border-radius:6px;padding:3px 7px;font-weight:700;color:#18375f}.toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:#172d4b;color:white;padding:10px 16px;border-radius:8px;font-size:13px;box-shadow:0 5px 20px #0002;display:none;z-index:20}
 .directory-toolbar{display:flex;align-items:center;gap:10px;margin:0 0 16px;padding:10px;background:#fff;border:1px solid #e1e6ef;border-radius:11px;box-shadow:0 3px 12px #1c31500a}
.directory-search{flex:1;min-width:180px}
.directory-filter{height:42px;min-width:125px;border:1px solid #d8deea;border-radius:9px;background:#fff;color:#29415f;padding:0 10px;font:inherit;font-size:12px}
/* AREA MULTI-SELECT CHECKBOX FILTER */
.area-select-wrap{position:relative;min-width:170px}
.area-select-button{width:100%;height:42px;padding:0 12px;border:1px solid #d8deea;border-radius:9px;background:#fff;color:#29415f;font-weight:700;font-size:12px;cursor:pointer;display:flex;align-items:center;justify-content:space-between;gap:10px}
.area-select-button:hover,.area-select-wrap.open .area-select-button{border-color:#5679b4;box-shadow:0 0 0 3px #5679b41c}
.area-select-arrow{font-size:15px;transition:transform .18s}
.area-select-wrap.open .area-select-arrow{transform:rotate(180deg)}
.area-select-menu{display:none;position:absolute;z-index:1000;top:calc(100% + 7px);left:0;width:100%;min-width:220px;background:#fff;border:1px solid #d8deea;border-radius:10px;box-shadow:0 12px 30px #17243a24;overflow:hidden}
.area-select-wrap.open .area-select-menu{display:block}
.area-select-menu-top{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px;border-bottom:1px solid #edf0f5;background:#f9fafc}
.area-select-menu-top strong{font-size:12px;color:#18375f}
.area-select-menu-top button{padding:3px 5px;background:transparent;color:#2468b4;font-size:11px}
.area-select-options{max-height:240px;overflow-y:auto;padding:6px}
.area-option{display:flex;align-items:center;gap:9px;padding:8px;border-radius:7px;cursor:pointer;font-size:12px;color:#29415f;font-weight:600}
.area-option:hover{background:#f3f6fa}
.area-option input{width:16px;height:16px;margin:0;accent-color:#18375f}

.status-chip{display:inline-block;border-radius:6px;padding:4px 8px;font-size:11px;font-weight:700;text-transform:capitalize}.status-open{background:#e8f6ed;color:#217344}.status-close{background:#fcecec;color:#a83232}.status-hold{background:#fff4dc;color:#946313}.status-new{background:#e8f0fc;color:#1c4bb0}
.directory-search input{width:100%;height:42px;border-radius:9px;font-size:13px;padding:0 13px}
.directory-add{height:42px;display:inline-flex;align-items:center;justify-content:center;padding:0 17px;border-radius:8px;background:#18375f;color:#fff;text-decoration:none;font-size:13px;font-weight:700;white-space:nowrap;transition:background .18s}
.directory-add:hover{background:#244b7b}
.area-card.search-hidden{display:none!important}
.entry-row.search-hidden{display:none!important}
@media(max-width:700px){.directory-toolbar{gap:7px;padding:8px;flex-wrap:wrap}.area-select-wrap{flex:1;min-width:135px}.directory-search{flex-basis:100%}.directory-filter{flex:1;min-width:0;height:38px}.directory-add{padding:0 13px}.directory-search input{font-size:12px}.page{padding:18px 10px 35px}.top{align-items:flex-start}h1{font-size:21px}.add-area{width:100%}.add-area input{flex:1;min-width:0}.entry-wrap{padding:8px}.entry-table th:nth-child(2){width:27%}.entry-table th:nth-child(3){width:30%}.entry-table th:last-child{width:75px}.entry-table td{padding:8px 5px;font-size:12px}.entry-table button{padding:6px 7px;font-size:11px}.add-entry{grid-template-columns:1fr 1fr}.add-entry input:nth-child(3){grid-column:1 / -1}.add-entry button{grid-column:1 / -1}.modal-fields{grid-template-columns:1fr}.area-head{padding:12px}.area-actions{gap:4px}}
</style>
</head>
<body>
<div class="page">
    <div class="top">
        <div>
            <h1>Developer Directory</h1>
            <div class="sub">The Divine Lands · Area-wise developer contacts</div>
        </div>
        <form class="add-area" id="areaForm">
            <input type="text" id="newAreaName" placeholder="Add new area" maxlength="150" required>
            <button class="primary" type="submit">+ Add Area</button> 
           <button class="primary" type="button" onclick="window.location.href='index.php'">
    All
</button>
        </form>
    </div>

    <div class="directory-toolbar">
        <div class="directory-search">
            <input type="search" id="directorySearch" placeholder="Search developers, schemes, notes or groups..." autocomplete="off" aria-label="Search developer directory">
        </div>
        <div class="area-select-wrap" id="areaSelectWrap">
            <button type="button" class="area-select-button" id="areaSelectButton" aria-expanded="false" aria-controls="areaSelectMenu">
                <span>📍 Select Area</span><span class="area-select-arrow">▾</span>
            </button>
            <div class="area-select-menu" id="areaSelectMenu">
                <div class="area-select-menu-top">
                    <strong>Select Areas</strong>
                    <button type="button" id="clearAreaFilter">All Areas</button>
                </div>
                <div class="area-select-options">
                    <?php foreach ($areas as $filterArea): ?>
                        <label class="area-option">
                            <input type="checkbox" name="area_filter[]" value="<?= (int)$filterArea['id'] ?>">
                            <span><?= tdlEscape($filterArea['area_name']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <select id="statusFilter" class="directory-filter" aria-label="Filter by status"><option value="">All Statuses</option><?php foreach ($developerStatuses as $statusKey => $statusLabel): ?><option value="<?= tdlEscape($statusKey) ?>"><?= tdlEscape($statusLabel) ?></option><?php endforeach; ?></select>
        <a class="directory-add" href="index.php" title="Go to Add page">+ Add</a>
    </div>

    <div class="area-list" id="areaList">
    <?php foreach ($areas as $area): ?>
        <section class="area-card" draggable="true" data-area-id="<?= (int)$area['id'] ?>">
            <div class="area-head">
                <span class="drag area-drag" title="Drag to reorder areas">⠿</span>
                <div class="area-title"><?= tdlEscape($area['area_name']) ?></div>
                <div class="area-actions">
                    <button class="light small rename-area" type="button">Rename</button>
                    <button class="danger small delete-area" type="button">Delete</button>
                </div>
            </div>
            <div class="entry-wrap">
                <table class="entry-table">
                    <thead><tr><th></th><th>Name</th><th>Schemes</th><th>Notes</th><th>Group</th><th>Grade</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody class="entry-list" data-area-id="<?= (int)$area['id'] ?>">
                    <?php foreach ($area['entries'] as $entry): ?>
                        <tr class="entry-row" draggable="true" data-entry-id="<?= (int)$entry['id'] ?>" data-status="<?= tdlEscape($entry['status'] ?? 'open') ?>">
                            <td><span class="drag entry-drag" title="Drag to reorder">⠿</span></td>
                            <td class="person-name"><?= tdlEscape($entry['person_name']) ?></td>
                            <td class="schemes"><?= tdlEscape($entry['schemes']) ?></td>
                            <td class="notes note"><?= tdlEscape($entry['notes']) ?></td>
                            <td class="group-label"><?php $gl=''; foreach ($developerGroups as $dg) { if ((int)$dg['id']===(int)($entry['group_id']??0)) { $gl=$dg['label']; break; } } ?><?php if (!empty($entry['group_id']) && $gl !== ''): ?><a class="group-open-link" href="datafordeveloperlist.php?open_group=<?= (int)$entry['group_id'] ?>#details-<?= (int)$entry['group_id'] ?>" target="_blank" rel="noopener noreferrer" title="Open this group in Data Showing"><?= tdlEscape($gl) ?></a><?php endif; ?></td>
                            <td class="grade"><span class="grade-chip"><?= tdlEscape($entry['grade'] ?? '') ?></span></td>
                            <td class="status-cell"><span class="status-chip status-<?= tdlEscape($entry['status'] ?? 'open') ?>"><?= tdlEscape(ucfirst($entry['status'] ?? 'open')) ?></span></td>
                            <td><button type="button" class="light small edit-entry">Edit</button> <button type="button" class="danger small delete-entry">×</button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (empty($area['entries'])): ?><div class="empty">No entries added yet.</div><?php endif; ?>
                <form class="add-entry" data-area-id="<?= (int)$area['id'] ?>">
                    <input name="person_name" placeholder="Name" maxlength="180" required>
                    <input name="schemes" placeholder="Schemes" maxlength="255">
                    <input name="notes" placeholder="Notes">
                    <input class="group-search" list="developerGroupOptions" placeholder="Search/select group" autocomplete="off">
                    <input type="hidden" name="group_id" value="0">
                    <select name="grade" aria-label="Grade"><option value="">Grade</option><option>A</option><option>B</option><option>C</option><option>D</option></select>
                    <select name="status" aria-label="Status"><?php foreach ($developerStatuses as $statusKey => $statusLabel): ?><option value="<?= tdlEscape($statusKey) ?>"<?= $statusKey === 'new' ? ' selected' : '' ?>><?= tdlEscape($statusLabel) ?></option><?php endforeach; ?></select>
                    <button class="primary" type="submit">+ Add</button>
                </form>
            </div>
        </section>
    <?php endforeach; ?>
    </div>
    <?php if (empty($areas)): ?><div class="empty" style="background:#fff;border:1px solid #e1e6ef;border-radius:10px;padding:22px">Add your first area above to get started.</div><?php endif; ?>
</div>
<datalist id="developerGroupOptions">
<?php foreach ($developerGroups as $g): ?><option value="<?= tdlEscape($g['label']) ?>" data-group-id="<?= (int)$g['id'] ?>"></option><?php endforeach; ?>
</datalist>
<div class="modal-backdrop" id="editModal">
    <form class="edit-modal" id="editEntryForm">
        <h2>Edit Developer Entry</h2>
        <input type="hidden" name="id" id="editId">
        <div class="modal-fields">
            <label>Name<input name="person_name" id="editName" required maxlength="180"></label>
            <label>Schemes<input name="schemes" id="editSchemes" maxlength="255"></label>
            <label class="wide">Notes<textarea name="notes" id="editNotes" rows="3"></textarea></label>
            <label class="wide">Search / Select Group<input class="group-search" id="editGroupSearch" list="developerGroupOptions" autocomplete="off" placeholder="Type company or scheme name"></label>
            <input type="hidden" name="group_id" id="editGroupId" value="0">
            <label>Grade<select name="grade" id="editGrade"><option value="">No Grade</option><option>A</option><option>B</option><option>C</option><option>D</option></select></label>
            <label>Status<select name="status" id="editStatus"><?php foreach ($developerStatuses as $statusKey => $statusLabel): ?><option value="<?= tdlEscape($statusKey) ?>"><?= tdlEscape($statusLabel) ?></option><?php endforeach; ?></select></label>
        </div>
        <div class="modal-actions"><button type="button" class="light" id="cancelEdit">Cancel</button><button type="submit" class="primary">Save Changes</button></div>
    </form>
</div>
<div class="toast" id="toast"></div>
<script>
const toastBox = document.getElementById('toast');
let toastTimer;
function toast(message){toastBox.textContent=message;toastBox.style.display='block';clearTimeout(toastTimer);toastTimer=setTimeout(()=>toastBox.style.display='none',2300)}

/* Search plus area/status filters. Keep the status options data-driven for easy future expansion. */
const directorySearch=document.getElementById('directorySearch');
const statusFilter=document.getElementById('statusFilter');
const areaSelectWrap=document.getElementById('areaSelectWrap');
const areaSelectButton=document.getElementById('areaSelectButton');
const areaSelectMenu=document.getElementById('areaSelectMenu');
const areaChecks=[...document.querySelectorAll('#areaSelectMenu input[name="area_filter[]"]')];

function getSelectedAreas(){
    return areaChecks.filter(check=>check.checked).map(check=>check.value);
}
function updateAreaFilterButton(){
    const count=getSelectedAreas().length;
    areaSelectButton.querySelector('span:first-child').textContent=
        count ? count+' Area'+(count===1?'':'s')+' Selected' : '📍 Select Area';
    areaSelectButton.setAttribute('aria-expanded',areaSelectWrap.classList.contains('open')?'true':'false');
}
areaSelectButton.addEventListener('click',e=>{
    e.stopPropagation();
    areaSelectWrap.classList.toggle('open');
    updateAreaFilterButton();
});
areaSelectMenu.addEventListener('click',e=>e.stopPropagation());
document.addEventListener('click',e=>{
    if(!areaSelectWrap.contains(e.target)){
        areaSelectWrap.classList.remove('open');
        updateAreaFilterButton();
    }
});
document.getElementById('clearAreaFilter').addEventListener('click',()=>{
    areaChecks.forEach(check=>check.checked=false);
    updateAreaFilterButton();
    filterDirectory();
});
areaChecks.forEach(check=>check.addEventListener('change',()=>{
    updateAreaFilterButton();
    filterDirectory();
}));

function filterDirectory(){
    const query=(directorySearch?.value || '').trim().toLocaleLowerCase();
    const selectedAreas=getSelectedAreas();
    const selectedStatus=statusFilter?.value || '';
    document.querySelectorAll('.area-card').forEach(card=>{
        const areaMatches=!query || card.querySelector('.area-title')?.textContent.toLocaleLowerCase().includes(query);
        const areaAllowed=selectedAreas.length===0 || selectedAreas.includes(card.dataset.areaId);
        let visibleEntries=0;
        card.querySelectorAll('.entry-row').forEach(row=>{
            const textMatches=!query || areaMatches || row.textContent.toLocaleLowerCase().includes(query);
            const statusMatches=!selectedStatus || row.dataset.status===selectedStatus;
            const show=areaAllowed && textMatches && statusMatches;
            row.classList.toggle('search-hidden',!show);
            if(show) visibleEntries++;
        });
        const hasEntries=card.querySelectorAll('.entry-row').length>0;
        const showCard=areaAllowed && (visibleEntries>0 || !hasEntries && (!selectedStatus) && (!query || areaMatches));
        card.classList.toggle('search-hidden',!showCard);
    });
}
[directorySearch,statusFilter].forEach(el=>el?.addEventListener(el===directorySearch?'input':'change',filterDirectory));

async function send(data){
    const body = new FormData();
    Object.keys(data).forEach(k=>body.append(k, data[k]));
    const response = await fetch(location.href, {method:'POST', body});
    const result = await response.json();
    if(!result.ok) throw new Error(result.error || 'Something went wrong.');
    return result;
}

const groupLookup = new Map([...document.querySelectorAll('#developerGroupOptions option')].map(o=>[o.value, o.dataset.groupId]));
function updateGroupCell(cell, groupId){
    cell.textContent='';
    if(!groupId || groupId==='0') return;
    const option=document.querySelector('#developerGroupOptions option[data-group-id="'+CSS.escape(String(groupId))+'"]');
    if(!option) return;
    const link=document.createElement('a');
    link.className='group-open-link';
    link.href='datafordeveloperlist.php?open_group='+encodeURIComponent(groupId)+'#details-'+encodeURIComponent(groupId);
    link.target='_blank';
    link.rel='noopener noreferrer';
    link.title='Open this group in Data Showing';
    link.textContent=option.value;
    cell.appendChild(link);
}
function bindGroupSearch(input, hidden){
    input.addEventListener('input',()=>{ hidden.value=groupLookup.get(input.value.trim()) || '0'; });
    input.addEventListener('change',()=>{ hidden.value=groupLookup.get(input.value.trim()) || '0'; });
}
document.querySelectorAll('.add-entry').forEach(form=>bindGroupSearch(form.querySelector('.group-search'),form.querySelector('[name=group_id]')));
bindGroupSearch(document.getElementById('editGroupSearch'),document.getElementById('editGroupId'));

/* Add area */
document.getElementById('areaForm').addEventListener('submit', async e=>{
    e.preventDefault();
    const input=document.getElementById('newAreaName');
    try{await send({action:'add_area',area_name:input.value.trim()});location.reload();}
    catch(err){toast(err.message);}
});

/* Area and entry actions */
document.addEventListener('click', async e=>{
    const card=e.target.closest('.area-card');
    if(!card) return;
    const areaId=card.dataset.areaId;
    try{
        if(e.target.closest('.rename-area')){
            const oldName=card.querySelector('.area-title').textContent.trim();
            const name=prompt('Area name:',oldName);
            if(name===null || !name.trim()) return;
            await send({action:'rename_area',id:areaId,area_name:name.trim()});location.reload();
        }
        if(e.target.closest('.delete-area')){
            if(!confirm('Delete this area and all entries inside it?')) return;
            await send({action:'delete_area',id:areaId});location.reload();
        }
        const row=e.target.closest('.entry-row');
        if(row && e.target.closest('.edit-entry')){
            const modal=document.getElementById('editModal');
            document.getElementById('editId').value=row.dataset.entryId;
            document.getElementById('editName').value=row.querySelector('.person-name').textContent.trim();
            document.getElementById('editSchemes').value=row.querySelector('.schemes').textContent.trim();
            document.getElementById('editNotes').value=row.querySelector('.notes').textContent.trim();
            document.getElementById('editGrade').value=row.querySelector('.grade').textContent.trim();
            document.getElementById('editStatus').value=row.dataset.status || 'open';
            const groupLabel=row.querySelector('.group-label').textContent.trim();
            document.getElementById('editGroupSearch').value=groupLabel;
            document.getElementById('editGroupId').value=groupLookup.get(groupLabel) || '0';
            modal.classList.add('open'); document.getElementById('editName').focus();
        }
        if(row && e.target.closest('.delete-entry')){
            if(!confirm('Delete this entry?')) return;
            await send({action:'delete_entry',id:row.dataset.entryId});row.remove();toast('Entry deleted.');
        }
    }catch(err){toast(err.message);}
});

document.getElementById('cancelEdit').addEventListener('click',()=>document.getElementById('editModal').classList.remove('open'));
document.getElementById('editModal').addEventListener('click',e=>{if(e.target.id==='editModal')e.currentTarget.classList.remove('open');});
document.getElementById('editEntryForm').addEventListener('submit',async e=>{
    e.preventDefault();
    const form=e.currentTarget; const values=Object.fromEntries(new FormData(form).entries());
    if(!values.person_name.trim()){toast('Name is required.');return;}
    try{
        await send({action:'update_entry',...values});
        const row=document.querySelector('.entry-row[data-entry-id="'+CSS.escape(values.id)+'"]');
        if(row){
            row.querySelector('.person-name').textContent=values.person_name.trim();
            row.querySelector('.schemes').textContent=values.schemes.trim();
            row.querySelector('.notes').textContent=values.notes.trim();
            row.querySelector('.grade').innerHTML='<span class="grade-chip"></span>'; row.querySelector('.grade-chip').textContent=values.grade;
            row.dataset.status=values.status;
            row.querySelector('.status-cell').innerHTML='<span class="status-chip status-'+values.status+'"></span>'; row.querySelector('.status-cell .status-chip').textContent=values.status.charAt(0).toUpperCase()+values.status.slice(1);
            updateGroupCell(row.querySelector('.group-label'), values.group_id);
        }
        document.getElementById('editModal').classList.remove('open'); toast('Entry updated.');
    }catch(err){toast(err.message);}
});

/* Add an entry to its area */
document.querySelectorAll('.add-entry').forEach(form=>form.addEventListener('submit',async e=>{
    e.preventDefault();
    const values=Object.fromEntries(new FormData(form).entries());
    try{await send({action:'add_entry',area_id:form.dataset.areaId,...values});location.reload();}
    catch(err){toast(err.message);}
}));

/* Drag and drop area order */
const areaList=document.getElementById('areaList');
let draggedArea=null;
areaList.querySelectorAll('.area-card').forEach(card=>{
    card.addEventListener('dragstart',e=>{draggedArea=card;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',card.dataset.areaId);card.classList.add('dragging');});
    card.addEventListener('dragend',()=>{card.classList.remove('dragging');draggedArea=null;saveAreaOrder();});
    card.addEventListener('dragover',e=>{
        if(!draggedArea || draggedArea===card) return;
        e.preventDefault();
        const rect=card.getBoundingClientRect();
        const after=e.clientY > rect.top + rect.height/2;
        areaList.insertBefore(draggedArea, after ? card.nextSibling : card);
    });
});
async function saveAreaOrder(){
    const ids=[...areaList.querySelectorAll('.area-card')].map(el=>el.dataset.areaId);
    try{await send({action:'reorder_areas',ids:JSON.stringify(ids)});}catch(err){toast(err.message);}
}

/* Drag and drop entry order, independently inside each area */
document.querySelectorAll('.entry-list').forEach(list=>{
    let draggedRow=null;
    list.querySelectorAll('.entry-row').forEach(row=>{
        row.addEventListener('dragstart',e=>{draggedRow=row;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',row.dataset.entryId);row.classList.add('dragging');});
        row.addEventListener('dragend',()=>{row.classList.remove('dragging');draggedRow=null;saveEntryOrder(list);});
        row.addEventListener('dragover',e=>{
            if(!draggedRow || draggedRow===row) return;
            e.preventDefault();
            const rect=row.getBoundingClientRect();
            const after=e.clientY > rect.top + rect.height/2;
            list.insertBefore(draggedRow, after ? row.nextSibling : row);
        });
    });
});
async function saveEntryOrder(list){
    const ids=[...list.querySelectorAll('.entry-row')].map(el=>el.dataset.entryId);
    try{await send({action:'reorder_entries',area_id:list.dataset.areaId,ids:JSON.stringify(ids)});}catch(err){toast(err.message);}
}
</script>
</body>
</html>
