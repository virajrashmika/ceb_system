<?php
include 'auth.php';
$needArea = 'csc';
include 'require_staff.php';
include 'require_admin.php';   // Administrator, CE and EE only
include 'db.php';

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $id = (int)$_POST['csc_id'];

    $stmt = $conn->prepare("UPDATE csc SET is_deleted = 1 WHERE csc_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $stmt->close();

    header("Location: manage_csc.php?deleted=1");
    exit;
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$stmt = $conn->prepare("SELECT csc_id, csc_name, csc_code FROM csc WHERE csc_id = ? AND is_deleted = 0");
$stmt->bind_param("i", $id);
$stmt->execute();
$csc = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$csc) {
    die("CSC not found. <a href='manage_csc.php'>Back</a>");
}

// How many transformers would be left on a deleted CSC?
$stmt = $conn->prepare("SELECT COUNT(*) AS n FROM transformers t
                        WHERE t.csc_id = ? AND " . txActiveSql('t'));
$stmt->bind_param("i", $id);
$stmt->execute();
$txCount = (int)$stmt->get_result()->fetch_assoc()['n'];
$stmt->close();

$pageTitle = "Delete CSC";
$activeNav = "admin";
include 'header.php';
?>

<div class="panel">
    <div class="panel-head"><h2>Confirm Delete</h2></div>
    <div class="panel-body">
        <p>Are you sure you want to delete
           <strong><?php echo htmlspecialchars($csc['csc_name']); ?></strong>
           (<?php echo htmlspecialchars($csc['csc_code']); ?>)?</p>

                <?php if ($txCount > 0) { ?>
            <div class="message message-error">
                <strong><?php echo number_format($txCount); ?>
                transformer<?php echo $txCount === 1 ? '' : 's'; ?></strong> still
                belong<?php echo $txCount === 1 ? 's' : ''; ?> to this CSC. They are kept, but the CSC
                will no longer be offered in the CSC lists. Adding a CSC with the same
                name or code again restores it.
            </div>
        <?php } ?>

        <form method="post">
            <input type="hidden" name="csc_id" value="<?php echo $csc['csc_id']; ?>">
            <button type="submit" class="btn btn-i delete"><?php echo btnIcon('delete'); ?>Yes, delete</button>
            <a href="manage_csc.php" class="action-link cancel-link">Cancel</a>
        </form>
    </div>
</div>

<?php include 'footer.php'; ?>