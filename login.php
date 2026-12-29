<?php
include_once 'session.php';
include 'db.php';
include_once 'functions.php';

$message = "";
$isError = true;

if (isset($_GET['timeout'])) {
    $message = "You were logged out because of inactivity. Please log in again.";
    $isError = false;
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    $stmt = $conn->prepare("SELECT user_id, username, password, full_name, role, must_change_password FROM users WHERE username = ? AND is_deleted = 0");
    $stmt->bind_param("s", $username);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id']       = $user['user_id'];
        $_SESSION['full_name']     = $user['full_name'];
        $_SESSION['role']          = $user['role'];
        $_SESSION['last_activity'] = time();

        /* Read once, here, so no later page has to ask the database again.
           If it is set, the home page they are about to land on draws the
           box that asks them to replace the starting password. */
        $_SESSION['must_change_password'] = (int)$user['must_change_password'];

        if ((int)$user['must_change_password'] === 1) {
            $destination = 'index.php';
        } elseif (roleIsAdmin($user['role'])) {
            $destination = 'admin.php';
        } else {
            $destination = 'index.php';
        }
        header("Location: " . $destination);
        exit;
    } else {
        $message = "Invalid username or password.";
        $isError = true;
    }
}

/* The login page stands on its own: no sidebar, no menu, no Back button,
   nothing that only makes sense once you are signed in. Just the card,
   centred on the page. style.css still supplies the background picture,
   the theme colours and the messages. */
$typedUser = isset($_POST['username']) ? trim((string)$_POST['username']) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in &mdash; TDMS</title>

<!-- Before the page is drawn, so dark mode does not flash white. -->
<script>
(function () {
    try {
        if (localStorage.getItem('ceb-theme') === 'dark') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    } catch (e) {}
})();
</script>

<link rel="stylesheet" href="style.css?v=130">
<link rel="icon" type="image/png" href="images/ceb-logo1.png">
</head>
<body class="login-page">

<div class="bg-blobs" aria-hidden="true">
    <span class="blob blob-1"></span>
    <span class="blob blob-2"></span>
    <span class="blob blob-3"></span>
</div>

<button type="button" class="login-theme" id="login-theme" aria-label="Switch light and dark mode">
    <svg class="login-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/></svg>
    <svg class="login-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.5 14.5A8.5 8.5 0 0 1 9.5 3.5 8.5 8.5 0 1 0 20.5 14.5Z"/></svg>
</button>

<main class="login-wrap">
    <section class="login-card" aria-labelledby="login-title">

        <header class="login-brand">
            <img src="images/ceb-logo1.png" alt="EDL" class="login-logo">
            <span class="login-tdm">TDMS</span>
            <span class="login-full">Transformer Data Management System</span>
            <span class="login-place">CEB &middot; Uva Province</span>
        </header>

        <h1 class="login-title" id="login-title">Sign in</h1>
        <p class="login-lead">Use your own account.</p>

<?php if ($message != "") { ?>
        <div class="message <?php echo $isError ? 'message-error' : 'message-info'; ?> login-message" role="alert">
            <?php echo htmlspecialchars($message); ?>
        </div>
<?php } ?>

        <form method="post" class="login-form">
            <label class="login-label" for="un">Username</label>
            <div class="login-field">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
                <input type="text" id="un" name="username" autocomplete="username"
                       autocapitalize="none" spellcheck="false" required
                       value="<?php echo htmlspecialchars($typedUser); ?>"<?php echo $typedUser === '' ? ' autofocus' : ''; ?>>
            </div>

            <label class="login-label" for="pw">Password</label>
            <div class="login-field">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
                <input type="password" id="pw" name="password" autocomplete="current-password" required<?php
                    echo $typedUser !== '' ? ' autofocus' : ''; ?>>
                <button type="button" class="login-eye" id="pw-eye" aria-label="Show password" aria-pressed="false">
                    <svg class="eye-open" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                    <svg class="eye-shut" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10 10 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.2 4.1M6.6 6.6C3.8 8.4 2 12 2 12s3.6 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                </button>
            </div>

            <button type="submit" class="login-submit">
                <span>Sign in</span>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/><path d="m13 6 6 6-6 6"/></svg>
            </button>
        </form>

        <p class="login-help">Forgot your password? Ask an administrator to reset it.</p>
    </section>

    <footer class="login-foot">&copy; <?php echo date('Y'); ?> Electricity Distribution Lanka</footer>
</main>

<script>
(function () {
    /* Show / hide the password. */
    var eye = document.getElementById('pw-eye'), pw = document.getElementById('pw');
    eye.addEventListener('click', function () {
        var show = pw.type === 'password';
        pw.type = show ? 'text' : 'password';
        eye.setAttribute('aria-pressed', show ? 'true' : 'false');
        eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        pw.focus();
    });

    /* Light / dark — the same setting every other page reads. */
    document.getElementById('login-theme').addEventListener('click', function () {
        var root = document.documentElement;
        var dark = root.getAttribute('data-theme') !== 'dark';
        if (dark) { root.setAttribute('data-theme', 'dark'); } else { root.removeAttribute('data-theme'); }
        try { localStorage.setItem('ceb-theme', dark ? 'dark' : 'light'); } catch (e) {}
    });
})();
</script>
</body>
</html>
