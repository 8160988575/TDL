<?php
/* The Divine Lands - separate Client Handling module.
   Client base: data.id. Handling: client_updates(cid,status,grade,notes,serious,open_client). */

if (!headers_sent() && function_exists('ob_gzhandler')) ob_start('ob_gzhandler');

$con = @mysqli_connect('localhost', 'root', '', 'tdl');
if (!$con) die('Database connection failed: ' . mysqli_connect_error());
mysqli_set_charset($con, 'utf8mb4');

function e($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function jr($ok, $a = [], $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge(['ok' => $ok], $a), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$statuses = ['New', 'Contacted', 'Interested', 'Requirement Received', 'Property Shared', 'Site Visit Planned', 'Site Visit Done', 'Negotiation', 'Follow-up', 'On Hold', 'Converted', 'Not Interested', 'Closed'];
$grades = ['A+', 'A', 'B', 'C', 'D'];

$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action === 'search_clients') {
    $q = trim((string)($_GET['q'] ?? ''));
    if (strlen($q) < 2) jr(true, ['clients' => []]);
    $x = '%' . $q . '%';

    $sql = "SELECT d.id,d.name,d.company_name,d.scheme_name,d.number1,d.number2,d.number3,d.area,
                   CASE WHEN cu.cid IS NULL THEN 0 ELSE 1 END is_active,cu.status,cu.serious
            FROM data d
            LEFT JOIN client_updates cu ON cu.cid=d.id
            WHERE d.name LIKE ? OR d.company_name LIKE ? OR d.scheme_name LIKE ?
               OR d.number1 LIKE ? OR d.number2 LIKE ? OR d.number3 LIKE ? OR d.area LIKE ?
            ORDER BY d.name ASC,d.id ASC LIMIT 60";

    $s = mysqli_prepare($con, $sql);
    if (!$s) jr(false, ['error' => mysqli_error($con)], 500);
    mysqli_stmt_bind_param($s, 'sssssss', $x, $x, $x, $x, $x, $x, $x);
    mysqli_stmt_execute($s);
    $r = mysqli_stmt_get_result($s);
    $out = [];
    while ($v = mysqli_fetch_assoc($r)) $out[] = $v;
    mysqli_stmt_close($s);
    jr(true, ['clients' => $out]);
}

if ($action === 'add_client') {
    $cid = (int)($_POST['cid'] ?? 0);
    $status = trim((string)($_POST['status'] ?? ''));
    $grade = trim((string)($_POST['grade'] ?? ''));
    $serious = !empty($_POST['serious']) ? 1 : 0;
    $open_client = !empty($_POST['open_client']) ? 1 : 0;

    if ($cid < 1) jr(false, ['error' => 'Invalid client.'], 400);
    if (!in_array($status, $statuses, true) || ($grade !== '' && !in_array($grade, $grades, true))) {
        jr(false, ['error' => 'Please select a valid status and grade.'], 400);
    }

    $s = mysqli_prepare($con, 'SELECT id FROM data WHERE id=? LIMIT 1');
    mysqli_stmt_bind_param($s, 'i', $cid);
    mysqli_stmt_execute($s);
    $r = mysqli_stmt_get_result($s);
    if (!mysqli_fetch_assoc($r)) {
        mysqli_stmt_close($s);
        jr(false, ['error' => 'Client was not found in the client base.'], 404);
    }
    mysqli_stmt_close($s);

    $s = mysqli_prepare($con, 'SELECT id FROM client_updates WHERE cid=? LIMIT 1');
    mysqli_stmt_bind_param($s, 'i', $cid);
    mysqli_stmt_execute($s);
    $r = mysqli_stmt_get_result($s);
    if (mysqli_fetch_assoc($r)) {
        mysqli_stmt_close($s);
        jr(false, ['error' => 'This client is already Active.'], 409);
    }
    mysqli_stmt_close($s);

    $notes = '';
    $s = mysqli_prepare($con, 'INSERT INTO client_updates(cid,status,grade,notes,serious,open_client) VALUES(?,?,?,?,?,?)');
    if (!$s) jr(false, ['error' => mysqli_error($con)], 500);
    mysqli_stmt_bind_param($s, 'isssii', $cid, $status, $grade, $notes, $serious, $open_client);
    if (!mysqli_stmt_execute($s)) {
        $er = mysqli_stmt_error($s);
        mysqli_stmt_close($s);
        jr(false, ['error' => $er], 500);
    }
    mysqli_stmt_close($s);
    jr(true, ['message' => 'Client added.']);
}

if ($action === 'update_client') {
    $id = (int)($_POST['id'] ?? 0);
    $status = trim((string)($_POST['status'] ?? ''));
    $grade = trim((string)($_POST['grade'] ?? ''));
    $serious = !empty($_POST['serious']) ? 1 : 0;
    $open_client = !empty($_POST['open_client']) ? 1 : 0;

    if ($id < 1 || !in_array($status, $statuses, true) || ($grade !== '' && !in_array($grade, $grades, true))) {
        jr(false, ['error' => 'Invalid update.'], 400);
    }

    $s = mysqli_prepare($con, 'UPDATE client_updates SET status=?,grade=?,serious=?,open_client=? WHERE id=?');
    if (!$s) jr(false, ['error' => mysqli_error($con)], 500);
    mysqli_stmt_bind_param($s, 'ssiii', $status, $grade, $serious, $open_client, $id);
    $ok = mysqli_stmt_execute($s);
    $er = mysqli_stmt_error($s);
    mysqli_stmt_close($s);
    if (!$ok) jr(false, ['error' => $er], 500);
    jr(true, ['message' => 'Updated.']);
}

if ($action === 'add_note') {
    $id = (int)($_POST['id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    if ($id < 1 || $note === '') jr(false, ['error' => 'Please enter a note.'], 400);

    $old = '';
    $found = false;
    $s = mysqli_prepare($con, 'SELECT notes FROM client_updates WHERE id=? LIMIT 1');
    mysqli_stmt_bind_param($s, 'i', $id);
    mysqli_stmt_execute($s);
    $r = mysqli_stmt_get_result($s);
    if ($v = mysqli_fetch_assoc($r)) {
        $found = true;
        $old = trim((string)$v['notes']);
    }
    mysqli_stmt_close($s);
    if (!$found) jr(false, ['error' => 'Active client not found.'], 404);

    $entry = '[' . date('d M Y, h:i A') . "]\n" . $note;
    $notes = $old === '' ? $entry : $entry . "\n\n" . $old;

    $s = mysqli_prepare($con, 'UPDATE client_updates SET notes=? WHERE id=?');
    if (!$s) jr(false, ['error' => mysqli_error($con)], 500);
    mysqli_stmt_bind_param($s, 'si', $notes, $id);
    $ok = mysqli_stmt_execute($s);
    $er = mysqli_stmt_error($s);
    mysqli_stmt_close($s);
    if (!$ok) jr(false, ['error' => $er], 500);
    jr(true, ['message' => 'Note added.']);
}

if ($action === 'remove_client') {
    $id = (int)($_POST['id'] ?? 0);
    $s = mysqli_prepare($con, 'DELETE FROM client_updates WHERE id=?');
    if (!$s) jr(false, ['error' => mysqli_error($con)], 500);
    mysqli_stmt_bind_param($s, 'i', $id);
    $ok = mysqli_stmt_execute($s);
    $er = mysqli_stmt_error($s);
    mysqli_stmt_close($s);
    if (!$ok) jr(false, ['error' => $er], 500);
    jr(true, ['message' => 'Removed from Active Clients.']);
}

$active = [];
$sql = "SELECT cu.id update_id,cu.cid,cu.status,cu.grade,cu.notes,cu.serious,cu.open_client,
               d.name,d.company_name,d.scheme_name,d.number1,d.number2,d.number3,d.area
        FROM client_updates cu
        INNER JOIN data d ON d.id=cu.cid
        ORDER BY cu.serious DESC,cu.id DESC";
$r = mysqli_query($con, $sql);
if ($r) while ($v = mysqli_fetch_assoc($r)) $active[] = $v;

$counts = array_fill_keys($statuses, 0);
$seriousCount = 0;
$openClientCount = 0;
foreach ($active as $v) {
    if (isset($counts[$v['status']])) $counts[$v['status']]++;
    if ((int)$v['serious']) $seriousCount++;
    if ((int)$v['open_client']) $openClientCount++;
}

$areas = [];
foreach ($active as $v) {
    foreach (preg_split('/\s*,\s*/', (string)$v['area']) as $a) {
        $a = trim($a);
        if ($a !== '' && !in_array($a, $areas, true)) $areas[] = $a;
    }
}
natcasesort($areas);
$areas = array_values($areas);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Client Handling | The Divine Lands</title>
<style>
:root{--g:#159957;--g2:#0d7745;--bg:#f5f7fb;--card:#fff;--txt:#172033;--muted:#6b7484;--line:#e6ebf1;--red:#d83b43;--shadow:0 18px 55px rgba(20,35,60,.09)}
*{box-sizing:border-box}
body{margin:0;background:linear-gradient(#f8fbfa 0,#f5f7fb 300px);font-family:Inter,system-ui,-apple-system,Segoe UI,sans-serif;color:var(--txt)}
button,input,select,textarea{font:inherit}
.wrap{max-width:1500px;margin:auto;padding:25px 22px 60px}
.top{display:flex;justify-content:space-between;align-items:center;margin-bottom:22px}
.brand{display:flex;gap:12px;align-items:center}
.logo{width:45px;height:45px;border-radius:14px;background:linear-gradient(135deg,var(--g),var(--g2));display:grid;place-items:center;color:#fff;font-weight:900;box-shadow:0 9px 24px #15995733}
.brand h1{margin:0;font-size:25px}
.brand p{margin:3px 0 0;color:var(--muted);font-size:13px}
.btn{border:0;border-radius:11px;padding:10px 14px;font-weight:800;cursor:pointer}
.primary{background:var(--g);color:#fff;box-shadow:0 8px 18px #1599572b}
.light{background:#f0f3f7;color:#263143}
.danger{background:#fff0f1;color:#bd3138}
.hero{color:#fff;background:linear-gradient(135deg,#0f2418,#175337);border-radius:25px;padding:30px;box-shadow:var(--shadow);margin-bottom:20px}
.hero h2{margin:0;font-size:30px;letter-spacing:-.8px}
.hero p{margin:8px 0 20px;color:#d5eadf}
.hero .btn{background:#fff;color:#155136;margin-right:7px}
.stats{display:grid;grid-template-columns:repeat(7,1fr);gap:12px;margin-bottom:20px}
.stat{background:var(--card);border:1px solid var(--line);border-radius:17px;padding:16px;box-shadow:0 7px 25px #14233c08}
.stat b{font-size:26px}
.stat span{display:block;color:var(--muted);font-size:12px;margin-top:3px}
.stat.red b{color:var(--red)}
.stat.green b{color:var(--g)}
.panel{background:#fff;border:1px solid var(--line);border-radius:20px;padding:19px;box-shadow:var(--shadow);margin-bottom:20px}
.head{display:flex;justify-content:space-between;gap:15px;align-items:center;margin-bottom:14px}
.head h3{margin:0;font-size:18px}
.sub{font-size:12px;color:var(--muted);margin-top:4px}
.searchbox{position:relative}
.search{width:100%;border:1px solid var(--line);border-radius:13px;padding:13px 15px;outline:0;background:#fafbfd}
.search:focus,.select:focus,textarea:focus{border-color:#75bd98;box-shadow:0 0 0 4px #15995712}
.results{display:none;position:absolute;left:0;right:0;top:53px;z-index:30;background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:0 22px 55px #10203826;max-height:400px;overflow:auto}
.result{padding:13px 15px;border-bottom:1px solid #eef1f5;display:flex;justify-content:space-between;align-items:center;gap:15px}
.result:last-child{border:0}
.rname{font-weight:850}
.rmeta{font-size:12px;color:var(--muted);margin-top:3px}
.tablewrap{overflow:auto;border:1px solid var(--line);border-radius:16px}
.table{border-collapse:separate;border-spacing:0;width:100%;min-width:1100px}
.table th{background:#f8fafc;color:#697386;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.06em;padding:12px;border-bottom:1px solid var(--line)}
.table td{padding:13px;border-bottom:1px solid #eef1f5;vertical-align:top}
.table tr:last-child td{border:0}
.name{font-weight:850}
.muted{color:var(--muted);font-size:12px;margin-top:4px}
.wa{color:#13834b;text-decoration:none;font-weight:750}
.select{border:1px solid var(--line);border-radius:10px;padding:8px;background:#fff;font-weight:750;min-width:165px}
.serious{font-size:12px;font-weight:800;color:#c7373c;white-space:nowrap}
.serious input{accent-color:#d83b43}
.open-client{font-size:12px;font-weight:800;color:#117441;white-space:nowrap}
.open-client input{accent-color:#159957}
.filterbar{display:grid;grid-template-columns:minmax(240px,1.7fr) minmax(160px,.8fr) minmax(160px,.8fr) minmax(140px,.7fr) auto auto auto;gap:9px;margin-bottom:12px}
.filter-search,.filter-select{border:1px solid var(--line);border-radius:11px;padding:10px 12px;background:#fff;outline:0}
.filter-search:focus,.filter-select:focus{border-color:#75bd98;box-shadow:0 0 0 4px #15995712}
.multi-dropdown{position:relative;min-width:0}
.multi-dropdown-trigger{width:100%;height:100%;min-height:42px;border:1px solid var(--line);border-radius:11px;padding:10px 34px 10px 12px;background:#fff;color:#344054;text-align:left;font-weight:650;cursor:pointer;position:relative;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.multi-dropdown-trigger:after{content:"";position:absolute;right:13px;top:50%;width:7px;height:7px;border-right:2px solid #667085;border-bottom:2px solid #667085;transform:translateY(-70%) rotate(45deg)}
.multi-dropdown.open .multi-dropdown-trigger{border-color:#75bd98;box-shadow:0 0 0 4px #15995712}
.multi-dropdown-menu{display:none;position:absolute;top:calc(100% + 6px);left:0;right:0;min-width:190px;max-height:260px;overflow-y:auto;background:#fff;border:1px solid var(--line);border-radius:12px;box-shadow:0 15px 35px #14233c20;padding:7px;z-index:80}
.multi-dropdown.open .multi-dropdown-menu{display:block}
.multi-dropdown-option{display:flex;align-items:center;gap:9px;padding:8px 9px;border-radius:8px;font-size:13px;color:#344054;cursor:pointer}
.multi-dropdown-option:hover{background:#f5f8f6}
.multi-dropdown-option input{width:16px;height:16px;margin:0;accent-color:var(--g);cursor:pointer;flex:0 0 auto}
.multi-dropdown-empty{padding:10px;color:var(--muted);font-size:12px}
.toggle-filter{border:1px solid var(--line);background:#fff;color:#5d6878;border-radius:11px;padding:9px 12px;font-weight:800;cursor:pointer}
.toggle-filter.on{background:#eaf8f0;border-color:#a9d9bd;color:#117441}
.filter-count{font-size:12px;color:var(--muted);margin:2px 0 12px}
.clear-filter{border:0;background:#f0f3f7;color:#344054;border-radius:11px;padding:9px 12px;font-weight:800;cursor:pointer}
.notes{max-width:340px;max-height:115px;overflow:auto;white-space:pre-wrap;color:#3f4b5d;font-size:12px;line-height:1.55;background:#f8fafc;border:1px solid #edf1f5;border-radius:11px;padding:10px}
.note-empty{color:#9aa3b1;font-style:italic}
.note-actions{display:flex;gap:6px;flex-wrap:wrap;margin-top:7px}
.note-btn{border:1px solid #dce5df;background:#f6fbf8;color:#117441;border-radius:9px;padding:6px 9px;font-size:11px;font-weight:800;cursor:pointer}
.empty{text-align:center;padding:55px 20px;color:var(--muted)}
.empty b{display:block;color:var(--txt);font-size:18px;margin-bottom:4px}
.modalbg{position:fixed;inset:0;background:#09132199;backdrop-filter:blur(6px);display:none;align-items:center;justify-content:center;padding:18px;z-index:100}
.modal{background:#fff;width:min(650px,100%);border-radius:23px;overflow:hidden;box-shadow:0 30px 90px #0004}
.mh{padding:19px 21px;border-bottom:1px solid var(--line);display:flex;justify-content:space-between}
.mh h3{margin:0}
.close{border:0;background:#eff2f5;border-radius:9px;width:35px;height:35px;font-size:20px;cursor:pointer}
.mb{padding:20px}
.mb textarea{width:100%;min-height:190px;border:1px solid var(--line);border-radius:13px;padding:13px;outline:0;resize:vertical}
.mf{padding:14px 20px;border-top:1px solid var(--line);background:#fafbfd;text-align:right}
.toast{position:fixed;right:20px;bottom:20px;display:none;padding:13px 16px;border-radius:12px;color:#fff;background:#172033;z-index:200;font-weight:750}
.toast.ok{background:#137743}
.toast.bad{background:#c7383e}
@media(max-width:1100px){.stats{grid-template-columns:repeat(4,1fr)}.filterbar{grid-template-columns:1fr 1fr 1fr}.filterbar .clear-filter{grid-column:span 1}}
@media(max-width:750px){.filterbar{grid-template-columns:1fr 1fr}.filterbar .filter-search{grid-column:1/-1}}
@media(max-width:650px){.wrap{padding:17px 11px 40px}.top .btn{display:none}.hero h2{font-size:24px}.stats{grid-template-columns:repeat(2,1fr)}.panel{padding:14px}}
</style>
</head>
<body>
<div class="wrap">

<div class="top">
    <div class="brand">
        <div class="logo">TDL</div>
        <div>
            <h1>Client Handling</h1>
            <p>The Divine Lands · Active Client Management</p>
        </div>
    </div>
    <button class="btn primary" type="button" onclick="window.location.href='index.php'">ALL</button>
</div>

<section class="hero">
    <h2>Manage your active clients professionally.</h2>
    <p>Select clients from your existing client base, track status, mark serious/open clients and maintain a running follow-up history.</p>
    <button class="btn" onclick="focusSearch()">＋ Select from Client Base</button>
    <button class="btn" onclick="document.getElementById('active').scrollIntoView({behavior:'smooth'})">View Active Clients ↓</button>
</section>

<section class="stats">
    <div class="stat"><b><?=count($active)?></b><span>Active Clients</span></div>
    <div class="stat red"><b><?=$seriousCount?></b><span>Serious Clients</span></div>
    <div class="stat green"><b><?=$openClientCount?></b><span>Open Clients</span></div>
    <div class="stat green"><b><?=$counts['Interested'] + $counts['Requirement Received']?></b><span>Interested</span></div>
    <div class="stat"><b><?=$counts['Site Visit Planned'] + $counts['Site Visit Done']?></b><span>Site Visits</span></div>
    <div class="stat green"><b><?=$counts['Negotiation']?></b><span>Negotiation</span></div>
    <div class="stat"><b><?=$counts['Converted']?></b><span>Converted</span></div>
</section>

<section class="panel" id="picker">
    <div class="head">
        <div>
            <h3>Select Client from Existing Client Base</h3>
            <div class="sub">Search the existing <b>data</b> table. No duplicate client record is created.</div>
        </div>
    </div>
    <div class="searchbox">
        <input id="search" class="search" autocomplete="off" placeholder="Search name, mobile, company, scheme or area…">
        <div id="results" class="results"></div>
    </div>
</section>

<div class="modalbg" id="addClientModal">
    <div class="modal">
        <div class="mh">
            <div>
                <h3>Add Client to Handling</h3>
                <div class="sub" id="addClientName">Select a status; grade is optional.</div>
            </div>
            <button class="close" type="button" onclick="closeAddClient()">×</button>
        </div>
        <div class="mb">
            <input type="hidden" id="addClientId">
            <label style="display:block;font-weight:800;margin-bottom:6px">Status</label>
            <select id="newClientStatus" class="select" style="width:100%;margin-bottom:14px">
                <option value="">Select Status</option>
                <?php foreach ($statuses as $s): ?>
                    <option value="<?=e($s)?>"><?=e($s)?></option>
                <?php endforeach; ?>
            </select>
            <label style="display:block;font-weight:800;margin-bottom:6px">Grade <span style="font-weight:500;color:#6b7484">(Optional)</span></label>
            <select id="newClientGrade" class="select" style="width:100%;margin-bottom:16px">
                <option value="">No Grade</option>
                <?php foreach ($grades as $g): ?>
                    <option value="<?=e($g)?>"><?=e($g)?></option>
                <?php endforeach; ?>
            </select>
            <div style="display:flex;gap:22px;flex-wrap:wrap">
                <label class="serious"><input type="checkbox" id="newClientSerious"> Serious Client</label>
                <label class="open-client"><input type="checkbox" id="newClientOpen"> Open Client</label>
            </div>
        </div>
        <div class="mf">
            <button class="btn light" type="button" onclick="closeAddClient()">Cancel</button>
            <button class="btn primary" type="button" onclick="submitAddClient()">Add Client</button>
        </div>
    </div>
</div>

<section class="panel" id="active">
    <div class="head">
        <div>
            <h3>Active Clients</h3>
            <div class="sub">Search and filter active clients by name, area, status, grade, serious and open.</div>
        </div>
    </div>

    <div class="filterbar">
        <input id="clientFilterSearch" class="filter-search" placeholder="Search active clients: name, mobile, company, scheme, area…" autocomplete="off">

        <div class="multi-dropdown" id="areaDropdown">
            <button type="button" class="multi-dropdown-trigger" onclick="toggleMultiDropdown('areaDropdown')">All Areas</button>
            <div class="multi-dropdown-menu">
                <?php foreach ($areas as $a): ?>
                    <label class="multi-dropdown-option">
                        <input type="checkbox" class="area-filter-option" value="<?=e($a)?>">
                        <span><?=e($a)?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="multi-dropdown" id="statusDropdown">
            <button type="button" class="multi-dropdown-trigger" onclick="toggleMultiDropdown('statusDropdown')">All Statuses</button>
            <div class="multi-dropdown-menu">
                <?php foreach ($statuses as $s): ?>
                    <label class="multi-dropdown-option">
                        <input type="checkbox" class="status-filter-option" value="<?=e($s)?>">
                        <span><?=e($s)?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="multi-dropdown" id="gradeDropdown">
            <button type="button" class="multi-dropdown-trigger" onclick="toggleMultiDropdown('gradeDropdown')">All Grades</button>
            <div class="multi-dropdown-menu">
                <?php foreach ($grades as $g): ?>
                    <label class="multi-dropdown-option">
                        <input type="checkbox" class="grade-filter-option" value="<?=e($g)?>">
                        <span><?=e($g)?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>

        <button id="seriousFilter" class="toggle-filter" type="button" onclick="toggleFlagFilter('serious')">🔴 Serious</button>
        <button id="openFilter" class="toggle-filter" type="button" onclick="toggleFlagFilter('open')">🟢 Open</button>
        <button class="clear-filter" type="button" onclick="clearClientFilters()">Clear</button>
    </div>

    <div class="filter-count" id="filterCount"></div>
    <div class="tablewrap">
        <?php if (!$active): ?>
            <div class="empty">
                <b>No active clients yet</b>
                Select a client from the existing client base above.
            </div>
        <?php else: ?>
            <table class="table" id="ct">
                <thead>
                    <tr>
                        <th>Client</th><th>Contact</th><th>Requirement / Area</th><th>Status</th><th>Grade</th><th>Serious</th><th>Open Client</th><th>Notes</th><th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($active as $c): ?>
                    <tr
                        data-status="<?=e($c['status'])?>"
                        data-grade="<?=e($c['grade'] ?? '')?>"
                        data-search="<?=e(trim($c['name'].' '.$c['company_name'].' '.$c['scheme_name'].' '.$c['number1'].' '.$c['number2'].' '.$c['number3'].' '.$c['area']))?>"
                        data-area="<?=e($c['area'])?>"
                        data-serious="<?=$c['serious'] ? 1 : 0?>"
                        data-open="<?=$c['open_client'] ? 1 : 0?>"
                    >
                        <td>
                            <div class="name"><?=e($c['name'])?></div>
                            <div class="muted"><?=e($c['company_name'])?><?=trim($c['scheme_name']) ? ' · '.e($c['scheme_name']) : ''?></div>
                        </td>
                        <td>
                            <?php foreach ([$c['number1'], $c['number2'], $c['number3']] as $n): if (trim((string)$n) !== ''): $wa = preg_replace('/[^0-9]/', '', (string)$n); ?>
                                <div><a class="wa" target="_blank" rel="noopener" href="https://wa.me/<?=e($wa)?>"><?=e($n)?></a></div>
                            <?php endif; endforeach; ?>
                        </td>
                        <td><?=e($c['area'])?><div class="muted"><?=e($c['scheme_name'])?></div></td>
                        <td>
                            <select class="select" data-id="<?=$c['update_id']?>" onchange="saveClient(this)">
                                <?php foreach ($statuses as $s): ?>
                                    <option <?= $c['status'] === $s ? 'selected' : '' ?>><?=e($s)?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td>
                            <select class="select grade-select" data-id="<?=$c['update_id']?>" onchange="saveClient(this)">
                                <option value="" <?=trim((string)($c['grade'] ?? '')) === '' ? 'selected' : ''?>>No Grade</option>
                                <?php foreach ($grades as $g): ?>
                                    <option <?= (($c['grade'] ?? '') === $g) ? 'selected' : '' ?>><?=e($g)?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td><label class="serious"><input type="checkbox" data-id="<?=$c['update_id']?>" <?=$c['serious'] ? 'checked' : ''?> onchange="saveSerious(this)"> Serious</label></td>
                        <td><label class="open-client"><input type="checkbox" data-id="<?=$c['update_id']?>" <?=$c['open_client'] ? 'checked' : ''?> onchange="saveOpenClient(this)"> Open Client</label></td>
                        <td>
                            <div class="notes"><?=trim((string)$c['notes']) !== '' ? e($c['notes']) : '<span class="note-empty">No notes yet.</span>'?></div>
                            <div class="note-actions">
                                <button class="note-btn" onclick='openNote(<?=$c['update_id']?>,<?=json_encode($c['name'], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>,<?=json_encode((string)$c['notes'], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>)'>＋ Add Note</button>
                                <button class="note-btn" onclick='viewNotes(<?=json_encode((string)$c['notes'], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>,<?=json_encode($c['name'], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>)'>View History</button>
                            </div>
                        </td>
                        <td><button class="btn danger" onclick="removeClient(<?=$c['update_id']?>)">Remove</button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>

</div>

<div class="modalbg" id="modal">
    <div class="modal">
        <div class="mh">
            <div>
                <h3 id="mt">Add Note</h3>
                <div class="sub">The new note will be added above the previous history.</div>
            </div>
            <button class="close" onclick="closeNote()">×</button>
        </div>
        <div class="mb">
            <div id="history" style="display:none;margin-bottom:14px;background:#f8fafc;border:1px solid #e6ebf1;border-radius:13px;padding:13px;max-height:260px;overflow:auto;white-space:pre-wrap;font-size:12px;line-height:1.6;color:#475467"></div>
            <textarea id="note" placeholder="Write follow-up details, requirement, site visit, price discussion, next action…"></textarea>
        </div>
        <div class="mf">
            <button class="btn light" onclick="closeNote()">Cancel</button>
            <button class="btn primary" onclick="saveNote()">Save Note</button>
        </div>
    </div>
</div>
<div class="toast" id="toast"></div>

<script>
const ep = location.pathname, statuses = <?=json_encode(array_merge(['All'], $statuses), JSON_UNESCAPED_UNICODE)?>;
let noteId = 0;

function esc(v) {
    return String(v ?? '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    }[m]));
}

function toast(m, ok = true) {
    let t = document.getElementById('toast');
    t.textContent = m;
    t.className = 'toast ' + (ok ? 'ok' : 'bad');
    t.style.display = 'block';
    clearTimeout(window.tt);
    window.tt = setTimeout(() => t.style.display = 'none', 2400);
}

function focusSearch() {
    let x = document.getElementById('search');
    x.focus();
    x.scrollIntoView({behavior: 'smooth', block: 'center'});
}

function post(action, data) {
    data = data || {};
    data.action = action;
    return fetch(ep, {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
        body: new URLSearchParams(data)
    }).then(r => r.json()).then(x => {
        if (!x.ok) throw Error(x.error || 'Request failed');
        return x;
    });
}

const search = document.getElementById('search');
const results = document.getElementById('results');
let st;

search.addEventListener('input', () => {
    clearTimeout(st);
    let q = search.value.trim();
    if (q.length < 2) {
        results.style.display = 'none';
        return;
    }
    st = setTimeout(() => find(q), 220);
});

document.addEventListener('click', e => {
    if (!e.target.closest('.searchbox')) results.style.display = 'none';
});

function find(q) {
    fetch(ep + '?action=search_clients&q=' + encodeURIComponent(q))
        .then(r => r.json())
        .then(x => {
            results.innerHTML = '';
            if (!x.clients.length) {
                results.innerHTML = '<div class="empty" style="padding:25px">No client found.</div>';
                results.style.display = 'block';
                return;
            }

            x.clients.forEach(c => {
                let row = document.createElement('div');
                row.className = 'result';
                row.innerHTML = '<div><div class="rname">' + esc(c.name || 'Unnamed') +
                    '</div><div class="rmeta">' + esc(c.company_name || '') +
                    (c.scheme_name ? ' · ' + esc(c.scheme_name) : '') +
                    (c.area ? ' · ' + esc(c.area) : '') + '</div></div>';

                let b = document.createElement('button');
                b.className = 'btn ' + (+c.is_active ? 'light' : 'primary');
                b.textContent = +c.is_active ? 'Already Active' : '＋ Add';
                b.disabled = +c.is_active;
                b.onclick = () => openAddClient(c.id, c.name || 'Unnamed');
                row.appendChild(b);
                results.appendChild(row);
            });
            results.style.display = 'block';
        })
        .catch(() => {});
}

function openAddClient(id, name) {
    document.getElementById('addClientId').value = id;
    document.getElementById('addClientName').textContent = 'Adding: ' + name;
    document.getElementById('newClientStatus').value = '';
    document.getElementById('newClientGrade').value = '';
    document.getElementById('newClientSerious').checked = false;
    document.getElementById('newClientOpen').checked = false;
    document.getElementById('addClientModal').style.display = 'flex';
}

function closeAddClient() {
    document.getElementById('addClientModal').style.display = 'none';
}

function submitAddClient() {
    let cid = document.getElementById('addClientId').value;
    let status = document.getElementById('newClientStatus').value;
    let grade = document.getElementById('newClientGrade').value;
    let serious = document.getElementById('newClientSerious').checked ? '1' : '0';
    let open_client = document.getElementById('newClientOpen').checked ? '1' : '0';

    if (!status) return toast('Please select a status.', false);

    post('add_client', {cid, status, grade, serious, open_client})
        .then(() => {
            toast('Client added');
            location.reload();
        })
        .catch(e => toast(e.message, false));
}

function saveClient(s) {
    let row = s.closest('tr');
    let statusSelect = row.querySelector('select[data-id].select:not(.grade-select)');
    let gradeSelect = row.querySelector('.grade-select');
    let checks = row.querySelectorAll('input[type=checkbox]');
    let serious = checks[0];
    let open = checks[1];

    post('update_client', {
        id: s.dataset.id,
        status: statusSelect.value,
        grade: gradeSelect.value,
        serious: serious.checked ? '1' : '0',
        open_client: open.checked ? '1' : '0'
    }).then(() => {
        row.dataset.status = statusSelect.value;
        applyClientFilters();
        toast(s.classList.contains('grade-select') ? 'Grade updated' : 'Status updated');
    }).catch(e => toast(e.message, false));
}

function saveSerious(b) {
    let row = b.closest('tr');
    let s = row.querySelector('.select');
    let open = row.querySelectorAll('input[type=checkbox]')[1];

    post('update_client', {
        id: b.dataset.id,
        status: s.value,
        grade: row.querySelector('.grade-select').value,
        serious: b.checked ? '1' : '0',
        open_client: open.checked ? '1' : '0'
    }).then(() => {
        row.dataset.serious = b.checked ? '1' : '0';
        applyClientFilters();
        toast(b.checked ? 'Marked serious' : 'Serious flag removed');
    }).catch(e => toast(e.message, false));
}

function saveOpenClient(b) {
    let row = b.closest('tr');
    let s = row.querySelector('.select');
    let serious = row.querySelectorAll('input[type=checkbox]')[0];

    post('update_client', {
        id: b.dataset.id,
        status: s.value,
        grade: row.querySelector('.grade-select').value,
        serious: serious.checked ? '1' : '0',
        open_client: b.checked ? '1' : '0'
    }).then(() => {
        row.dataset.open = b.checked ? '1' : '0';
        applyClientFilters();
        toast(b.checked ? 'Marked open client' : 'Open client flag removed');
    }).catch(e => toast(e.message, false));
}

function openNote(id, name, history) {
    noteId = id;
    document.getElementById('mt').textContent = 'Notes · ' + name;
    document.getElementById('history').style.display = history && history.trim() ? 'block' : 'none';
    document.getElementById('history').textContent = history && history.trim() ? history : 'No previous notes yet.';
    document.getElementById('note').value = '';
    document.getElementById('modal').style.display = 'flex';
    setTimeout(() => document.getElementById('note').focus(), 50);
}

function viewNotes(history, name) {
    noteId = 0;
    document.getElementById('mt').textContent = 'Note History · ' + name;
    document.getElementById('history').style.display = 'block';
    document.getElementById('history').textContent = history && history.trim() ? history : 'No notes yet.';
    document.getElementById('note').style.display = 'none';
    document.getElementById('modal').style.display = 'flex';
    document.querySelector('#modal .mf').innerHTML = '<button class="btn light" onclick="closeNote()">Close</button>';
}

function closeNote() {
    document.getElementById('modal').style.display = 'none';
    noteId = 0;
    document.getElementById('note').style.display = 'block';
    document.getElementById('history').style.display = 'none';
    document.querySelector('#modal .mf').innerHTML =
        '<button class="btn light" onclick="closeNote()">Cancel</button> ' +
        '<button class="btn primary" onclick="saveNote()">Save Note</button>';
}

function saveNote() {
    let n = document.getElementById('note').value.trim();
    if (!n) return toast('Please enter a note.', false);

    post('add_note', {id: noteId, note: n})
        .then(() => {
            toast('Note saved');
            closeNote();
            location.reload();
        })
        .catch(e => toast(e.message, false));
}

function removeClient(id) {
    if (!confirm('Remove this client from Active Clients? The original client base record will NOT be deleted.')) return;

    post('remove_client', {id: id})
        .then(() => {
            toast('Removed from Active Clients');
            location.reload();
        })
        .catch(e => toast(e.message, false));
}

/* Checkbox dropdown filters */
let flagFilters = {serious: false, open: false};

const cfs = document.getElementById('clientFilterSearch');

function normalizeFilter(v) {
    return String(v || '').toLowerCase().trim();
}

function getSelectedValues(selector) {
    return Array.from(document.querySelectorAll(selector + ':checked'))
        .map(input => normalizeFilter(input.value));
}

function updateMultiDropdownLabel(dropdownId, defaultLabel, selector) {
    const dropdown = document.getElementById(dropdownId);
    const selected = Array.from(dropdown.querySelectorAll(selector + ':checked'))
        .map(input => input.nextElementSibling.textContent.trim());
    const trigger = dropdown.querySelector('.multi-dropdown-trigger');

    if (selected.length === 0) {
        trigger.textContent = defaultLabel;
    } else if (selected.length === 1) {
        trigger.textContent = selected[0];
    } else {
        trigger.textContent = selected.length + ' selected';
    }
}

function toggleMultiDropdown(dropdownId) {
    const target = document.getElementById(dropdownId);
    const wasOpen = target.classList.contains('open');

    document.querySelectorAll('.multi-dropdown.open').forEach(dropdown => {
        dropdown.classList.remove('open');
    });

    if (!wasOpen) target.classList.add('open');
}

document.addEventListener('click', function(event) {
    if (!event.target.closest('.multi-dropdown')) {
        document.querySelectorAll('.multi-dropdown.open').forEach(dropdown => {
            dropdown.classList.remove('open');
        });
    }
});

document.querySelectorAll('.area-filter-option').forEach(input => {
    input.addEventListener('change', () => {
        updateMultiDropdownLabel('areaDropdown', 'All Areas', '.area-filter-option');
        applyClientFilters();
    });
});

document.querySelectorAll('.status-filter-option').forEach(input => {
    input.addEventListener('change', () => {
        updateMultiDropdownLabel('statusDropdown', 'All Statuses', '.status-filter-option');
        applyClientFilters();
    });
});

document.querySelectorAll('.grade-filter-option').forEach(input => {
    input.addEventListener('change', () => {
        updateMultiDropdownLabel('gradeDropdown', 'All Grades', '.grade-filter-option');
        applyClientFilters();
    });
});

cfs.addEventListener('input', applyClientFilters);

function rowMatchesSearch(row, q) {
    if (!q) return true;
    let text = normalizeFilter(row.dataset.search || row.textContent || '');
    return q.split(/\s+/).filter(Boolean).every(word => text.indexOf(word) !== -1);
}

function applyClientFilters() {
    let q = normalizeFilter(cfs.value);
    let areas = getSelectedValues('.area-filter-option');
    let statuses = getSelectedValues('.status-filter-option');
    let grades = getSelectedValues('.grade-filter-option');
    let rows = document.querySelectorAll('#ct tbody tr');
    let shown = 0;

    rows.forEach(row => {
        let rowAreas = (row.dataset.area || '').split(',').map(normalizeFilter);
        let rowStatus = normalizeFilter(row.dataset.status);
        let rowGrade = normalizeFilter(row.dataset.grade);

        let ok =
            rowMatchesSearch(row, q) &&
            (!areas.length || areas.some(a => rowAreas.includes(a))) &&
            (!statuses.length || statuses.includes(rowStatus)) &&
            (!grades.length || grades.includes(rowGrade)) &&
            (!flagFilters.serious || row.dataset.serious === '1') &&
            (!flagFilters.open || row.dataset.open === '1');

        row.style.display = ok ? '' : 'none';
        if (ok) shown++;
    });

    let count = document.getElementById('filterCount');
    if (count) count.textContent = shown + ' of ' + rows.length + ' active clients shown';

    document.getElementById('seriousFilter').classList.toggle('on', flagFilters.serious);
    document.getElementById('openFilter').classList.toggle('on', flagFilters.open);
}

function toggleFlagFilter(flag) {
    flagFilters[flag] = !flagFilters[flag];
    applyClientFilters();
}

function clearClientFilters() {
    cfs.value = '';

    document.querySelectorAll('.area-filter-option, .status-filter-option, .grade-filter-option')
        .forEach(input => input.checked = false);

    updateMultiDropdownLabel('areaDropdown', 'All Areas', '.area-filter-option');
    updateMultiDropdownLabel('statusDropdown', 'All Statuses', '.status-filter-option');
    updateMultiDropdownLabel('gradeDropdown', 'All Grades', '.grade-filter-option');

    flagFilters = {serious: false, open: false};

    document.querySelectorAll('.multi-dropdown.open').forEach(dropdown => {
        dropdown.classList.remove('open');
    });

    applyClientFilters();
}

applyClientFilters();
</script>
</body>
</html>
