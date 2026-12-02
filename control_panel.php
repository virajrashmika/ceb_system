<?php
/* ---------------------------------------------------------------------------
   control_panel.php — switch the system's rules on and off.

   Administrator, CE and EE only. What each setting does, and its default,
   is in settings.php; this page only shows and saves them. Every change is
   logged with who made it.
   --------------------------------------------------------------------------- */
include 'auth.php';
include 'require_admin.php';
include 'db.php';

if (!isset($_SESSION['control_panel_csrf'])) {
    $_SESSION['control_panel_csrf'] = bin2hex(random_bytes(32));
}

$ready = controlPanelReady($conn);
$units = array('minutes' => 1, 'hours' => 60, 'days' => 1440);

$flash = null;
if (isset($_SESSION['control_panel_message'])) {
    $flash = $_SESSION['control_panel_message'];
    unset($_SESSION['control_panel_message']);
}

/* Who could be offered events: everybody who may work on them, plus anybody
   already chosen. Those chosen come first, in their present order. */
$chosenIds = eventAssigneeIds();
$people = array();
$res = $conn->query("SELECT user_id, full_name, role FROM users WHERE is_deleted = 0 ORDER BY full_name");
while ($u = $res->fetch_assoc()) {
    $uid  = (int)$u['user_id'];
    $rank = roleRank($u['role']);
    $all  = userRoles();
    $code = strtolower(trim($u['role']));
    $works = ($rank === 'admin' || ($rank === 'staff' && !isset($all[$code]['can'])));
    if ($works || in_array($uid, $chosenIds, true)) { $people[$uid] = $u; }
}
$ordered = array();
foreach ($chosenIds as $uid) { if (isset($people[$uid])) { $ordered[$uid] = $people[$uid]; } }
$ordered += $people;

// ---- Save ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $text = function ($name) {
        return isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    };
    $error = '';

    if (!hash_equals($_SESSION['control_panel_csrf'], $text('csrf_token'))) {
        $error = 'This page had expired, so nothing was changed. Please try again.';
    } elseif (!$ready) {
        $error = 'The Control Panel is not set up on this database yet.';
    }

    $new = array();

    foreach (settingDefs() as $key => $d) {
        if ($d['type'] === 'bool') { $new[$key] = isset($_POST[$key]) ? '1' : '0'; }
    }

    // The editing time: a whole number and its unit.
    $amount  = $text('edit_limit_amount');
    $unit    = $text('edit_limit_unit');
    $minutes = (ctype_digit($amount) && strlen($amount) <= 6 && isset($units[$unit]))
             ? (int)$amount * $units[$unit] : 0;
    if ($error === '' && ($minutes < 1 || $minutes > 525600)) {
        $error = 'The editing time must be a whole number, from 1 minute to 365 days. Nothing was changed.';
    }
    $new['edit_limit_minutes'] = $minutes;

    $new['idle_minutes'] = $text('idle_minutes');

    $posted = (isset($_POST['assignees']) && is_array($_POST['assignees']))
            ? array_map('intval', array_filter($_POST['assignees'], 'is_scalar')) : array();
    $picked = array();
    foreach (array_keys($ordered) as $uid) {
        if (in_array($uid, $posted, true)) { $picked[] = $uid; }
    }
    if ($error === '' && !$picked) {
        $error = 'Choose at least one person events can be assigned to. Nothing was changed.';
    }
    $new['event_assignees'] = implode(',', $picked);

    $new['notice_text'] = str_replace("\r\n", "\n", $text('notice_text'));
    if ($error === '' && $new['notice_on'] === '1' && $new['notice_text'] === '') {
        $error = 'Type the notice before switching it on. Nothing was changed.';
    }

    if ($error === '') {
        $n = saveSettings($conn, $new, (int)$_SESSION['user_id']);
        $_SESSION['control_panel_message'] = array(true, $n === 0
            ? 'Nothing was different, so nothing was changed.'
            : $n . ($n === 1 ? ' setting' : ' settings') . ' saved. The change is already in effect.');
    } else {
        $_SESSION['control_panel_message'] = array(false, $error);
    }
    header('Location: control_panel.php');
    exit;
}

// ---- What to show -------------------------------------------------------
$limit = setting('edit_limit_minutes');
$limitUnit = 'minutes';
foreach (array('days', 'hours') as $u) {
    if ($limit % $units[$u] === 0) { $limitUnit = $u; break; }
}
// 24 hours reads better than 1 day.
if ($limit === 1440) { $limitUnit = 'hours'; }
$limitAmount = intdiv($limit, $units[$limitUnit]);

$oldEvents = $ready
    ? (int)$conn->query("SELECT COUNT(*) AS n FROM tasks
                         WHERE is_deleted = 0 AND entered_at IS NULL")->fetch_assoc()['n'] : 0;

$log = $ready
    ? $conn->query("SELECT l.*, u.full_name FROM settings_log l
                    LEFT JOIN users u ON l.changed_by = u.user_id
                    ORDER BY l.log_id DESC LIMIT 15")->fetch_all(MYSQLI_ASSOC) : array();

/** A stored value as a person would say it, for the list of changes. */
$say = function ($key, $v) {
    $defs = settingDefs();
    if (!isset($defs[$key])) { return (string)$v; }
    switch ($defs[$key]['type']) {
        case 'bool':   return $v === '1' ? 'On' : 'Off';
        case 'int':
        case 'choice': return durationText($v);
        case 'ids':    $n = count(explode(',', (string)$v));
                       return $n . ($n === 1 ? ' person' : ' people');
        default:       return trim((string)$v) === '' ? 'blank' : $v;
    }
};

/** One on/off switch. */
$switch = function ($key, $confirmOn = '') {
    $defs = settingDefs();
    echo '<label class="switch"><input type="checkbox" role="switch" name="' . $key . '" value="1"'
       . (setting($key) ? ' checked' : '')
       . ' aria-label="' . htmlspecialchars($defs[$key]['label'], ENT_QUOTES) . '"'
       . ($confirmOn !== '' ? ' data-confirm-on="' . htmlspecialchars($confirmOn, ENT_QUOTES) . '"' : '')
       . '><span class="switch-state" aria-hidden="true"></span></label>';
};

$showBack     = true;
$backFallback = 'admin.php';
$pageTitle    = 'Control Panel';
$pageDesc     = 'Switch the system\'s rules on or off. The event rules and read-only mode never limit Administrator, CE or EE.';
$activeNav    = 'admin';
include 'header.php';
?>

<?php if ($flash) { ?>
    <div class="message <?php echo $flash[0] ? 'message-success' : 'message-error'; ?>">
        <?php echo htmlspecialchars($flash[1]); ?>
    </div>
<?php } ?>

<?php if (!$ready) { ?>
    <div class="message message-error">
        <strong>Not set up on this database yet.</strong>
        Run sql/2026-11-30_control_panel.sql, then reload this page. Until then every setting keeps its default.
    </div>
<?php } ?>

<form method="post" action="control_panel.php" id="control-panel">
<input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['control_panel_csrf']); ?>">

<div class="panel">
    <div class="panel-head">
        <h2>Events</h2>
        <span class="panel-note">for ES, DEU, DEA and DEO</span>
    </div>

    <div class="setting-row">
        <div class="setting-text">
            <strong>Limit editing time</strong>
            <span class="field-hint">After an event is added it can be edited only for this long. Then only
                Administrator, CE or EE can edit it, or open it again for a while from the event's page.
                <?php if ($oldEvents > 0) { ?>The <?php echo number_format($oldEvents); ?> events added before
                this feature have no recorded time, so they close as soon as this is on.<?php } ?></span>
        </div>
        <div class="setting-control">
            <input type="number" name="edit_limit_amount" min="1" max="525600" step="1" required
                   aria-label="Editing time" value="<?php echo $limitAmount; ?>">
            <select name="edit_limit_unit" aria-label="Unit of the editing time">
                <?php foreach ($units as $u => $size) { ?>
                <option value="<?php echo $u; ?>"<?php echo $u === $limitUnit ? ' selected' : ''; ?>><?php echo $u; ?></option>
                <?php } ?>
            </select>
            <?php $switch('edit_limit_on'); ?>
        </div>
    </div>

    <div class="setting-row">
        <div class="setting-text">
            <strong>Lock completed events</strong>
            <span class="field-hint">An event marked Completed can no longer be edited.</span>
        </div>
        <div class="setting-control"><?php $switch('lock_completed'); ?></div>
    </div>

    <div class="setting-row">
        <div class="setting-text">
            <strong>Deletion needs approval</strong>
            <span class="field-hint">On: a deletion waits on the Delete Requests page. Off: they delete at once,
                except events closed for editing. Deleting permanently stays with Administrator, CE and EE.</span>
        </div>
        <div class="setting-control"><?php $switch('delete_approval'); ?></div>
    </div>

    <div class="setting-row">
        <div class="setting-text setting-wide">
            <strong>People events can be assigned to</strong>
            <span class="field-hint">The list in "Assigned To". Events already assigned do not change.</span>
        </div>
        <div class="setting-wide setting-people">
            <?php foreach ($ordered as $uid => $u) { ?>
            <label><input type="checkbox" name="assignees[]" value="<?php echo $uid; ?>"<?php
                echo in_array($uid, $chosenIds, true) ? ' checked' : ''; ?>>
                <span><?php echo htmlspecialchars($u['full_name']); ?>
                <span class="field-hint" style="display:inline"><?php echo htmlspecialchars(roleLabel($u['role'])); ?></span></span></label>
            <?php } ?>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <h2>Sign-in and Accounts</h2>
        <span class="panel-note">for everybody</span>
    </div>

    <div class="setting-row">
        <div class="setting-text">
            <strong>Automatic logout</strong>
            <span class="field-hint">How long somebody may be away before they must log in again.</span>
        </div>
        <div class="setting-control">
            <select name="idle_minutes" aria-label="Automatic logout time">
                <?php $defs = settingDefs(); foreach ($defs['idle_minutes']['choices'] as $m) { ?>
                <option value="<?php echo $m; ?>"<?php echo $m === setting('idle_minutes') ? ' selected' : ''; ?>><?php
                    echo durationText($m); ?></option>
                <?php } ?>
            </select>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <h2>System</h2>
        <span class="panel-note">for everybody</span>
    </div>

    <div class="setting-row">
        <div class="setting-text">
            <strong>Read-only mode</strong>
            <span class="field-hint">Everybody can look up records, but only Administrator, CE and EE can change them.
                Use it while copying the database to the other PC.</span>
        </div>
        <div class="setting-control"><?php $switch('read_only',
            'Turn on read-only mode? ES, DEU, DEA, DEO and Draughtsman cannot add or edit anything until you turn it off.'); ?></div>
    </div>

    <div class="setting-row">
        <div class="setting-text">
            <strong>Show a notice</strong>
            <span class="field-hint">A message at the top of the pages and the login page, at most 300 characters.</span>
        </div>
        <div class="setting-control"><?php $switch('notice_on'); ?></div>
        <div class="setting-wide">
            <textarea name="notice_text" rows="2" maxlength="300" aria-label="Notice text"
                      placeholder="For example: The system will be closed today from 5.00 PM."><?php
                echo htmlspecialchars(setting('notice_text')); ?></textarea>
        </div>
    </div>
</div>

<p>
    <button type="submit" class="btn"<?php echo $ready ? '' : ' disabled'; ?>>Save settings</button>
    <a href="admin.php" class="action-link cancel-link">Cancel</a>
</p>
</form>

<?php if ($log) { ?>
<div class="panel">
    <div class="panel-head">
        <h2>Recent Changes</h2>
        <span class="panel-note">latest 15</span>
    </div>
    <div class="table-wrap">
        <table class="data plain-table">
            <thead><tr><th>When</th><th>Who</th><th>Setting</th><th>From</th><th>To</th></tr></thead>
            <tbody>
            <?php foreach ($log as $l) {
                $d = settingDefs(); ?>
                <tr>
                    <td data-label="When"><?php echo date('d M Y, h:i A', strtotime($l['changed_at'])); ?></td>
                    <td data-label="Who"><?php echo htmlspecialchars((string)$l['full_name']); ?></td>
                    <td data-label="Setting"><?php echo htmlspecialchars(isset($d[$l['setting_key']])
                        ? $d[$l['setting_key']]['label'] : $l['setting_key']); ?></td>
                    <td data-label="From"><?php echo htmlspecialchars($say($l['setting_key'], $l['old_value'])); ?></td>
                    <td data-label="To"><?php echo htmlspecialchars($say($l['setting_key'], $l['new_value'])); ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php } ?>

<script>
(function () {
    // Some switches ask first. Saying no puts the switch back.
    var asks = document.querySelectorAll('#control-panel [data-confirm-on]');
    for (var i = 0; i < asks.length; i++) {
        asks[i].addEventListener('change', function () {
            if (this.checked && !confirm(this.getAttribute('data-confirm-on'))) { this.checked = false; }
        });
    }
})();
</script>

<?php include 'footer.php'; ?>
