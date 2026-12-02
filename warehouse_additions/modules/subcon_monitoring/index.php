<?php
require_once __DIR__ . '/../../config/config.php';
requireLogin();

$db     = getDB();
$style  = trim($_GET['style'] ?? '');
$scFilter = trim($_GET['subcon'] ?? '');
$searched = $style !== '';

$bySubcon = [];

if ($searched) {
    $where  = ['po.style_no LIKE :style', "po.status IN ('NEW','WIP','COMPLETED')"];
    $params = [':style' => '%' . $style . '%'];

    if ($scFilter !== '') {
        $where[]          = 'sc.subcon_name LIKE :sc';
        $params[':sc']    = '%' . $scFilter . '%';
    }

    $whereSQL = implode(' AND ', $where);

    $stPOs = $db->prepare("
        SELECT po.po_id, po.po_number, po.po_number_alias, po.po_qty,
               po.market_type, po.export_destination, po.status,
               po.style_no,
               sc.subcon_id, sc.subcon_name
        FROM purchase_orders po
        LEFT JOIN subcons sc ON sc.subcon_id = po.subcon_id
        WHERE {$whereSQL}
        ORDER BY sc.subcon_name ASC, po.market_type ASC, po.export_destination ASC
    ");
    $stPOs->execute($params);
    $pos = $stPOs->fetchAll();

    $poIds = array_column($pos, 'po_id');
    $grnsByPo = [];

    if ($poIds) {
        $ph  = implode(',', array_fill(0, count($poIds), '?'));
        $stG = $db->prepare("
            SELECT g.grn_id, g.grn_code, g.grn_date, g.po_id,
                   COALESCE(gi.size, '—') AS size,
                   SUM(gi.qty_received)   AS size_qty
            FROM grn g
            LEFT JOIN grn_items gi ON gi.grn_id = g.grn_id
            WHERE g.po_id IN ({$ph})
              AND g.status IN ('COMPLETED','RECEIVED','QC_IN_PROGRESS')
            GROUP BY g.grn_id, gi.size
            ORDER BY g.grn_date ASC, g.grn_id ASC
        ");
        $stG->execute($poIds);

        foreach ($stG->fetchAll() as $gr) {
            $grnsByPo[$gr['po_id']][$gr['grn_id']][] = $gr;
        }
    }

    foreach ($pos as $po) {
        $scId   = $po['subcon_id'] ?? 0;
        $scName = $po['subcon_name'] ?? '(No Subcon)';
        if (!isset($bySubcon[$scId])) {
            $bySubcon[$scId] = ['name' => $scName, 'pos' => []];
        }
        $po['_market'] = $po['export_destination'] ?? ($po['market_type'] === 'local' ? 'LOCAL' : 'EXPORT');
        $po['_grns']   = $grnsByPo[$po['po_id']] ?? [];
        $bySubcon[$scId]['pos'][] = $po;
    }
}

$pageTitle = 'Subcon Delivery Monitoring';
include __DIR__ . '/../../includes/header.php';
?>
<style media="print">
    @page { size: A4 landscape; margin: 10mm; }
    #gwRail, .top, .tabbar, #gwLayers, .toasts,
    .search-card, .print-btn-wrap { display: none !important; }
    .shell { padding: 0 !important; }
    main  { padding: 0 !important; }
    body  { background: #fff !important; color: #000 !important; }
    .monitor-table { font-size: 8pt; }
    .monitor-table th, .monitor-table td { border: 1px solid #000 !important; padding: 2px 4px !important; }
    .badge { border: 1px solid #000; color: #000 !important; background: none !important; }
    .subcon-header { font-size: 10pt; font-weight: bold; margin: 8px 0 2px; }
    .report-header { margin-bottom: 8px; }
</style>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0"><i class="bi bi-clipboard2-check me-1"></i>Subcon Delivery Monitoring</h5>
    <?php if ($searched && $bySubcon): ?>
    <div class="print-btn-wrap">
        <button class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print / PDF
        </button>
    </div>
    <?php endif; ?>
</div>

<!-- Search -->
<form method="get" class="card border-0 shadow-sm p-3 mb-3 search-card">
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
            <button type="submit" class="btn btn-dark btn-sm flex-grow-1">
                <i class="bi bi-search me-1"></i>Search
            </button>
            <a href="index.php" class="btn btn-outline-secondary btn-sm">Clear</a>
        </div>
    </div>
</form>

<?php if (!$searched): ?>
<div class="text-center text-muted py-5">
    <i class="bi bi-clipboard2-check fs-1 d-block mb-2"></i>
    Enter a style number to generate the monitoring guide.
</div>

<?php elseif (!$bySubcon): ?>
<div class="text-center text-muted py-5">
    <i class="bi bi-search fs-1 d-block mb-2"></i>
    No POs found for style <strong><?= h($style) ?></strong>.
</div>

<?php else: ?>

<!-- Report header (visible in print) -->
<div class="report-header mb-3">
    <h6 class="mb-0 fw-bold">SUBCON DELIVERY MONITORING GUIDE</h6>
    <div class="small text-muted">Style #: <strong><?= h(strtoupper($style)) ?></strong>
        <?php if ($scFilter): ?> &nbsp;|&nbsp; Subcon: <strong><?= h($scFilter) ?></strong><?php endif; ?>
        &nbsp;|&nbsp; Generated: <?= date('d M Y H:i') ?>
    </div>
</div>

<?php
$marketBadge = [
    'LOCAL'      => 'primary',
    'SG'         => 'success',
    'MALAYSIA'   => 'info',
    'INDO'       => 'warning',
    'SAUDI'      => 'danger',
    'SM BALIWAG' => 'secondary',
    'EXPORT'     => 'success',
    'BUFFER'     => 'dark',
];

foreach ($bySubcon as $scData):
    // Group POs by market
    $posByMarket = [];
    foreach ($scData['pos'] as $po) {
        $posByMarket[$po['_market']][] = $po;
    }

    // Totals per market
    $cutByMarket = [];
    foreach ($posByMarket as $mkt => $mpos) {
        $cutByMarket[$mkt] = array_sum(array_column($mpos, 'po_qty'));
    }

    // All GRN batches for this subcon's POs, keyed by GRN code
    $allGrnCodes = [];
    foreach ($scData['pos'] as $po) {
        foreach ($po['_grns'] as $grnId => $grnSizes) {
            $first = $grnSizes[0];
            $allGrnCodes[$grnId] = [
                'code' => $first['grn_code'],
                'date' => $first['grn_date'],
                'po_id' => $first['po_id'],
            ];
        }
    }

    // Build delivery summary: market → [grn_code → total_qty]
    $delByMarketGrn = [];
    foreach ($scData['pos'] as $po) {
        $mkt = $po['_market'];
        foreach ($po['_grns'] as $grnId => $grnSizes) {
            $qty = array_sum(array_column($grnSizes, 'size_qty'));
            $delByMarketGrn[$mkt][$grnId] = ($delByMarketGrn[$mkt][$grnId] ?? 0) + $qty;
        }
    }

    // Total delivered per market
    $deliveredByMarket = [];
    foreach ($delByMarketGrn as $mkt => $grnMap) {
        $deliveredByMarket[$mkt] = array_sum($grnMap);
    }

    $markets = array_keys($cutByMarket);
    $grandCut = array_sum($cutByMarket);
    $grandDel = array_sum($deliveredByMarket);
    $grandBal = $grandCut - $grandDel;
?>

<div class="subcon-header mb-2 mt-4">
    <i class="bi bi-person-workspace me-1"></i>
    <strong><?= h($scData['name']) ?></strong>
    <span class="ms-2 small text-muted"><?= count($scData['pos']) ?> PO(s)</span>
</div>

<!-- PO reference list -->
<div class="d-flex flex-wrap gap-2 mb-3">
<?php foreach ($posByMarket as $mkt => $mpos): $mc = $marketBadge[$mkt] ?? 'secondary'; ?>
    <div class="card border-0 bg-dark bg-opacity-25 p-2" style="min-width:160px">
        <div class="small fw-semibold mb-1">
            <span class="badge bg-<?= $mc ?>"><?= h($mkt) ?></span>
        </div>
        <?php foreach ($mpos as $mp): ?>
        <div class="small text-muted"><?= h($mp['po_number']) ?><?= $mp['po_number_alias'] ? ' / ' . h($mp['po_number_alias']) : '' ?> — <?= number_format($mp['po_qty']) ?> pcs</div>
        <?php endforeach; ?>
        <div class="small fw-semibold mt-1">Cut: <?= number_format($cutByMarket[$mkt]) ?></div>
    </div>
<?php endforeach; ?>
</div>

<!-- Delivery tracking table -->
<div class="table-responsive mb-3">
<table class="table table-sm table-bordered monitor-table align-middle" style="font-size:.82rem">
    <thead class="table-dark">
        <tr>
            <th rowspan="2">Market</th>
            <th rowspan="2" class="text-end">Cut Qty</th>
            <th rowspan="2" class="text-end">Total Delivered</th>
            <th rowspan="2" class="text-end">Balance</th>
            <th rowspan="2">Status</th>
            <?php if ($allGrnCodes): ?>
            <th colspan="<?= count($allGrnCodes) ?>" class="text-center">GRN Deliveries</th>
            <?php endif; ?>
        </tr>
        <tr>
            <?php foreach ($allGrnCodes as $grnId => $grnInfo): ?>
            <th class="text-center" style="min-width:80px; white-space:nowrap">
                <div><?= h($grnInfo['code']) ?></div>
                <div class="text-muted" style="font-size:.7rem"><?= date('d-M', strtotime($grnInfo['date'])) ?></div>
            </th>
            <?php endforeach; ?>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($markets as $mkt):
        $cut = $cutByMarket[$mkt] ?? 0;
        $del = $deliveredByMarket[$mkt] ?? 0;
        $bal = $cut - $del;
        $mc  = $marketBadge[$mkt] ?? 'secondary';
    ?>
    <tr>
        <td><span class="badge bg-<?= $mc ?>"><?= h($mkt) ?></span></td>
        <td class="text-end fw-semibold"><?= number_format($cut) ?></td>
        <td class="text-end"><?= number_format($del) ?></td>
        <td class="text-end <?= $bal === 0 ? 'text-success fw-bold' : ($bal < 0 ? 'text-danger fw-bold' : '') ?>">
            <?= number_format($bal) ?>
        </td>
        <td>
            <?php if ($bal === 0): ?>
                <span class="badge bg-success">CLEARED</span>
            <?php elseif ($del === 0): ?>
                <span class="badge bg-secondary">PENDING</span>
            <?php else: ?>
                <span class="badge bg-warning text-dark"><?= number_format(abs($bal)) ?> PCS <?= $bal < 0 ? 'EXCESS' : 'LACKING' ?></span>
            <?php endif; ?>
        </td>
        <?php foreach ($allGrnCodes as $grnId => $grnInfo):
            $qty = $delByMarketGrn[$mkt][$grnId] ?? 0;
        ?>
        <td class="text-center <?= $qty > 0 ? 'fw-semibold' : 'text-muted' ?>">
            <?= $qty > 0 ? number_format($qty) : '—' ?>
        </td>
        <?php endforeach; ?>
    </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot class="table-secondary fw-bold">
        <tr>
            <td>GRAND TOTAL</td>
            <td class="text-end"><?= number_format($grandCut) ?></td>
            <td class="text-end"><?= number_format($grandDel) ?></td>
            <td class="text-end <?= $grandBal === 0 ? 'text-success' : ($grandBal < 0 ? 'text-danger' : '') ?>">
                <?= number_format($grandBal) ?>
            </td>
            <td>
                <?php if ($grandBal === 0 && $grandCut > 0): ?>
                    <span class="badge bg-success">ALL CLEARED</span>
                <?php elseif ($grandDel === 0): ?>
                    <span class="badge bg-secondary">NO DELIVERIES</span>
                <?php else: ?>
                    <span class="badge bg-warning text-dark"><?= number_format(abs($grandBal)) ?> PCS <?= $grandBal < 0 ? 'EXCESS' : 'LACKING' ?></span>
                <?php endif; ?>
            </td>
            <?php foreach ($allGrnCodes as $grnId => $unused):
                $colTotal = 0;
                foreach ($delByMarketGrn as $mkt => $grnMap) {
                    $colTotal += $grnMap[$grnId] ?? 0;
                }
            ?>
            <td class="text-center"><?= $colTotal > 0 ? number_format($colTotal) : '—' ?></td>
            <?php endforeach; ?>
        </tr>
    </tfoot>
</table>
</div>

<!-- Size breakdown per GRN (if available) -->
<?php
$hasSizes = false;
foreach ($scData['pos'] as $po) {
    foreach ($po['_grns'] as $grnId => $grnSizes) {
        foreach ($grnSizes as $gs) {
            if ($gs['size'] !== '—' && $gs['size'] !== null) { $hasSizes = true; break 3; }
        }
    }
}
if ($hasSizes):
    // Collect all sizes across all GRNs for this subcon
    $allSizes = [];
    foreach ($scData['pos'] as $po) {
        foreach ($po['_grns'] as $grnId => $grnSizes) {
            foreach ($grnSizes as $gs) {
                if ($gs['size'] && $gs['size'] !== '—') $allSizes[$gs['size']] = true;
            }
        }
    }
    ksort($allSizes);
    $allSizes = array_keys($allSizes);

    // Build size × grn delivery matrix
    $sizeGrnMatrix = []; // size → grn_id → qty
    foreach ($scData['pos'] as $po) {
        foreach ($po['_grns'] as $grnId => $grnSizes) {
            foreach ($grnSizes as $gs) {
                $sz = $gs['size'] ?? '—';
                $sizeGrnMatrix[$sz][$grnId] = ($sizeGrnMatrix[$sz][$grnId] ?? 0) + (int)$gs['size_qty'];
            }
        }
    }
?>
<div class="mt-2 mb-4">
    <div class="small fw-semibold text-muted mb-1">Delivery Breakdown by Size</div>
    <div class="table-responsive">
    <table class="table table-sm table-bordered monitor-table align-middle" style="font-size:.8rem">
        <thead class="table-secondary">
            <tr>
                <th>Size</th>
                <th class="text-end">Total Delivered</th>
                <?php foreach ($allGrnCodes as $grnId => $grnInfo): ?>
                <th class="text-center"><?= h($grnInfo['code']) ?><br><span style="font-size:.7rem"><?= date('d-M', strtotime($grnInfo['date'])) ?></span></th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($allSizes as $sz):
            $szTotal = 0;
            foreach ($allGrnCodes as $grnId => $unused) {
                $szTotal += $sizeGrnMatrix[$sz][$grnId] ?? 0;
            }
        ?>
        <tr>
            <td class="fw-semibold"><?= h($sz) ?></td>
            <td class="text-end"><?= number_format($szTotal) ?></td>
            <?php foreach ($allGrnCodes as $grnId => $unused):
                $q = $sizeGrnMatrix[$sz][$grnId] ?? 0;
            ?>
            <td class="text-center <?= $q > 0 ? '' : 'text-muted' ?>"><?= $q > 0 ? number_format($q) : '—' ?></td>
            <?php endforeach; ?>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php endforeach; ?>

<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
