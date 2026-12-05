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
.pdf-capture .monitor-table { font-size: 10pt !important; }
.pdf-capture .monitor-table th,
.pdf-capture .monitor-table td { border: 1px solid #000 !important; padding: 1px 2px !important; }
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
        <button class="btn btn-success btn-sm" id="btnXls" onclick="exportExcel()">
            <i class="bi bi-file-earmark-excel me-1"></i>Download Excel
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
<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
<script>
function exportExcel() {
    const btn = document.getElementById('btnXls');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Generating…';

    const styleNo    = <?= json_encode(strtoupper($styleNo)) ?>;
    const collName   = <?= json_encode($collName) ?>;
    const posByMkt   = <?= json_encode($posByMarket) ?>;
    const blocks     = <?= json_encode($subconBlocks) ?>;

    const rows = [], merges = [];
    let R = 0;
    function addMerge(r1,c1,r2,c2){ merges.push({s:{r:r1,c:c1},e:{r:r2,c:c2}}); }
    function fmtDate(d){ if(!d) return ''; const dt=new Date(d); return dt.getDate()+'-'+['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][dt.getMonth()]; }
    function num(v){ return v || ''; }

    // ── Info header ──────────────────────────────────────────────
    rows.push(['STYLE #:', styleNo, '', '', 'SUBCON DELIVERY MONITORING GUIDE']); R++;
    rows.push(['CATEGORY:', '', '', '', 'PO # '+[...posByMkt.export,...posByMkt.local].join(', ')]); R++;
    rows.push(['COLLECTION:', collName, '', '', 'EXPORT '+posByMkt.export.join(', ')]); R++;
    rows.push(['', '', '', '', 'LOCAL '+posByMkt.local.join(', ')]); R++;
    rows.push(['', '', '', '', 'BUFFER '+posByMkt.buffer.join(', ')]); R++;
    rows.push(['SEWING DELIVERIES']); R++;

    // ── Per subcon block ─────────────────────────────────────────
    blocks.forEach(block => {
        const expGrns = Object.values(block.grns.export || {});
        const locGrns = Object.values(block.grns.local  || {});
        const bufGrns = Object.values(block.grns.buffer || {});
        const nExp = Math.max(1, expGrns.length);
        const nLoc = Math.max(1, locGrns.length);
        const nBuf = Math.max(1, bufGrns.length);
        const sizes  = block.sizes;
        const matrix = block.matrix;
        const cut    = block.cut;
        const cutTot = cut.export + cut.local + cut.buffer;

        // Column indices
        const C_SC  = 0, C_SZ = 1;
        const C_CE  = 2, C_CL = 3, C_CB = 4, C_CT = 5; // CUT QTY cols
        const C_EXP = 6;                                  // EXPORT GRN cols start
        const C_ETT = C_EXP + nExp;
        const C_EBL = C_ETT + 1;
        const C_ERM = C_EBL + 1;
        const C_LOC = C_ERM + 1;                          // LOCAL GRN cols start
        const C_LTT = C_LOC + nLoc;
        const C_LBL = C_LTT + 1;
        const C_LRM = C_LBL + 1;
        const C_BUF = C_LRM + 1;                          // BUFFER GRN cols start
        const C_BTT = C_BUF + nBuf;
        const C_BBL = C_BTT + 1;
        const C_BRM = C_BBL + 1;
        const C_GR  = C_BRM + 1;
        const C_TB  = C_GR  + 1;
        const TOTAL = C_TB + 1;

        // ── Header row 1 ─────────────────────────────────────────
        const hdr1Row = R;
        const h1 = Array(TOTAL).fill('');
        h1[C_SC]='Name of\nSubcon'; h1[C_SZ]='SIZE';
        h1[C_CE]='CUT QTY';
        h1[C_EXP]='EXPORT'; h1[C_LOC]='LOCAL'; h1[C_BUF]='BUFFER';
        h1[C_GR]='GRAND\nTOTAL'; h1[C_TB]='TOTAL\nBAL';
        rows.push(h1); R++;

        addMerge(hdr1Row, C_SC,  hdr1Row+1, C_SC);       // Subcon rowspan=2
        addMerge(hdr1Row, C_SZ,  hdr1Row+1, C_SZ);       // SIZE rowspan=2
        addMerge(hdr1Row, C_CE,  hdr1Row,   C_CT);       // CUT QTY colspan=4
        addMerge(hdr1Row, C_EXP, hdr1Row,   C_ERM);      // EXPORT colspan=nExp+3
        addMerge(hdr1Row, C_LOC, hdr1Row,   C_LRM);      // LOCAL colspan=nLoc+3
        addMerge(hdr1Row, C_BUF, hdr1Row,   C_BRM);      // BUFFER colspan=nBuf+3
        addMerge(hdr1Row, C_GR,  hdr1Row+1, C_GR);       // GRAND TOTAL rowspan=2
        addMerge(hdr1Row, C_TB,  hdr1Row+1, C_TB);       // TOTAL BAL rowspan=2

        // ── Header row 2 ─────────────────────────────────────────
        const h2 = Array(TOTAL).fill('');
        h2[C_CE]='EXP\nORT'; h2[C_CL]='LOC\nAL'; h2[C_CB]='BUF\nFER'; h2[C_CT]='TOT\nAL';
        if (expGrns.length) expGrns.forEach((g,i)=>{ h2[C_EXP+i]=g.code+'\n'+fmtDate(g.date); });
        else h2[C_EXP]='—';
        h2[C_ETT]='TOT\nAL'; h2[C_EBL]='BAL.'; h2[C_ERM]='REMARKS';
        if (locGrns.length) locGrns.forEach((g,i)=>{ h2[C_LOC+i]=g.code+'\n'+fmtDate(g.date); });
        else h2[C_LOC]='—';
        h2[C_LTT]='TOT\nAL'; h2[C_LBL]='BAL.'; h2[C_LRM]='REMARKS';
        if (bufGrns.length) bufGrns.forEach((g,i)=>{ h2[C_BUF+i]=g.code+'\n'+fmtDate(g.date); });
        else h2[C_BUF]='—';
        h2[C_BTT]='TOT\nAL'; h2[C_BBL]='BAL.'; h2[C_BRM]='REMARKS';
        rows.push(h2); R++;

        // ── Compute AL totals ─────────────────────────────────────
        const alEB={}, alLB={}, alBB={};
        let alET=0, alLT=0, alBT=0;
        sizes.forEach(sz => {
            expGrns.forEach(g=>{ const q=+(matrix[sz]?.export?.[g.grn_id]??0); alEB[g.grn_id]=(alEB[g.grn_id]||0)+q; alET+=q; });
            locGrns.forEach(g=>{ const q=+(matrix[sz]?.local?.[g.grn_id]??0);  alLB[g.grn_id]=(alLB[g.grn_id]||0)+q; alLT+=q; });
            bufGrns.forEach(g=>{ const q=+(matrix[sz]?.buffer?.[g.grn_id]??0); alBB[g.grn_id]=(alBB[g.grn_id]||0)+q; alBT+=q; });
        });
        const alEBal=cut.export-alET, alLBal=cut.local-alLT, alBBal=cut.buffer-alBT;
        const alGrand=alET+alLT+alBT, alBal=cutTot-alGrand;
        function status(bal,tot){ return bal===0&&tot>0?'CLEARED':tot===0?'':(bal<0?'EXCESS '+Math.abs(bal):bal+' LACKING'); }

        // ── Size data rows ────────────────────────────────────────
        const szRowStart = R;
        sizes.forEach((sz, i) => {
            const r = Array(TOTAL).fill('');
            if (i===0) r[C_SC] = block.name;
            r[C_SZ]=sz; r[C_CE]='—'; r[C_CL]='—'; r[C_CB]='—'; r[C_CT]='—';
            let eT=0,lT=0,bT=0;
            expGrns.forEach((g,gi)=>{ const q=+(matrix[sz]?.export?.[g.grn_id]??0); r[C_EXP+gi]=num(q); eT+=q; });
            if(!expGrns.length) r[C_EXP]='';
            r[C_ETT]=num(eT); r[C_EBL]=''; r[C_ERM]='';
            locGrns.forEach((g,gi)=>{ const q=+(matrix[sz]?.local?.[g.grn_id]??0);  r[C_LOC+gi]=num(q); lT+=q; });
            if(!locGrns.length) r[C_LOC]='';
            r[C_LTT]=num(lT); r[C_LBL]=''; r[C_LRM]='';
            bufGrns.forEach((g,gi)=>{ const q=+(matrix[sz]?.buffer?.[g.grn_id]??0); r[C_BUF+gi]=num(q); bT+=q; });
            if(!bufGrns.length) r[C_BUF]='';
            r[C_BTT]=num(bT); r[C_BBL]=''; r[C_BRM]='';
            r[C_GR]=num(eT+lT+bT); r[C_TB]='';
            rows.push(r); R++;
        });
        // Merge subcon name across all size + AL rows
        addMerge(szRowStart, C_SC, szRowStart+sizes.length, C_SC);

        // ── AL totals row ─────────────────────────────────────────
        const al = Array(TOTAL).fill('');
        al[C_SZ]='AL';
        al[C_CE]=num(cut.export); al[C_CL]=num(cut.local); al[C_CB]=num(cut.buffer); al[C_CT]=num(cutTot);
        expGrns.forEach((g,gi)=>{ al[C_EXP+gi]=num(alEB[g.grn_id]||0); });
        if(!expGrns.length) al[C_EXP]='';
        al[C_ETT]=num(alET); al[C_EBL]=alEBal; al[C_ERM]=status(alEBal,alET);
        locGrns.forEach((g,gi)=>{ al[C_LOC+gi]=num(alLB[g.grn_id]||0); });
        if(!locGrns.length) al[C_LOC]='';
        al[C_LTT]=num(alLT); al[C_LBL]=alLBal; al[C_LRM]=status(alLBal,alLT);
        bufGrns.forEach((g,gi)=>{ al[C_BUF+gi]=num(alBB[g.grn_id]||0); });
        if(!bufGrns.length) al[C_BUF]='';
        al[C_BTT]=num(alBT); al[C_BBL]=alBBal; al[C_BRM]=status(alBBal,alBT);
        al[C_GR]=alGrand; al[C_TB]=alBal;
        rows.push(al); R++;

        rows.push(Array(TOTAL).fill('')); R++; // blank separator
    });

    const ws = XLSX.utils.aoa_to_sheet(rows);
    ws['!merges'] = merges;
    const colW = Array(40).fill({wch:9});
    colW[0]={wch:16}; colW[1]={wch:5};
    ws['!cols'] = colW;

    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, 'Subcon Monitoring');
    XLSX.writeFile(wb, 'subcon-monitoring-'+styleNo+'.xlsx');

    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-file-earmark-excel me-1"></i>Download Excel';
}

function exportPdf() {
    const btn = document.getElementById('btnPdf');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Generating…';

    const style = <?= json_encode(strtoupper($styleNo)) ?>;
    const original = document.getElementById('monitorReport');

    // Off-screen container — no width constraint so clone renders at natural width
    const wrap = document.createElement('div');
    wrap.style.cssText = 'position:fixed;left:-9999px;top:0;background:#fff;padding:0;margin:0;overflow:visible;';
    document.body.appendChild(wrap);

    const clone = original.cloneNode(true);
    clone.classList.add('pdf-capture');
    wrap.appendChild(clone);

    // Allow one layout tick so browser computes natural widths
    setTimeout(function() {
        const captureW = clone.scrollWidth;

        html2pdf().set({
            margin:     [4, 3, 4, 3],
            filename:   'subcon-monitoring-' + style + '.pdf',
            image:      { type: 'jpeg', quality: 0.98 },
            html2canvas:{
                scale:       2,
                useCORS:     true,
                logging:     false,
                windowWidth: captureW,
                scrollX:     0,
                scrollY:     0
            },
            jsPDF:      { unit: 'mm', format: 'a4', orientation: 'landscape' }
        }).from(clone).save().then(function() {
            document.body.removeChild(wrap);
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-file-earmark-pdf me-1"></i>Download PDF';
        });
    }, 200);
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
