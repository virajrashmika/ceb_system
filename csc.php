<?php
include 'auth.php';
include 'db.php';

$pageTitle = "Analysis";
$pageDesc  = "the detailed examination of something complex.";
$activeNav = "csc";
include 'header.php';
?>

<?php include 'dashboard_panels.php'; ?>

<?php include 'csc_breakdown.php'; ?>

<?php include 'footer.php'; ?>