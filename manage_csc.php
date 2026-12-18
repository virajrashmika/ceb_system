<?php
/* ---------------------------------------------------------------------------
   manage_csc.php — the CSC list, with Add, Edit and Delete.

   Administrators only: Administrator, CE and EE. Nobody else is shown a link
   to this page, and require_admin.php refuses them if they type the address.
   --------------------------------------------------------------------------- */
include 'auth.php';
include 'require_admin.php';
include 'db.php';

$message = "";
if (isset($_GET['deleted']) && $_GET['deleted'] === '1') {
    $message = "CSC deleted. To bring it back, add a CSC with the same name or code.";
}

$showBack     = true;
$backFallback = 'admin.php';
$pageTitle    = "CSC Management";
$pageDesc     = "Add, edit or delete Consumer Service Centres.";
$activeNav    = "admin";
include 'header.php';

$rows = $conn->query(
    "SELECT c.csc_id, c.csc_name, c.csc_code, a.area_name,
            (SELECT COUNT(*) FROM transformers t
              WHERE t.csc_id = c.csc_id AND " . txActiveSql('t') . ") AS tx_count
     FROM csc c
     LEFT JOIN areas a ON c.area_id = a.area_id
     WHERE c.is_deleted = 0
     ORDER BY a.area_name, c.csc_name"
)->fetch_all(MYSQLI_ASSOC);
?>

<?php if ($message !== "") { ?>
    <div class="message message-success"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<p><a href="add_csc.php" class="btn btn-i btn-add"><?php echo btnIcon('add'); ?>Add CSC</a></p>

<div class="panel">
    <div class="panel-head">
        <h2>Consumer Service Centres</h2>
        <span class="panel-note"><?php echo count($rows); ?> CSCs</span>
    </div>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>CSC Name</th>
                    <th>Code</th>
                    <th>Area</th>
                    <th class="num">Transformers</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows) { ?>
                <tr><td colspan="5"><div class="table-empty">No CSCs yet.</div></td></tr>
            <?php } ?>
            <?php foreach ($rows as $r) { $cid = (int)$r['csc_id']; ?>
                <tr>
                    <td data-label="CSC Name"><?php echo htmlspecialchars($r['csc_name']); ?></td>
                    <td data-label="Code" class="code-cell"><?php echo htmlspecialchars($r['csc_code']); ?></td>
                    <td data-label="Area"><?php echo htmlspecialchars((string)$r['area_name']); ?></td>
                    <td data-label="Transformers" class="num"><?php echo number_format((int)$r['tx_count']); ?></td>
                    <td class="actions">
                        <a href="edit_csc.php?id=<?php echo $cid; ?>" class="action-link">Edit</a>
                        <span class="action-sep">|</span>
                        <a href="delete_csc.php?id=<?php echo $cid; ?>" class="action-link delete">Delete</a>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php include 'footer.php'; ?>
