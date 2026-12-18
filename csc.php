<?php
include 'auth.php';
include 'db.php';

$pageTitle = "Analysis";
$pageDesc  = "the detailed examination of something complex.";
$activeNav = "csc";
$pageAction = array('Print / PDF', 'print.php?type=analysis',
                    '<path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6z"/>');
include 'header.php';
?>

<?php include 'csc_breakdown.php'; ?>

<?php include 'work_type_panel.php'; ?>

<?php include 'footer.php'; ?>