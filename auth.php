<?php
include_once 'session.php';   // starts the session

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
    
}
// ---- session timeout ----
// The limit is on the Control Panel. Somebody not signed in never gets
// this far, so a stranger costs no database connection.
include_once 'functions.php';
include_once 'db.php';

$endReason = sessionEndReason($conn);
if ($endReason !== '') {
    session_unset();
    session_destroy();
    header('Location: login.php?timeout=1');
    exit;
}

/* A page that refreshes itself is not somebody at work. stats_api.php is
   asked every half minute by an open Analysis page; it sets this to false,
   or that page would hold the session open for ever. */
if (!isset($countsAsActivity) || $countsAsActivity) {
    $_SESSION['last_activity'] = time();
}
// ---- end session timeout ----

/* ---------------------------------------------------------------------------
   First login: the shared starting password has to go.

   Every new account is handed the same starting password, so by the time
   somebody signs in with it, it is not a secret — half the office knows it.
   The account carries must_change_password until they pick their own.

   What they see is a box on the home page, drawn by header.php, with no way
   past it but setting a password or signing out. This block is what makes
   the box more than decoration: while the flag is set, the home page is the
   only page that answers. Typing another address, or using a bookmark,
   lands them back on the home page with the same box waiting.

   Three files are let through. change_password.php is where the box posts
   to, and is the whole form again as a plain page for a browser with
   JavaScript switched off. stats_api.php feeds the home page's numbers and
   would otherwise answer a JSON request with a redirect. logout.php is not
   on the list because it never includes this file, so signing out always
   works.
   --------------------------------------------------------------------------- */
if (mustChangePassword()) {

    $openWhileLocked = array('index.php', 'change_password.php', 'stats_api.php');

    if (!in_array(basename($_SERVER['PHP_SELF']), $openWhileLocked)) {
        header('Location: index.php');
        exit;
    }
}
?>
