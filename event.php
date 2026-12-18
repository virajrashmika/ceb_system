<?php
/* ---------------------------------------------------------------------------
   event.php — one event, read only.

   Until now a single event could only be seen by opening the edit form, which
   meant anyone wanting to look something up had to open a page that can change
   it. This page shows everything about one event and changes nothing.

   Anyone signed in may read it. The Edit and Delete links are shown only to
   the roles that require_staff.php lets through, so a worker sees the record
   without being offered buttons that would refuse them. Delete permanently
   is for Administrator, CE and EE only.
   --------------------------------------------------------------------------- */
include 'auth.php';
include 'db.php';
include_once 'functions.php';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$permanentDeleteMessage = '';
$permanentDeleteError = false;

if (!isset($_SESSION['event_delete_csrf'])) {
    $_SESSION['event_delete_csrf'] = bin2hex(random_bytes(32));
}

/* Open one event for editing after its time is over, or close it again. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_unlock'])) {
    if (!roleIsAdmin(currentRole()) || !controlPanelReady($conn)
        || !isset($_POST['csrf_token']) || !is_string($_POST['csrf_token'])
        || !hash_equals($_SESSION['event_delete_csrf'], $_POST['csrf_token'])) {
        http_response_code(403);
        $permanentDeleteMessage = 'Nothing was changed. Reload the page and try again.';
        $permanentDeleteError = true;
    } else {
        $opening = ($_POST['edit_unlock'] === 'open');
        setEventUnlock($conn, $id, $opening ? setting('edit_limit_minutes') : 0);
        logChanges($conn, 'task', $id,
            array('Editing' => $opening ? 'Closed' : 'Open'),
            array('Editing' => $opening
                ? 'Opened for ' . durationText(setting('edit_limit_minutes')) : 'Closed'),
            (int)$_SESSION['user_id']);
        header("Location: event.php?id=" . $id);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['permanently_delete'])) {
    if (!roleCanApproveEventDelete(currentRole())) {
        http_response_code(403);
        $permanentDeleteMessage = 'Access denied. Only Administrator, CE and EE can permanently delete events.';
        $permanentDeleteError = true;
    } elseif (!isset($_POST['csrf_token'])
        || !is_string($_POST['csrf_token'])
        || !hash_equals($_SESSION['event_delete_csrf'], $_POST['csrf_token'])) {
        http_response_code(403);
        $permanentDeleteMessage = 'This confirmation expired. Reload the page and try again.';
        $permanentDeleteError = true;
    } else {
        try {
            $conn->begin_transaction();

            $lock = $conn->prepare(
                "SELECT task_id FROM tasks WHERE task_id = ? AND is_deleted = 1 FOR UPDATE"
            );
            $lock->bind_param("i", $id);
            $lock->execute();
            $found = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$found) {
                $conn->rollback();
                $permanentDeleteMessage = 'This deleted event no longer exists.';
                $permanentDeleteError = true;
            } else {
                foreach (array(
                    'task_abc_cables',
                    'task_load_feeders',
                    'task_load_info',
                    'task_subtype_links',
                    'task_transformers'
                ) as $childTable) {
                    $deleteChildren = $conn->prepare(
                        "DELETE FROM " . $childTable . " WHERE task_id = ?"
                    );
                    $deleteChildren->bind_param("i", $id);
                    $deleteChildren->execute();
                    $deleteChildren->close();
                }

                $deleteHistory = $conn->prepare(
                    "DELETE FROM change_log WHERE record_type = 'task' AND record_id = ?"
                );
                $deleteHistory->bind_param("i", $id);
                $deleteHistory->execute();
                $deleteHistory->close();

                $deleteEvent = $conn->prepare(
                    "DELETE FROM tasks WHERE task_id = ? AND is_deleted = 1"
                );
                $deleteEvent->bind_param("i", $id);
                $deleteEvent->execute();
                $removed = ($deleteEvent->affected_rows === 1);
                $deleteEvent->close();

                if (!$removed) {
                    $conn->rollback();
                    $permanentDeleteMessage = 'This event could not be permanently deleted. No event data was removed.';
                    $permanentDeleteError = true;
                } else {
                    $conn->commit();
                    $_SESSION['event_delete_csrf'] = bin2hex(random_bytes(32));
                    header("Location: deleted_events.php?permanently_deleted=1");
                    exit;
                }
            }
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            error_log('Permanent event deletion failed for task ' . $id . ': ' . $e->getMessage());
            $permanentDeleteMessage = 'Permanent deletion failed. No event data was removed. Please try again or contact the administrator.';
            $permanentDeleteError = true;
        }
    }
}

$stmt = $conn->prepare(
    "SELECT t.*,
            tx.transformer_id, tx.transformer_code, tx.substation_name,
            (NOT " . txActiveSql('tx') . ") AS tx_removed,
            csc.csc_name, csc.csc_code,
            areas.area_name,
            ty.type_name, ty.type_code, ty.description AS type_desc, ty.is_active AS type_active,
            s.status_name, s.description AS status_desc,
            au.full_name AS assigned_name,
            cu.full_name AS created_name,
            du.full_name AS deleted_by_name,
            (SELECT GROUP_CONCAT(st.subtype_name
                                 ORDER BY st.subtype_id SEPARATOR ', ')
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
     WHERE t.task_id = ?"
);
$stmt->bind_param("i", $id);
$stmt->execute();
$ev = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$ev) {
    $pageTitle = "Event";
    $activeNav = "tasks";
    include 'header.php';
    echo "<div class='message message-error'>Event not found. It may have been deleted.</div>";
    echo "<p><a href='tasks.php' class='btn'>Back to events</a></p>";
    include 'footer.php';
    exit;
}

// Which extra fields does this event's work type ask for? A field is shown
// when the type asks for it, and also when it holds a value anyway — an old
// record whose type has since changed must not hide what it still carries.
$ticked = array();
$tk = $conn->prepare("SELECT subtype_id FROM task_subtype_links WHERE task_id = ?");
$tk->bind_param("i", $id);
$tk->execute();
$tkRes = $tk->get_result();
while ($r = $tkRes->fetch_assoc()) { $ticked[] = (int)$r['subtype_id']; }
$tk->close();

$allowed = taskAllowedFields($conn, (int)$ev['type_id'], $ticked);
$abcGrid = loadAbcGrid($conn, $id);
$loadRdg = loadLoadReading($conn, $id);

/* Edit and Delete are offered only for active events and to roles that could use them.
   require_staff.php on those pages is what actually enforces it; this
   only decides whether the buttons are drawn. */
$isDeleted = (int)$ev['is_deleted'] === 1;
$mayManageEvents = roleCan(currentRole(), 'events');
$mayEdit = !$isDeleted && $mayManageEvents;
$mayApproveDelete = roleCanApproveEventDelete(currentRole());
$mayDeleteNow     = roleMayDeleteEventNow($conn, currentRole(), $id);

/* Closed for editing by the Control Panel's rules? An administrator is never
   closed out, and is shown instead how the event stands for the staff. */
$editLock = eventEditLock($conn, $id, roleIsAdmin(currentRole()) ? 'es' : currentRole());
if ($editLock['locked'] && !roleIsAdmin(currentRole())) { $mayEdit = false; }

// The latest delete request, if there is one: waiting, rejected or approved.
$delReq     = latestEventDeleteRequest($conn, $id);
$delWaiting = ($delReq && $delReq['status'] === 'pending' && !$isDeleted);

$badgeMap = array(
    'Pending'   => 'badge-pending',
    'Created'   => 'badge-created',
    'Completed' => 'badge-completed',
    'Cancelled' => 'badge-cancelled'
);
$badge = isset($badgeMap[$ev['status_name']]) ? $badgeMap[$ev['status_name']] : '';

$blank = "<span class='field-hint'>Not recorded</span>";

/* Show a value, or a quiet "Not recorded" when there is nothing. */
function evText($v, $blank) {
    return (trim((string)$v) !== '') ? htmlspecialchars($v) : $blank;
}

$typeLabel = $ev['type_name'] ? $ev['type_name'] : 'Not decided yet';

$pageTitle    = $ev['transformer_code'] ? $ev['transformer_code'] : 'Event';
$pageDesc     = $typeLabel . ($ev['csc_name'] ? ' — ' . $ev['csc_name'] : '');
$activeNav    = "tasks";
$showBack     = true;
$backFallback = 'tasks.php';

// The whole history of this event's transformer — the transformer and every
// event on it — so this event's changes are seen next to everything else
// that happened to the same machine. Falls back to this event alone if the
// event somehow has no transformer.
$pageAction = array('History',
                    $ev['transformer_id']
                        ? 'history.php?type=transformer&amp;id=' . (int)$ev['transformer_id']
                        : 'history.php?type=task&amp;id=' . $id,
                    '<path d="M3.5 12a8.5 8.5 0 1 0 2.8-6.3L3 8"/>'
                  . '<path d="M3 3.5V8h4.5"/><path d="M12 7.5V12l3 1.8"/>');

include 'header.php';
?>

<div class="panel">
    <?php if ($permanentDeleteMessage !== '') { ?>
        <div class="message <?php echo $permanentDeleteError ? 'message-error' : 'message-success'; ?>">
            <?php echo htmlspecialchars($permanentDeleteMessage); ?>
        </div>
    <?php } ?>
    <?php if (!$isDeleted && isset($_GET['restored'])) { ?>
        <div class="message message-success">Event restored. It is back in the register.</div>
    <?php } ?>
    <?php if ($delWaiting) { ?>
        <div class="message message-info">
            <strong><?php echo isset($_GET['delete_requested'])
                ? 'Delete request sent.' : 'Delete request waiting.'; ?></strong>
            <?php echo htmlspecialchars((string)$delReq['requested_name']); ?> asked to delete this event on
            <?php echo date('d M Y, h:i A', strtotime($delReq['requested_at'])); ?>.
            It stays in the register until an Administrator, CE or EE approves.
            <?php if ($mayApproveDelete) { ?>
                <a href="event_delete_requests.php">Review the request</a>
            <?php } ?>
            <?php if ($mayManageEvents) { ?>
                <br><strong>Reason:</strong> <?php echo nl2br(htmlspecialchars($delReq['reason'])); ?>
            <?php } ?>
        </div>
    <?php } elseif (!$isDeleted && $delReq && $delReq['status'] === 'rejected'
                    && (int)$delReq['requested_by'] === (int)$_SESSION['user_id']) { ?>
        <div class="message message-info">
            <strong>Your delete request was rejected</strong>
            by <?php echo htmlspecialchars((string)$delReq['decided_name']); ?> on
            <?php echo date('d M Y, h:i A', strtotime($delReq['decided_at'])); ?>.
            <?php if (trim((string)$delReq['decision_note']) !== '') { ?>
                <br><strong>Note:</strong> <?php echo htmlspecialchars($delReq['decision_note']); ?>
            <?php } ?>
        </div>
    <?php } ?>
    <?php if ($isDeleted) { ?>
        <div class="message message-error">
            <strong>DELETED EVENT</strong>
        
            <?php if (!empty($ev['deleted_at'])) { ?>
                Deleted on <?php echo date('d M Y, h:i A', strtotime($ev['deleted_at'])); ?>.
            <?php } ?>
            <?php if (!empty($ev['deleted_by_name'])) { ?>
                By <?php echo htmlspecialchars($ev['deleted_by_name']); ?>.
            <?php } ?>
            <?php if ($delReq && $delReq['status'] === 'approved'
                      && (int)$delReq['requested_by'] === (int)$ev['deleted_by']
                      && (int)$delReq['decided_by'] !== (int)$ev['deleted_by']) { ?>
                Approved by <?php echo htmlspecialchars((string)$delReq['decided_name']); ?>.
            <?php } ?>
            <br><strong>Reason:</strong>
            <?php echo trim((string)$ev['deleted_reason']) !== ''
                ? nl2br(htmlspecialchars($ev['deleted_reason']))
                : "<span class='field-hint'>Not recorded for this older deletion.</span>"; ?>
        </div>
    <?php } ?>
    <div class="panel-head">
        <h2>Event Details</h2>
        <span class="panel-note">
            raised by <?php echo evText($ev['created_name'], 'someone no longer listed'); ?> on
            <?php echo date('d M Y', strtotime($ev['date_created'])); ?>
        </span>
    </div>

    <?php
            $rows = array();

            $rows['Proposal No'] = (trim((string)$ev['request_id']) !== '')
                ? "<span class='code-cell'>" . htmlspecialchars($ev['request_id']) . "</span>"
                : $blank;

            $rows['RID'] = evText($ev['rid'], $blank);

            $rows['Job No'] = (trim((string)$ev['job_no']) !== '')
                ? "<span class='code-cell'>" . htmlspecialchars($ev['job_no']) . "</span>"
                : $blank;

            // The date on the paper. Older records carry only the date they
            // were entered, so that is shown when there is nothing else.
            $rows['Date'] = $ev['task_date']
                ? date('d M Y', strtotime($ev['task_date']))
                : date('d M Y', strtotime($ev['date_created']))
                  . " <span class='field-hint'>(date entered)</span>";

            /* One transformer, or up to five on a job that covers several.
               Each is the S/N, linked to its page, then its substation name.
               An event with only one keeps the plain "Transformer" label it
               always had; T1, T2 … appear only when there is more than one. */
            $txLink = function ($id, $code, $name, $gone) {
                return "<a href='transformer.php?id=" . (int)$id . "'>"
                     . "<span class='code-cell'>" . htmlspecialchars($code) . "</span></a>"
                     . ((trim((string)$name) !== '') ? " &mdash; " . htmlspecialchars($name) : "")
                     . ($gone ? " <span class='field-hint'>removed from the register</span>" : "");
            };

            $extraTx = eventExtraTransformers($conn, $id);

            /* With more than one transformer, each one names its CSC too:
               T2 to T5 may come from a neighbouring CSC. */
            $cscTag = function ($name, $code) {
                return trim((string)$name) !== ''
                    ? " <span class='field-hint'>" . htmlspecialchars($name . ' (' . $code . ')') . " CSC</span>"
                    : "";
            };

            $rows[$extraTx ? 'Transformer T1' : 'Transformer'] = $ev['transformer_code']
                ? $txLink($ev['transformer_id'], $ev['transformer_code'], $ev['substation_name'], (int)$ev['tx_removed'] === 1)
                  . ($extraTx ? $cscTag($ev['csc_name'], $ev['csc_code']) : '')
                : $blank;

            foreach ($extraTx as $x) {
                $rows['Transformer T' . (int)$x['position']]
                    = $txLink($x['id'], $x['code'], $x['substation'], (int)$x['is_removed'] === 1)
                    . $cscTag($x['csc_name'], $x['csc_code']);
            }

            /* Load Sharing: T1 shares its load to each of the others. */
            if ($extraTx && $ev['type_code'] === 'LSH' && $ev['transformer_code']) {
                $share = "<div class='lsh-detail'><div><span class='code-cell'>"
                       . htmlspecialchars($ev['transformer_code']) . "</span> (T1) shares its load to:</div><ul>";
                foreach ($extraTx as $x) {
                    $share .= "<li><span class='cap-arrow'>&rarr;</span> <span class='code-cell'>"
                            . htmlspecialchars($x['code']) . "</span> (T" . (int)$x['position'] . ")"
                            . (trim((string)$x['substation']) !== '' ? " &mdash; " . htmlspecialchars($x['substation']) : "")
                            . (trim((string)$x['csc_name']) !== ''
                               ? ", " . htmlspecialchars($x['csc_name']) . " CSC" : "")
                            . "</li>";
                }
                $rows['Load Sharing'] = $share . "</ul></div>";
            }

            $rows['CSC'] = $ev['csc_name']
                ? htmlspecialchars($ev['csc_name'] . ' (' . $ev['csc_code'] . ')')
                  . ($ev['area_name'] ? " <span class='field-hint'>"
                     . htmlspecialchars($ev['area_name']) . "</span>" : "")
                : $blank;

            $rows['Work Type'] = $ev['type_name']
                ? htmlspecialchars($ev['type_name'] . ' (' . $ev['type_code'] . ')')
                  . (((int)$ev['type_active'] === 0)
                     ? " <span class='field-hint'>no longer offered for new events</span>" : "")
                : $blank;

            $rows['Work Details'] = evText($ev['subtype_list'], $blank);

            // Capacity, shown as the change when there is one.
            if ($ev['capacity_after']) {
                $rows['Capacity'] = "<span class='cap-change'>"
                    . (int)$ev['capacity_before'] . " <span class='cap-arrow'>&rarr;</span> "
                    . "<span class='cap-new'>" . (int)$ev['capacity_after'] . " kVA</span></span>";
            } else {
                $rows['Capacity'] = $ev['capacity_before']
                    ? (int)$ev['capacity_before'] . " kVA <span class='field-hint'>unchanged</span>"
                    : $blank;
            }

            // The conditional fields — shown when the work type asks for one,
            // or when the record holds a value regardless.
            if (!empty($allowed['connections']) || $ev['no_of_connections'] !== null) {
                $rows['No. of Connections'] = ($ev['no_of_connections'] !== null)
                    ? (int)$ev['no_of_connections'] : $blank;
            }
            if (!empty($allowed['feeders']) || $ev['no_of_feeders'] !== null) {
                $rows['No. of Feeders'] = ($ev['no_of_feeders'] !== null)
                    ? (int)$ev['no_of_feeders'] : $blank;
            }
            if (!empty($allowed['length']) || trim((string)$ev['feeder_length']) !== '') {
                $rows['Length'] = evText($ev['feeder_length'], $blank);
            }

            $rows['Estimated Cost'] = ($ev['est_cost'] !== null)
                ? 'Rs. ' . number_format((float)$ev['est_cost'], 2) : $blank;

            $rows['Status'] = "<span class='badge " . $badge . "'>"
                . htmlspecialchars($ev['status_name']) . "</span>";

            $rows['Assigned To'] = $ev['assigned_name']
                ? htmlspecialchars($ev['assigned_name'])
                : "<span class='unassigned-tag'>UNASSIGNED</span>";

            if ($ev['date_completed']) {
                $rows['Completed On'] = date('d M Y, H:i', strtotime($ev['date_completed']));
            }

            $rows['Description'] = (trim((string)$ev['description']) !== '')
                ? nl2br(htmlspecialchars($ev['description'])) : $blank;

            /* Two columns, split so the paperwork numbers stay together on
               the left and what the work actually was reads down the right.
               Description goes across the bottom: it is the one that runs to
               several lines and would leave one column far taller. */
            renderDetailColumns($rows, 6 + count($extraTx), array('Description'));
            ?>

    <div class="panel-body">
        <?php if (!$isDeleted && $mayManageEvents && ($editLock['locked'] || $editLock['until'])) { ?>
            <p class="edit-window">
            <?php if (!roleIsAdmin(currentRole())) {
                      echo $editLock['locked']
                         ? htmlspecialchars($editLock['reason'])
                         : 'You can edit this event until <strong>'
                           . date('d M Y, h:i A', strtotime($editLock['until'])) . '</strong>.';
                  } else {
                      echo $editLock['locked']
                         ? 'ES, DEU, DEA and DEO can no longer edit this event.'
                         : 'ES, DEU, DEA and DEO can edit this event until <strong>'
                           . date('d M Y, h:i A', strtotime($editLock['until'])) . '</strong>'
                           . ($editLock['unlocked'] ? ' (opened by an administrator).' : '.');
                  } ?>
            </p>
        <?php } ?>
        <?php if ($mayEdit) { ?>
            <a href="edit_task.php?id=<?php echo $id; ?>" class="btn btn-i btn-edit"><?php echo btnIcon('edit'); ?>Edit this event</a>
            <span class="action-sep">|</span>
        <?php } ?>
        <?php if (!$isDeleted && $mayManageEvents && (!$delWaiting || $mayApproveDelete)) { ?>
            <a href="delete_task.php?id=<?php echo $id; ?>" class="btn btn-i delete"><?php echo btnIcon('delete');
                echo $mayDeleteNow ? 'Delete' : 'Request delete'; ?></a>
            <span class="action-sep">|</span>
        <?php } ?>
        <?php if (!$isDeleted && roleIsAdmin(currentRole())
                  && ($editLock['locked'] || $editLock['unlocked'])) { ?>
            <form method="post" action="event.php?id=<?php echo $id; ?>" class="inline-form">
                <input type="hidden" name="csrf_token"
                       value="<?php echo htmlspecialchars($_SESSION['event_delete_csrf']); ?>">
                <button type="submit" name="edit_unlock" class="btn btn-i btn-secondary"
                        value="<?php echo $editLock['locked'] ? 'open' : 'close'; ?>"><?php
                    echo $editLock['locked']
                        ? btnIcon('unlock') . 'Allow editing for ' . durationText(setting('edit_limit_minutes'))
                        : btnIcon('close') . 'Close editing now'; ?></button>
            </form>
            <span class="action-sep">|</span>
        <?php } ?>
        <?php if ($isDeleted && $mayApproveDelete) { ?>
            <form method="post" action="deleted_events.php" class="inline-form"
                  onsubmit="return confirm('Restore this event to the register?');">
                <input type="hidden" name="csrf_token"
                       value="<?php echo htmlspecialchars($_SESSION['event_delete_csrf']); ?>">
                <input type="hidden" name="restore_id" value="<?php echo $id; ?>">
                <button type="submit" class="btn btn-i btn-add"><?php echo btnIcon('restore'); ?>Restore</button>
            </form>
            <span class="action-sep">|</span>
            <form method="post" action="event.php?id=<?php echo $id; ?>" style="display:inline;"
                  onsubmit="return confirm('Permanently delete this event and its linked records? This cannot be undone.');">
                <input type="hidden" name="permanently_delete" value="1">
                <input type="hidden" name="csrf_token"
                       value="<?php echo htmlspecialchars($_SESSION['event_delete_csrf']); ?>">
                <button type="submit" class="btn btn-i delete"><?php echo btnIcon('delete'); ?>Delete permanently</button>
            </form>
            <span class="action-sep">|</span>
        <?php } ?>
        <a href="print.php?type=event&amp;id=<?php echo $id; ?>" class="btn btn-i btn-secondary"><?php
            echo btnIcon('print'); ?>Print / PDF</a>
        <a href="tasks.php" class="action-link">Back to events</a>
    </div>
</div>

<?php
/* The ABC cable grid, when this event has one. Every number here — the boxes,
   the row totals, the column totals and the grand total — is read and added
   up from the database on this request. Nothing is a stored total. */
if ($abcGrid || !empty($allowed['abcgrid'])) { ?>
<div class="panel">
    <div class="panel-head">
        <h2>Cables</h2>
        <span class="panel-note">
            <?php echo abcNum(abcGridSum($abcGrid)) . ' km in total'; ?>
        </span>
    </div>
    <?php if ($abcGrid) {
        renderAbcGridView($conn, $abcGrid);
    } else { ?>
        <div class="panel-body">
            <div class="table-empty">No cable lengths recorded for this event yet.</div>
        </div>
    <?php } ?>
</div>
<?php } ?>

<?php
/* The Load Reading sheet, when this event has one. The totals and percentages
   are worked out on this request from the stored readings and the capacity
   the event was raised against (capacity_before) — never from the
   transformer's capacity today, so an augmentation later does not change an
   old reading. */
if (lrHasAny($loadRdg) || !empty($allowed['loadreading'])) {
    $lrKva = (int)$ev['capacity_before']; ?>
<div class="panel">
    <div class="panel-head">
        <h2>Load Reading</h2>
        <span class="panel-note">
            <?php if ($lrKva > 0) {
                echo 'Capacity ' . $lrKva . ' kVA when the event was raised'
                   . ' &middot; rated current '
                   . lrFmt($lrKva * 1000 / (LR_LINE_VOLTS * LR_ROOT_THREE)) . ' A';
            } else {
                echo 'Capacity not recorded for this event, so percentages cannot be worked out';
            } ?>
        </span>
    </div>
    <?php if (lrHasAny($loadRdg)) {
        renderLoadReadingView($loadRdg, $lrKva);
    } else { ?>
        <div class="panel-body">
            <div class="table-empty">No load readings recorded for this event yet.</div>
        </div>
    <?php } ?>
</div>
<?php } ?>

<?php include 'footer.php'; ?>
