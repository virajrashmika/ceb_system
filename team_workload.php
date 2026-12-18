<?php
/* ---------------------------------------------------------------------------
   team_workload.php — what each ES has on their plate.

   One card per person events can be assigned to (the list on the Control
   Panel), busiest first, and one for the events nobody has yet. Each card
   opens that person's events in the Events register. The figures come from
   workloadFor() in functions.php; the ES home page shows each ES their own.

   Administrator, CE and EE only. Opened from the Team Workload card on the
   Admin Panel.
   --------------------------------------------------------------------------- */
include 'auth.php';
include 'require_admin.php';
include 'db.php';

$team     = eventAssignees($conn);
$teamWork = workloadFor($conn, array_keys($team));

$teamRole = array();
if ($team) {
    $rr = $conn->query("SELECT user_id, role FROM users
                        WHERE user_id IN (" . implode(',', array_map('intval', array_keys($team))) . ")");
    while ($r = $rr->fetch_assoc()) { $teamRole[(int)$r['user_id']] = roleLabel($r['role']); }
}

// Busiest first; equal ones keep the Control Panel's order.
$order = array_keys($team);
uksort($team, function ($a, $b) use ($teamWork, $order) {
    return ($teamWork[$b]['open'] - $teamWork[$a]['open'])
        ?: (array_search($a, $order) - array_search($b, $order));
});

$nobody = $conn->query(
    "SELECT COUNT(*) AS total, COALESCE(SUM(" . eventOpenSql('s') . "), 0) AS open_n
     FROM tasks t LEFT JOIN statuses s ON t.status_id = s.status_id
     WHERE t.is_deleted = 0 AND t.assigned_to IS NULL")->fetch_assoc();

$sum = array('open' => 0, 'done' => 0, 'total' => 0);
foreach ($teamWork as $w) {
    $sum['open']  += $w['open'];
    $sum['done']  += $w['done'];
    $sum['total'] += $w['total'];
}

// "D.L.H.M. Rathnalal" -> "DR"; a title such as "Mr." is skipped.
$initials = function ($name) {
    $words = preg_split('/[\s.]+/', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
    $words = array_values(array_filter($words, function ($w) {
        return !in_array(strtolower($w), array('mr', 'mrs', 'ms', 'miss', 'dr', 'eng'), true);
    }));
    if (!$words) { return '?'; }
    $first = mb_substr($words[0], 0, 1, 'UTF-8');
    $last  = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1, 'UTF-8') : '';
    return mb_strtoupper($first . $last, 'UTF-8');
};

$showBack     = true;
$backFallback = 'admin.php';
$pageTitle    = 'Team Workload';
$pageDesc     = 'The events assigned to each ES: how many are still open, how many are done, and the kinds of work they get most.';
$activeNav    = 'admin';
include 'header.php';
?>

<div class="stats">
    <div class="stat wl-stat-open">
        <span class="stat-label">Open</span>
        <span class="stat-value"><?php echo $sum['open']; ?></span>
        <span class="stat-note">assigned and not finished</span>
    </div>
    <div class="stat">
        <span class="stat-label">Completed</span>
        <span class="stat-value"><?php echo $sum['done']; ?></span>
        <span class="stat-note">of <?php echo $sum['total']; ?> assigned events</span>
    </div>
    <a class="stat stat-link stat-alert" href="tasks.php?assigned=none&amp;open=1">
        <span class="stat-label">Not assigned yet</span>
        <span class="stat-value"><?php echo (int)$nobody['open_n']; ?></span>
        <span class="stat-note">open events with nobody on them</span>
    </a>
    <div class="stat">
        <span class="stat-label">People</span>
        <span class="stat-value"><?php echo count($team); ?></span>
        <span class="stat-note"><a href="control_panel.php">change who is listed</a></span>
    </div>
</div>

<?php if (!$team) { ?>
    <div class="message message-info">Nobody is set up to be given events.
        Choose the people on the <a href="control_panel.php">Control Panel</a>.</div>
<?php } ?>

<div class="wl-grid">
<?php foreach ($team as $uid => $name) {
    $w     = $teamWork[$uid];
    $pct   = $w['total'] > 0 ? (int)round($w['done'] * 100 / $w['total']) : 0;
    $top   = array_slice($w['types'], 0, 3);
    $most  = $top ? $top[0][1] : 1; ?>
    <div class="panel wl-card">
        <div class="wl-person">
            <span class="wl-avatar" aria-hidden="true"><?php echo htmlspecialchars($initials($name)); ?></span>
            <span class="wl-who">
                <strong><?php echo htmlspecialchars($name); ?></strong>
                <small><?php echo htmlspecialchars(isset($teamRole[$uid]) ? $teamRole[$uid] : ''); ?></small>
            </span>
        </div>

        <div class="wl-numbers">
            <a class="wl-num wl-num-open" href="tasks.php?assigned=<?php echo (int)$uid; ?>&amp;open=1">
                <strong><?php echo $w['open']; ?></strong><span>open</span></a>
            <a class="wl-num" href="tasks.php?assigned=<?php echo (int)$uid; ?>">
                <strong><?php echo $w['total']; ?></strong><span>assigned</span></a>
            <span class="wl-num">
                <strong><?php echo $w['done']; ?></strong><span>completed</span></span>
            <span class="wl-num">
                <strong><?php echo $w['added']; ?></strong><span>added</span></span>
        </div>

        <div class="wl-progress">
            <span class="wl-bar" aria-hidden="true"><span style="width:<?php echo $pct; ?>%"></span></span>
            <span class="wl-pct"><?php echo $pct; ?>% completed</span>
        </div>

        <?php if ($top) { ?>
        <ul class="type-bars wl-types" aria-label="Work types given most">
            <?php foreach ($top as $t) { ?>
            <li>
                <span class="type-bar-name"><?php echo htmlspecialchars($t[0]); ?></span>
                <span class="type-bar-track" aria-hidden="true"><span class="type-bar-fill"
                      style="background:<?php echo workTypeColor($conn, $t[2]); ?>;width:<?php echo max(4, (int)round($t[1] * 100 / $most)); ?>%"></span></span>
                <span class="type-bar-n"><?php echo $t[1]; ?></span>
            </li>
            <?php } ?>
        </ul>
        <?php } else { ?>
        <p class="field-hint wl-empty">No events assigned yet.</p>
        <?php } ?>

        <a class="btn btn-small wl-go" href="tasks.php?assigned=<?php echo (int)$uid; ?>&amp;open=1">View open events</a>
    </div>
<?php } ?>
</div>

<?php include 'footer.php'; ?>
