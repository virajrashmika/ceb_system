<?php
include 'auth.php';
$needArea = 'events';
include 'require_staff.php';   // Guest and Worker may read events, not change them
include 'db.php';

$id = ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['task_id']))
    ? (int)$_POST['task_id']
    : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
$reason = isset($_POST['delete_reason']) && !is_array($_POST['delete_reason'])
    ? trim((string)$_POST['delete_reason']) : '';
$message = '';

/* Administrator, CE and EE delete at once. ES, DEU, DEA and DEO send a
   request, and the event stays until one of them approves it — unless the
   Control Panel lets them delete without approval. */
$mayDeleteNow = roleMayDeleteEventNow($conn, currentRole(), $id);

if (!isset($_SESSION['event_delete_csrf'])) {
    $_SESSION['event_delete_csrf'] = bin2hex(random_bytes(32));
}

/* The proposal number and the transformer are what name an event on paper,
   so they are what the confirmation asks about. It used to quote the
   system's own reference number, which nobody outside this screen ever
   saw and which no longer exists. */
$stmt = $conn->prepare("SELECT t.task_id, t.request_id, t.job_no,
                               tx.transformer_code, ty.type_name
                        FROM tasks t
                        LEFT JOIN transformers tx ON t.transformer_id = tx.transformer_id
                        LEFT JOIN task_types ty   ON t.type_id = ty.type_id
                        WHERE t.task_id = ? AND t.is_deleted = 0");
$stmt->bind_param("i", $id);
$stmt->execute();
$task = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$task) {
    die("Event not found. <a href='tasks.php'>Back</a>");
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token'])
        || !hash_equals($_SESSION['event_delete_csrf'], $_POST['csrf_token'])) {
        $message = "This page had expired, so nothing was changed. Please try again.";
    } elseif ($reason === '') {
        $message = "Please enter a reason for deleting this event.";
    } elseif (mb_strlen($reason, 'UTF-8') > 2000) {
        $message = "The reason must be 2,000 characters or fewer.";
    } else {
        $userId = (int)$_SESSION['user_id'];

        if ($mayDeleteNow) {
            list($ok, $message) = deleteEventNow($conn, $id, $reason, $userId);
            $next = "deleted_events.php?deleted=1";
        } else {
            list($ok, $message) = requestEventDeletion($conn, $id, $reason, $userId);
            $next = "event.php?id=" . $id . "&delete_requested=1";
        }

        if ($ok) {
            header("Location: " . $next);
            exit;
        }
    }
}

$waiting = latestEventDeleteRequest($conn, $id);
if ($waiting && $waiting['status'] !== 'pending') { $waiting = null; }

$pageTitle = $mayDeleteNow ? "Delete Event" : "Request Event Deletion";
$activeNav = "tasks";
include 'header.php';
?>

<div class="panel">
    <div class="panel-head"><h2><?php echo $mayDeleteNow ? 'Confirm Delete' : 'Ask to Delete'; ?></h2></div>
    <div class="panel-body">
        <p><?php echo $mayDeleteNow
            ? 'Are you sure you want to delete this event?'
            : 'Send this event to the administrators for deletion?'; ?></p>

        <?php if ($message !== '') { ?>
            <div class="message message-error"><?php echo htmlspecialchars($message); ?></div>
        <?php } ?>

        <?php if ($waiting) { ?>
            <div class="message message-info">
                <strong>Waiting for approval.</strong>
                <?php echo htmlspecialchars((string)$waiting['requested_name']); ?> asked to delete this event on
                <?php echo date('d M Y, h:i A', strtotime($waiting['requested_at'])); ?>.
                <?php if (roleCanApproveEventDelete(currentRole())) { ?>
                    <a href="event_delete_requests.php">Review the request</a>, or delete the event here.
                <?php } ?>
            </div>
        <?php } ?>

        <div class="table-wrap">
            <table class="data detail-table">
                <tbody>
                    <tr><th style="width:42%">Proposal No</th>
                        <td><?php echo (trim((string)$task['request_id']) !== '')
                              ? "<span class='code-cell'>" . htmlspecialchars($task['request_id']) . "</span>"
                              : "<span class='field-hint'>Not recorded</span>"; ?></td></tr>
                    <tr><th>Transformer</th>
                        <td><span class="code-cell"><?php echo htmlspecialchars($task['transformer_code']); ?></span></td></tr>
                    <tr><th>Work Type</th>
                        <td><?php echo (trim((string)$task['type_name']) !== '')
                              ? htmlspecialchars($task['type_name'])
                              : "<span class='field-hint'>Not decided yet</span>"; ?></td></tr>
                    <tr><th>Job No</th>
                        <td><?php echo (trim((string)$task['job_no']) !== '')
                              ? "<span class='code-cell'>" . htmlspecialchars($task['job_no']) . "</span>"
                              : "<span class='field-hint'>Not recorded</span>"; ?></td></tr>
                </tbody>
            </table>
        </div>

        <?php if ($waiting && !$mayDeleteNow) { ?>
        <a href="event.php?id=<?php echo (int)$task['task_id']; ?>" class="btn">Back to event</a>
        <?php } else { ?>
        <p class="field-hint"><?php echo $mayDeleteNow
            ? 'The event will be marked deleted, kept searchable in Deleted Events,
               and excluded from event counts. The reason is required.'
            : 'The event stays in the register until an Administrator, CE or EE approves
               the request. The reason is required.'; ?></p>

        <form method="post">
            <input type="hidden" name="csrf_token"
                   value="<?php echo htmlspecialchars($_SESSION['event_delete_csrf']); ?>">
            <input type="hidden" name="task_id" value="<?php echo $task['task_id']; ?>">
            <div class="form-row">
                <label for="delete_reason">Reason for deletion</label>
                <textarea id="delete_reason" name="delete_reason" rows="4" maxlength="2000"
                          required><?php echo htmlspecialchars($reason); ?></textarea>
            </div>
            <button type="submit" class="btn btn-i delete"><?php echo btnIcon('delete');
                echo $mayDeleteNow ? 'Yes, delete' : 'Send delete request'; ?></button>
            <a href="event.php?id=<?php echo (int)$task['task_id']; ?>" class="action-link cancel-link">Cancel</a>
        </form>
        <?php } ?>
    </div>
</div>

<?php include 'footer.php'; ?>