<?php
/* ===========================================================================
   print.php — Print / PDF.

   One page for every printout the system makes:

     ?type=event&id=N            one event, in full
     ?type=events&ids=1,2,3      the events ticked on the Event Register
     ?type=events&csc=&status=…  a list of events, chosen by filters
     ?type=transformer&id=N      one transformer and the events on it
     ?type=csc&csc=N             a CSC's transformers (csc=0: every CSC)
     ?type=csc&ids=1,2,3         the transformers ticked on the Transformers page
     ?type=csc&kva[]=100&kva[]=160   only those capacities (kva=100 also works)
     ?type=analysis&area=N       the Analysis summary (area=0: all of Uva)
     (no type)                   a menu of the above

   On the left are the settings; on the right is the preview, drawn as real
   sheets of paper. The script at the foot lays the report out onto those
   sheets itself, page by page, so what the preview shows is what prints:
   the same pages, the same page count. Paper, orientation, margins and text
   size re-lay the sheets on the spot; anything that changes WHICH records
   are printed reloads the page with the new choice.

   "Save as PDF" is the browser's own: Print, then choose Save as PDF as the
   printer. Nothing here writes a file.

   Read only. Anyone signed in may print what they may already read.
   =========================================================================== */
include 'auth.php';
include 'db.php';
include_once 'functions.php';

/* ---------------------------------------------------------------------------
   Small helpers
   --------------------------------------------------------------------------- */
function prE($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** A value, or a quiet dash when there is nothing. */
function prOr($v, $blank = '&mdash;') {
    return trim((string)$v) !== '' ? prE($v) : "<span class='pr-muted'>" . $blank . "</span>";
}

function prGet($k, $default = '') {
    return (isset($_GET[$k]) && is_scalar($_GET[$k])) ? trim((string)$_GET[$k]) : $default;
}

function prNum($k, $default = 0) {
    $v = prGet($k, '');
    return ($v !== '' && preg_match('/^-?\d+$/', $v)) ? (int)$v : $default;
}

/* A tick box. The form always sends set=1, so a box that is missing from a
   submitted form was unticked; with no form sent yet, the default stands. */
function prOn($k, $default = true) {
    if (!isset($_GET['set'])) { return $default; }
    return isset($_GET[$k]) && $_GET[$k] === '1';
}

/** The date an event is "on": the date on the paper, else the day it was entered. */
function prEvDate($taskDate, $created) {
    $d = $taskDate ? $taskDate : $created;
    return $d ? date('d M Y', strtotime($d)) : '';
}

/** Capacity as it reads on the register: 100 kVA, or 100 → 160 kVA. */
function prCap($before, $after) {
    if ($after)  { return (int)$before . ' &rarr; <strong>' . (int)$after . ' kVA</strong>'; }
    if ($before) { return (int)$before . ' kVA'; }
    return "<span class='pr-muted'>&mdash;</span>";
}

/* Transformer types, grouped the way the Analysis page groups them: every
   imported "Bulk (…)" variant counts as Bulk. */
function prTypeGroupSql($col) {
    return "CASE WHEN TRIM(IFNULL($col, '')) = '' THEN 'none'
                 WHEN TRIM($col) = 'Distribution' THEN 'dist'
                 WHEN TRIM($col) = 'Bulk & Distribution' THEN 'bulkdist'
                 WHEN TRIM($col) LIKE 'Bulk%' THEN 'bulk'
                 ELSE 'other' END";
}

function prTypeGroups() {
    return array(
        'dist'     => 'Distribution',
        'bulk'     => 'Bulk',
        'bulkdist' => 'Bulk & Distribution',
        'other'    => 'Other',
        'none'     => 'Type not recorded',
    );
}

/**
 * A label-and-value table in two pairs of columns, the way the event and
 * transformer pages lay out their details. $full rows run across the width.
 * Marked splittable, so a long one carries on onto the next page.
 */
function prKv(array $left, array $right, array $full = array()) {
    $h = "<table class='pt pt-kv' data-split='1'><tbody>";
    $n = max(count($left), count($right));
    $lk = array_keys($left);
    $rk = array_keys($right);
    for ($i = 0; $i < $n; $i++) {
        $h .= "<tr>";
        if (isset($lk[$i])) { $h .= "<th>" . prE($lk[$i]) . "</th><td>" . $left[$lk[$i]] . "</td>"; }
        else                { $h .= "<th></th><td></td>"; }
        if (isset($rk[$i])) { $h .= "<th>" . prE($rk[$i]) . "</th><td>" . $right[$rk[$i]] . "</td>"; }
        else                { $h .= "<th></th><td></td>"; }
        $h .= "</tr>";
    }
    foreach ($full as $label => $value) {
        $h .= "<tr><th>" . prE($label) . "</th><td colspan='3'>" . $value . "</td></tr>";
    }
    return $h . "</tbody></table>";
}

/** A section heading. It is kept with whatever follows it onto a page. */
function prH($text, $note = '') {
    return "<h3 class='pr-h pr-keep'><span>" . prE($text) . "</span>"
         . ($note !== '' ? "<small>" . $note . "</small>" : "") . "</h3>";
}

/** A row of small number tiles: array(label => number). */
function prTiles(array $tiles) {
    $h = "<div class='pr-tiles'>";
    foreach ($tiles as $label => $n) {
        $h .= "<div class='pr-tile'><span>" . prE($label) . "</span><strong>" . $n . "</strong></div>";
    }
    return $h . "</div>";
}

/** Capture what a render…() helper echoes, so it can be placed as a block. */
function prCapture(callable $fn) {
    ob_start();
    $fn();
    return ob_get_clean();
}

/* ---------------------------------------------------------------------------
   Settings
   --------------------------------------------------------------------------- */
$papers = array(
    'A4'     => array('A4',     210,   297),
    'A3'     => array('A3',     297,   420),
    'A5'     => array('A5',     148,   210),
    'Letter' => array('Letter', 215.9, 279.4),
    'Legal'  => array('Legal',  215.9, 355.6),
);
$margins = array('narrow' => array('Narrow', 8), 'normal' => array('Normal', 14), 'wide' => array('Wide', 20));
$fonts   = array('small' => array('Small', 8.5), 'normal' => array('Normal', 10), 'large' => array('Large', 11.5));

$type   = prGet('type');
$paper  = isset($papers[prGet('paper')]) ? prGet('paper') : 'A4';
$orient = prGet('orient') === 'landscape' ? 'landscape' : (prGet('orient') === 'portrait' ? 'portrait' : '');
$margin = isset($margins[prGet('margin')]) ? prGet('margin') : 'normal';
$font   = isset($fonts[prGet('font')]) ? prGet('font') : 'normal';
$hdrAll = prOn('hdr', true);
$pnum   = prOn('pnum', true);
$zoom   = in_array(prGet('zoom'), array('fit', '50', '75', '100'), true) ? prGet('zoom') : 'fit';

$blocks   = array();   // the report, block by block, laid onto sheets by the script
$title    = '';        // the report's name, on every sheet's header
$subtitle = '';
$settings = '';        // the report's own settings, drawn in the left panel
$notice   = '';        // a message instead of a report
$suggestLandscape = false;

$printedBy = $_SESSION['full_name'] ?? '';

/* ===========================================================================
   Event details — used for one event and for several in full.
   =========================================================================== */
function prEventBlocks(mysqli $conn, int $id, array $opt) {
    $stmt = $conn->prepare(
        "SELECT t.*,
                tx.transformer_id, tx.transformer_code, tx.substation_name, tx.capacity_kva,
                csc.csc_name, csc.csc_code, areas.area_name,
                ty.type_name, ty.type_code,
                s.status_name,
                au.full_name AS assigned_name,
                cu.full_name AS created_name,
                du.full_name AS deleted_by_name,
                (SELECT GROUP_CONCAT(st.subtype_name ORDER BY st.subtype_id SEPARATOR ', ')
                   FROM task_subtype_links l
                   JOIN task_subtypes st ON l.subtype_id = st.subtype_id
                  WHERE l.task_id = t.task_id) AS subtype_list
         FROM tasks t
         LEFT JOIN transformers tx ON t.transformer_id = tx.transformer_id
         LEFT JOIN csc             ON tx.csc_id = csc.csc_id
         LEFT JOIN areas           ON csc.area_id = areas.area_id
         LEFT JOIN task_types ty   ON t.type_id = ty.type_id
         LEFT JOIN statuses s      ON t.status_id = s.status_id
         LEFT JOIN users au        ON t.assigned_to = au.user_id
         LEFT JOIN users cu        ON t.created_by = cu.user_id
         LEFT JOIN users du        ON t.deleted_by = du.user_id
         WHERE t.task_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $ev = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$ev) { return array(); }

    $b = array();
    $code = $ev['transformer_code'] ? $ev['transformer_code'] : 'Event';
    $typeLabel = $ev['type_name'] ? $ev['type_name'] : 'Work type not decided yet';

    $b[] = "<div class='pr-ev-title pr-keep" . (!empty($opt['break']) ? " pr-break" : "") . "'>"
         . "<div><span class='pr-code'>" . prE($code) . "</span> <span class='pr-ev-type'>" . prE($typeLabel) . "</span></div>"
         . "<div class='pr-ev-meta'>Event #" . (int)$ev['task_id']
         . " &middot; raised by " . prOr($ev['created_name'], 'someone no longer listed')
         . " on " . date('d M Y', strtotime($ev['date_created']))
         . " &middot; <span class='pr-status pr-st-" . strtolower(prE($ev['status_name'])) . "'>" . prE($ev['status_name']) . "</span></div>"
         . "</div>";

    if ((int)$ev['is_deleted'] === 1) {
        $b[] = "<div class='pr-alert'><strong>DELETED EVENT.</strong> "
             . ($ev['deleted_at'] ? 'Deleted on ' . date('d M Y, h:i A', strtotime($ev['deleted_at'])) . '. ' : '')
             . ($ev['deleted_by_name'] ? 'By ' . prE($ev['deleted_by_name']) . '. ' : '')
             . (trim((string)$ev['deleted_reason']) !== '' ? 'Reason: ' . prE($ev['deleted_reason']) : '')
             . "</div>";
    }

    $extraTx = eventExtraTransformers($conn, $id);
    $txText = function ($code, $name, $cscName = '', $cscCode = '') {
        return "<span class='pr-code'>" . prE($code) . "</span>"
             . (trim((string)$name) !== '' ? " &mdash; " . prE($name) : "")
             . (trim((string)$cscName) !== '' ? " <span class='pr-muted'>(" . prE($cscName . ' ' . $cscCode) . " CSC)</span>" : "");
    };

    $left = array();
    $left['Proposal No'] = trim((string)$ev['request_id']) !== '' ? "<span class='pr-code'>" . prE($ev['request_id']) . "</span>" : prOr('');
    $left['RID']         = prOr($ev['rid']);
    $left['Job No']      = trim((string)$ev['job_no']) !== '' ? "<span class='pr-code'>" . prE($ev['job_no']) . "</span>" : prOr('');
    $left['Date']        = $ev['task_date'] ? date('d M Y', strtotime($ev['task_date']))
                         : date('d M Y', strtotime($ev['date_created'])) . " <span class='pr-muted'>(date entered)</span>";
    $left[$extraTx ? 'Transformer T1' : 'Transformer'] = $ev['transformer_code']
        ? $txText($ev['transformer_code'], $ev['substation_name'], $extraTx ? $ev['csc_name'] : '', $extraTx ? $ev['csc_code'] : '')
        : prOr('');
    foreach ($extraTx as $x) {
        $left['Transformer T' . (int)$x['position']] = $txText($x['code'], $x['substation'], $x['csc_name'], $x['csc_code']);
    }

    $right = array();
    $right['CSC'] = $ev['csc_name']
        ? prE($ev['csc_name'] . ' (' . $ev['csc_code'] . ')') . ($ev['area_name'] ? " <span class='pr-muted'>" . prE($ev['area_name']) . "</span>" : "")
        : prOr('');
    $right['Work Type']    = $ev['type_name'] ? prE($ev['type_name'] . ' (' . $ev['type_code'] . ')') : prOr('');
    $right['Work Details'] = prOr($ev['subtype_list']);
    $right['Capacity']     = $ev['capacity_after'] ? prCap($ev['capacity_before'], $ev['capacity_after'])
                           : ($ev['capacity_before'] ? (int)$ev['capacity_before'] . " kVA <span class='pr-muted'>unchanged</span>" : prOr(''));
    if ($ev['no_of_connections'] !== null) { $right['No. of Connections'] = (int)$ev['no_of_connections']; }
    if ($ev['no_of_feeders'] !== null)     { $right['No. of Feeders']     = (int)$ev['no_of_feeders']; }
    if (trim((string)$ev['feeder_length']) !== '') { $right['Length'] = prE($ev['feeder_length']); }
    $right['Estimated Cost'] = $ev['est_cost'] !== null ? 'Rs. ' . number_format((float)$ev['est_cost'], 2) : prOr('');
    $right['Assigned To']    = $ev['assigned_name'] ? prE($ev['assigned_name']) : "<span class='pr-muted'>Unassigned</span>";
    if ($ev['date_completed']) { $right['Completed On'] = date('d M Y, H:i', strtotime($ev['date_completed'])); }

    $full = array();
    if ($extraTx && $ev['type_code'] === 'LSH' && $ev['transformer_code']) {
        $s = "<span class='pr-code'>" . prE($ev['transformer_code']) . "</span> (T1) shares its load to: ";
        $parts = array();
        foreach ($extraTx as $x) {
            $parts[] = "<span class='pr-code'>" . prE($x['code']) . "</span> (T" . (int)$x['position'] . ")";
        }
        $full['Load Sharing'] = $s . implode(', ', $parts);
    }
    $full['Description'] = trim((string)$ev['description']) !== '' ? nl2br(prE($ev['description'])) : prOr('', 'Not recorded');
    $b[] = prKv($left, $right, $full);

    /* The transformer(s) the event is on, with their register details —
       the same box as the Transformer Details printout. */
    if (!empty($opt['tx'])) {
        $txIds = array();
        if ($ev['transformer_id']) { $txIds[($extraTx ? 'T1 ' : '')] = (int)$ev['transformer_id']; }
        foreach ($extraTx as $x) { $txIds['T' . (int)$x['position'] . ' '] = (int)$x['id']; }
        foreach ($txIds as $pos => $txId) {
            $tx = prTransformerRow($conn, $txId);
            if (!$tx) { continue; }
            $b[] = prH('Transformer ' . $pos . 'Details',
                       prE($tx['transformer_code'] . ($tx['substation_name'] ? ' · ' . $tx['substation_name'] : ''))
                       . ' &middot; as in the register now');
            $b[] = prTransformerKv($tx);
        }
    }

    if (!empty($opt['abc'])) {
        $abc = loadAbcGrid($conn, $id);
        if ($abc) {
            $b[] = prH('Cables', abcNum(abcGridSum($abc)) . ' km in total');
            $b[] = "<div class='pr-embed'>" . prCapture(function () use ($conn, $abc) { renderAbcGridView($conn, $abc); }) . "</div>";
        }
    }
    if (!empty($opt['lr'])) {
        $lr = loadLoadReading($conn, $id);
        if (lrHasAny($lr)) {
            $kva = (int)$ev['capacity_before'];
            $b[] = prH('Load Reading', $kva > 0 ? 'Capacity ' . $kva . ' kVA when the event was raised' : '');
            $b[] = "<div class='pr-embed pr-lr'>" . prCapture(function () use ($lr, $kva) { renderLoadReadingView($lr, $kva); }) . "</div>";
        }
    }
    if (!empty($opt['hist']) && $ev['transformer_id']) {
        $rows = prTransformerEvents($conn, (int)$ev['transformer_id'], $id);
        if ($rows) {
            $b[] = prH('Other events on ' . $code, count($rows) . ' event' . (count($rows) === 1 ? '' : 's'));
            $b[] = prHistoryTable($rows);
        }
    }
    return $b;
}

/** One transformer with its CSC, area and province, or null. */
function prTransformerRow(mysqli $conn, int $id) {
    $stmt = $conn->prepare(
        "SELECT t.*, csc.csc_name, csc.csc_code, areas.area_name, provinces.province_name,
                (NOT " . txActiveSql('t') . ") AS is_removed
         FROM transformers t
         LEFT JOIN csc       ON t.csc_id = csc.csc_id
         LEFT JOIN areas     ON csc.area_id = areas.area_id
         LEFT JOIN provinces ON areas.province_id = provinces.province_id
         WHERE t.transformer_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $tx = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $tx ?: null;
}

/** The transformer's register details — the same box on the transformer
    printout and inside an event printout. */
function prTransformerKv(array $tx) {
    return prKv(
        array(
            'S/N'               => "<span class='pr-code'>" . prE($tx['transformer_code']) . "</span>"
                                 . ($tx['is_removed'] ? " <span class='pr-muted'>(removed from the register)</span>" : ""),
            'Substation Name'   => prOr($tx['substation_name']),
            'Capacity'          => $tx['capacity_kva'] ? (int)$tx['capacity_kva'] . ' kVA' : prOr(''),
            'Type'              => prOr($tx['transformer_type']),
            'No. of LT Feeders' => $tx['lt_feeders'] !== null ? (int)$tx['lt_feeders'] : prOr(''),
            'Serial No'         => trim((string)$tx['serial_no']) !== '' ? "<span class='pr-code'>" . prE($tx['serial_no']) . "</span>" : prOr(''),
        ),
        array(
            'Proposal No' => trim((string)$tx['proposal_no']) !== '' ? "<span class='pr-code'>" . prE($tx['proposal_no']) . "</span>" : prOr(''),
            'CSC'         => $tx['csc_name'] ? prE($tx['csc_name'] . ' (' . $tx['csc_code'] . ')') : prOr(''),
            'Area'        => prOr($tx['area_name']),
            'Province'    => prOr($tx['province_name']),
            'Details'     => prOr($tx['details']),
        ));
}

/** Every event on a transformer — as T1 or as one of T2…T5 — newest first. */
function prTransformerEvents(mysqli $conn, int $txId, int $skipTaskId = 0) {
    $stmt = $conn->prepare(
        "SELECT t.task_id, t.task_date, t.date_created, t.request_id, t.job_no,
                t.capacity_before, t.capacity_after,
                ty.type_name, s.status_name, au.full_name AS assigned_name
         FROM tasks t
         LEFT JOIN task_types ty ON t.type_id = ty.type_id
         LEFT JOIN statuses s    ON t.status_id = s.status_id
         LEFT JOIN users au      ON t.assigned_to = au.user_id
         WHERE t.is_deleted = 0 AND t.task_id <> ?
           AND (t.transformer_id = ?
                OR EXISTS (SELECT 1 FROM task_transformers x
                           WHERE x.task_id = t.task_id AND x.transformer_id = ?))
         ORDER BY COALESCE(t.task_date, DATE(t.date_created)) DESC, t.task_id DESC");
    $stmt->bind_param("iii", $skipTaskId, $txId, $txId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function prHistoryTable(array $rows) {
    $h = "<table class='pt' data-split='1'><thead><tr><th>Date</th><th>Work Type</th><th>Proposal No</th>"
       . "<th>Job No</th><th>Capacity</th><th>Status</th><th>Assigned To</th></tr></thead><tbody>";
    foreach ($rows as $r) {
        $h .= "<tr><td class='nw'>" . prEvDate($r['task_date'], $r['date_created']) . "</td>"
            . "<td>" . prOr($r['type_name']) . "</td>"
            . "<td class='pr-code'>" . prOr($r['request_id']) . "</td>"
            . "<td class='pr-code'>" . prOr($r['job_no']) . "</td>"
            . "<td class='nw'>" . prCap($r['capacity_before'], $r['capacity_after']) . "</td>"
            . "<td>" . prE($r['status_name']) . "</td>"
            . "<td>" . ($r['assigned_name'] ? prE($r['assigned_name']) : "<span class='pr-muted'>Unassigned</span>") . "</td></tr>";
    }
    return $h . "</tbody></table>";
}

/* ===========================================================================
   The reports
   =========================================================================== */

/* Lists for the settings panel. */
$cscList = $conn->query(
    "SELECT c.csc_id, c.csc_name, c.csc_code, a.area_id, a.area_name
     FROM csc c JOIN areas a ON a.area_id = c.area_id
     WHERE c.is_deleted = 0 ORDER BY a.area_name, c.csc_name")->fetch_all(MYSQLI_ASSOC);
$areaList = $conn->query(
    "SELECT area_id, area_name FROM areas WHERE is_deleted = 0 ORDER BY area_name")->fetch_all(MYSQLI_ASSOC);

function prCscOptions(array $cscList, $selected, $allLabel) {
    $h = $allLabel !== null ? "<option value='0'>" . prE($allLabel) . "</option>" : "";
    $area = null;
    foreach ($cscList as $c) {
        if ($c['area_name'] !== $area) {
            if ($area !== null) { $h .= "</optgroup>"; }
            $area = $c['area_name'];
            $h .= "<optgroup label='" . prE($area) . " Area'>";
        }
        $h .= "<option value='" . (int)$c['csc_id'] . "'" . ((int)$selected === (int)$c['csc_id'] ? ' selected' : '') . ">"
            . prE($c['csc_name'] . ' (' . $c['csc_code'] . ')') . "</option>";
    }
    return $h . ($area !== null ? "</optgroup>" : "");
}

function prCheck($name, $label, $on) {
    return "<label class='ps-check'><input type='checkbox' name='" . prE($name) . "' value='1'" . ($on ? ' checked' : '')
         . " data-reload='1'> <span>" . prE($label) . "</span></label>";
}

/* ---- One event ---------------------------------------------------------- */
if ($type === 'event') {
    $id  = prNum('id');
    $opt = array('tx' => prOn('tx'), 'abc' => prOn('abc'), 'lr' => prOn('lr'), 'hist' => prOn('hist', false));
    $blocks = prEventBlocks($conn, $id, $opt);
    if (!$blocks) {
        $notice = 'That event could not be found.';
    } else {
        $code  = $conn->query("SELECT tx.transformer_code FROM tasks t LEFT JOIN transformers tx
                               ON tx.transformer_id = t.transformer_id WHERE t.task_id = " . $id)->fetch_row()[0];
        $title    = 'Event Details';
        $subtitle = ($code ?: 'Event') . ' · Event #' . $id;
    }
    $settings = "<input type='hidden' name='id' value='" . $id . "'>"
              . "<div class='ps-group'><span class='ps-label'>Include</span>"
              . prCheck('tx', 'Transformer details', $opt['tx'])
              . prCheck('abc', 'Cables (ABC grid)', $opt['abc'])
              . prCheck('lr', 'Load reading', $opt['lr'])
              . prCheck('hist', "Other events on this transformer", $opt['hist'])
              . "</div>";
}

/* ---- Several events ----------------------------------------------------- */
elseif ($type === 'events') {
    $ids = array();
    foreach (explode(',', prGet('ids')) as $v) {
        if (ctype_digit(trim($v))) { $ids[] = (int)trim($v); }
    }
    $ids = array_slice(array_values(array_unique($ids)), 0, 500);

    $fCsc    = prNum('csc');
    $fArea   = prNum('area');
    $fStatus = prGet('status');           // '', 'open', or a status id
    $fType   = prNum('wtype');
    $fFrom   = preg_match('/^\d{4}-\d{2}-\d{2}$/', prGet('from')) ? prGet('from') : '';
    $fTo     = preg_match('/^\d{4}-\d{2}-\d{2}$/', prGet('to'))   ? prGet('to')   : '';
    $fAssign = prGet('assigned');
    $fQ      = prGet('q');
    $layout  = prGet('layout') === 'details' ? 'details' : (prGet('layout') === 'table' ? 'table'
             : (($ids && count($ids) <= 10) ? 'details' : 'table'));
    $newPage = prOn('newpage', false);

    $allCols = array(
        'sn' => 'S/N', 'sub' => 'Substation', 'csc' => 'CSC', 'wt' => 'Work Type', 'wd' => 'Work Details',
        'prop' => 'Proposal No', 'job' => 'Job No', 'rid' => 'RID', 'date' => 'Date', 'cap' => 'Capacity',
        'status' => 'Status', 'asg' => 'Assigned To', 'cost' => 'Est. Cost',
    );
    $defCols = array('sn', 'csc', 'wt', 'prop', 'date', 'cap', 'status', 'asg');
    $cols = array();
    foreach ($allCols as $k => $label) {
        if (prOn('c_' . $k, in_array($k, $defCols, true))) { $cols[] = $k; }
    }
    if (!$cols) { $cols = array('sn'); }

    $where = array("t.is_deleted = 0");
    $types = '';
    $args  = array();
    if ($ids) {
        $where[] = "t.task_id IN (" . implode(',', $ids) . ")";
    } else {
        if ($fCsc > 0)  { $where[] = "tx.csc_id = ?";   $types .= 'i'; $args[] = $fCsc; }
        elseif ($fArea > 0) { $where[] = "csc.area_id = ?"; $types .= 'i'; $args[] = $fArea; }
        if ($fStatus === 'open') { $where[] = eventOpenSql('s'); }
        elseif (ctype_digit($fStatus) && (int)$fStatus > 0) { $where[] = "t.status_id = ?"; $types .= 'i'; $args[] = (int)$fStatus; }
        if ($fType > 0) { $where[] = "t.type_id = ?"; $types .= 'i'; $args[] = $fType; }
        if ($fFrom !== '') { $where[] = "COALESCE(t.task_date, DATE(t.date_created)) >= ?"; $types .= 's'; $args[] = $fFrom; }
        if ($fTo !== '')   { $where[] = "COALESCE(t.task_date, DATE(t.date_created)) <= ?"; $types .= 's'; $args[] = $fTo; }
        if ($fAssign === 'me')   { $where[] = "t.assigned_to = " . (int)$_SESSION['user_id']; }
        elseif ($fAssign === 'none') { $where[] = "t.assigned_to IS NULL"; }
        elseif (ctype_digit($fAssign) && (int)$fAssign > 0) { $where[] = "t.assigned_to = " . (int)$fAssign; }
        if ($fQ !== '') {
            // The same match as the register's search box: lower case, spaces removed.
            $needle = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'),
                      preg_replace('/\s+/', '', mb_strtolower($fQ, 'UTF-8'))) . '%';
            $where[] = "(REPLACE(LOWER(IFNULL(tx.transformer_code,'')),' ','') LIKE ?
                         OR REPLACE(LOWER(IFNULL(t.request_id,'')),' ','') LIKE ?
                         OR REPLACE(LOWER(IFNULL(ty.type_name,'')),' ','') LIKE ?
                         OR REPLACE(LOWER(IFNULL(ty.type_code,'')),' ','') LIKE ?)";
            $types .= 'ssss';
            array_push($args, $needle, $needle, $needle, $needle);
        }
    }

    $sql = "SELECT t.task_id, t.task_date, t.date_created, t.request_id, t.job_no, t.rid,
                   t.capacity_before, t.capacity_after, t.est_cost,
                   tx.transformer_code, tx.substation_name, csc.csc_name, csc.csc_code,
                   ty.type_name, s.status_name, au.full_name AS assigned_name,
                   (SELECT GROUP_CONCAT(st.subtype_name ORDER BY st.subtype_id SEPARATOR ', ')
                      FROM task_subtype_links l JOIN task_subtypes st ON l.subtype_id = st.subtype_id
                     WHERE l.task_id = t.task_id) AS subtype_list
            FROM tasks t
            LEFT JOIN transformers tx ON t.transformer_id = tx.transformer_id
            LEFT JOIN csc             ON tx.csc_id = csc.csc_id
            LEFT JOIN task_types ty   ON t.type_id = ty.type_id
            LEFT JOIN statuses s      ON t.status_id = s.status_id
            LEFT JOIN users au        ON t.assigned_to = au.user_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY COALESCE(t.task_date, DATE(t.date_created)) DESC, t.task_id DESC";
    $stmt = $conn->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$args); }
    $stmt->execute();
    $evs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // What the list is, in words, for the heading.
    $what = array();
    if ($ids) { $what[] = count($ids) . ' selected'; }
    else {
        foreach ($cscList as $c) { if ((int)$c['csc_id'] === $fCsc) { $what[] = $c['csc_name'] . ' CSC'; } }
        if (!$fCsc) { foreach ($areaList as $a) { if ((int)$a['area_id'] === $fArea) { $what[] = $a['area_name'] . ' Area'; } } }
        if ($fStatus === 'open') { $what[] = 'open only'; }
        if ($fFrom !== '' || $fTo !== '') {
            $what[] = ($fFrom !== '' ? date('d M Y', strtotime($fFrom)) : '…') . ' to ' . ($fTo !== '' ? date('d M Y', strtotime($fTo)) : 'today');
        }
        if ($fQ !== '') { $what[] = '"' . $fQ . '"'; }
    }

    $title    = $layout === 'details' ? 'Event Details' : 'Event List';
    $subtitle = $ids
        ? count($evs) . ' selected event' . (count($evs) === 1 ? '' : 's')
        : count($evs) . ' event' . (count($evs) === 1 ? '' : 's') . ($what ? ' · ' . implode(' · ', $what) : '');

    if (!$evs) {
        $notice = 'No events match these choices.';
    } elseif ($layout === 'details') {
        $max = 200;
        if (count($evs) > $max) {
            $blocks[] = "<div class='pr-alert'>Only the newest " . $max . " of " . count($evs)
                      . " events are printed in full. Use the table layout for the whole list.</div>";
        }
        $first = true;
        foreach (array_slice($evs, 0, $max) as $e) {
            $eb = prEventBlocks($conn, (int)$e['task_id'], array(
                'tx' => prOn('tx'), 'abc' => prOn('abc'), 'lr' => prOn('lr'), 'hist' => false,
                'break' => ($newPage && !$first)));
            if (!$first && !$newPage) { $blocks[] = "<div class='pr-sep'></div>"; }
            $blocks = array_merge($blocks, $eb);
            $first = false;
        }
    } else {
        // A count by status first, then the table.
        $byStatus = array();
        foreach ($evs as $e) { $s = $e['status_name'] ?: '—'; $byStatus[$s] = ($byStatus[$s] ?? 0) + 1; }
        $blocks[] = prTiles(array('Events' => count($evs)) + $byStatus);

        $h = "<table class='pt' data-split='1'><thead><tr><th class='num'>#</th>";
        foreach ($cols as $k) { $h .= "<th" . ($k === 'cost' ? " class='num'" : "") . ">" . prE($allCols[$k]) . "</th>"; }
        $h .= "</tr></thead><tbody>";
        $i = 0;
        $costSum = 0;
        foreach ($evs as $e) {
            $i++;
            $costSum += (float)$e['est_cost'];
            $h .= "<tr><td class='num pr-muted'>" . $i . "</td>";
            foreach ($cols as $k) {
                switch ($k) {
                    case 'sn':     $h .= "<td class='pr-code nw'>" . prOr($e['transformer_code']) . "</td>"; break;
                    case 'sub':    $h .= "<td>" . prOr($e['substation_name']) . "</td>"; break;
                    case 'csc':    $h .= "<td>" . prOr($e['csc_name']) . "</td>"; break;
                    case 'wt':     $h .= "<td>" . prOr($e['type_name']) . "</td>"; break;
                    case 'wd':     $h .= "<td>" . prOr($e['subtype_list']) . "</td>"; break;
                    case 'prop':   $h .= "<td class='pr-code'>" . prOr($e['request_id']) . "</td>"; break;
                    case 'job':    $h .= "<td class='pr-code'>" . prOr($e['job_no']) . "</td>"; break;
                    case 'rid':    $h .= "<td>" . prOr($e['rid']) . "</td>"; break;
                    case 'date':   $h .= "<td class='nw'>" . prEvDate($e['task_date'], $e['date_created']) . "</td>"; break;
                    case 'cap':    $h .= "<td class='nw'>" . prCap($e['capacity_before'], $e['capacity_after']) . "</td>"; break;
                    case 'status': $h .= "<td>" . prOr($e['status_name']) . "</td>"; break;
                    case 'asg':    $h .= "<td>" . ($e['assigned_name'] ? prE($e['assigned_name']) : "<span class='pr-muted'>Unassigned</span>") . "</td>"; break;
                    case 'cost':   $h .= "<td class='num nw'>" . ($e['est_cost'] !== null ? number_format((float)$e['est_cost'], 2) : prOr('')) . "</td>"; break;
                }
            }
            $h .= "</tr>";
        }
        $h .= "</tbody>";
        $blocks[] = $h . "</table>";
        if (in_array('cost', $cols, true)) {
            $blocks[] = "<p class='pr-total'>Total estimated cost: <strong>Rs. " . number_format($costSum, 2) . "</strong></p>";
        }
        $suggestLandscape = count($cols) > 7;
    }

    /* Settings */
    $st = '';
    if ($ids) {
        $st .= "<input type='hidden' name='ids' value='" . prE(implode(',', $ids)) . "'>"
             . "<p class='ps-note'>" . count($ids) . " event" . (count($ids) === 1 ? '' : 's')
             . " ticked on the Event Register.</p>";
    } else {
        $st .= "<div class='ps-group'><label class='ps-label' for='ps-area'>Area</label>"
             . "<select id='ps-area' name='area' data-reload='1'><option value='0'>All areas</option>";
        foreach ($areaList as $a) {
            $st .= "<option value='" . (int)$a['area_id'] . "'" . ($fArea === (int)$a['area_id'] ? ' selected' : '') . ">" . prE($a['area_name']) . "</option>";
        }
        $st .= "</select></div>"
             . "<div class='ps-group'><label class='ps-label' for='ps-csc'>CSC</label>"
             . "<select id='ps-csc' name='csc' data-reload='1'>" . prCscOptions($cscList, $fCsc, 'All CSCs') . "</select></div>"
             . "<div class='ps-group'><label class='ps-label' for='ps-status'>Status</label>"
             . "<select id='ps-status' name='status' data-reload='1'><option value=''>All statuses</option>"
             . "<option value='open'" . ($fStatus === 'open' ? ' selected' : '') . ">Open (not completed or cancelled)</option>";
        foreach ($conn->query("SELECT status_id, status_name FROM statuses ORDER BY status_id") as $s) {
            $st .= "<option value='" . (int)$s['status_id'] . "'" . ($fStatus === (string)$s['status_id'] ? ' selected' : '') . ">" . prE($s['status_name']) . "</option>";
        }
        $st .= "</select></div>"
             . "<div class='ps-group'><label class='ps-label' for='ps-wtype'>Work type</label>"
             . "<select id='ps-wtype' name='wtype' data-reload='1'><option value='0'>All work types</option>";
        foreach ($conn->query("SELECT type_id, type_name FROM task_types ORDER BY is_active DESC, type_name") as $w) {
            $st .= "<option value='" . (int)$w['type_id'] . "'" . ($fType === (int)$w['type_id'] ? ' selected' : '') . ">" . prE($w['type_name']) . "</option>";
        }
        $st .= "</select></div>"
             . "<div class='ps-group ps-dates'><div><label class='ps-label' for='ps-from'>From date</label>"
             . "<input type='date' id='ps-from' name='from' value='" . prE($fFrom) . "' data-reload='1'></div>"
             . "<div><label class='ps-label' for='ps-to'>To date</label>"
             . "<input type='date' id='ps-to' name='to' value='" . prE($fTo) . "' data-reload='1'></div></div>"
             . ($fAssign !== '' ? "<input type='hidden' name='assigned' value='" . prE($fAssign) . "'>" : "")
             . ($fQ !== '' ? "<div class='ps-group'><label class='ps-label' for='ps-q'>Search</label>"
                           . "<input type='text' id='ps-q' name='q' value='" . prE($fQ) . "' data-reload='1'></div>" : "");
    }
    $st .= "<div class='ps-group'><span class='ps-label'>Layout</span>"
         . "<label class='ps-radio'><input type='radio' name='layout' value='table'" . ($layout === 'table' ? ' checked' : '') . " data-reload='1'> <span>Table &mdash; one line per event</span></label>"
         . "<label class='ps-radio'><input type='radio' name='layout' value='details'" . ($layout === 'details' ? ' checked' : '') . " data-reload='1'> <span>Full details of each event</span></label>"
         . "</div>";
    if ($layout === 'details') {
        $st .= "<div class='ps-group'><span class='ps-label'>Details</span>"
             . prCheck('newpage', 'Start each event on a new page', $newPage)
             . prCheck('tx', 'Transformer details', prOn('tx'))
             . prCheck('abc', 'Cables (ABC grid)', prOn('abc'))
             . prCheck('lr', 'Load reading', prOn('lr'))
             . "</div>";
    } else {
        $st .= "<div class='ps-group'><span class='ps-label'>Columns</span><div class='ps-cols'>";
        foreach ($allCols as $k => $label) { $st .= prCheck('c_' . $k, $label, in_array($k, $cols, true)); }
        $st .= "</div></div>";
    }
    $settings = $st;
}

/* ---- One transformer ---------------------------------------------------- */
elseif ($type === 'transformer') {
    $id = prNum('id');
    if (!$id && prGet('code') !== '') {
        // Typed as an S/N on the menu page: UBB 001, ubb001 and "UBB  001" all find it.
        $c = preg_replace('/\s+/', '', mb_strtolower(prGet('code'), 'UTF-8'));
        $f = $conn->prepare("SELECT transformer_id FROM transformers
                             WHERE REPLACE(LOWER(transformer_code), ' ', '') = ? LIMIT 1");
        $f->bind_param("s", $c);
        $f->execute();
        $row = $f->get_result()->fetch_row();
        $f->close();
        $id = $row ? (int)$row[0] : 0;
    }
    $hist = prOn('hist');
    $tx = $id ? prTransformerRow($conn, $id) : null;

    if (!$tx) {
        $notice = 'That transformer could not be found.';
    } else {
        $title    = 'Transformer Details';
        $subtitle = $tx['transformer_code'] . ($tx['substation_name'] ? ' · ' . $tx['substation_name'] : '');
        $blocks[] = "<div class='pr-ev-title pr-keep'><div><span class='pr-code'>" . prE($tx['transformer_code']) . "</span> "
                  . "<span class='pr-ev-type'>" . prOr($tx['substation_name']) . "</span></div>"
                  . "<div class='pr-ev-meta'>" . prE($tx['csc_name'] . ' CSC') . " &middot; " . prE($tx['area_name'] . ' Area')
                  . ($tx['is_removed'] ? " &middot; <strong>Removed from the register</strong>" : "") . "</div></div>";
        $blocks[] = prTransformerKv($tx);
        if ($hist) {
            $rows = prTransformerEvents($conn, $id);
            $blocks[] = prH('Event History', count($rows) . ' event' . (count($rows) === 1 ? '' : 's') . ' · newest first');
            $blocks[] = $rows ? prHistoryTable($rows) : "<div class='pr-empty'>No events recorded on this transformer.</div>";
        }
    }
    $settings = "<input type='hidden' name='id' value='" . (int)$id . "'>"
              . "<div class='ps-group'><span class='ps-label'>Include</span>"
              . prCheck('hist', 'Event history', $hist) . "</div>";
}

/* ---- A CSC's transformers ----------------------------------------------- */
elseif ($type === 'csc') {
    $fCsc   = prNum('csc');
    $fArea  = prNum('area');
    $fType  = in_array(prGet('ttype'), array('dist', 'bulk', 'bulkdist', 'none'), true) ? prGet('ttype') : 'all';
    $sum    = prOn('summary');
    $perCsc = prOn('newpage', false);

    /* The transformers ticked on the Transformers page, if any. They are
       printed as they are; the area, CSC, type and capacity choices are
       for a list chosen by filters, so they are not offered then. */
    $txIds = array();
    foreach (explode(',', prGet('ids')) as $v) {
        if (ctype_digit(trim($v))) { $txIds[] = (int)trim($v); }
    }
    $txIds = array_slice(array_values(array_unique($txIds)), 0, 3000);

    /* Capacity: any number of sizes may be ticked; none ticked means all.
       kva[]=100&kva[]=160 from the tick boxes, or kva=100 (or 100,160)
       from a link. */
    $kvaIn = isset($_GET['kva']) ? $_GET['kva'] : array();
    if (!is_array($kvaIn)) { $kvaIn = explode(',', (string)$kvaIn); }
    $fKvas = array();
    foreach ($kvaIn as $v) {
        if (is_scalar($v) && ctype_digit(trim((string)$v)) && (int)$v > 0) { $fKvas[] = (int)$v; }
    }
    $fKvas = array_values(array_unique($fKvas));
    sort($fKvas);

    $allCols = array('sn' => 'S/N', 'sub' => 'Substation Name', 'serial' => 'Serial No', 'type' => 'Type',
                     'cap' => 'Capacity', 'lt' => 'LT Feeders', 'prop' => 'Proposal No', 'det' => 'Details');
    $defCols = array('sn', 'sub', 'serial', 'type', 'cap');
    $cols = array();
    foreach ($allCols as $k => $label) {
        if (prOn('c_' . $k, in_array($k, $defCols, true))) { $cols[] = $k; }
    }
    if (!$cols) { $cols = array('sn'); }

    $grp = prTypeGroupSql('t.transformer_type');
    $where = "c.is_deleted = 0 AND " . txActiveSql('t');
    if ($txIds) {
        $where .= " AND t.transformer_id IN (" . implode(',', $txIds) . ")";
    } else {
        if ($fCsc > 0)        { $where .= " AND c.csc_id = " . $fCsc; }
        elseif ($fArea > 0)   { $where .= " AND c.area_id = " . $fArea; }
        if ($fType !== 'all') { $where .= " AND (" . $grp . ") = '" . $fType . "'"; }
        if ($fKvas)           { $where .= " AND t.capacity_kva IN (" . implode(',', $fKvas) . ")"; }
    }

    $txs = $conn->query(
        "SELECT t.*, ($grp) AS grp, c.csc_id AS cid, c.csc_name, c.csc_code, a.area_name
         FROM transformers t
         JOIN csc c   ON t.csc_id = c.csc_id
         JOIN areas a ON a.area_id = c.area_id
         WHERE $where
         ORDER BY a.area_name, c.csc_name, t.transformer_code")->fetch_all(MYSQLI_ASSOC);

    $byCsc = array();
    foreach ($txs as $t) { $byCsc[$t['cid']][] = $t; }

    $groups = prTypeGroups();
    $typeWord = ($fType === 'all' || $txIds) ? 'Transformers' : $groups[$fType] . ' transformers';
    $where2 = array();
    if ($txIds) { $where2[] = count($txIds) . ' selected'; }
    elseif ($fCsc > 0) { foreach ($cscList as $c) { if ((int)$c['csc_id'] === $fCsc) { $where2[] = $c['csc_name'] . ' (' . $c['csc_code'] . ') CSC'; } } }
    elseif ($fArea > 0) { foreach ($areaList as $a) { if ((int)$a['area_id'] === $fArea) { $where2[] = $a['area_name'] . ' Area'; } } }
    else { $where2[] = 'All CSCs'; }
    if ($fKvas && !$txIds) {
        $where2[] = implode(', ', $fKvas) . ' kVA only';
    }

    $title    = 'Transformer List';
    $subtitle = $typeWord . ' · ' . implode(' · ', $where2) . ' · ' . count($txs) . ' in all';

    /* The summary: how many of each type, and the kVA they add up to. */
    $summaryFor = function (array $list) use ($groups) {
        $n = array_fill_keys(array_keys($groups), 0);
        $kva = 0;
        foreach ($list as $t) { $n[$t['grp']]++; $kva += (int)$t['capacity_kva']; }
        $tiles = array('Total' => number_format(count($list)));
        foreach ($groups as $k => $label) {
            if ($n[$k] > 0 || in_array($k, array('dist', 'bulk', 'bulkdist'), true)) { $tiles[$label] = number_format($n[$k]); }
        }
        $tiles['Total capacity'] = number_format($kva) . ' kVA';
        return prTiles($tiles);
    };

    if (!$txs) {
        $notice = 'No transformers match these choices.';
    } else {
        if ($sum && count($byCsc) > 1) {
            $blocks[] = prH('Summary — every CSC on this list');
            $blocks[] = $summaryFor($txs);
        }
        $first = true;
        foreach ($byCsc as $cid => $list) {
            $c0 = $list[0];
            $blocks[] = "<h3 class='pr-h pr-keep" . ($perCsc && !$first ? " pr-break" : "") . "'><span>"
                      . prE($c0['csc_name'] . ' (' . $c0['csc_code'] . ') CSC') . "</span><small>"
                      . prE($c0['area_name']) . " Area &middot; " . count($list) . " transformer" . (count($list) === 1 ? '' : 's') . "</small></h3>";
            if ($sum) { $blocks[] = $summaryFor($list); }
            $h = "<table class='pt' data-split='1'><thead><tr><th class='num'>#</th>";
            foreach ($cols as $k) { $h .= "<th" . (in_array($k, array('cap', 'lt'), true) ? " class='num'" : "") . ">" . prE($allCols[$k]) . "</th>"; }
            $h .= "</tr></thead><tbody>";
            $i = 0;
            foreach ($list as $t) {
                $i++;
                $h .= "<tr><td class='num pr-muted'>" . $i . "</td>";
                foreach ($cols as $k) {
                    switch ($k) {
                        case 'sn':     $h .= "<td class='pr-code nw'>" . prE($t['transformer_code']) . "</td>"; break;
                        case 'sub':    $h .= "<td>" . prOr($t['substation_name']) . "</td>"; break;
                        case 'serial': $h .= "<td class='pr-code'>" . prOr($t['serial_no']) . "</td>"; break;
                        case 'type':   $h .= "<td>" . prOr($t['transformer_type']) . "</td>"; break;
                        case 'cap':    $h .= "<td class='num nw'>" . ($t['capacity_kva'] ? (int)$t['capacity_kva'] . ' kVA' : prOr('')) . "</td>"; break;
                        case 'lt':     $h .= "<td class='num'>" . ($t['lt_feeders'] !== null ? (int)$t['lt_feeders'] : prOr('')) . "</td>"; break;
                        case 'prop':   $h .= "<td class='pr-code'>" . prOr($t['proposal_no']) . "</td>"; break;
                        case 'det':    $h .= "<td>" . prOr($t['details']) . "</td>"; break;
                    }
                }
                $h .= "</tr>";
            }
            $blocks[] = $h . "</tbody></table>";
            $first = false;
        }
        $suggestLandscape = count($cols) > 6;
    }

    if ($txIds) {
        $st = "<input type='hidden' name='ids' value='" . prE(implode(',', $txIds)) . "'>"
            . "<p class='ps-note'>" . count($txIds) . " transformer" . (count($txIds) === 1 ? '' : 's')
            . " ticked on the Transformers page.</p>"
            . "<div class='ps-group'><span class='ps-label'>Include</span>"
            . prCheck('summary', 'Summary (how many of each type)', $sum)
            . (count($byCsc) > 1 ? prCheck('newpage', 'Start each CSC on a new page', $perCsc) : '')
            . "</div>";
    } else {
    $st = "<div class='ps-group'><label class='ps-label' for='ps-area'>Area</label>"
        . "<select id='ps-area' name='area' data-reload='1'><option value='0'>All areas</option>";
    foreach ($areaList as $a) {
        $st .= "<option value='" . (int)$a['area_id'] . "'" . ($fArea === (int)$a['area_id'] ? ' selected' : '') . ">" . prE($a['area_name']) . "</option>";
    }
    $st .= "</select></div>"
         . "<div class='ps-group'><label class='ps-label' for='ps-csc'>CSC</label>"
         . "<select id='ps-csc' name='csc' data-reload='1'>" . prCscOptions($cscList, $fCsc, 'All CSCs in the area') . "</select></div>"
         . "<div class='ps-group'><label class='ps-label' for='ps-ttype'>Transformer type</label>"
         . "<select id='ps-ttype' name='ttype' data-reload='1'><option value='all'>All types</option>";
    foreach (array('dist', 'bulk', 'bulkdist', 'none') as $k) {
        $st .= "<option value='" . $k . "'" . ($fType === $k ? ' selected' : '') . ">" . prE($groups[$k]) . ($k === 'bulk' ? ' (incl. HT, MHP, DPP)' : '') . "</option>";
    }
    /* Capacity: tick as many sizes as wanted. None ticked prints them all. */
    $st .= "</select></div>"
         . "<div class='ps-group'><span class='ps-label'>Capacity</span>"
         . "<p class='ps-hint'>" . ($fKvas ? count($fKvas) . " ticked" : "None ticked &mdash; every capacity is printed") . "</p>"
         . "<div class='ps-cols'>";
    foreach ($conn->query("SELECT kva FROM capacities ORDER BY kva") as $k) {
        $kv = (int)$k['kva'];
        $st .= "<label class='ps-check'><input type='checkbox' name='kva[]' value='" . $kv . "'"
             . (in_array($kv, $fKvas, true) ? ' checked' : '') . " data-reload='1'> <span>" . $kv . " kVA</span></label>";
    }
    $st .= "</div></div>"
         . "<div class='ps-group'><span class='ps-label'>Include</span>"
         . prCheck('summary', 'Summary (how many of each type)', $sum)
         . ($fCsc === 0 ? prCheck('newpage', 'Start each CSC on a new page', $perCsc) : '')
         . "</div>";
    }
    $st .= "<div class='ps-group'><span class='ps-label'>Columns</span><div class='ps-cols'>";
    foreach ($allCols as $k => $label) { $st .= prCheck('c_' . $k, $label, in_array($k, $cols, true)); }
    $settings = $st . "</div></div>";
}

/* ---- Analysis summary --------------------------------------------------- */
elseif ($type === 'analysis') {
    $fArea = prNum('area');
    $sec = array(
        'totals'   => prOn('s_totals'),
        'bycsc'    => prOn('s_bycsc'),
        'bycap'    => prOn('s_bycap'),
        'bytype'   => prOn('s_bytype'),
        'bystatus' => prOn('s_bystatus'),
    );
    $areaName = 'Uva Province — all areas';
    foreach ($areaList as $a) { if ((int)$a['area_id'] === $fArea) { $areaName = $a['area_name'] . ' Area'; } }
    $title    = 'Analysis Summary';
    $subtitle = $areaName;
    $areaSql  = $fArea > 0 ? " AND c.area_id = " . $fArea : "";
    $groups   = prTypeGroups();
    $grp      = prTypeGroupSql('t.transformer_type');

    /* Transformers by CSC and type, with the CSCs that have none. */
    $cscRows = array();
    foreach ($conn->query("SELECT c.csc_id, c.csc_name, c.csc_code, a.area_name
                           FROM csc c JOIN areas a ON a.area_id = c.area_id
                           WHERE c.is_deleted = 0" . $areaSql . "
                           ORDER BY a.area_name, c.csc_name") as $c) {
        $cscRows[$c['csc_id']] = $c + array('n' => array_fill_keys(array_keys($groups), 0), 'all' => 0, 'kva' => 0);
    }
    foreach ($conn->query("SELECT t.csc_id, ($grp) AS grp, COUNT(*) AS n, SUM(IFNULL(t.capacity_kva, 0)) AS kva
                           FROM transformers t JOIN csc c ON c.csc_id = t.csc_id
                           WHERE c.is_deleted = 0 AND " . txActiveSql('t') . $areaSql . "
                           GROUP BY t.csc_id, grp") as $r) {
        if (!isset($cscRows[$r['csc_id']])) { continue; }
        $cscRows[$r['csc_id']]['n'][$r['grp']] += (int)$r['n'];
        $cscRows[$r['csc_id']]['all'] += (int)$r['n'];
        $cscRows[$r['csc_id']]['kva'] += (int)$r['kva'];
    }
    // Which type columns to show: the three main ones always, the others only if used.
    $showGroups = array('dist', 'bulk', 'bulkdist');
    foreach (array('other', 'none') as $g) {
        foreach ($cscRows as $c) { if ($c['n'][$g] > 0) { $showGroups[] = $g; break; } }
    }
    $grand = array('n' => array_fill_keys(array_keys($groups), 0), 'all' => 0, 'kva' => 0);
    foreach ($cscRows as $c) {
        foreach ($groups as $g => $l) { $grand['n'][$g] += $c['n'][$g]; }
        $grand['all'] += $c['all'];
        $grand['kva'] += $c['kva'];
    }

    /* Events */
    $evWhere = "t.is_deleted = 0" . ($fArea > 0 ? " AND c.area_id = " . $fArea : "");
    $evJoin  = "FROM tasks t
                LEFT JOIN transformers tx ON tx.transformer_id = t.transformer_id
                LEFT JOIN csc c          ON c.csc_id = tx.csc_id
                LEFT JOIN statuses s     ON s.status_id = t.status_id";
    $evTotals = $conn->query("SELECT COUNT(*) AS n,
                                     SUM(" . eventOpenSql('s') . ") AS open_n,
                                     SUM(s.status_name = 'Completed') AS done_n
                              $evJoin WHERE $evWhere")->fetch_assoc();

    if ($sec['totals']) {
        $blocks[] = prH('At a glance');
        $tiles = array('Transformers' => number_format($grand['all']));
        foreach (array('dist', 'bulk', 'bulkdist') as $g) { $tiles[$groups[$g]] = number_format($grand['n'][$g]); }
        $tiles['Total capacity'] = number_format($grand['kva']) . ' kVA';
        $tiles['CSCs'] = count($cscRows);
        $tiles['Events'] = number_format((int)$evTotals['n']);
        $tiles['Open events'] = number_format((int)$evTotals['open_n']);
        $tiles['Completed'] = number_format((int)$evTotals['done_n']);
        $blocks[] = prTiles($tiles);
    }

    if ($sec['bycsc']) {
        $blocks[] = prH('Transformers by CSC and type', 'Bulk includes Bulk (HT), (MHP) and (DPP)');
        $h = "<table class='pt' data-split='1'><thead><tr><th>CSC</th><th>Area</th>";
        foreach ($showGroups as $g) { $h .= "<th class='num'>" . prE($groups[$g]) . "</th>"; }
        $h .= "<th class='num'>Total</th><th class='num'>Total kVA</th></tr></thead><tbody>";
        $area = null;
        $sub = null;
        $flushSub = function () use (&$sub, &$h, $showGroups) {
            if ($sub === null) { return; }
            $h .= "<tr class='pr-subtotal'><td colspan='2'>" . prE($sub['name']) . " Area total</td>";
            foreach ($showGroups as $g) { $h .= "<td class='num'>" . number_format($sub['n'][$g]) . "</td>"; }
            $h .= "<td class='num'>" . number_format($sub['all']) . "</td><td class='num'>" . number_format($sub['kva']) . "</td></tr>";
        };
        foreach ($cscRows as $c) {
            if ($c['area_name'] !== $area) {
                if ($fArea === 0) { $flushSub(); }
                $area = $c['area_name'];
                $sub = array('name' => $area, 'n' => array_fill_keys(array_keys($groups), 0), 'all' => 0, 'kva' => 0);
            }
            foreach ($groups as $g => $l) { $sub['n'][$g] += $c['n'][$g]; }
            $sub['all'] += $c['all'];
            $sub['kva'] += $c['kva'];
            $h .= "<tr><td>" . prE($c['csc_name']) . " <span class='pr-muted'>" . prE($c['csc_code']) . "</span></td><td>" . prE($c['area_name']) . "</td>";
            foreach ($showGroups as $g) { $h .= "<td class='num'>" . ($c['n'][$g] ? number_format($c['n'][$g]) : "<span class='pr-muted'>0</span>") . "</td>"; }
            $h .= "<td class='num'><strong>" . number_format($c['all']) . "</strong></td><td class='num'>" . number_format($c['kva']) . "</td></tr>";
        }
        if ($fArea === 0) { $flushSub(); }
        $h .= "</tbody><tfoot><tr><th colspan='2'>Total</th>";
        foreach ($showGroups as $g) { $h .= "<td class='num'><strong>" . number_format($grand['n'][$g]) . "</strong></td>"; }
        $h .= "<td class='num'><strong>" . number_format($grand['all']) . "</strong></td><td class='num'><strong>"
            . number_format($grand['kva']) . "</strong></td></tr></tfoot></table>";
        $blocks[] = $h;
    }

    if ($sec['bycap']) {
        $capRows = array();
        foreach ($conn->query("SELECT IFNULL(t.capacity_kva, 0) AS kva, ($grp) AS grp, COUNT(*) AS n
                               FROM transformers t JOIN csc c ON c.csc_id = t.csc_id
                               WHERE c.is_deleted = 0 AND " . txActiveSql('t') . $areaSql . "
                               GROUP BY kva, grp ORDER BY kva") as $r) {
            $k = (int)$r['kva'];
            if (!isset($capRows[$k])) { $capRows[$k] = array_fill_keys(array_keys($groups), 0); }
            $capRows[$k][$r['grp']] += (int)$r['n'];
        }
        $blocks[] = prH('Transformers by capacity');
        $h = "<table class='pt' data-split='1'><thead><tr><th>Capacity</th>";
        foreach ($showGroups as $g) { $h .= "<th class='num'>" . prE($groups[$g]) . "</th>"; }
        $h .= "<th class='num'>Total</th><th class='num'>Total kVA</th></tr></thead><tbody>";
        foreach ($capRows as $kva => $n) {
            $tot = array_sum($n);
            $h .= "<tr><td class='nw'>" . ($kva > 0 ? number_format($kva) . ' kVA' : "<span class='pr-muted'>Not recorded</span>") . "</td>";
            foreach ($showGroups as $g) { $h .= "<td class='num'>" . ($n[$g] ? number_format($n[$g]) : "<span class='pr-muted'>0</span>") . "</td>"; }
            $h .= "<td class='num'><strong>" . number_format($tot) . "</strong></td><td class='num'>" . number_format($tot * $kva) . "</td></tr>";
        }
        $blocks[] = $h . "</tbody></table>";
    }

    if ($sec['bytype']) {
        $blocks[] = prH('Events by work type');
        $h = "<table class='pt' data-split='1'><thead><tr><th>Work type</th><th class='num'>Events</th><th class='num'>Open</th>"
           . "<th class='num'>Completed</th><th class='num'>Cancelled</th><th class='num'>Est. cost (Rs.)</th></tr></thead><tbody>";
        $tot = array(0, 0, 0, 0, 0.0);
        foreach ($conn->query("SELECT IFNULL(ty.type_name, 'Not decided yet') AS name, COUNT(*) AS n,
                                      SUM(" . eventOpenSql('s') . ") AS o,
                                      SUM(s.status_name = 'Completed') AS d,
                                      SUM(s.status_name = 'Cancelled') AS x,
                                      SUM(IFNULL(t.est_cost, 0)) AS cost
                               $evJoin LEFT JOIN task_types ty ON ty.type_id = t.type_id
                               WHERE $evWhere GROUP BY name ORDER BY n DESC, name") as $r) {
            $h .= "<tr><td>" . prE($r['name']) . "</td><td class='num'><strong>" . number_format($r['n']) . "</strong></td>"
                . "<td class='num'>" . number_format($r['o']) . "</td><td class='num'>" . number_format($r['d']) . "</td>"
                . "<td class='num'>" . number_format($r['x']) . "</td><td class='num'>" . number_format((float)$r['cost'], 2) . "</td></tr>";
            $tot[0] += $r['n']; $tot[1] += $r['o']; $tot[2] += $r['d']; $tot[3] += $r['x']; $tot[4] += (float)$r['cost'];
        }
        $h .= "</tbody><tfoot><tr><th>Total</th><td class='num'><strong>" . number_format($tot[0]) . "</strong></td>"
            . "<td class='num'><strong>" . number_format($tot[1]) . "</strong></td><td class='num'><strong>" . number_format($tot[2]) . "</strong></td>"
            . "<td class='num'><strong>" . number_format($tot[3]) . "</strong></td><td class='num'><strong>" . number_format($tot[4], 2) . "</strong></td></tr></tfoot></table>";
        $blocks[] = $h;
    }

    if ($sec['bystatus']) {
        $statuses = $conn->query("SELECT status_id, status_name FROM statuses ORDER BY status_id")->fetch_all(MYSQLI_ASSOC);
        $blocks[] = prH('Events by CSC and status');
        $h = "<table class='pt' data-split='1'><thead><tr><th>CSC</th>";
        foreach ($statuses as $s) { $h .= "<th class='num'>" . prE($s['status_name']) . "</th>"; }
        $h .= "<th class='num'>Total</th></tr></thead><tbody>";
        $cells = array();
        foreach ($conn->query("SELECT c.csc_id, t.status_id, COUNT(*) AS n $evJoin
                               WHERE $evWhere GROUP BY c.csc_id, t.status_id") as $r) {
            $cells[(int)$r['csc_id']][(int)$r['status_id']] = (int)$r['n'];
        }
        $colTot = array();
        foreach ($cscRows as $cid => $c) {
            $rowTot = 0;
            $h .= "<tr><td>" . prE($c['csc_name']) . " <span class='pr-muted'>" . prE($c['csc_code']) . "</span></td>";
            foreach ($statuses as $s) {
                $n = $cells[(int)$cid][(int)$s['status_id']] ?? 0;
                $rowTot += $n;
                $colTot[$s['status_id']] = ($colTot[$s['status_id']] ?? 0) + $n;
                $h .= "<td class='num'>" . ($n ? number_format($n) : "<span class='pr-muted'>0</span>") . "</td>";
            }
            $h .= "<td class='num'><strong>" . number_format($rowTot) . "</strong></td></tr>";
        }
        $h .= "</tbody><tfoot><tr><th>Total</th>";
        $all = 0;
        foreach ($statuses as $s) { $all += $colTot[$s['status_id']] ?? 0; $h .= "<td class='num'><strong>" . number_format($colTot[$s['status_id']] ?? 0) . "</strong></td>"; }
        $blocks[] = $h . "<td class='num'><strong>" . number_format($all) . "</strong></td></tr></tfoot></table>";
    }
    if (!array_filter($sec)) { $notice = 'Tick at least one section to print.'; }

    $st = "<div class='ps-group'><label class='ps-label' for='ps-area'>Area</label>"
        . "<select id='ps-area' name='area' data-reload='1'><option value='0'>All areas (Uva Province)</option>";
    foreach ($areaList as $a) {
        $st .= "<option value='" . (int)$a['area_id'] . "'" . ($fArea === (int)$a['area_id'] ? ' selected' : '') . ">" . prE($a['area_name']) . "</option>";
    }
    $settings = $st . "</select></div>"
         . "<div class='ps-group'><span class='ps-label'>Sections</span>"
         . prCheck('s_totals', ' (totals)', $sec['totals'])
         . prCheck('s_bycsc', 'Transformers by CSC and type', $sec['bycsc'])
         . prCheck('s_bycap', 'Transformers by capacity', $sec['bycap'])
         . prCheck('s_bytype', 'Events by work type', $sec['bytype'])
         . prCheck('s_bystatus', 'Events by CSC and status', $sec['bystatus'])
         . "</div>";
}

else {
    $type = '';
}

if ($orient === '') { $orient = $suggestLandscape ? 'landscape' : 'portrait'; }

/* Where Back goes: the page that opened this one, if it is on this site. */
$backLink = 'index.php';
if (!empty($_SERVER['HTTP_REFERER'])
    && parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST) === $_SERVER['HTTP_HOST']
    && basename((string)parse_url($_SERVER['HTTP_REFERER'], PHP_URL_PATH)) !== 'print.php') {
    $backLink = $_SERVER['HTTP_REFERER'];
}
if (isset($_GET['back']) && is_scalar($_GET['back']) && preg_match('/^[a-z_]+\.php(\?[\w=&%.\-]*)?$/i', (string)$_GET['back'])) {
    $backLink = (string)$_GET['back'];
}

$reportNames = array('event' => 'One event', 'events' => 'Events', 'transformer' => 'Transformer',
                     'csc' => 'CSC transformer list', 'analysis' => 'Analysis summary');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo prE($title !== '' ? $title . ($subtitle !== '' ? ' — ' . $subtitle : '') : 'Print / PDF'); ?> &mdash; TDMS</title>
<script>
(function () {
    try {
        if (localStorage.getItem('ceb-theme') === 'dark') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    } catch (e) {}
})();
</script>
<link rel="stylesheet" href="print.css?v=2">
<link rel="icon" type="image/png" href="images/ceb-logo1.png">
<style id="pr-page-size">@page { size: A4 portrait; margin: 0; }</style>
</head>
<body class="pr-body">

<header class="pr-bar">
    <a class="pr-back" href="<?php echo prE($backLink); ?>">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5"/><path d="m12 19-7-7 7-7"/></svg>
        <span>Back</span>
    </a>
    <div class="pr-bar-title">
        <strong><?php echo prE($title !== '' ? $title : 'Print / PDF'); ?></strong>
        <span><?php echo prE($subtitle !== '' ? $subtitle : 'Choose what to print'); ?></span>
    </div>
<?php if ($type !== '' && $notice === '') { ?>
    <span class="pr-count" id="pr-count" aria-live="polite">Laying out pages…</span>
    <button type="button" class="pr-print" id="pr-print">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6z"/></svg>
        <span>Print / Save PDF</span>
    </button>
<?php } ?>
</header>

<?php if ($type === '') { /* ====================== the menu ====================== */ ?>
<main class="pr-menu">
    <p class="pr-menu-lead">Choose what to print. Every report opens in a preview where you can set the paper,
        see how many pages it takes, and then print it or save it as a PDF.</p>

    <div class="pr-cards">
        <section class="pr-card">
            <h2>Analysis summary</h2>
            <p>Transformers by CSC and type (how many Distribution, Bulk and Bulk &amp; Distribution in each CSC),
               by capacity, and events by work type and status.</p>
            <form method="get" action="print.php">
                <input type="hidden" name="type" value="analysis">
                <label for="m-area">Area</label>
                <select id="m-area" name="area"><option value="0">All areas (Uva Province)</option>
                    <?php foreach ($areaList as $a) { echo "<option value='" . (int)$a['area_id'] . "'>" . prE($a['area_name']) . "</option>"; } ?>
                </select>
                <button type="submit">Open preview</button>
            </form>
        </section>

        <section class="pr-card">
            <h2>CSC transformer list</h2>
            <p>Every transformer in a CSC, with a count of each type and the total kVA. Choose one CSC or all of them.</p>
            <form method="get" action="print.php">
                <input type="hidden" name="type" value="csc">
                <label for="m-csc">CSC</label>
                <select id="m-csc" name="csc"><?php echo prCscOptions($cscList, 0, 'All CSCs'); ?></select>
                <label for="m-ttype">Type</label>
                <select id="m-ttype" name="ttype">
                    <option value="all">All types</option><option value="dist">Distribution</option>
                    <option value="bulk">Bulk</option><option value="bulkdist">Bulk &amp; Distribution</option>
                </select>
                <button type="submit">Open preview</button>
            </form>
        </section>

        <section class="pr-card">
            <h2>Event list</h2>
            <p>Events chosen by CSC, status, work type and date, as a table or in full. To print particular events,
               tick them on the <a href="tasks.php">Event Register</a>.</p>
            <form method="get" action="print.php">
                <input type="hidden" name="type" value="events">
                <label for="m-ecsc">CSC</label>
                <select id="m-ecsc" name="csc"><?php echo prCscOptions($cscList, 0, 'All CSCs'); ?></select>
                <label for="m-status">Status</label>
                <select id="m-status" name="status"><option value="">All statuses</option><option value="open">Open only</option>
                    <?php foreach ($conn->query("SELECT status_id, status_name FROM statuses ORDER BY status_id") as $s) {
                        echo "<option value='" . (int)$s['status_id'] . "'>" . prE($s['status_name']) . "</option>"; } ?>
                </select>
                <button type="submit">Open preview</button>
            </form>
        </section>

        <section class="pr-card">
            <h2>Transformer details</h2>
            <p>One transformer's details and every event on it. Type its S/N, or press Print / PDF on its page.</p>
            <form method="get" action="print.php">
                <input type="hidden" name="type" value="transformer">
                <label for="m-code">S/N</label>
                <input type="text" id="m-code" name="code" placeholder="e.g. UBB 001" required>
                <button type="submit">Open preview</button>
            </form>
        </section>
    </div>
</main>

<?php } else { /* ====================== the preview ====================== */ ?>
<div class="pr-layout">

    <form class="pr-settings" id="pr-form" method="get" action="print.php">
        <input type="hidden" name="type" value="<?php echo prE($type); ?>">
        <input type="hidden" name="set" value="1">
        <?php if (isset($_GET['back'])) { ?><input type="hidden" name="back" value="<?php echo prE($backLink); ?>"><?php } ?>

        <h2 class="ps-title">Page setup</h2>
        <div class="ps-group ps-two">
            <div>
                <label class="ps-label" for="ps-paper">Paper</label>
                <select id="ps-paper" name="paper">
                    <?php foreach ($papers as $k => $p) {
                        echo "<option value='" . $k . "'" . ($paper === $k ? ' selected' : '') . " title='"
                           . rtrim(rtrim(number_format($p[1], 1), '0'), '.') . " × " . rtrim(rtrim(number_format($p[2], 1), '0'), '.') . " mm'>" . $p[0] . "</option>";
                    } ?>
                </select>
            </div>
            <div>
                <label class="ps-label" for="ps-orient">Orientation</label>
                <select id="ps-orient" name="orient">
                    <option value="portrait"<?php echo $orient === 'portrait' ? ' selected' : ''; ?>>Portrait</option>
                    <option value="landscape"<?php echo $orient === 'landscape' ? ' selected' : ''; ?>>Landscape</option>
                </select>
            </div>
        </div>
        <div class="ps-group ps-two">
            <div>
                <label class="ps-label" for="ps-margin">Margins</label>
                <select id="ps-margin" name="margin">
                    <?php foreach ($margins as $k => $m) {
                        echo "<option value='" . $k . "'" . ($margin === $k ? ' selected' : '') . " title='" . $m[1] . " mm'>" . $m[0] . "</option>";
                    } ?>
                </select>
            </div>
            <div>
                <label class="ps-label" for="ps-font">Text size</label>
                <select id="ps-font" name="font">
                    <?php foreach ($fonts as $k => $f) {
                        echo "<option value='" . $k . "'" . ($font === $k ? ' selected' : '') . ">" . $f[0] . "</option>";
                    } ?>
                </select>
            </div>
        </div>
        <div class="ps-group">
            <label class="ps-check"><input type="checkbox" name="hdr" value="1" id="ps-hdr"<?php echo $hdrAll ? ' checked' : ''; ?>>
                <span>Logo header on every page</span></label>
            <label class="ps-check"><input type="checkbox" name="pnum" value="1" id="ps-pnum"<?php echo $pnum ? ' checked' : ''; ?>>
                <span>Page numbers</span></label>
        </div>

        <?php if ($settings !== '') { ?>
        <h2 class="ps-title"><?php echo prE($reportNames[$type]); ?></h2>
        <?php echo $settings; ?>
        <?php } ?>

        <h2 class="ps-title">Preview</h2>
        <div class="ps-group">
            <label class="ps-label" for="ps-zoom">Zoom</label>
            <select id="ps-zoom" name="zoom">
                <option value="fit"<?php echo $zoom === 'fit' ? ' selected' : ''; ?>>Fit to width</option>
                <option value="50"<?php echo $zoom === '50' ? ' selected' : ''; ?>>50%</option>
                <option value="75"<?php echo $zoom === '75' ? ' selected' : ''; ?>>75%</option>
                <option value="100"<?php echo $zoom === '100' ? ' selected' : ''; ?>>100%</option>
            </select>
        </div>

        <noscript><button type="submit" class="ps-apply">Apply</button></noscript>

        <p class="ps-tip">To make a PDF, press <strong>Print / Save PDF</strong> and choose
            <strong>Save as PDF</strong> as the printer. Leave the margins on <em>Default</em> and scale at 100%.</p>
    </form>

    <main class="pr-preview" id="pr-preview">
<?php if ($notice !== '') { ?>
        <div class="pr-notice"><?php echo prE($notice); ?></div>
<?php } else { ?>
        <div class="pr-pages" id="pr-pages"></div>
<?php } ?>
    </main>
</div>

<?php if ($notice === '') { ?>
<?php /* The report, block by block. The script copies these onto sheets. */ ?>
<div id="pr-source" hidden>
    <?php /* The report's name across the top of page one. An event or a
             transformer opens with its own title line instead. */
    if (!in_array($type, array('event', 'transformer'), true)) { ?>
    <div class="pr-doc-title">
        <h1><?php echo prE($title); ?></h1>
        <p><?php echo prE($subtitle); ?></p>
    </div>
    <?php } ?>
    <?php echo implode("\n", $blocks); ?>
</div>

<template id="pr-sheet-tpl">
    <section class="sheet">
        <header class="sheet-head">
            <img src="images/ceb-logo1.png" alt="EDL">
            <div class="sheet-brand">
                <strong>TDMS</strong>
                <span>Transformer Data Management System</span>
                <small>CEB &middot; Uva Province</small>
            </div>
            <div class="sheet-title">
                <strong><?php echo prE($title); ?></strong>
                <span><?php echo prE($subtitle); ?></span>
            </div>
        </header>
        <div class="sheet-body"></div>
        <footer class="sheet-foot">
            <span>Printed <?php echo date('d M Y, h:i A'); ?><?php echo $printedBy !== '' ? ' by ' . prE($printedBy) : ''; ?></span>
            <span class="sheet-num"></span>
        </footer>
    </section>
</template>

<script>
(function () {
    var PAPERS  = <?php echo json_encode(array_map(function ($p) { return array($p[1], $p[2]); }, $papers)); ?>;
    var MARGINS = <?php echo json_encode(array_map(function ($m) { return $m[1]; }, $margins)); ?>;
    var FONTS   = <?php echo json_encode(array_map(function ($f) { return $f[1]; }, $fonts)); ?>;

    var form    = document.getElementById('pr-form');
    var pages   = document.getElementById('pr-pages');
    var source  = document.getElementById('pr-source');
    var tpl     = document.getElementById('pr-sheet-tpl');
    var count   = document.getElementById('pr-count');
    var preview = document.getElementById('pr-preview');
    var pageCss = document.getElementById('pr-page-size');

    function val(name) { var el = form.elements[name]; return el ? el.value : ''; }
    function on(id)    { var el = document.getElementById(id); return el ? el.checked : true; }

    /* ---- one empty sheet ---- */
    function newSheet(index) {
        var s = tpl.content.firstElementChild.cloneNode(true);
        if (index > 0 && !on('ps-hdr')) { s.classList.add('sheet-nohead'); }
        pages.appendChild(s);
        return s.querySelector('.sheet-body');
    }

    function overflows(body) { return body.scrollHeight > body.clientHeight + 1; }

    /* A heading left at the foot of a page goes over with what follows it. */
    function carryHeadings(from, to) {
        var moved = [];
        while (from.lastElementChild && from.lastElementChild.classList.contains('pr-keep')) {
            moved.unshift(from.lastElementChild);
            from.removeChild(from.lastElementChild);
        }
        for (var i = moved.length - 1; i >= 0; i--) { to.insertBefore(moved[i], to.firstChild); }
    }

    /* A table with its header and footer but no body rows yet. */
    function shell(table, cont) {
        var t = table.cloneNode(false);
        if (cont) { t.classList.add('pt-cont'); }
        if (table.tHead) { t.appendChild(table.tHead.cloneNode(true)); }
        t.appendChild(document.createElement('tbody'));
        return t;
    }

    /* Too tall for any page on its own: shrink it to fit, never cut it off. */
    function squeeze(el, body) {
        var room = body.clientHeight, h = el.getBoundingClientRect().height;
        if (h > room && h > 0) { el.style.zoom = Math.max(0.4, room / h * 0.98); }
    }

    function layout() {
        var paper = PAPERS[val('paper')] || PAPERS.A4;
        var land  = val('orient') === 'landscape';
        var w = land ? paper[1] : paper[0], h = land ? paper[0] : paper[1];

        pages.style.zoom = 1;
        pages.style.setProperty('--pw', w + 'mm');
        pages.style.setProperty('--ph', h + 'mm');
        pages.style.setProperty('--pm', (MARGINS[val('margin')] || 14) + 'mm');
        pages.style.setProperty('--pf', (FONTS[val('font')] || 10) + 'pt');
        pages.classList.toggle('no-pnum', !on('ps-pnum'));
        pageCss.textContent = '@page { size: ' + w + 'mm ' + h + 'mm; margin: 0; }';
        pages.innerHTML = '';

        var n = 0;
        var body = newSheet(n++);
        var blocks = source.children;

        for (var i = 0; i < blocks.length; i++) {
            var src = blocks[i];

            if (src.classList.contains('pr-break') && body.children.length) {
                body = newSheet(n++);
            }

            if (src.tagName === 'TABLE' && src.getAttribute('data-split')) {
                var rows = src.tBodies[0] ? Array.prototype.slice.call(src.tBodies[0].rows) : [];
                var cur = shell(src, false);
                body.appendChild(cur);
                if (overflows(body) && body.children.length > 1) {
                    body.removeChild(cur);
                    var nb = newSheet(n++);
                    carryHeadings(body, nb);
                    body = nb;
                    body.appendChild(cur);
                }
                for (var r = 0; r < rows.length; r++) {
                    var row = rows[r].cloneNode(true);
                    cur.tBodies[0].appendChild(row);
                    if (overflows(body)) {
                        cur.tBodies[0].removeChild(row);
                        var empty = cur.tBodies[0].rows.length === 0;
                        var next = newSheet(n++);
                        if (empty) {
                            body.removeChild(cur);
                            carryHeadings(body, next);
                            next.appendChild(cur);
                        } else {
                            cur = shell(src, true);
                            next.appendChild(cur);
                        }
                        body = next;
                        cur.tBodies[0].appendChild(row);
                    }
                }
                if (src.tFoot) {
                    var foot = src.tFoot.cloneNode(true);
                    cur.appendChild(foot);
                    if (overflows(body)) {
                        // The total never goes over alone: the last row goes with it.
                        cur.removeChild(foot);
                        var lastRow = cur.tBodies[0].rows.length > 1 ? cur.tBodies[0].lastElementChild : null;
                        if (lastRow) { cur.tBodies[0].removeChild(lastRow); }
                        body = newSheet(n++);
                        cur = shell(src, true);
                        if (lastRow) { cur.tBodies[0].appendChild(lastRow); }
                        cur.appendChild(foot);
                        body.appendChild(cur);
                    }
                }
                continue;
            }

            var el = src.cloneNode(true);
            body.appendChild(el);
            if (overflows(body)) {
                if (body.children.length > 1) {
                    body.removeChild(el);
                    var nb2 = newSheet(n++);
                    if (!el.classList.contains('pr-keep')) { carryHeadings(body, nb2); }
                    body = nb2;
                    body.appendChild(el);
                }
                if (overflows(body)) { squeeze(el, body); }
            }
        }

        // A last sheet left empty by a trailing heading or break.
        if (!body.children.length && n > 1) { body.parentNode.parentNode.removeChild(body.parentNode); n--; }

        var sheets = pages.querySelectorAll('.sheet');
        for (var s = 0; s < sheets.length; s++) {
            sheets[s].querySelector('.sheet-num').textContent = 'Page ' + (s + 1) + ' of ' + sheets.length;
        }
        var paperName = val('paper') + ' ' + (land ? 'landscape' : 'portrait');
        count.textContent = sheets.length + (sheets.length === 1 ? ' page' : ' pages') + ' · ' + paperName;
        document.title = document.title.replace(/^\(\d+ pages?\) /, '');
        applyZoom();
    }

    function applyZoom() {
        var z = val('zoom');
        var first = pages.querySelector('.sheet');
        if (!first) { return; }
        var factor;
        if (z === 'fit') {
            pages.style.zoom = 1;
            var room = preview.clientWidth - 48;
            factor = Math.min(1, room / first.offsetWidth);
        } else {
            factor = parseInt(z, 10) / 100;
        }
        pages.style.zoom = factor;
    }

    /* Keep the address in step, so a reload or a shared link keeps the setup. */
    function remember() {
        var url = new URL(window.location.href);
        ['paper', 'orient', 'margin', 'font', 'zoom'].forEach(function (k) { url.searchParams.set(k, val(k)); });
        url.searchParams.set('set', '1');
        ['hdr', 'pnum'].forEach(function (k) {
            if (on('ps-' + k)) { url.searchParams.set(k, '1'); } else { url.searchParams.delete(k); }
        });
        history.replaceState(null, '', url);
    }

    form.addEventListener('change', function (e) {
        if (e.target.getAttribute('data-reload')) {
            form.submit();          // a different set of records: ask the server again
            return;
        }
        if (e.target.name === 'zoom') { applyZoom(); remember(); return; }
        layout();
        remember();
    });
    form.addEventListener('submit', function () { /* plain GET, settings travel with it */ });

    document.getElementById('pr-print').addEventListener('click', function () { window.print(); });

    var resizeTimer;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () { if (val('zoom') === 'fit') { applyZoom(); } }, 120);
    });

    /* Lay out once the logo and fonts have loaded, so the measurements hold. */
    function start() { layout(); }
    if (document.readyState === 'complete') { start(); } else { window.addEventListener('load', start); }
})();
</script>
<?php } ?>
<?php } ?>
</body>
</html>
