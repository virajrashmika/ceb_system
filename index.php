<?php
include 'auth.php';
include 'db.php';
include_once 'functions.php';   // role helpers and txActiveSql()

/* ES uses a small home page of its own. The shared header still provides
   the password-change gate and common theme behavior, but this page does
   not load the dashboard or its charts. */
if (strtolower(trim(currentRole())) === 'es') {
    $keyword = isset($_GET['q']) && !is_array($_GET['q'])
        ? trim((string)$_GET['q']) : '';
    $rows = array();

    if ($keyword !== '') {
        $escaped = str_replace(
            array('\\', '%', '_'),
            array('\\\\', '\\%', '\\_'),
            $keyword
        );
        $like = '%' . $escaped . '%';

        $stmt = $conn->prepare(
            "SELECT search_rows.*
             FROM (
                 SELECT t.transformer_id, t.transformer_code, t.substation_name,
                        t.capacity_kva, t.transformer_type, t.serial_no, t.details,
                        csc.csc_name, csc.csc_code, areas.area_name,
                        0 AS is_removed, t.transformer_code AS original_code
                 FROM transformers t
                 LEFT JOIN csc   ON t.csc_id = csc.csc_id
                 LEFT JOIN areas ON csc.area_id = areas.area_id
                 WHERE " . txActiveSql('t') . "
                   AND (t.transformer_code LIKE ?
                     OR t.serial_no LIKE ?
                     OR t.substation_name LIKE ?
                     OR t.details LIKE ?
                     OR csc.csc_name LIKE ?
                     OR areas.area_name LIKE ?)

                 UNION ALL

                 SELECT r.transformer_id, r.removed_code AS transformer_code,
                        r.substation_name, r.capacity_kva, r.transformer_type,
                        r.serial_no, r.details, csc.csc_name, csc.csc_code,
                        areas.area_name, 1 AS is_removed, r.original_code
                 FROM removed_transformers r
                 LEFT JOIN csc   ON r.csc_id = csc.csc_id
                 LEFT JOIN areas ON csc.area_id = areas.area_id
                 WHERE (r.removed_code LIKE ?
                     OR r.original_code LIKE ?
                     OR r.serial_no LIKE ?
                     OR r.substation_name LIKE ?
                     OR r.details LIKE ?
                     OR csc.csc_name LIKE ?
                     OR areas.area_name LIKE ?)
             ) AS search_rows
             ORDER BY search_rows.transformer_code
             LIMIT 25"
        );
        $stmt->bind_param(
            "sssssssssssss",
            $like, $like, $like, $like, $like, $like,
            $like, $like, $like, $like, $like, $like, $like
        );
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }

    $pageTitle = 'Home';
    $pageDesc = '';
    $activeNav = 'home';
    $esHomePage = true;
    include 'header.php';

    $escape = function ($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    };
    ?>
    <div class="panel">
        <div class="panel-head"><h2>Transformer Search</h2></div>
        <div class="panel-body">
            <form class="head-search es-home-search" method="get" action="index.php"
                  id="es-search-form" role="search">
                <svg class="head-search-icon" viewBox="0 0 24 24" width="16" height="16"
                     fill="none" stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="7"/>
                    <path d="m20 20-3.5-3.5"/>
                </svg>
                <input type="search" autocomplete="off" id="es-search-q" name="q"
                       value="<?php echo $escape($keyword); ?>"
                       placeholder="Search by S/N, serial number, substation, CSC or area">
                <button type="submit" class="head-search-go">Search</button>
            </form>
            <p class="search-hero-hints" id="es-search-hint" aria-live="polite"><?php
                if ($keyword === '') {
                    echo 'Search a transformer to add an event.';
                } else {
                    echo count($rows) . ' result' . (count($rows) === 1 ? '' : 's')
                       . ' shown for "' . $escape($keyword) . '".';
                }
            ?></p>
            <div id="es-search-results">
                <?php if ($keyword !== '' && !$rows) { ?>
                    <div class="table-empty">No transformers found for "<?php echo $escape($keyword); ?>".</div>
                <?php } elseif ($rows) { ?>
                    <div class="table-wrap">
                        <table class="data plain-table">
                            <thead>
                                <tr>
                                    <th>S/N</th>
                                    <th>Substation Name</th>
                                    <th>Serial No</th>
                                    <th>Type</th>
                                    <th class="num">Capacity</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $row) {
                                    $id = (int)$row['transformer_id'];
                                    $href = 'transformer.php?id=' . $id;
                                ?>
                                <tr class="<?php echo !empty($row['is_removed']) ? 'deleted-transformer-row' : ''; ?>"
                                    data-href="<?php echo $escape($href); ?>">
                                    <td data-label="S/N" class="code-cell">
                                        <a href="<?php echo $escape($href); ?>"><?php echo $escape($row['transformer_code']); ?></a>
                                    </td>
                                    <td data-label="Substation Name"><?php echo $escape($row['substation_name']); ?></td>
                                    <td data-label="Serial No" class="code-cell"><?php echo $escape($row['serial_no']); ?></td>
                                    <td data-label="Type"><?php echo $escape($row['transformer_type']); ?></td>
                                    <td data-label="Capacity" class="num"><?php
                                        echo $row['capacity_kva'] ? (int)$row['capacity_kva'] . ' kVA' : '—';
                                    ?></td>
                                </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>
    </div>

    <script>
    (function () {
        var input = document.getElementById('es-search-q');
        var hint = document.getElementById('es-search-hint');
        var results = document.getElementById('es-search-results');
        var timer = null;
        var requestNumber = 0;

        function render(data, query) {
            results.textContent = '';

            if (data.error) {
                hint.textContent = data.error;
                return;
            }

            if (!data.rows || data.rows.length === 0) {
                hint.textContent = '';
                var empty = document.createElement('p');
                empty.className = 'table-empty';
                empty.textContent = 'No transformers found for "' + query + '".';
                results.appendChild(empty);
                return;
            }

            hint.textContent = (data.total > data.shown)
                ? 'Showing ' + data.shown + ' of ' + data.total + ' matches. Refine your search to narrow it down.'
                : data.total + ' result' + (data.total === 1 ? '' : 's') + '.';

            var wrap = document.createElement('div');
            wrap.className = 'table-wrap';
            var table = document.createElement('table');
            table.className = 'data plain-table';
            var thead = document.createElement('thead');
            var headerRow = document.createElement('tr');
            var headings = ['S/N', 'Substation Name', 'Serial No', 'Type', 'Capacity'];

            headings.forEach(function (heading) {
                var th = document.createElement('th');
                th.textContent = heading;
                if (heading === 'Capacity') { th.className = 'num'; }
                headerRow.appendChild(th);
            });
            thead.appendChild(headerRow);
            table.appendChild(thead);

            var tbody = document.createElement('tbody');
            data.rows.forEach(function (row) {
                var id = parseInt(row.id, 10);
                if (!id || id < 1) { return; }
                var href = 'transformer.php?id=' + id;
                var tr = document.createElement('tr');
                tr.setAttribute('data-href', href);
                if (row.removed) {
                    tr.className = 'deleted-transformer-row';
                }

                var codeCell = document.createElement('td');
                codeCell.setAttribute('data-label', 'S/N');
                codeCell.className = 'code-cell';
                var link = document.createElement('a');
                link.href = href;
                link.textContent = row.code || '';
                codeCell.appendChild(link);
                tr.appendChild(codeCell);

                function addCell(label, value, className) {
                    var td = document.createElement('td');
                    td.setAttribute('data-label', label);
                    if (className) { td.className = className; }
                    td.textContent = value || '—';
                    tr.appendChild(td);
                }

                addCell('Substation Name', row.name);
                addCell('Serial No', row.serial, 'code-cell');
                addCell('Type', row.txtype);
                addCell('Capacity', row.kva ? row.kva + ' kVA' : '', 'num');
                tbody.appendChild(tr);
            });

            table.appendChild(tbody);
            wrap.appendChild(table);
            results.appendChild(wrap);
        }

        function search() {
            var query = input.value.trim();
            var currentRequest = ++requestNumber;
            results.textContent = '';

            if (!query) {
                hint.textContent = 'Search a transformer to add an event.';
                return;
            }

            hint.textContent = 'Searching…';
            fetch('search_api.php?q=' + encodeURIComponent(query), {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'fetch' }
            })
            .then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok && !data.error) {
                        throw new Error('Search could not be completed. Please try again.');
                    }
                    return data;
                });
            })
            .then(function (data) {
                if (currentRequest === requestNumber) {
                    render(data, query);
                }
            })
            .catch(function () {
                if (currentRequest === requestNumber) {
                    var error = document.createElement('div');
                    error.className = 'message message-error';
                    error.textContent = 'Search could not be completed. Please try again.';
                    results.appendChild(error);
                }
            });
        }

        input.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(search, 250);
        });

        if (input.value.trim()) {
            search();
        }
    })();
    </script>
    <?php include 'footer.php'; ?>
    <?php
    exit;
}

/* The separate Search page is gone — this page is the search now.
   A plain ?q= is still answered here by PHP, so the form below does
   something real with JavaScript switched off, and a link such as
   index.php?q=UBB+105 can still be pasted into an e-mail. */
$keyword = isset($_GET['q']) ? trim($_GET['q']) : "";
$rows    = array();

if ($keyword !== "") {

    /* % and _ are wildcards inside a LIKE pattern. Escaping them first
       means a worker searching for % finds a % and not the whole
       register. The backslash is escaped first, or it would escape
       the escapes added after it. */
    $escaped = str_replace(
        array('\\', '%', '_'),
        array('\\\\', '\\%', '\\_'),
        $keyword
    );
    $like = "%" . $escaped . "%";

    $stmt = $conn->prepare(
        "SELECT search_rows.*
         FROM (
             SELECT t.transformer_id, t.transformer_code, t.substation_name,
                    t.capacity_kva, t.transformer_type, t.serial_no, t.details,
                    csc.csc_name, csc.csc_code, areas.area_name,
                    0 AS is_removed, t.transformer_code AS original_code
             FROM transformers t
             LEFT JOIN csc   ON t.csc_id = csc.csc_id
             LEFT JOIN areas ON csc.area_id = areas.area_id
             WHERE " . txActiveSql('t') . "
               AND (t.transformer_code LIKE ?
                 OR t.serial_no LIKE ?
                 OR t.substation_name LIKE ?
                 OR t.details LIKE ?
                 OR csc.csc_name LIKE ?
                 OR areas.area_name LIKE ?)

             UNION ALL

             SELECT r.transformer_id, r.removed_code AS transformer_code,
                    r.substation_name, r.capacity_kva, r.transformer_type,
                    r.serial_no, r.details, csc.csc_name, csc.csc_code,
                    areas.area_name, 1 AS is_removed, r.original_code
             FROM removed_transformers r
             LEFT JOIN csc   ON r.csc_id = csc.csc_id
             LEFT JOIN areas ON csc.area_id = areas.area_id
             WHERE (r.removed_code LIKE ?
                 OR r.original_code LIKE ?
                 OR r.serial_no LIKE ?
                 OR r.substation_name LIKE ?
                 OR r.details LIKE ?
                 OR csc.csc_name LIKE ?
                 OR areas.area_name LIKE ?)
         ) AS search_rows
         ORDER BY search_rows.transformer_code"
    );
    $stmt->bind_param(
        "sssssssssssss",
        $like, $like, $like, $like, $like, $like,
        $like, $like, $like, $like, $like, $like, $like
    );
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

$pageTitle = "Home";
$pageDesc  = "Welcome to the CEB Transformer Management System.";
$activeNav = "home";

/* The search box lives in the heading now.

   It was a button up here and the box down in the body, which looked fine
   and did not work: pressing Search filled the results panel, but that
   panel sits under the whole dashboard, so the answer appeared a screen
   and a half below the fold and nothing seemed to happen. Box and answer
   belong together, so both moved to the top. */
$pageSearch = array(
    'action'      => 'index.php',
    'id'          => 'live-form',
    'input_id'    => 'live-q',
    'name'        => 'q',
    'value'       => $keyword,
    'placeholder' => 'Search by S/N, serial no, substation, CSC or area',
);

include 'header.php';
?>

<?php /* The answer sits directly under the box that asked for it. It is
         empty until somebody searches, and an empty
         .search-hero-hints is hidden by the stylesheet, so nothing here
         takes up room on a page nobody has searched on. */ ?>
<p class="search-hero-hints" id="live-hint"><?php
if ($keyword !== "") {
    $n = count($rows);
    echo $n . " match" . ($n === 1 ? "" : "es") . ' for "'
       . htmlspecialchars($keyword) . '".';
}
?></p>

<!-- Results live in here. PHP fills it on a plain ?q= search; the script
     below empties it and writes its own rows once you start typing, so
     there is only ever one set of results on screen. -->
<div id="live-results">
<?php
if ($keyword !== "") {

    $dash = "<span class='field-hint'>&mdash;</span>";

    if (count($rows) === 0) {
        echo "<div class='table-empty'>No transformers found for \""
           . htmlspecialchars($keyword) . "\".</div>";
    } else {
?>
    <?php /* The same five columns as the transformer register, in the same
             order, with the same plain-table row layout. A search result and
             a register row are the same thing, so they should not read as
             two different tables — and the CSC, area and details the search
             looks through are all on the transformer's own page, which the
             row opens. */ ?>
    <div class="table-wrap">
        <table class="data plain-table">
            <thead>
                <tr>
                    <th>S/N</th>
                    <th>Substation Name</th>
                    <th>Serial No</th>
                    <th>Type</th>
                    <th class="num">Capacity</th>
                </tr>
            </thead>
            <tbody>
<?php
        foreach ($rows as $row) {

            $id = (int)$row['transformer_id'];

            // The whole row opens the transformer; footer.php does the work.
            $rowClass = !empty($row['is_removed']) ? " class='deleted-transformer-row'" : "";
            echo "<tr" . $rowClass . " data-href='transformer.php?id=" . $id . "'>";

            echo "<td data-label='S/N' class='code-cell'>"
               . "<a href='transformer.php?id=" . $id . "'>"
               . htmlspecialchars($row['transformer_code']) . "</a></td>";

            echo "<td data-label='Substation Name'>"
               . (trim((string)$row['substation_name']) !== ''
                  ? htmlspecialchars($row['substation_name']) : $dash) . "</td>";

            echo "<td data-label='Serial No' class='code-cell'>"
               . (trim((string)$row['serial_no']) !== ''
                  ? htmlspecialchars($row['serial_no']) : $dash) . "</td>";

            echo "<td data-label='Type'>"
               . (trim((string)$row['transformer_type']) !== ''
                  ? htmlspecialchars($row['transformer_type']) : $dash) . "</td>";

            echo "<td data-label='Capacity' class='num'>"
               . ($row['capacity_kva'] ? $row['capacity_kva'] . " kVA" : $dash) . "</td>";

            echo "</tr>";
        }
?>
            </tbody>
        </table>
    </div>
<?php
    }
}
?>
</div>
<script>
(function () {

    var box     = document.getElementById('live-q');
    var form    = document.getElementById('live-form');
    var hint    = document.getElementById('live-hint');
    var results = document.getElementById('live-results');

    // If anything is missing, leave the plain form alone and do nothing.
    if (!box || !form || !results) { return; }

    // One character is enough. A leading-wildcard LIKE reads the whole table
    // whatever the length, so on this register a single letter costs about
    // the same as a whole word — roughly 3 milliseconds. Keep this the same
    // number as the check in search_api.php.
    var MIN_CHARS = 1;
    var SHORT_MSG = (MIN_CHARS === 1)
        ? 'Type a letter or a number to search.'
        : 'Type at least ' + MIN_CHARS + ' characters.';

    var DELAY     = 250;   // milliseconds to wait after the last keystroke

    var timer   = null;
    var lastReq = 0;       // counts requests, so a slow reply cannot
    var shownReq = 0;      // overwrite a newer one
    var broken  = false;   // set if the live search cannot be reached, so
                           // Enter goes back to submitting the form

    // The Search button now sits in the top right corner beside the light
    // and dark switch, outside the form, tied to it by its form attribute.
    // Results appear as you type, so it is not needed to run a search — it
    // is there for the keyboard, and for JavaScript being switched off.

    function clearResults(message) {
        results.textContent = '';
        if (hint) { hint.textContent = message || ''; }
    }

    function cell(row, label, text, cls) {
        var td = document.createElement('td');
        td.setAttribute('data-label', label);
        if (cls) { td.className = cls; }
        // textContent, never innerHTML: a Details field holding < or >
        // is then shown as typed and can never become markup.
        td.textContent = (text === null || text === '') ? '—' : text;
        row.appendChild(td);
        return td;
    }

    function render(data) {

        results.textContent = '';

        if (data.error) {
            var err = document.createElement('div');
            err.className = 'message message-error';
            err.textContent = data.error;
            results.appendChild(err);
            if (hint) { hint.textContent = ''; }
            return;
        }

        if (!data.rows || data.rows.length === 0) {
            var none = document.createElement('div');
            none.className = 'table-empty';
            none.textContent = 'No transformers found for "' + box.value.trim() + '".';
            results.appendChild(none);
            if (hint) { hint.textContent = ''; }
            return;
        }

        if (hint) {
            hint.textContent = (data.total > data.shown)
                ? 'Showing ' + data.shown + ' of ' + data.total + ' matches — refine the search to narrow it down.'
                : data.total + ' match' + (data.total === 1 ? '' : 'es') + '.';
        }

        var wrap = document.createElement('div');
        wrap.className = 'table-wrap';

        var table = document.createElement('table');
        // plain-table, and the same five columns PHP prints above, so the
        // list does not change shape the moment you start typing.
        table.className = 'data plain-table';

        var thead = document.createElement('thead');
        var hrow  = document.createElement('tr');
        var heads = ['S/N', 'Substation Name', 'Serial No', 'Type', 'Capacity'];

        for (var h = 0; h < heads.length; h++) {
            var th = document.createElement('th');
            th.textContent = heads[h];
            if (heads[h] === 'Capacity') { th.className = 'num'; }
            hrow.appendChild(th);
        }
        thead.appendChild(hrow);
        table.appendChild(thead);

        var tbody = document.createElement('tbody');

        for (var i = 0; i < data.rows.length; i++) {

            var r  = data.rows[i];
            var tr = document.createElement('tr');

            /* The whole row opens the transformer. The handler in footer.php
               listens on the document, so a row written here after the page
               has loaded works exactly like one PHP printed. */
            tr.setAttribute('data-href', 'transformer.php?id=' + r.id);
            if (r.removed) {
                tr.className = 'deleted-transformer-row';
            }

            // S/N is the link through to the full record.
            var td = document.createElement('td');
            td.setAttribute('data-label', 'S/N');
            td.className = 'code-cell';
            var a = document.createElement('a');
            a.href = 'transformer.php?id=' + r.id;
            a.textContent = r.code;
            td.appendChild(a);
            tr.appendChild(td);

            cell(tr, 'Substation Name', r.name);
            cell(tr, 'Serial No', r.serial, 'code-cell');
            cell(tr, 'Type', r.txtype);
            cell(tr, 'Capacity', r.kva ? r.kva + ' kVA' : '', 'num');

            tbody.appendChild(tr);
        }

        table.appendChild(tbody);
        wrap.appendChild(table);
        results.appendChild(wrap);
    }

    function search() {

        var q = box.value.trim();

        if (q.length < MIN_CHARS) {
            clearResults(SHORT_MSG);
            return;
        }

        lastReq++;
        var myReq = lastReq;

        if (hint) { hint.textContent = 'Searching…'; }

        fetch('search_api.php?q=' + encodeURIComponent(q), {
            credentials: 'same-origin'
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            // A slow reply for an older keystroke must not replace a
            // newer one that has already been drawn.
            if (myReq < shownReq) { return; }
            shownReq = myReq;
            render(data);
        })
        .catch(function () {
            if (myReq < shownReq) { return; }
            shownReq = myReq;
            broken = true;
            results.textContent = '';
            var err = document.createElement('div');
            err.className = 'message message-error';
            err.textContent = 'The search could not be reached. Check your connection, then press Enter to search the ordinary way.';
            results.appendChild(err);
            if (hint) { hint.textContent = ''; }
        });
    }

    // Restart the timer on every keystroke, so one search runs after the
    // typing stops rather than one search per letter.
    box.addEventListener('input', function () {
        if (timer) { clearTimeout(timer); }
        timer = setTimeout(search, DELAY);
    });

    // Enter must not reload the page while the live search is working.
    // If it has stopped working, let the form submit normally instead —
    // PHP at the top of this page answers ?q= on its own.
    form.addEventListener('submit', function (e) {
        if (broken) { return; }
        e.preventDefault();
        if (timer) { clearTimeout(timer); }
        search();
    });

    box.focus();

})();
</script>




<?php include 'footer.php'; ?>
