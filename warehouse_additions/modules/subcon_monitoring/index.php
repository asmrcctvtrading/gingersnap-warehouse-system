<?php
require_once __DIR__ . '/../../config/config.php';
requireLogin();

$db       = getDB();
$style    = trim($_GET['style']  ?? '');
$scFilter = trim($_GET['subcon'] ?? '');
$searched = $style !== '';

$reportData   = null;
$styleNo      = '';
$collName     = '';
$posByMarket  = ['export' => [], 'local' => [], 'buffer' => []];
$subconBlocks = []; // ordered array of subcon data for rendering

if ($searched) {
    $where  = ["po.style_no LIKE :style", "po.status IN ('NEW','WIP','COMPLETED')"];
    $params = [':style' => '%' . $style . '%'];
    if ($scFilter !== '') { $where[] = 'sc.subcon_name LIKE :sc'; $params[':sc'] = '%' . $scFilter . '%'; }

    $stPOs = $db->prepare("
        SELECT po.po_id, po.po_number, po.po_number_alias, po.po_qty,
               po.market_type, po.export_destination, po.status, po.style_no,
               sc.subcon_id, sc.subcon_name,
               c.collection_name
        FROM purchase_orders po
        LEFT JOIN subcons sc ON sc.subcon_id = po.subcon_id
        LEFT JOIN collections c ON c.collection_id = po.collection_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY sc.subcon_name ASC, po.market_type ASC
    ");
    $stPOs->execute($params);
    $pos = $stPOs->fetchAll();

    if ($pos) {
        $styleNo = $pos[0]['style_no'];
        foreach ($pos as $p) { if ($p['collection_name']) { $collName = $p['collection_name']; break; } }

        // Classify each PO market
        $allPoIds   = [];
        $scPoMap    = []; // scId → {name, cut_exp, cut_loc, cut_buf, po_numbers_exp, po_numbers_loc}
        foreach ($pos as $po) {
            $allPoIds[] = $po['po_id'];
            $scId   = $po['subcon_id'] ?? 0;
            $scName = $po['subcon_name'] ?? '(No Subcon)';
            $mkt    = $po['market_type'] === 'export' ? 'export' : 'local';

            if (!isset($scPoMap[$scId])) {
                $scPoMap[$scId] = ['name' => $scName, 'cut' => ['export'=>0,'local'=>0,'buffer'=>0], 'po_nos' => ['export'=>[],'local'=>[],'buffer'=>[]]];
            }
            $scPoMap[$scId]['cut'][$mkt]  += (int)$po['po_qty'];
            $pno = $po['po_number_alias'] ?: $po['po_number'];
            if (!in_array($pno, $scPoMap[$scId]['po_nos'][$mkt])) $scPoMap[$scId]['po_nos'][$mkt][] = $pno;

            // Global PO list for header
            if (!in_array($pno, $posByMarket[$mkt])) $posByMarket[$mkt][] = $pno;
        }

        // Get GRNs for these POs (use PO's subcon_id via join)
        $ph    = implode(',', array_fill(0, count($allPoIds), '?'));
        $stG   = $db->prepare("
            SELECT g.grn_id, g.grn_code, g.grn_date, g.po_id,
                   po.subcon_id, po.market_type
            FROM grn g
            INNER JOIN purchase_orders po ON po.po_id = g.po_id
            WHERE g.po_id IN ({$ph})
              AND g.status IN ('COMPLETED','RECEIVED','QC_IN_PROGRESS')
            ORDER BY g.grn_date ASC, g.grn_id ASC
        ");
        $stG->execute($allPoIds);
        $grns = $stG->fetchAll();

        // Get GRN items
        $grnSizeQty = []; // grn_id → size → qty
        if ($grns) {
            $grnIds = array_column($grns, 'grn_id');
            $giPh   = implode(',', array_fill(0, count($grnIds), '?'));
            $stI    = $db->prepare("
                SELECT gi.grn_id,
                       COALESCE(NULLIF(TRIM(gi.size),''), '—') AS size,
                       SUM(gi.qty_received) AS qty
                FROM grn_items gi
                WHERE gi.grn_id IN ({$giPh})
                GROUP BY gi.grn_id, gi.size
            ");
            $stI->execute($grnIds);
            foreach ($stI->fetchAll() as $gi) {
                $grnSizeQty[$gi['grn_id']][$gi['size']] = (int)$gi['qty'];
            }
        }

        // Build per-subcon blocks
        foreach ($scPoMap as $scId => $sc) {
            // Collect GRNs for this subcon, split by market
            $scGrns = ['export' => [], 'local' => [], 'buffer' => []];
            $matrix = []; // size → market → grn_id → qty
            $sizes  = [];

            foreach ($grns as $g) {
                if ((int)($g['subcon_id'] ?? 0) !== (int)$scId) continue;
                $mkt = $g['market_type'] === 'export' ? 'export' : 'local';
                $gid = $g['grn_id'];

                // Add GRN to market list (deduplicate)
                if (!isset($scGrns[$mkt][$gid])) {
                    $scGrns[$mkt][$gid] = ['grn_id' => $gid, 'code' => $g['grn_code'], 'date' => $g['grn_date']];
                }

                foreach ($grnSizeQty[$gid] ?? [] as $sz => $qty) {
                    $matrix[$sz][$mkt][$gid] = ($matrix[$sz][$mkt][$gid] ?? 0) + $qty;
                    if (!in_array($sz, $sizes)) $sizes[] = $sz;
                }
            }

            // Sort sizes (try numeric-aware sort)
            usort($sizes, function($a, $b) {
                $order = ['NB'=>0,'0M'=>1,'3M'=>2,'6M'=>3,'9M'=>4,'12M'=>5,'18M'=>6,'24M'=>7,'2Y'=>8,'3Y'=>9,'4Y'=>10,'5Y'=>11,'6Y'=>12];
                $oa = $order[$a] ?? 99;
                $ob = $order[$b] ?? 99;
                return $oa !== $ob ? $oa - $ob : strcmp($a, $b);
            });

            $subconBlocks[] = [
                'id'     => $scId,
                'name'   => $sc['name'],
                'cut'    => $sc['cut'],
                'po_nos' => $sc['po_nos'],
                'grns'   => $scGrns,
                'matrix' => $matrix,
                'sizes'  => $sizes,
            ];
        }
    }
}

$pageTitle = 'Subcon Delivery Monitoring';
include __DIR__ . '/../../includes/header.php';
?>
<style>
/* ── Print: match physical form layout ───────────────────────── */
@media print {
    @page { size: A4 landscape; margin: 8mm; }
    #gwRail, .top, .tabbar, #gwLayers, .toasts,
    .search-card, .no-print { display: none !important; }
    .shell { padding: 0 !important; }
    main  { padding: 0 !important; }
    body, .shell, main { background: #fff !important; color: #000 !important; }
    .monitor-wrap { color: #000 !important; }
    .form-header { border: 1px solid #000; padding: 4px 8px; margin-bottom: 4px; }
    .form-header table { width: 100%; font-size: 8pt; }
    .form-title { font-size: 10pt; font-weight: 900; text-align: right; }
    .sewing-label { font-size: 9pt; font-weight: bold; color: #cc0000; margin: 4px 0 2px; }
    .subcon-block { margin-bottom: 8px; }
    .monitor-table { font-size: 7pt; border-collapse: collapse; width: 100%; }
    .monitor-table th, .monitor-table td { border: 1px solid #000; padding: 1px 2px; text-align: center; }
    .monitor-table th { font-weight: bold; background: none !important; color: #000 !important; }
    .grp-cut    { color: #000 !important; background: none !important; }
    .grp-export { color: #cc0000 !important; font-weight: bold; }
    .grp-local  { color: #cc0000 !important; font-weight: bold; }
    .grp-buffer { color: #cc0000 !important; font-weight: bold; }
    .row-al td  { font-weight: bold; border-top: 2px solid #000; }
    .subcon-cell { font-weight: bold; writing-mode: vertical-rl; transform: rotate(180deg); padding: 4px 1px !important; }
    .cleared { color: #cc0000; font-weight: bold; }
}
/* ── PDF export overrides (applied via JS before capture) ───── */
.pdf-capture, .pdf-capture * { color: #000 !important; background: #fff !important; }
.pdf-capture .monitor-table { font-size: 6pt !important; }
.pdf-capture .monitor-table th,
.pdf-capture .monitor-table td { border: 1px solid #000 !important; padding: 0 1px !important; min-width: 0 !important; }
.pdf-capture .grp-export th { color: #cc0000 !important; }
.pdf-capture .grp-local  th { color: #cc0000 !important; }
.pdf-capture .grp-buffer th { color: #cc0000 !important; }
.pdf-capture .sewing-label  { color: #cc0000 !important; font-size: 8pt !important; }
.pdf-capture .cleared       { color: #cc0000 !important; }
.pdf-capture .form-header   { border: 1px solid #000 !important; font-size: 7.5pt !important; }
.pdf-capture .form-title    { font-size: 9pt !important; }
.pdf-capture .row-al td     { border-top: 2px solid #000 !important; font-weight: bold !important; }
.pdf-capture .subcon-block  { margin-bottom: 4px !important; }
.pdf-capture .col-rem       { display: none !important; }

/* ── Screen styles ───────────────────────────────────────────── */
@media screen {
    .form-header { background: var(--surface-raised, #1e1e1e); border-radius: 6px; padding: 12px 16px; margin-bottom: 12px; }
    .form-title { font-size: 1rem; font-weight: 700; }
    .sewing-label { font-size: .85rem; font-weight: 700; color: #e06060; margin: 10px 0 4px; }
    .subcon-block { margin-bottom: 24px; }
    .monitor-table { font-size: .75rem; border-collapse: collapse; width: 100%; }
    .monitor-table th, .monitor-table td { border: 1px solid rgba(255,255,255,.12); padding: 3px 5px; text-align: center; white-space: nowrap; }
    .monitor-table thead th { background: rgba(255,255,255,.07); }
    .grp-export th { color: #f28b82; }
    .grp-local  th { color: #81c995; }
    .grp-buffer th { color: #aecbfa; }
    .row-al td  { font-weight: 700; border-top: 2px solid rgba(255,255,255,.3); }
    .subcon-cell { font-weight: 700; min-width: 60px; }
    .cleared { color: #e06060; font-weight: 700; }
}
</style>

<!-- ── Page header ─────────────────────────────────────────── -->
<div class="d-flex justify-content-between align-items-center mb-3 no-print">
    <h5 class="mb-0"><i class="bi bi-clipboard2-check me-1"></i>Subcon Delivery Monitoring</h5>
    <?php if ($subconBlocks): ?>
    <div class="d-flex gap-2">
        <button class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print
        </button>
        <button class="btn btn-danger btn-sm" id="btnPdf" onclick="exportPdf()">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
    </div>
    <?php endif; ?>
</div>

<!-- ── Search ──────────────────────────────────────────────── -->
<form method="get" class="card border-0 shadow-sm p-3 mb-3 search-card no-print">
    <div class="row g-2 align-items-end">
        <div class="col-sm-4">
            <label class="form-label small mb-1">Style Number</label>
            <input type="text" name="style" class="form-control form-control-sm"
                   value="<?= h($style) ?>" placeholder="e.g. IGSHB0052" required>
        </div>
        <div class="col-sm-4">
            <label class="form-label small mb-1">Subcontractor (optional)</label>
            <input type="text" name="subcon" class="form-control form-control-sm"
                   value="<?= h($scFilter) ?>" placeholder="Leave blank for all">
        </div>
        <div class="col-sm-4 d-flex gap-1">
            <button type="submit" class="btn btn-dark btn-sm flex-grow-1"><i class="bi bi-search me-1"></i>Search</button>
            <a href="index.php" class="btn btn-outline-secondary btn-sm">Clear</a>
        </div>
    </div>
</form>

<?php if (!$searched): ?>
<div class="text-center text-muted py-5 no-print">
    <i class="bi bi-clipboard2-check fs-1 d-block mb-2"></i>
    Enter a style number to generate the monitoring guide.
</div>
<?php elseif (!$subconBlocks): ?>
<div class="text-center text-muted py-5 no-print">
    No POs found for style <strong><?= h($style) ?></strong>.
</div>
<?php else: ?>

<div class="monitor-wrap" id="monitorReport">

<!-- ── Form header (matches physical form top section) ─────── -->
<div class="form-header">
    <table>
        <tr>
            <td style="width:120px; border:1px solid currentColor; padding:8px; text-align:center; font-size:.7rem; color:gray; vertical-align:middle">
                PHOTO
            </td>
            <td style="padding-left:16px; vertical-align:top; width:220px">
                <div style="font-size:.7rem; line-height:1.8">
                    <strong>STYLE #:</strong> <?= h(strtoupper($styleNo)) ?><br>
                    <strong>CATEGORY:</strong><br>
                    <strong>COLLECTION NAME:</strong> <?= h($collName) ?>
                </div>
            </td>
            <td style="text-align:right; vertical-align:top; padding-left:16px">
                <div class="form-title">SUBCON DELIVERY MONITORING GUIDE</div>
                <div style="font-size:.7rem; line-height:2; text-align:right; margin-top:4px">
                    <strong>PO #</strong> <?= h(implode(', ', array_merge($posByMarket['export'], $posByMarket['local']))) ?><br>
                    <strong>EXPORT</strong> <?= h(implode(', ', $posByMarket['export'])) ?><br>
                    <strong>LOCAL</strong> <?= h(implode(', ', $posByMarket['local'])) ?><br>
                    <strong>BUFFER</strong> <?= h(implode(', ', $posByMarket['buffer'])) ?>
                </div>
            </td>
        </tr>
    </table>
</div>

<div class="sewing-label">SEWING DELIVERIES</div>

<?php foreach ($subconBlocks as $sc):
    $expGrns = array_values($sc['grns']['export']);
    $locGrns = array_values($sc['grns']['local']);
    $bufGrns = array_values($sc['grns']['buffer']);
    $sizes   = $sc['sizes'];
    $matrix  = $sc['matrix'];
    $cutExp  = $sc['cut']['export'];
    $cutLoc  = $sc['cut']['local'];
    $cutBuf  = $sc['cut']['buffer'];
    $cutTot  = $cutExp + $cutLoc + $cutBuf;

    // Col counts
    $nExp = max(1, count($expGrns));
    $nLoc = max(1, count($locGrns));
    $nBuf = max(1, count($bufGrns));
    // Each market group: N batch cols + TOT + BAL + REMARKS = N+3
    $totalCols = 2 + 4 + ($nExp+3) + ($nLoc+3) + ($nBuf+3) + 2;

    // AL row: sums per batch column
    $alExpBatch = []; // grn_id → total qty across all sizes
    $alLocBatch = [];
    $alBufBatch = [];
    $alExpTotal = 0; $alLocTotal = 0; $alBufTotal = 0;
    foreach ($sizes as $sz) {
        foreach ($expGrns as $g) { $q = $matrix[$sz]['export'][$g['grn_id']] ?? 0; $alExpBatch[$g['grn_id']] = ($alExpBatch[$g['grn_id']] ?? 0) + $q; $alExpTotal += $q; }
        foreach ($locGrns as $g) { $q = $matrix[$sz]['local'][$g['grn_id']]  ?? 0; $alLocBatch[$g['grn_id']] = ($alLocBatch[$g['grn_id']] ?? 0) + $q; $alLocTotal += $q; }
        foreach ($bufGrns as $g) { $q = $matrix[$sz]['buffer'][$g['grn_id']] ?? 0; $alBufBatch[$g['grn_id']] = ($alBufBatch[$g['grn_id']] ?? 0) + $q; $alBufTotal += $q; }
    }
    $alExpBal = $cutExp - $alExpTotal;
    $alLocBal = $cutLoc - $alLocTotal;
    $alBufBal = $cutBuf - $alBufTotal;
    $alGrand  = $alExpTotal + $alLocTotal + $alBufTotal;
    $alBal    = $cutTot - $alGrand;
?>
<div class="subcon-block">
<div class="table-responsive">
<table class="monitor-table">
<thead>
    <tr>
        <th rowspan="2" style="min-width:50px">Name of<br>Subcon</th>
        <th rowspan="2">SIZE</th>
        <!-- CUT QTY -->
        <th colspan="4" class="grp-cut">CUT QTY</th>
        <!-- EXPORT -->
        <th colspan="<?= $nExp+3 ?>" class="grp-export" style="color:#f28b82">EXPORT</th>
        <!-- LOCAL -->
        <th colspan="<?= $nLoc+3 ?>" class="grp-local" style="color:#81c995">LOCAL</th>
        <!-- BUFFER -->
        <th colspan="<?= $nBuf+3 ?>" class="grp-buffer" style="color:#aecbfa">BUFFER</th>
        <th rowspan="2">GRAND<br>TOTAL</th>
        <th rowspan="2">TOTAL<br>BAL</th>
    </tr>
    <tr>
        <!-- CUT QTY sub-headers -->
        <th>EXP<br>ORT</th><th>LOC<br>AL</th><th>BUF<br>FER</th><th>TOT<br>AL</th>
        <!-- EXPORT batch headers -->
        <?php foreach ($expGrns as $g): ?>
        <th><?= h($g['code']) ?><br><span style="font-size:.65rem"><?= date('j-M', strtotime($g['date'])) ?></span></th>
        <?php endforeach; ?>
        <?php if (!$expGrns): ?><th>—</th><?php endif; ?>
        <th>TOT<br>AL</th><th>BAL.</th><th class="col-rem" style="min-width:60px">REMARKS</th>
        <!-- LOCAL batch headers -->
        <?php foreach ($locGrns as $g): ?>
        <th><?= h($g['code']) ?><br><span style="font-size:.65rem"><?= date('j-M', strtotime($g['date'])) ?></span></th>
        <?php endforeach; ?>
        <?php if (!$locGrns): ?><th>—</th><?php endif; ?>
        <th>TOT<br>AL</th><th>BAL.</th><th class="col-rem" style="min-width:60px">REMARKS</th>
        <!-- BUFFER batch headers -->
        <?php foreach ($bufGrns as $g): ?>
        <th><?= h($g['code']) ?><br><span style="font-size:.65rem"><?= date('j-M', strtotime($g['date'])) ?></span></th>
        <?php endforeach; ?>
        <?php if (!$bufGrns): ?><th>—</th><?php endif; ?>
        <th>TOT<br>AL</th><th>BAL.</th><th class="col-rem" style="min-width:60px">REMARKS</th>
    </tr>
</thead>
<tbody>
<?php foreach ($sizes as $i => $sz):
    $expRowTotal = 0; foreach ($expGrns as $g) { $expRowTotal += $matrix[$sz]['export'][$g['grn_id']] ?? 0; }
    $locRowTotal = 0; foreach ($locGrns as $g) { $locRowTotal += $matrix[$sz]['local'][$g['grn_id']]  ?? 0; }
    $bufRowTotal = 0; foreach ($bufGrns as $g) { $bufRowTotal += $matrix[$sz]['buffer'][$g['grn_id']] ?? 0; }
    $grandRow = $expRowTotal + $locRowTotal + $bufRowTotal;
    // Balance per size (no per-size cut qty in DB, leave blank)
?>
<tr>
    <?php if ($i === 0): ?>
    <td rowspan="<?= count($sizes) + 1 ?>" class="subcon-cell"><?= h($sc['name']) ?></td>
    <?php endif; ?>
    <td class="fw-semibold"><?= h($sz) ?></td>
    <!-- CUT QTY per size (not in DB) -->
    <td class="text-muted">—</td><td class="text-muted">—</td><td class="text-muted">—</td><td class="text-muted">—</td>
    <!-- EXPORT batches -->
    <?php foreach ($expGrns as $g): $q = $matrix[$sz]['export'][$g['grn_id']] ?? 0; ?>
    <td><?= $q > 0 ? number_format($q) : '' ?></td>
    <?php endforeach; ?>
    <?php if (!$expGrns): ?><td></td><?php endif; ?>
    <td><?= $expRowTotal > 0 ? number_format($expRowTotal) : '' ?></td>
    <td></td><td class="col-rem"></td>
    <!-- LOCAL batches -->
    <?php foreach ($locGrns as $g): $q = $matrix[$sz]['local'][$g['grn_id']] ?? 0; ?>
    <td><?= $q > 0 ? number_format($q) : '' ?></td>
    <?php endforeach; ?>
    <?php if (!$locGrns): ?><td></td><?php endif; ?>
    <td><?= $locRowTotal > 0 ? number_format($locRowTotal) : '' ?></td>
    <td></td><td class="col-rem"></td>
    <!-- BUFFER batches -->
    <?php foreach ($bufGrns as $g): $q = $matrix[$sz]['buffer'][$g['grn_id']] ?? 0; ?>
    <td><?= $q > 0 ? number_format($q) : '' ?></td>
    <?php endforeach; ?>
    <?php if (!$bufGrns): ?><td></td><?php endif; ?>
    <td><?= $bufRowTotal > 0 ? number_format($bufRowTotal) : '' ?></td>
    <td></td><td class="col-rem"></td>
    <!-- GRAND -->
    <td><?= $grandRow > 0 ? number_format($grandRow) : '' ?></td>
    <td></td>
</tr>
<?php endforeach; ?>

<!-- AL totals row -->
<tr class="row-al">
    <td class="fw-bold">AL</td>
    <!-- CUT QTY totals (from PO qty) -->
    <td><?= $cutExp > 0 ? number_format($cutExp) : '' ?></td>
    <td><?= $cutLoc > 0 ? number_format($cutLoc) : '' ?></td>
    <td><?= $cutBuf > 0 ? number_format($cutBuf) : '' ?></td>
    <td><?= $cutTot > 0 ? number_format($cutTot) : '' ?></td>
    <!-- EXPORT batch totals -->
    <?php foreach ($expGrns as $g): $q = $alExpBatch[$g['grn_id']] ?? 0; ?>
    <td><?= $q > 0 ? number_format($q) : '' ?></td>
    <?php endforeach; ?>
    <?php if (!$expGrns): ?><td></td><?php endif; ?>
    <td><?= $alExpTotal > 0 ? number_format($alExpTotal) : '' ?></td>
    <td><?= $alExpBal !== 0 ? number_format($alExpBal) : '0' ?></td>
    <td class="cleared col-rem"><?= $alExpBal === 0 && $alExpTotal > 0 ? 'CLEARED' : ($alExpTotal === 0 ? '' : ($alExpBal < 0 ? 'EXCESS '.number_format(abs($alExpBal)) : number_format($alExpBal).' LACKING')) ?></td>
    <!-- LOCAL batch totals -->
    <?php foreach ($locGrns as $g): $q = $alLocBatch[$g['grn_id']] ?? 0; ?>
    <td><?= $q > 0 ? number_format($q) : '' ?></td>
    <?php endforeach; ?>
    <?php if (!$locGrns): ?><td></td><?php endif; ?>
    <td><?= $alLocTotal > 0 ? number_format($alLocTotal) : '' ?></td>
    <td><?= $alLocBal !== 0 ? number_format($alLocBal) : '0' ?></td>
    <td class="cleared col-rem"><?= $alLocBal === 0 && $alLocTotal > 0 ? 'CLEARED' : ($alLocTotal === 0 ? '' : ($alLocBal < 0 ? 'EXCESS '.number_format(abs($alLocBal)) : number_format($alLocBal).' LACKING')) ?></td>
    <!-- BUFFER batch totals -->
    <?php foreach ($bufGrns as $g): $q = $alBufBatch[$g['grn_id']] ?? 0; ?>
    <td><?= $q > 0 ? number_format($q) : '' ?></td>
    <?php endforeach; ?>
    <?php if (!$bufGrns): ?><td></td><?php endif; ?>
    <td><?= $alBufTotal > 0 ? number_format($alBufTotal) : '' ?></td>
    <td><?= $alBufBal !== 0 ? number_format($alBufBal) : '0' ?></td>
    <td class="cleared col-rem"><?= $alBufBal === 0 && $alBufTotal > 0 ? 'CLEARED' : ($alBufTotal === 0 ? '' : ($alBufBal < 0 ? 'EXCESS '.number_format(abs($alBufBal)) : number_format($alBufBal).' LACKING')) ?></td>
    <!-- GRAND -->
    <td><?= number_format($alGrand) ?></td>
    <td class="<?= $alBal < 0 ? 'text-danger' : ($alBal === 0 && $alGrand > 0 ? 'cleared' : '') ?>"><?= number_format($alBal) ?></td>
</tr>
</tbody>
</table>
</div>
<!-- Subcon name label below table (like physical form bottom label) -->
<div class="d-flex gap-4 mt-1 small text-muted" style="font-size:.7rem">
    <?php if ($sc['grns']['export']): ?>
    <span><?php foreach ($expGrns as $g): ?><?= h($g['code']) ?> <?php endforeach; ?></span>
    <?php endif; ?>
    <?php if ($sc['grns']['local']): ?>
    <span><?php foreach ($locGrns as $g): ?><?= h($g['code']) ?> <?php endforeach; ?></span>
    <?php endif; ?>
    <?php
    $remarkParts = [];
    if ($alBal > 0) $remarkParts[] = number_format($alBal) . ' PCS. LACKING';
    if ($alBal < 0) $remarkParts[] = number_format(abs($alBal)) . ' PCS. EXCESS';
    if ($remarkParts): ?><span class="cleared fw-bold"><?= implode(' / ', $remarkParts) ?></span><?php endif; ?>
</div>
</div>
<?php endforeach; ?>

</div><!-- .monitor-wrap -->
<?php endif; ?>

<?php if ($subconBlocks): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
function exportPdf() {
    const btn = document.getElementById('btnPdf');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Generating…';

    const el = document.getElementById('monitorReport');
    const style = <?= json_encode(strtoupper($styleNo)) ?>;

    el.classList.add('pdf-capture');

    // Capture full scroll width so wide tables aren't clipped
    const fullWidth = el.scrollWidth;

    html2pdf().set({
        margin:     [4, 3, 4, 3],
        filename:   'subcon-monitoring-' + style + '.pdf',
        image:      { type: 'jpeg', quality: 0.98 },
        html2canvas:{
            scale:       2,
            useCORS:     true,
            logging:     false,
            windowWidth: fullWidth,
            scrollX:     0,
            scrollY:     -window.scrollY
        },
        jsPDF:      { unit: 'mm', format: 'a4', orientation: 'landscape' }
    }).from(el).save().then(function() {
        el.classList.remove('pdf-capture');
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-file-earmark-pdf me-1"></i>Download PDF';
    });
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
