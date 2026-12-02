<?php
/* Database connection for the CEB System.
   Uses the limited ceb_app account, not root.

   auth.php opens the connection to read the settings, and the page that
   included auth.php then includes this again, so a second time does nothing. */
if (isset($conn) && $conn instanceof mysqli) { return; }

/* ---------------------------------------------------------------------------
   The clock.

   XAMPP ships php.ini with date.timezone = "Europe/Berlin", and nobody ever
   changes it, so PHP believed it was 10:59 while the office clock and the
   database both said 14:29 — three and a half hours out. MariaDB was right
   all along: its system time zone is Asia/Colombo, so NOW() and the change
   log were never affected. It was PHP, and anything PHP wrote or printed.

   Setting it here rather than in php.ini means it holds for every page that
   talks to the database, needs no Apache restart, and survives XAMPP being
   reinstalled over the top. php.ini is still the place for a server-wide
   fix; this is the one that travels with the system.
   --------------------------------------------------------------------------- */
date_default_timezone_set('Asia/Colombo');

$host   = "127.0.0.1";
$user   = "ceb_app";
$pass   = "admin123";          // change this when you change the ceb_app password
$dbname = "ceb_system";

/* ---------------------------------------------------------------------------
   When the database is not there.

   Since PHP 8.1 a failed connection throws instead of setting connect_error,
   so the old check never ran and people were shown a raw PHP error.
   dbUnavailable() is what they see now. The real reason goes to the Apache
   error log, where an administrator can read it.

   It answers JSON to anything that asked for JSON, so the live search and
   the charts show the same message instead of failing on a page of HTML.
   --------------------------------------------------------------------------- */
if (!function_exists('dbUnavailable')) {
function dbUnavailable(Throwable $e) {

    error_log('CEB System database error ' . $e->getCode() . ': ' . $e->getMessage());

    $text = 'The system cannot reach the database right now. '
          . 'Please wait a minute and try again. If it continues, '
          . 'please contact the system administrator.';

    $wantsJson = !empty($_POST['ajax'])
              || in_array(basename($_SERVER['PHP_SELF']),
                          array('search_api.php', 'stats_api.php', 'csc_stats_api.php',
                                'csc_transformers_api.php'), true);

    // Throw away any half-drawn page still waiting to be sent.
    while (ob_get_level() > 0) { ob_end_clean(); }

    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 60');
        header('Cache-Control: no-store');
        header('Content-Type: ' . ($wantsJson ? 'application/json' : 'text/html')
             . '; charset=utf-8');
    }

    if ($wantsJson) {
        // 'error' is what the live search reads, 'message' the password box.
        echo json_encode(array('ok' => false, 'error' => $text, 'message' => $text,
                               'rows' => array(), 'total' => 0, 'shown' => 0));
        exit;
    }

    // No header.php here: this must not depend on anything that needs the database.
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Please try again &mdash; CEB System</title>
<style>
.db-down { box-sizing: border-box; max-width: 460px; margin: 12vh auto 0; padding: 32px 28px;
           background: #fff; border: 1px solid #d5dbe3; border-radius: 10px; text-align: center;
           font-family: "Segoe UI", Arial, sans-serif; color: #22303f; }
.db-down img { height: 64px; }
.db-down h1 { margin: 14px 0 8px; font-size: 21px; }
.db-down p  { margin: 0 0 20px; font-size: 15px; line-height: 1.55; }
.db-down a  { display: inline-block; padding: 10px 24px; border-radius: 999px;
              background: #1a4d80; color: #fff; font-weight: 600; text-decoration: none; }
</style>
</head>
<body style="margin:0;padding:0 16px;background:#eef1f5;">
<div class="db-down" role="alert">
    <img src="images/ceb-logo1.png" alt="CEB">
    <h1>System temporarily unavailable</h1>
    <p><?php echo htmlspecialchars($text); ?></p>
    <a href="index.php">Try again</a>
</div>
</body>
</html>
<?php
    exit;
}
}

/* The connection can also be lost half way through a page. Only the codes
   that mean "the server is not there" get the friendly page; any other
   database error is a fault in the code and must not be disguised. */
set_exception_handler(function (Throwable $e) {
    if ($e instanceof mysqli_sql_exception
        && in_array((int)$e->getCode(), array(1053, 2002, 2003, 2006, 2013), true)) {
        dbUnavailable($e);
    }
    throw $e;
});

try {
    $conn = new mysqli($host, $user, $pass, $dbname);
} catch (mysqli_sql_exception $e) {
    dbUnavailable($e);
}

$conn->set_charset("utf8mb4");