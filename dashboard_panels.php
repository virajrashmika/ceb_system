<?php
// Part of a page, not a page: opened by its own address it goes to Home.
if (basename($_SERVER['SCRIPT_NAME']) === basename(__FILE__)) { header('Location: index.php'); exit; }
/* ---------------------------------------------------------------------------
   dashboard_panels.php — "Transformers by area", on the Home page
   (index.php, every role but ES). It used to head the Analysis page.

   Built the same way as "Transformers by type" under it:

     tiles      the total, then one tile per area: its count, its share of
                the province and how many CSCs it has
     map        the office's own Area & CSC map, larger, one colour per area
     breakdown  one row per area with a split bar by transformer type, in
                the same colours the "by type" section uses

   Choosing an area — a tile, a row or a CSC on the map — picks it out on
   the map and in the breakdown, and sets the Area filter of a "By CSC"
   table when the page has one. Choosing it again clears it.

   The events per work type, which used to share the area panel, are on
   work_type_panel.php: they count events, not transformers.
   --------------------------------------------------------------------------- */

$stats = dashboardStats($conn);

/* The register's transformers by area and type. The types are matched the
   way csc_stats_api.php matches them — trimmed, any case, and every
   "Bulk (...)" counted as Bulk — so these bars add up to the tiles under
   "Transformers by type". */
$tt = "LOWER(TRIM(IFNULL(t.transformer_type, '')))";
$areaRows = array();
$res = $conn->query(
    "SELECT a.area_id, a.area_name, COUNT(*) AS n,
            SUM($tt = 'distribution')                     AS dist,
            SUM($tt = 'bulk' OR $tt LIKE 'bulk (%')        AS bulk,
            SUM($tt = 'bulk & distribution')               AS bd,
            SUM($tt = '')                                  AS none
     FROM transformers t
     LEFT JOIN csc   c ON t.csc_id  = c.csc_id
     LEFT JOIN areas a ON c.area_id = a.area_id
     WHERE " . txActiveSql('t') . "
     GROUP BY a.area_id, a.area_name
     ORDER BY n DESC");
while ($r = $res->fetch_assoc()) {
    $n = (int)$r['n'];
    $areaRows[] = array(
        'id'    => $r['area_id'] !== null ? (int)$r['area_id'] : 0,
        'name'  => ($r['area_name'] !== null && trim($r['area_name']) !== '')
                   ? $r['area_name'] : 'No area recorded',
        'n'     => $n,
        'dist'  => (int)$r['dist'],
        'bulk'  => (int)$r['bulk'],
        'bd'    => (int)$r['bd'],
        'none'  => (int)$r['none'],
        'other' => $n - (int)$r['dist'] - (int)$r['bulk'] - (int)$r['bd'] - (int)$r['none'],
    );
}

$cscPerArea = array();
$res = $conn->query("SELECT area_id, COUNT(*) AS n FROM csc WHERE is_deleted = 0 GROUP BY area_id");
while ($r = $res->fetch_assoc()) { $cscPerArea[(int)$r['area_id']] = (int)$r['n']; }

$txTotal  = 0;
foreach ($areaRows as $a) { $txTotal += $a['n']; }
$cscTotal = array_sum($cscPerArea);

/* One colour per area, fixed by name, the same table the map script uses,
   so an area is the same colour on the tile, the map and the bar. */
$areaSlot = function ($name, $i) {
    $slots = array('Badulla' => 's1', 'Diyathalawa' => 's2', 'Monaragala' => 's3',
                   'Wellawaya' => 's4', 'Mahiyanganaya' => 's5');
    return isset($slots[$name]) ? $slots[$name] : 's' . (($i % 5) + 1);
};

/* The transformer types, in the colours "Transformers by type" gives them:
   Distribution orange, Bulk blue, Bulk & Distribution green. */
$splitTypes = array(
    'dist'  => array('Distribution',        'donut-s2'),
    'bulk'  => array('Bulk',                'donut-s1'),
    'bd'    => array('Bulk & Distribution', 'donut-s3'),
    'other' => array('Other',               'donut-s4'),
    'none'  => array('Unspecified',         'split-none'),
);
$pct = function ($n, $of) { return $of > 0 ? $n * 100 / $of : 0; };
?>

<section class="area-section" id="area-section" aria-labelledby="area-title">

    <h2 class="cscx-title" id="area-title">Transformers by area</h2>

    <div class="stats stats-compact area-tiles">
        <div class="stat">
            <span class="stat-label">Total transformers</span>
            <span class="stat-value"><?php echo number_format($txTotal); ?></span>
            <span class="stat-note"><?php echo count($areaRows); ?> areas &middot; <?php echo $cscTotal; ?> CSCs</span>
        </div>
        <?php foreach ($areaRows as $i => $a) {
            $slot = $areaSlot($a['name'], $i); ?>
        <button type="button" class="stat area-tile area-pick" data-area="<?php echo htmlspecialchars($a['name']); ?>"
                data-area-id="<?php echo (int)$a['id']; ?>" aria-pressed="false">
            <span class="stat-label"><span class="legend-dot donut-<?php echo $slot; ?>" aria-hidden="true"></span><?php
                echo htmlspecialchars($a['name']); ?></span>
            <span class="stat-value"><?php echo number_format($a['n']); ?></span>
            <span class="stat-note"><?php echo number_format($pct($a['n'], $txTotal), 1); ?>% &middot; <?php
                $c = isset($cscPerArea[$a['id']]) ? $cscPerArea[$a['id']] : 0;
                echo $c . ' CSC' . ($c === 1 ? '' : 's'); ?></span>
        </button>
        <?php } ?>
    </div>

    <div class="area-pair">

        <div class="panel">
            <div class="panel-head">
                <h2>Uva Province</h2>
                <span class="panel-note">Point at a CSC for its count</span>
            </div>
            <div class="panel-body">
                <div class="chart-map area-map" id="chart-map">
                    <p class="field-hint" id="map-fallback">Loading the map&hellip;</p>
                </div>
                <p class="field-hint map-note">From the office&rsquo;s Uva Province Area &amp; CSC map.</p>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <h2>Area Breakdown</h2>
                <span class="panel-note">by transformer type</span>
            </div>
            <div class="panel-body">
                <ul class="split-legend" aria-label="Transformer types">
                    <?php foreach ($splitTypes as $k => $st) {
                        $sum = 0; foreach ($areaRows as $a) { $sum += $a[$k]; }
                        if ($sum === 0 && $k !== 'dist' && $k !== 'bulk' && $k !== 'bd') { continue; } ?>
                    <li><span class="legend-dot <?php echo $st[1]; ?>" aria-hidden="true"></span><?php echo $st[0]; ?></li>
                    <?php } ?>
                </ul>

                <div class="area-rows">
                <?php foreach ($areaRows as $i => $a) {
                    $slot = $areaSlot($a['name'], $i);
                    $tip  = array(); ?>
                    <button type="button" class="area-row area-pick" data-area="<?php echo htmlspecialchars($a['name']); ?>"
                            data-area-id="<?php echo (int)$a['id']; ?>" aria-pressed="false">
                        <span class="area-row-top">
                            <span class="area-row-name"><span class="legend-dot donut-<?php echo $slot; ?>" aria-hidden="true"></span><?php
                                echo htmlspecialchars($a['name']); ?></span>
                            <span class="area-row-n"><?php echo number_format($a['n']); ?></span>
                        </span>
                        <span class="split-bar" style="width:<?php
                            echo max(8, round($pct($a['n'], $areaRows[0]['n']), 1)); ?>%">
                            <?php foreach ($splitTypes as $k => $st) {
                                if ($a[$k] <= 0) { continue; }
                                $tip[] = $st[0] . ' ' . number_format($a[$k]); ?>
                            <span class="split-seg <?php echo $st[1]; ?>" style="width:<?php
                                echo round($pct($a[$k], $a['n']), 2); ?>%"
                                  title="<?php echo htmlspecialchars($st[0] . ': ' . number_format($a[$k])); ?>"></span>
                            <?php } ?>
                        </span>
                        <span class="area-row-sub"><?php echo htmlspecialchars(implode(' · ', $tip)); ?></span>
                    </button>
                <?php } ?>
                </div>
            </div>
        </div>

    </div>
</section>

<script>
/* ---- Transformers by area ------------------------------------------------
   Draws the office map from uva-areas.json, and links the tiles, the
   breakdown rows and the map: choosing an area picks it out everywhere
   and sets the Area filter of the "By CSC" table below. */
(function () {

    var areaCounts = <?php
        $ac = array();
        foreach ($areaRows as $a) { $ac[$a['name']] = $a['n']; }
        echo json_encode($ac, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var cscCounts = <?php
        $cc = array();
        foreach ($stats['csc'] as $c) { $cc[$c['label']] = $c['n']; }
        echo json_encode($cc, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var total = <?php echo (int)$txTotal; ?>;

    var SVG = 'http://www.w3.org/2000/svg';
    var host = document.getElementById('chart-map');
    if (!host) { return; }

    /* Fixed by name, never by rank, and the same table as the PHP above:
       an area keeps its colour whatever the counts do. */
    var SLOTS = { 'Badulla': 's1', 'Diyathalawa': 's2', 'Monaragala': 's3',
                  'Wellawaya': 's4', 'Mahiyanganaya': 's5' };
    function slotFor(name, i) { return SLOTS[name] || ('s' + ((i % 5) + 1)); }

    function node(name, attrs) {
        var n = document.createElementNS(SVG, name);
        for (var k in attrs) { n.setAttribute(k, attrs[k]); }
        return n;
    }

    /* Longitude degrees narrow towards the poles; multiplying by the cosine
       of the middle latitude keeps the locator's shape honest. */
    function projector(bbox, w, h, pad) {
        var lon0 = bbox[0], lon1 = bbox[1], lat0 = bbox[2], lat1 = bbox[3];
        var k  = Math.cos((lat0 + lat1) / 2 * Math.PI / 180);
        var dx = (lon1 - lon0) * k, dy = (lat1 - lat0);
        var s  = Math.min((w - pad * 2) / dx, (h - pad * 2) / dy);
        var ox = (w - dx * s) / 2, oy = (h - dy * s) / 2;
        return function (lon, lat) { return [ox + (lon - lon0) * k * s, oy + (lat1 - lat) * s]; };
    }

    function ringPath(ring, p) {
        var d = '';
        for (var i = 0; i < ring.length; i++) {
            var q = p(ring[i][0], ring[i][1]);
            d += (i ? 'L' : 'M') + q[0].toFixed(1) + ' ' + q[1].toFixed(1);
        }
        return d + 'Z';
    }

    var areaMap = null, nationMap = null, chosen = '';

    function fmt(n) { return Number(n).toLocaleString(); }

    function drawMap() {
        if (!areaMap) { return; }
        host.textContent = '';

        var svg = node('svg', {
            viewBox: '0 0 ' + areaMap.viewBox[0] + ' ' + areaMap.viewBox[1],
            role: 'img',
            'aria-label': 'Map of Uva Province divided into the five CEB areas'
        });
        svg.classList.add('map-svg');

        var tip = document.createElement('div');
        tip.className = 'chart-tip';
        tip.hidden = true;

        function place(e) {
            var b = host.getBoundingClientRect();
            tip.style.left = (e.clientX - b.left) + 'px';
            tip.style.top  = (e.clientY - b.top) + 'px';
        }

        /* The CSCs are the shapes, each in its area's colour, so the five
           areas read as five blocks and the CSC lines stay visible. */
        for (var s = 0; s < (areaMap.csc || []).length; s++) {
            var cs = areaMap.csc[s];
            var g  = node('g', { class: 'map-csc', 'data-area': cs.area });
            for (var q = 0; q < cs.paths.length; q++) {
                g.appendChild(node('path', { d: cs.paths[q], class: 'csc-shape donut-' + slotFor(cs.area, 0) }));
            }
            (function (name, area) {
                var n = cscCounts[name] || 0;
                g.addEventListener('mouseenter', function (e) {
                    tip.textContent = name + ' CSC — ' + fmt(n) + ' transformers · ' + area + ' area';
                    tip.hidden = false; place(e);
                });
                g.addEventListener('mousemove', place);
                g.addEventListener('mouseleave', function () { tip.hidden = true; });
                g.addEventListener('click', function () { choose(chosen === area ? '' : area); });
            })(cs.name, cs.area);
            svg.appendChild(g);
        }

        // Each area's name and count, written over its shapes.
        for (var i = 0; i < areaMap.areas.length; i++) {
            var ar = areaMap.areas[i];
            var lg = node('g', { class: 'map-label', 'data-area': ar.name });
            var t1 = node('text', { x: ar.cx, y: ar.cy - 8, class: 'area-name', 'text-anchor': 'middle' });
            t1.textContent = ar.name;
            var t2 = node('text', { x: ar.cx, y: ar.cy + 44, class: 'area-count', 'text-anchor': 'middle' });
            t2.textContent = fmt(areaCounts[ar.name] || 0);
            lg.appendChild(t1);
            lg.appendChild(t2);
            svg.appendChild(lg);
        }

        host.appendChild(svg);

        // Where Uva sits in Sri Lanka, for anyone who does not know.
        if (nationMap) {
            var iW = 78, iH = 104;
            var ip = projector(nationMap.bbox, iW, iH, 4);
            var inset = node('svg', { viewBox: '0 0 ' + iW + ' ' + iH, 'aria-hidden': 'true' });
            inset.classList.add('map-inset');
            for (var t = 0; t < nationMap.provinces.length; t++) {
                var pv = nationMap.provinces[t];
                for (var u = 0; u < pv.rings.length; u++) {
                    inset.appendChild(node('path', { d: ringPath(pv.rings[u], ip),
                                                     class: pv.uva ? 'inset-uva' : 'inset-other' }));
                }
            }
            host.appendChild(inset);
        }

        host.appendChild(tip);
        mark();
    }

    /* Show the chosen area everywhere: the others fade on the map, and the
       tile and row that match are pressed. */
    function mark() {
        var el = document.querySelectorAll('#chart-map [data-area]');
        for (var i = 0; i < el.length; i++) {
            el[i].classList.toggle('is-dim', chosen !== '' && el[i].getAttribute('data-area') !== chosen);
        }
        var picks = document.querySelectorAll('.area-pick');
        for (var j = 0; j < picks.length; j++) {
            picks[j].setAttribute('aria-pressed', picks[j].getAttribute('data-area') === chosen ? 'true' : 'false');
        }
        host.classList.toggle('has-choice', chosen !== '');
    }

    /* Choose an area, or '' for none, and filter the By CSC table to it —
       once that table has filled in its list of areas. */
    function choose(name) {
        chosen = name;
        mark();
        var sel = document.getElementById('cscx-area');
        if (!sel) { return; }
        var id = '';
        var pick = name ? document.querySelector('.area-pick[data-area="' + name.replace(/"/g, '\\"') + '"]') : null;
        if (pick) { id = pick.getAttribute('data-area-id'); }
        for (var k = 0; k < sel.options.length; k++) {
            if (sel.options[k].value === id) {
                if (sel.value !== id) {
                    sel.value = id;
                    sel.dispatchEvent(new Event('change'));
                }
                break;
            }
        }
    }

    var buttons = document.querySelectorAll('.area-pick');
    for (var b = 0; b < buttons.length; b++) {
        buttons[b].addEventListener('click', function () {
            var a = this.getAttribute('data-area');
            choose(chosen === a ? '' : a);
        });
    }

    // Changing the By CSC table's own Area filter moves the choice too.
    document.addEventListener('change', function (e) {
        if (!e.target || e.target.id !== 'cscx-area') { return; }
        var id = e.target.value, name = '';
        for (var b = 0; b < buttons.length; b++) {
            if (buttons[b].getAttribute('data-area-id') === id) { name = buttons[b].getAttribute('data-area'); }
        }
        if (name !== chosen) { chosen = name; mark(); }
    });

    /* Two files: the office's area boundaries, which are the map, and the
       national outlines, which are only the small locator. */
    fetch('uva-areas.json')
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (m) {
            if (!m || !m.areas) { throw new Error('no area map'); }
            areaMap = m;
            drawMap();
        })
        .catch(function () {
            var f = document.getElementById('map-fallback');
            if (f) { f.textContent = 'The map could not be loaded. The figures beside it are unaffected.'; }
        });

    fetch('uva-map.json')
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (m) {
            if (!m || !m.provinces) { return; }
            nationMap = m;
            if (areaMap) { drawMap(); }
        })
        .catch(function () { /* the locator is a nicety, not the map */ });
})();
</script>
