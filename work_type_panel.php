<?php
// Part of a page, not a page: opened by its own address it goes to Home.
if (basename($_SERVER['SCRIPT_NAME']) === basename(__FILE__)) { header('Location: index.php'); exit; }
/* ---------------------------------------------------------------------------
   work_type_panel.php — "Events by work type", at the foot of the Analysis
   page (csc.php).

   How many events each work type holds, done or not, and how many of them
   are still open. Each type is drawn in the colour workTypeColor() gives
   it, the same colour it has on the ES home page and the Team Workload
   page. Biggest first; a work type still offered with nothing booked
   against it is listed, dimmed, because a nought is a real answer.
   --------------------------------------------------------------------------- */

$wtRows = $conn->query(
    "SELECT ty.type_id, ty.type_name, ty.is_active,
            COUNT(t.task_id) AS n,
            COALESCE(SUM(" . eventOpenSql('s') . " AND t.task_id IS NOT NULL), 0) AS open_n
     FROM task_types ty
     LEFT JOIN tasks t    ON t.type_id = ty.type_id AND t.is_deleted = 0
     LEFT JOIN statuses s ON t.status_id = s.status_id
     GROUP BY ty.type_id, ty.type_name, ty.is_active
     HAVING ty.is_active = 1 OR n > 0
     ORDER BY n DESC, ty.type_name")->fetch_all(MYSQLI_ASSOC);

$wtNone = (int)$conn->query("SELECT COUNT(*) AS n FROM tasks
                             WHERE is_deleted = 0 AND type_id IS NULL")->fetch_assoc()['n'];
$wtMost = 1;
foreach ($wtRows as $r) { $wtMost = max($wtMost, (int)$r['n']); }
$wtSum = $wtNone;
foreach ($wtRows as $r) { $wtSum += (int)$r['n']; }
?>

<section class="wt-section" aria-labelledby="wt-title">
    <h2 class="cscx-title" id="wt-title">Events by work type</h2>

    <div class="panel">
        <div class="panel-head">
            <h2>Work Types</h2>
            <span class="panel-note"><?php echo number_format($wtSum); ?> events &middot; biggest first</span>
        </div>
        <div class="panel-body">
            <ul class="type-bars wt-bars">
            <?php foreach ($wtRows as $r) {
                $n = (int)$r['n']; ?>
                <li class="<?php echo $n === 0 ? 'is-idle' : ''; ?>">
                    <span class="type-bar-name"><?php echo htmlspecialchars($r['type_name']); ?></span>
                    <span class="type-bar-track" aria-hidden="true"><span class="type-bar-fill"
                          style="background:<?php echo workTypeColor($conn, $r['type_id']); ?>;width:<?php
                          echo $n > 0 ? max(2, round($n * 100 / $wtMost, 1)) : 0; ?>%"></span></span>
                    <span class="type-bar-n"><?php echo number_format($n); ?></span>
                    <span class="wt-open"><?php echo (int)$r['open_n'] > 0
                        ? number_format((int)$r['open_n']) . ' open' : ''; ?></span>
                </li>
            <?php } ?>
            <?php if ($wtNone > 0) { ?>
                <li>
                    <span class="type-bar-name">Not decided yet</span>
                    <span class="type-bar-track" aria-hidden="true"><span class="type-bar-fill"
                          style="background:<?php echo workTypeColor($conn, 0); ?>;width:<?php
                          echo max(2, round($wtNone * 100 / $wtMost, 1)); ?>%"></span></span>
                    <span class="type-bar-n"><?php echo number_format($wtNone); ?></span>
                    <span class="wt-open"></span>
                </li>
            <?php } ?>
            </ul>
        </div>
    </div>
</section>
