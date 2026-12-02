<?php
/* ---------------------------------------------------------------------------
   session.php — starts the session, and checks the idle limit. The limit
   itself is "Automatic logout" on the Control Panel, 5 hours unless changed.

   Every page that needs the session includes this instead of calling
   session_start() itself, so a page and the live search can never disagree
   about when somebody has been away too long.

   XAMPP's php.ini throws idle session files away after 24 minutes
   (session.gc_maxlifetime = 1440), which would sign people out long before
   the limit. Raising it here covers this system, and giving it a
   folder of its own stops another site on the same XAMPP from clearing
   these files out on its own, shorter limit.
   --------------------------------------------------------------------------- */

/** The longest idle time the Control Panel offers: 12 hours. */
const SESSION_IDLE_MAX_SECONDS = 12 * 60 * 60;

if (session_status() !== PHP_SESSION_ACTIVE) {

    // An hour over the longest limit, so the limit is what signs people out and
    // they are told why, rather than the file simply vanishing.
    ini_set('session.gc_maxlifetime', (string)(SESSION_IDLE_MAX_SECONDS + 3600));

    $sessionBase = session_save_path();
    if ($sessionBase === '' || $sessionBase === false) { $sessionBase = sys_get_temp_dir(); }
    $sessionDir = rtrim($sessionBase, '/\\') . DIRECTORY_SEPARATOR . 'ceb_system_sessions';

    // If the folder cannot be made, the ordinary one still works.
    if (is_dir($sessionDir) || @mkdir($sessionDir, 0700, true) || is_dir($sessionDir)) {
        session_save_path($sessionDir);
    }
    unset($sessionBase, $sessionDir);

    session_start();
}

/** Has this session been idle for longer than the limit? Needs functions.php. */
function sessionIsIdle() {
    return isset($_SESSION['last_activity'])
        && (time() - (int)$_SESSION['last_activity']) > setting('idle_minutes') * 60;
}
