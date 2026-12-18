<?php
/* ---------------------------------------------------------------------------
   event_delete_requests.php — deletions waiting for an administrator.

   ES, DEU, DEA and DEO cannot delete an event themselves; delete_task.php
   turns their deletion into a request, and it is decided here. Approving
   moves the event to Deleted Events. Rejecting leaves it as it is.

   Administrator, CE and EE only.
   --------------------------------------------------------------------------- */
include 'auth.php';
include 'require_admin.php';
include 'db.php';

if (!isset($_SESSION['event_delete_csrf'])) {
    $_SESSION['event_delete_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $requestId = isset($_POST['delete_request_id']) ? (int)$_POST['delete_request_id'] : 0;
    $decision  = isset($_POST['decision']) ? $_POST['decision'] : '';
    $note      = isset($_POST['note']) && is_string($_POST['note']) ? trim($_POST['note']) : '';

    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token'])
        || !hash_equals($_SESSION['event_delete_csrf'], $_POST['csrf_token'])) {
        $result = array(false, "This page had expired, so nothing was changed. Please try again.");
    } elseif (!in_array($decision, array('approve', 'reject'), true)) {
        $result = array(false, "Nothing was changed.");
    } else {
        $result = decideEventDeletion($conn, $requestId, $decision === 'approve',
                                      (int)$_SESSION['user_id'], mb_substr($note, 0, 500, 'UTF-8'));
    }

    // Redirect, so reloading the page cannot send the decision twice.
    $_SESSION['event_delete_message'] = $result;
    header("Location: event_delete_requests.php");
    exit;
}

$flash = null;
if (isset($_SESSION['event_delete_message'])) {
    $flash = $_SESSION['event_delete_message'];
    unset($_SESSION['event_delete_message']);
}

$showBack     = true;
$backFallback = 'admin.php';
$pageTitle    = "Delete Requests";
$pageDesc     = "Events ES, DEU, DEA and DEO have asked to delete. Nothing is deleted until you approve it.";
$activeNav    = "admin";
include 'header.php';

$ready   = eventDeleteRequestsReady($conn);
$pending = array();
$decided = array();

if ($ready) {
    $select =
        "SELECT r.*, t.request_id AS proposal_no, t.job_no, t.is_deleted, tx.transformer_code, ty.type_name,
                ru.full_name AS requested_name, ru.role AS requested_role,
                du.full_name AS decided_name
         FROM event_delete_requests r
         JOIN tasks t              ON r.task_id = t.task_id
         LEFT JOIN transformers tx ON t.transformer_id = tx.transformer_id
         LEFT JOIN task_types ty   ON t.type_id = ty.type_id
         LEFT JOIN users ru        ON r.requested_by = ru.user_id
         LEFT JOIN users du        ON r.decided_by = du.user_id ";

    $pending = $conn->query($select . "WHERE r.status = 'pending'
        ORDER BY r.requested_at, r.delete_request_id")->fetch_all(MYSQLI_ASSOC);
    $decided = $conn->query($select . "WHERE r.status <> 'pending'
        ORDER BY r.decided_at DESC, r.delete_request_id DESC LIMIT 20")->fetch_all(MYSQLI_ASSOC);
}

$dash = "<span class='field-hint'>&mdash;</span>";
$show = function ($v) use ($dash) {
    return trim((string)$v) !== '' ? htmlspecialchars($v) : $dash;
};
$when = function ($v) use ($dash) {
    return $v ? date('d M Y, h:i A', strtotime($v)) : $dash;
};
$eventLink = function ($r) {
    return "<a href='event.php?id=" . (int)$r['task_id'] . "'>"
         . (trim((string)$r['transformer_code']) !== ''
            ? htmlspecialchars($r['transformer_code']) : 'Open event') . "</a>";
};
?>

<?php if ($flash) { ?>
    <div class="message <?php echo $flash[0] ? 'message-success' : 'message-error'; ?>">
        <?php echo htmlspecialchars($flash[1]); ?>
    </div>
<?php } ?>

<?php if (!$ready) { ?>
    <div class="message message-error">
        <strong>Not set up on this database yet.</strong>
        Run sql/2026-11-30_event_delete_requests.sql, then reload this page.
    </div>
<?php } ?>

<div class="panel">
    <div class="panel-head">
        <h2>Waiting for Approval</h2>
        <span class="panel-note"><?php echo count($pending); ?> waiting</span>
    </div>
    <div class="table-wrap">
        <table class="data plain-table">
            <thead>
                <tr>
                    <th>S/N</th>
                    <th>Work Type</th>
                    <th>Proposal No</th>
                    <th>Job No</th>
                    <th>Requested By</th>
                    <th>Reason</th>
                    <th>Decision</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$pending) { ?>
                <tr><td colspan="7"><div class="table-empty">No delete requests are waiting.</div></td></tr>
            <?php } ?>
            <?php foreach ($pending as $r) { ?>
                <tr>
                    <td data-label="S/N" class="code-cell"><?php echo $eventLink($r); ?></td>
                    <td data-label="Work Type"><?php echo $show($r['type_name']); ?></td>
                    <td data-label="Proposal No" class="code-cell"><?php echo $show($r['proposal_no']); ?></td>
                    <td data-label="Job No" class="code-cell"><?php echo $show($r['job_no']); ?></td>
                    <td data-label="Requested By"><?php echo $show($r['requested_name']); ?>
                        <span class="field-hint"><?php
                            echo htmlspecialchars(roleLabel($r['requested_role'])); ?>,
                            <?php echo $when($r['requested_at']); ?></span></td>
                    <td data-label="Reason"><?php echo nl2br(htmlspecialchars($r['reason'])); ?></td>
                    <td data-label="Decision">
                        <form method="post" action="event_delete_requests.php" class="decision-form">
                            <input type="hidden" name="csrf_token"
                                   value="<?php echo htmlspecialchars($_SESSION['event_delete_csrf']); ?>">
                            <input type="hidden" name="delete_request_id"
                                   value="<?php echo (int)$r['delete_request_id']; ?>">
                            <?php /* Enter in the note must not press the first button of
                                     the form, which would be Approve. */ ?>
                            <input type="text" name="note" maxlength="500"
                                   aria-label="Note to the requester (optional)"
                                   placeholder="Note (optional)"
                                   onkeydown="return event.key !== 'Enter';">
                            <div class="decision-buttons">
                                <button type="submit" name="decision" value="approve" class="btn btn-small btn-i delete"
                                        onclick="return confirm('Approve this request and delete the event?');"><?php echo btnIcon('check'); ?>Approve delete</button>
                                <button type="submit" name="decision" value="reject" class="btn btn-small btn-i btn-secondary"
                                        onclick="return confirm('Reject this request and keep the event?');"><?php echo btnIcon('close'); ?>Reject</button>
                            </div>
                        </form>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($decided) { ?>
<div class="panel">
    <div class="panel-head">
        <h2>Recently Decided</h2>
        <span class="panel-note">latest 20</span>
    </div>
    <div class="table-wrap">
        <table class="data plain-table">
            <thead>
                <tr>
                    <th>S/N</th>
                    <th>Work Type</th>
                    <th>Requested By</th>
                    <th>Reason</th>
                    <th>Decision</th>
                    <th>Decided By</th>
                    <th>Note</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($decided as $r) { ?>
                <tr>
                    <td data-label="S/N" class="code-cell"><?php echo $eventLink($r); ?></td>
                    <td data-label="Work Type"><?php echo $show($r['type_name']); ?></td>
                    <td data-label="Requested By"><?php echo $show($r['requested_name']); ?>
                        <span class="field-hint"><?php echo $when($r['requested_at']); ?></span></td>
                    <td data-label="Reason"><?php echo nl2br(htmlspecialchars($r['reason'])); ?></td>
                    <td data-label="Decision"><?php echo $r['status'] === 'approved'
                        ? ((int)$r['is_deleted'] === 1
                            ? '<span class="badge badge-cancelled">DELETED</span>'
                            : '<span class="badge badge-created">RESTORED</span>')
                        : '<span class="badge badge-created">REJECTED</span>'; ?></td>
                    <td data-label="Decided By"><?php echo $show($r['decided_name']); ?>
                        <span class="field-hint"><?php echo $when($r['decided_at']); ?></span></td>
                    <td data-label="Note"><?php echo $show($r['decision_note']); ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php } ?>

<?php include 'footer.php'; ?>
