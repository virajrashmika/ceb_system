<?php
/* Deactivate or reactivate one account. Posted from manage_users.php after
   the administrator has confirmed it.

   POST only, with a token, so it cannot be set off by a link. The action is
   named rather than flipped, so pressing the button twice does not undo it. */
include 'auth.php';
include 'require_admin.php';
include 'db.php';

function toggleDone($message, $isError) {
    $_SESSION['user_toggle_message'] = array($message, $isError);
    header("Location: manage_users.php");
    exit;
}

$id     = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
$action = isset($_POST['action']) ? $_POST['action'] : '';

if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || !in_array($action, array('deactivate', 'reactivate'), true)) {
    header("Location: manage_users.php");
    exit;
}

if (empty($_SESSION['user_toggle_csrf'])
    || !isset($_POST['csrf_token']) || !is_string($_POST['csrf_token'])
    || !hash_equals($_SESSION['user_toggle_csrf'], $_POST['csrf_token'])) {
    toggleDone("This page had expired, so nothing was changed. Please try again.", true);
}

// You cannot deactivate yourself.
if ($id === (int)$_SESSION['user_id']) {
    toggleDone("You cannot deactivate yourself.", true);
}

$stmt = $conn->prepare("SELECT user_id, full_name, role, is_deleted FROM users WHERE user_id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    toggleDone("That user no longer exists.", true);
}

// Never leave the system without an administrator.
if ($action === 'deactivate' && $user['is_deleted'] == 0 && $user['role'] === 'admin') {
    $n = $conn->query("SELECT COUNT(*) AS n FROM users
                       WHERE role = 'admin' AND is_deleted = 0")->fetch_assoc()['n'];
    if ($n <= 1) {
        toggleDone("This is the last active administrator and cannot be deactivated.", true);
    }
}

$new = ($action === 'deactivate') ? 1 : 0;

$stmt = $conn->prepare("UPDATE users SET is_deleted = ? WHERE user_id = ?");
$stmt->bind_param("ii", $new, $id);
$stmt->execute();
$stmt->close();

toggleDone($user['full_name'] . " was " . ($new ? "deactivated." : "reactivated."), false);
