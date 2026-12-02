<?php
/* ---------------------------------------------------------------------------
   settings.php — the settings on the Control Panel, and the rules that use
   them. functions.php includes this file, so every page has it.

   Adding a setting is one entry in settingDefs() and one row on
   control_panel.php. A setting nobody has changed keeps its default, and so
   does every setting while the settings table does not exist
   (sql/2026-11-30_control_panel.sql).
   --------------------------------------------------------------------------- */

/** Every setting: its kind, its default and what to call it in the log. */
function settingDefs() {
    return array(
        'edit_limit_on'      => array('type' => 'bool', 'default' => 0,
            'label' => 'Limit event editing time'),
        'edit_limit_minutes' => array('type' => 'int',  'default' => 1440,
            'min' => 1, 'max' => 525600, 'label' => 'Event editing time'),
        'lock_completed'     => array('type' => 'bool', 'default' => 0,
            'label' => 'Lock completed events'),
        'delete_approval'    => array('type' => 'bool', 'default' => 1,
            'label' => 'Event deletion needs approval'),

        /* Who an event may be assigned to, by user_id, in the order they are
           offered. Held by id, not name, because the names on the accounts
           are spelt differently from the office's list. The default is the
           six ES the office gave. */
        'event_assignees'    => array('type' => 'ids',  'default' => '7,8,9,10,11,12',
            'label' => 'People events can be assigned to'),

        'idle_minutes'       => array('type' => 'choice', 'default' => 300,
            'choices' => array(30, 60, 120, 180, 300, 480, 720),
            'label' => 'Automatic logout time'),

        'read_only'          => array('type' => 'bool', 'default' => 0,
            'label' => 'Read-only mode'),
        'notice_on'          => array('type' => 'bool', 'default' => 0,
            'label' => 'Show a notice'),
        'notice_text'        => array('type' => 'text', 'default' => '', 'max' => 300,
            'label' => 'Notice text'),
    );
}


/**
 * Bring a value to the form it is stored in. Anything out of range comes
 * back as the default, so a bad row in the table cannot break a page.
 */
function cleanSetting($key, $value) {

    $defs = settingDefs();
    $d = $defs[$key];

    switch ($d['type']) {
        case 'bool':
            return ((string)$value === '1') ? '1' : '0';

        case 'int':
            $n = (int)$value;
            return (string)(($n >= $d['min'] && $n <= $d['max']) ? $n : $d['default']);

        case 'choice':
            $n = (int)$value;
            return (string)(in_array($n, $d['choices'], true) ? $n : $d['default']);

        case 'ids':
            $ids = array();
            foreach (explode(',', (string)$value) as $i) {
                $i = (int)$i;
                if ($i > 0) { $ids[$i] = $i; }
            }
            return $ids ? implode(',', $ids) : (string)$d['default'];

        default:
            return mb_substr(trim((string)$value), 0, $d['max'], 'UTF-8');
    }
}


/** Are the Control Panel's tables and columns there yet? Asked once a page. */
function controlPanelReady(mysqli $conn) {

    static $ready = null;
    if ($ready === null) {
        $row = $conn->query(
            "SELECT (SELECT COUNT(*) FROM information_schema.tables
                      WHERE table_schema = DATABASE()
                        AND table_name IN ('settings', 'settings_log')) AS t,
                    (SELECT COUNT(*) FROM information_schema.columns
                      WHERE table_schema = DATABASE() AND table_name = 'tasks'
                        AND column_name IN ('entered_at', 'edit_unlocked_until')) AS c"
        )->fetch_assoc();
        $ready = ((int)$row['t'] === 2 && (int)$row['c'] === 2);
    }
    return $ready;
}


/**
 * Every setting as it stands, in its stored form. Read once a page.
 * Pages reach the database through $conn, which auth.php opens before any
 * setting is asked for; without one, the defaults answer.
 */
function settingsStored() {

    global $conn;
    static $all = null;
    if ($all !== null) { return $all; }

    $values = array();
    foreach (settingDefs() as $key => $d) { $values[$key] = (string)$d['default']; }

    if (!isset($conn) || !($conn instanceof mysqli)) { return $values; }

    if (controlPanelReady($conn)) {
        $res = $conn->query("SELECT setting_key, setting_value FROM settings");
        while ($r = $res->fetch_assoc()) {
            if (isset($values[$r['setting_key']])) {
                $values[$r['setting_key']] = cleanSetting($r['setting_key'], $r['setting_value']);
            }
        }
    }
    return $all = $values;
}


/** One setting, ready to use: true/false, a number, a list of ids or text. */
function setting($key) {

    $defs   = settingDefs();
    $stored = settingsStored();
    $v      = $stored[$key];

    switch ($defs[$key]['type']) {
        case 'bool': return $v === '1';
        case 'ids':  return array_map('intval', explode(',', $v));
        case 'text': return $v;
        default:     return (int)$v;
    }
}


/**
 * Save the settings that really changed, each with a line in the log.
 * $new is key => value for every setting on the form. Returns how many.
 */
function saveSettings(mysqli $conn, array $new, int $userId) {

    $before  = settingsStored();
    $changed = 0;

    $conn->begin_transaction();
    try {
        $put = $conn->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                               ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $log = $conn->prepare("INSERT INTO settings_log
                                   (setting_key, old_value, new_value, changed_by, changed_at)
                               VALUES (?, ?, ?, ?, NOW())");

        foreach ($new as $key => $value) {
            if (!isset($before[$key])) { continue; }
            $value = cleanSetting($key, $value);
            if ($value === $before[$key]) { continue; }

            $put->bind_param("ss", $key, $value);
            $put->execute();
            $log->bind_param("sssi", $key, $before[$key], $value, $userId);
            $log->execute();
            $changed++;
        }

        $put->close();
        $log->close();
        $conn->commit();

    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
    return $changed;
}


/** 1440 -> "1 day", 90 -> "1 hour 30 minutes". */
function durationText($minutes) {

    $minutes = (int)$minutes;
    if ($minutes === 1440) { return '24 hours'; }

    $parts = array();
    foreach (array('day' => 1440, 'hour' => 60, 'minute' => 1) as $unit => $size) {
        $n = intdiv($minutes, $size);
        $minutes -= $n * $size;
        if ($n > 0) { $parts[] = $n . ' ' . $unit . ($n === 1 ? '' : 's'); }
    }
    return implode(' ', $parts);
}


/* ===========================================================================
   Editing an event: how long, and who.

   Administrator, CE and EE may always edit. For ES, DEU, DEA and DEO the
   Control Panel decides. edit_task.php asks this before it shows the form
   and again before it saves.
   =========================================================================== */

/**
 * Is this event closed to this role?
 *
 *   locked    true when the event may not be edited
 *   reason    why, as a sentence for the screen
 *   until     when the editing time ends, as the database writes it, or null
 *   unlocked  true while an administrator has opened it specially
 */
function eventEditLock(mysqli $conn, int $taskId, $role) {

    $open = array('locked' => false, 'reason' => '', 'until' => null, 'unlocked' => false);

    if (roleIsAdmin($role) || !controlPanelReady($conn)) { return $open; }

    // The database's clock throughout: it stamped entered_at.
    $minutes = setting('edit_limit_minutes');
    $st = $conn->prepare(
        "SELECT s.status_name, t.edit_unlocked_until,
                (t.edit_unlocked_until > NOW())            AS opened,
                t.entered_at + INTERVAL ? MINUTE           AS ends_at,
                (t.entered_at + INTERVAL ? MINUTE > NOW()) AS in_time
         FROM tasks t LEFT JOIN statuses s ON t.status_id = s.status_id
         WHERE t.task_id = ?"
    );
    $st->bind_param("iii", $minutes, $minutes, $taskId);
    $st->execute();
    $ev = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$ev) { return $open; }

    // An administrator opened it: that beats both rules below.
    if ((int)$ev['opened'] === 1) {
        return array('locked' => false, 'reason' => '',
                     'until' => $ev['edit_unlocked_until'], 'unlocked' => true);
    }

    $ask = ' Please ask an Administrator, CE or EE if it needs a change.';

    if (setting('lock_completed') && $ev['status_name'] === 'Completed') {
        return array('locked' => true, 'until' => null, 'unlocked' => false,
                     'reason' => 'This event is completed, so it can no longer be edited.' . $ask);
    }

    if (setting('edit_limit_on')) {
        if ((int)$ev['in_time'] !== 1) {
            return array('locked' => true, 'until' => null, 'unlocked' => false,
                         'reason' => 'An event can be edited for ' . durationText($minutes)
                                   . ' after it is added. That time is over.' . $ask);
        }
        return array('locked' => false, 'reason' => '',
                     'until' => $ev['ends_at'], 'unlocked' => false);
    }

    return $open;
}


/** Open one event for editing again, or close it. 0 minutes closes it. */
function setEventUnlock(mysqli $conn, int $taskId, int $minutes) {
    $st = $conn->prepare("UPDATE tasks
                          SET edit_unlocked_until = IF(? > 0, NOW() + INTERVAL ? MINUTE, NULL)
                          WHERE task_id = ? AND is_deleted = 0");
    $st->bind_param("iii", $minutes, $minutes, $taskId);
    $st->execute();
    $st->close();
}


/**
 * May this role delete this event at once, without asking?
 *
 * Administrators always. Staff only while the Control Panel does not ask
 * for approval, and never an event that is closed to them for editing —
 * deleting it would be a way round the lock.
 */
function roleMayDeleteEventNow(mysqli $conn, $role, int $taskId) {
    if (roleCanApproveEventDelete($role)) { return true; }
    if (!roleCan($role, 'events') || setting('delete_approval')) { return false; }
    $lock = eventEditLock($conn, $taskId, $role);
    return !$lock['locked'];
}


/* ===========================================================================
   The signed-in session.
   =========================================================================== */

/**
 * Should this session end now? Returns '' to carry on, or 'idle' when it
 * has been away longer than the Control Panel's logout time.
 */
function sessionEndReason(mysqli $conn) {
    return sessionIsIdle() ? 'idle' : '';
}
