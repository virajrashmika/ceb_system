<?php
include 'auth.php';
include 'db.php';

$q = isset($_GET['q']) && !is_array($_GET['q']) ? trim((string)$_GET['q']) : '';
$needle = preg_replace('/\s+/', '', mb_strtolower($q, 'UTF-8'));
$message = (isset($_GET['deleted']) && $_GET['deleted'] === '1')
    ? 'Event marked deleted. It is excluded from event counts and remains available here.'
    : '';
if (isset($_GET['permanently_deleted']) && $_GET['permanently_deleted'] === '1') {
    $message = 'Event permanently deleted with its linked records and edit history.';
}


/* ---- Restore: Administrator, CE and EE only -------------------------- */
$mayRestore   = roleCanApproveEventDelete(currentRole());
$restoreError = '';

if (!isset($_SESSION['event_delete_csrf'])) {
    $_SESSION['event_delete_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['restore_id'])) {
    if (!$mayRestore) {
        http_response_code(403);
        $restoreError = 'Access denied. Only Administrator, CE and EE can restore events.';
    } elseif (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token'])
        || !hash_equals($_SESSION['event_delete_csrf'], $_POST['csrf_token'])) {
        $restoreError = 'This page had expired, so nothing was changed. Please try again.';
    } else {
        $restoreId = (int)$_POST['restore_id'];
        list($ok, $restoreError) = restoreEvent($conn, $restoreId, (int)$_SESSION['user_id']);
        if ($ok) {
            // To the event itself, so the restore can be seen.
            header("Location: event.php?id=" . $restoreId . "&restored=1");
            exit;
        }
    }
}

$cols = $mayRestore ? 9 : 8;

$pageTitle = "Deleted Events";
$pageDesc = "Events marked deleted, with their reasons and deletion details.";
$activeNav = "tasks";
$pageSearch = array(
    'action'      => 'deleted_events.php',
    'id'          => 'deleted-event-search',
    'input_id'    => 'deleted-event-q',
    'name'        => 'q',
    'value'       => $q,
    'placeholder' => 'Search deleted events by S/N, Proposal No, Job No, work type or reason',
    'wide'        => true,
);

include 'header.php';

// Who approved it, when the deletion began as a staff request.
$approvedBy = eventDeleteRequestsReady($conn)
    ? "(SELECT au.full_name FROM event_delete_requests er
          JOIN users au ON er.decided_by = au.user_id
         WHERE er.task_id = t.task_id AND er.status = 'approved'
           AND er.requested_by = t.deleted_by
           AND er.decided_by <> t.deleted_by
         ORDER BY er.delete_request_id DESC LIMIT 1)"
    : "NULL";

$rows = array();
$sql = "SELECT t.task_id, t.request_id, t.job_no,
               t.rid, t.description, t.deleted_reason, t.deleted_at,
               tx.transformer_code, tt.type_name, tt.type_code,
               du.full_name AS deleted_by_name,
               $approvedBy AS approved_by_name,
               (SELECT GROUP_CONCAT(etx.transformer_code
                                    ORDER BY et.position SEPARATOR ' ')
                  FROM task_transformers et
                  JOIN transformers etx ON et.transformer_id = etx.transformer_id
                 WHERE et.task_id = t.task_id) AS extra_transformers
        FROM tasks t
        LEFT JOIN transformers tx ON t.transformer_id = tx.transformer_id
        LEFT JOIN task_types tt ON t.type_id = tt.type_id
        LEFT JOIN users du ON t.deleted_by = du.user_id
        WHERE t.is_deleted = 1
        ORDER BY t.deleted_at DESC, t.task_id DESC";

$stmt = $conn->prepare($sql);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$dash = "<span class='field-hint'>&mdash;</span>";
$matchCount = 0;
?>

<?php if ($message !== '') { ?>
    <div class="message message-success"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<?php if ($restoreError !== '') { ?>
    <div class="message message-error"><?php echo htmlspecialchars($restoreError); ?></div>
<?php } ?>

<div class="panel">
    <div class="panel-head">
        <h2>Deleted Events</h2>
        <span class="panel-note"><span id="deleted-event-count"><?php
            echo $q !== '' ? $matchCount . ' of ' : ''; ?><?php
            echo count($rows) . ' deleted events'; ?></span>
            &mdash; not included in event counts</span>
    </div>
    <div class="table-wrap">
        <table class="data plain-table deleted-events-table">
            <thead>
                <tr>
                    <th>S/N</th>
                    <th>Work Type</th>
                    <th>Proposal No</th>
                    <th>Job No</th>
                    <th>Deleted On</th>
                    <th>Deleted By</th>
                    <th>Reason</th>
                    <th>Status</th>
                    <?php if ($mayRestore) { ?><th>Action</th><?php } ?>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows) { ?>
                <tr><td colspan="<?php echo $cols; ?>"><div class="table-empty"><?php
                    echo 'No events have been deleted.';
                ?></div></td></tr>
            <?php } ?>
            <?php foreach ($rows as $row) {
                $id = (int)$row['task_id'];
                $searchText = implode(' ', array(
                    $row['transformer_code'], $row['extra_transformers'],
                    $row['request_id'], $row['job_no'], $row['rid'],
                    $row['description'], $row['deleted_reason'],
                    $row['type_name'], $row['type_code'],
                    $row['deleted_by_name'], $row['approved_by_name'], $row['deleted_at']
                ));
                $haystack = preg_replace('/\s+/', '', mb_strtolower($searchText, 'UTF-8'));
                $matches = ($needle === '' || strpos($haystack, $needle) !== false);
                if ($matches) { $matchCount++; } ?>
                <tr class="deleted-event-row" data-search="<?php echo htmlspecialchars($haystack, ENT_QUOTES); ?>"
                    data-href="event.php?id=<?php echo $id; ?>"<?php echo $matches ? '' : ' hidden'; ?>>
                    <td data-label="S/N" class="code-cell">
                        <a href="event.php?id=<?php echo $id; ?>"><?php
                            echo trim((string)$row['transformer_code']) !== ''
                                ? htmlspecialchars($row['transformer_code']) : $dash; ?></a>
                    </td>
                    <td data-label="Work Type"><?php
                        echo trim((string)$row['type_name']) !== ''
                            ? htmlspecialchars($row['type_name']) : $dash; ?></td>
                    <td data-label="Proposal No" class="code-cell"><?php
                        echo trim((string)$row['request_id']) !== ''
                            ? htmlspecialchars($row['request_id']) : $dash; ?></td>
                    <td data-label="Job No" class="code-cell"><?php
                        echo trim((string)$row['job_no']) !== ''
                            ? htmlspecialchars($row['job_no']) : $dash; ?></td>
                    <td data-label="Deleted On"><?php
                        echo $row['deleted_at']
                            ? date('d M Y, h:i A', strtotime($row['deleted_at']))
                            : $dash; ?></td>
                    <td data-label="Deleted By"><?php
                        echo $row['deleted_by_name']
                            ? htmlspecialchars($row['deleted_by_name']) : $dash;
                        echo $row['approved_by_name']
                            ? " <span class='field-hint'>approved by "
                              . htmlspecialchars($row['approved_by_name']) . "</span>" : ''; ?></td>
                    <td data-label="Reason"><?php
                        echo trim((string)$row['deleted_reason']) !== ''
                            ? nl2br(htmlspecialchars($row['deleted_reason']))
                            : "<span class='field-hint'>Not recorded for this older deletion.</span>"; ?></td>
                    <td data-label="Status"><span class="badge badge-cancelled">DELETED</span></td>
                    <?php if ($mayRestore) { ?>
                    <td data-label="Action">
                        <form method="post" action="deleted_events.php" class="inline-form"
                              onsubmit="return confirm('Restore this event to the register?');">
                            <input type="hidden" name="csrf_token"
                                   value="<?php echo htmlspecialchars($_SESSION['event_delete_csrf']); ?>">
                            <input type="hidden" name="restore_id" value="<?php echo $id; ?>">
                            <button type="submit" class="btn btn-small btn-i btn-add"><?php echo btnIcon('restore'); ?>Restore</button>
                        </form>
                    </td>
                    <?php } ?>
                </tr>
            <?php } ?>
            <?php if ($rows) { ?>
                <tr id="deleted-event-none"<?php echo $matchCount > 0 ? ' hidden' : ''; ?>>
                    <td colspan="<?php echo $cols; ?>"><div class="table-empty">No deleted events match your search.</div></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<p><a href="tasks.php" class="action-link">Back to events</a></p>

<script>
(function () {
    var box = document.getElementById('deleted-event-q');
    var form = document.getElementById('deleted-event-search');
    var rows = document.querySelectorAll('tr.deleted-event-row');
    var none = document.getElementById('deleted-event-none');
    var count = document.getElementById('deleted-event-count');
    if (!box || !form) { return; }

    function norm(s) { return String(s).toLowerCase().replace(/\s+/g, ''); }

    function apply() {
        var needle = norm(box.value), shown = 0;
        for (var i = 0; i < rows.length; i++) {
            var hit = needle === '' || rows[i].getAttribute('data-search').indexOf(needle) !== -1;
            rows[i].hidden = !hit;
            if (hit) { shown++; }
        }
        if (none) { none.hidden = shown !== 0; }
        if (count) {
            count.textContent = needle === ''
                ? rows.length + ' deleted events'
                : shown + ' of ' + rows.length + ' deleted events';
        }

        if (window.history && history.replaceState) {
            var url = new URL(window.location.href);
            var query = box.value.trim();
            if (query) { url.searchParams.set('q', query); }
            else { url.searchParams.delete('q'); }
            history.replaceState(null, '', url);
        }
    }

    box.addEventListener('input', apply);
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        apply();
    });
})();
</script>

<?php include 'footer.php'; ?>
