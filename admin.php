<?php
include 'auth.php';
include 'require_admin.php';

include 'db.php';

$userName = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : '';
$userRole = isset($_SESSION['role']) ? roleLabel($_SESSION['role']) : '';
$escape = function ($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};

$pendingDeletes = pendingEventDeleteCount($conn);

/* The Team Workload card carries the team's open count; the people and
   their figures are on team_workload.php. */
$teamOpen = 0;
foreach (workloadFor($conn, array_keys(eventAssignees($conn))) as $w) { $teamOpen += $w['open']; }

$tools = array(
    array(
        'title' => 'Home',
        'description' => 'Search transformers and see them by area.',
        'label' => 'Main page',
        'href' => 'index.php',
        'icon' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/>'
    ),
    array(
        'title' => 'Control Panel',
        'description' => 'Switch rules on or off and set time limits.',
        'label' => 'System settings',
        'href' => 'control_panel.php',
        'icon' => '<path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/>'
    ),
    array(
        'title' => 'User Management',
        'description' => 'Add users, manage roles and account access.',
        'label' => 'People & access',
        'href' => 'manage_users.php',
        'icon' => '<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>'
    ),
    array(
        'title' => 'Team Workload',
        'description' => 'See the events each ES has open and completed.',
        'label' => $teamOpen . ' open events',
        'href' => 'team_workload.php',
        'icon' => '<path d="M3 3v18h18"/><path d="M7 15v3M11 11v7M15 7v11M19 12v6"/>'
    ),
    array(
        'title' => 'Add Transformer',
        'description' => 'Register a transformer in the network.',
        'label' => 'Network assets',
        'href' => 'add_transformer.php',
        'icon' => '<path d="M12 2v6"/><path d="M8 8h8l-2 6h-4z"/><path d="M12 14v8"/><path d="M8 22h8"/>'
    ),
    array(
        'title' => 'CSC Management',
        'description' => 'Add, edit or delete a CSC.',
        'label' => 'Service centres',
        'href' => 'manage_csc.php',
        'icon' => '<path d="M3 21h18"/><path d="M5 21V7l7-4 7 4v14"/><path d="M10 21v-5h4v5"/><path d="M9 9h.01M15 9h.01"/>'
    ),
    array(
        'title' => 'Add Event',
        'description' => 'Create a work event for the register.',
        'label' => 'Work planning',
        'href' => 'add_task.php',
        'icon' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18M12 14v5M9.5 16.5h5"/>'
    ),
    array(
        'title' => 'Delete Requests',
        'description' => 'Approve or reject event deletions.',
        'label' => 'Waiting for approval',
        'href' => 'event_delete_requests.php',
        'count' => $pendingDeletes,
        'icon' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10 21h4"/>'
    ),
    array(
        'title' => 'Deleted Events',
        'description' => 'Review events marked as deleted.',
        'label' => 'Event register',
        'href' => 'deleted_events.php',
        'icon' => '<path d="M3 12a9 9 0 1 0 2.64-6.36L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>'
    ),
    array(
        'title' => 'Deleted Transformers',
        'description' => 'Review or restore removed transformers.',
        'label' => 'Network assets',
        'href' => 'deleted_transformers.php',
        'icon' => '<path d="M3 12a9 9 0 1 0 2.64-6.36L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>'
    ),
    array(
        'title' => 'Recent Activity',
        'description' => 'See the latest changes across the register.',
        'label' => 'Edit history',
        'href' => 'history.php',
        'icon' => '<path d="M3 12a9 9 0 1 0 2.64-6.36L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>'
    ),
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Panel — CEB System</title>
    <link rel="icon" type="image/png" href="images/ceb-logo1.png">
    <link rel="stylesheet" href="admin.css?v=10">
    <script>
    (function () {
        try {
            if (localStorage.getItem('ceb-theme') === 'dark') {
                document.documentElement.setAttribute('data-theme', 'dark');
            }
        } catch (error) {
            // The dashboard remains usable when browser storage is disabled.
        }
    })();
    </script>
</head>
<body>
    <header class="topbar">
        <a class="brand" href="index.php" aria-label="CEB System home">
            <img src="images/ceb-logo1.png" alt="">
            <span class="brand-copy">
                <strong>TDMS</strong>
                <span class="brand-full">Transformer Data Management System</span>
                <small>CEB · Uva Province</small>
            </span>
        </a>

        <div class="top-actions">
            <button type="button" class="theme-toggle" id="theme-toggle" aria-label="Switch to dark mode">
                <svg class="sun-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/></svg>
                <svg class="moon-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.5 14.5A8.5 8.5 0 0 1 9.5 3.5 8.5 8.5 0 1 0 20.5 14.5Z"/></svg>
            </button>
            <div class="profile-pill">
                <span class="profile-copy">
                    <strong><?php echo $escape($userName); ?></strong>
                    <small class="role-pill <?php echo roleClass($_SESSION['role'] ?? ''); ?>"><?php echo $escape($userRole); ?></small>
                </span>
                <a class="logout-link" href="logout.php">Logout</a>
            </div>
            <button type="button" class="menu-toggle" id="menu-toggle"
                    aria-label="Open menu" aria-expanded="false" aria-controls="mobile-menu">
                <span></span><span></span><span></span>
            </button>
        </div>
        <nav class="mobile-menu" id="mobile-menu" aria-label="Quick links">
            <a href="index.php">Home</a>
            <a href="manage_users.php">User Management</a>
            <a href="logout.php">Logout</a>
        </nav>
    </header>

    <main class="dashboard">
        <section class="intro" aria-labelledby="page-title">
            <div>
                <p class="eyebrow">Admin Panel</p>
                <?php /* Back to the page you came from on this site, or Home. */
                $adminBack = 'index.php';
                if (!empty($_SERVER['HTTP_REFERER'])
                    && parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST) === $_SERVER['HTTP_HOST']
                    && basename((string)parse_url($_SERVER['HTTP_REFERER'], PHP_URL_PATH)) !== 'admin.php') {
                    $adminBack = $_SERVER['HTTP_REFERER'];
                } ?>
                <a href="<?php echo htmlspecialchars($adminBack); ?>" class="back-link">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor"
                         stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>
                    </svg>
                    <span>Back</span>
                </a>
           
            </div>
            <?php if ($pendingDeletes > 0) { ?>
            <a class="admin-notice" href="event_delete_requests.php">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10 21h4"/></svg>
                <span><strong><?php echo $pendingDeletes; ?></strong>
                    <?php echo $pendingDeletes === 1
                        ? 'event deletion is waiting for your approval'
                        : 'event deletions are waiting for your approval'; ?></span>
                <span class="admin-notice-go">Review</span>
            </a>
            <?php } ?>
            <?php if (setting('read_only')) { ?>
            <a class="admin-notice" href="control_panel.php">
                <span><strong>Read-only mode is on</strong></span>
                <span class="admin-notice-go">Change</span>
            </a>
            <?php } ?>
            <span class="access-badge">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4.5 6v5c0 5 3.2 8.3 7.5 10 4.3-1.7 7.5-5 7.5-10V6L12 3Z"/><path d="m9 12 2 2 4-4"/></svg>
                Admin access only
            </span>
        </section>

        <section class="tools-section" aria-labelledby="tools-heading">
            <div class="section-heading">
                <h2 id="tools-heading">Administration</h2>
                <span id="tool-count"><?php echo count($tools); ?> management tools</span>
            </div>
            <div class="tool-grid" id="tool-grid">
                <?php foreach ($tools as $tool) { ?>
                <a class="tool-card" href="<?php echo $escape($tool['href']); ?>">
                    <span class="tool-icon">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?php echo $tool['icon']; ?></svg>
                    </span>
                    <?php if (!empty($tool['count'])) { ?>
                    <span class="tool-badge"><?php echo (int)$tool['count']; ?></span>
                    <?php } ?>
                    <svg class="card-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
                    <h3><?php echo $escape($tool['title']); ?></h3>
                    <p><?php echo $escape($tool['description']); ?></p>
                    <small><?php echo $escape($tool['label']); ?></small>
                </a>
                <?php } ?>
            </div>
        </section>

    </main>

    <footer class="page-footer">
        <span>&copy; 2026 Electricity Distribution Lanka</span>
        <span>Uva Province, Sri Lanka</span>
    </footer>

    <script>
    (function () {
        var themeToggle = document.getElementById('theme-toggle');
        var menuToggle = document.getElementById('menu-toggle');
        var mobileMenu = document.getElementById('mobile-menu');

        themeToggle.setAttribute('aria-label',
            document.documentElement.getAttribute('data-theme') === 'dark'
                ? 'Switch to light mode' : 'Switch to dark mode');

        themeToggle.addEventListener('click', function () {
            var root = document.documentElement;
            var isDark = root.getAttribute('data-theme') === 'dark';
            try {
                if (isDark) {
                    root.removeAttribute('data-theme');
                    localStorage.setItem('ceb-theme', 'light');
                    themeToggle.setAttribute('aria-label', 'Switch to dark mode');
                } else {
                    root.setAttribute('data-theme', 'dark');
                    localStorage.setItem('ceb-theme', 'dark');
                    themeToggle.setAttribute('aria-label', 'Switch to light mode');
                }
            } catch (error) {
                if (isDark) {
                    root.removeAttribute('data-theme');
                    themeToggle.setAttribute('aria-label', 'Switch to dark mode');
                } else {
                    root.setAttribute('data-theme', 'dark');
                    themeToggle.setAttribute('aria-label', 'Switch to light mode');
                }
            }
        });

        menuToggle.addEventListener('click', function () {
            var isOpen = menuToggle.getAttribute('aria-expanded') === 'true';
            menuToggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
            menuToggle.setAttribute('aria-label', isOpen ? 'Open menu' : 'Close menu');
            mobileMenu.classList.toggle('is-open', !isOpen);
        });

        mobileMenu.addEventListener('click', function (event) {
            if (event.target.tagName === 'A') {
                menuToggle.setAttribute('aria-expanded', 'false');
                menuToggle.setAttribute('aria-label', 'Open menu');
                mobileMenu.classList.remove('is-open');
            }
        });

    })();
    </script>
</body>
</html>
