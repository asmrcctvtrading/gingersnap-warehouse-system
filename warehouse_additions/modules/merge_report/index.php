<?php
require_once __DIR__ . '/../../config/config.php';
requireLogin();

// ── POST: commit handler (must run before any HTML output) ─────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'commit') {
    verifyCsrf();
    requirePermission('merge_report', 'commit');

    $poId         = (int)($_POST['po_id']         ?? 0);
    $market       = trim($_POST['market']          ?? '');
    $committedQty = max(0, (int)($_POST['committed_qty'] ?? 0));
    $notes        = trim($_POST['notes']           ?? '') ?: null;
    $userId       = (int)($_SESSION['user_id']     ?? 0);
    $validMarkets = ['LOCAL', 'SG', 'MALAYSIA', 'INDO', 'SAUDI', 'SM BALIWAG'];

    // Preserve search params for redirect
    $backQs = http_build_query([
        'style'  => $_POST['_style']  ?? '',
        'vendor' => $_POST['_vendor'] ?? '',
    ]);

    if ($poId <= 0) {
        setFlash('error', 'Invalid PO.');
        header('Location: ' . BASE_URL . '/modules/merge_report/index.php?' . $backQs);
        exit;
    }

    if (!in_array($market, $validMarkets, true)) {
        setFlash('error', 'Invalid market.');
        header('Location: ' . BASE_URL . '/modules/merge_report/index.php?' . $backQs);
        exit;
    }

    // Fetch PO
    $db  = getDB();
    $stPo = $db->prepare(
        "SELECT po_qty, export_destination, market_type, status FROM purchase_orders WHERE po_id = ? LIMIT 1"
    );
    $stPo->execute([$poId]);
    $po = $stPo->fetch();

    if (!$po) {
        setFlash('error', 'PO not found.');
        header('Location: ' . BASE_URL . '/modules/merge_report/index.php?' . $backQs);
        exit;
    }

    if (!in_array($po['status'], ['NEW', 'WIP'], true)) {
        setFlash('error', 'Cannot commit to a PO with status ' . $po['status'] . '.');
        header('Location: ' . BASE_URL . '/modules/merge_report/index.php?' . $backQs);
        exit;
    }

    if ($committedQty > (int)$po['po_qty']) {
        setFlash('error', 'Committed qty exceeds PO quantity of ' . (int)$po['po_qty'] . '.');
        header('Location: ' . BASE_URL . '/modules/merge_report/index.php?' . $backQs);
        exit;
    }

    // Effective market: NULL export_destination on a local PO is treated as LOCAL
    $effectiveMarket = $po['export_destination'] ?? ($po['market_type'] === 'local' ? 'LOCAL' : null);
    if ($market !== $effectiveMarket) {
        setFlash('error', 'Market mismatch: PO is tagged ' . ($effectiveMarket ?? '—') . ', cannot commit as ' . $market . '.');
        header('Location: ' . BASE_URL . '/modules/merge_report/index.php?' . $backQs);
        exit;
    }

    // Upsert commitment
    $stUpsert = $db->prepare(
        "INSERT INTO coordinator_commitments
           (po_id, coordinator_id, market, committed_qty, notes)
         VALUES (:po_id, :uid, :market, :qty, :notes)
         ON DUPLICATE KEY UPDATE
           committed_qty = VALUES(committed_qty),
           notes         = VALUES(notes),
           committed_at  = NOW()"
    );
    $stUpsert->execute([
        ':po_id'  => $poId,
        ':uid'    => $userId,
        ':market' => $market,
        ':qty'    => $committedQty,
        ':notes'  => $notes,
    ]);

    logActivity('commit', 'merge_report', $poId, "Committed {$committedQty} for market {$market}");

    setFlash('success', 'Commitment saved successfully.');
    header('Location: ' . BASE_URL . '/modules/merge_report/index.php?' . $backQs);
    exit;
}

// ── GET: search half ───────────────────────────────────────────────────────
requirePermission('merge_report', 'view');

$db      = getDB();
$style   = trim($_GET['style']  ?? '');
$vendor  = trim($_GET['vendor'] ?? '');
$rows    = [];
$searched = ($style !== '' || $vendor !== '');

if ($searched) {
    $stSearch = $db->prepare(
        "SELECT po.po_id, po.po_number, po.style_no,
                po.po_qty, po.export_destination, po.market_type, po.status,
                sc.subcon_name,
                COALESCE(cc.committed_qty, 0)              AS committed_qty,
                COALESCE(cc.market, po.export_destination) AS committed_market,
                cc.notes                                   AS commitment_notes
         FROM purchase_orders po
         LEFT JOIN subcons sc ON sc.subcon_id = po.subcon_id
         LEFT JOIN coordinator_commitments cc
                ON cc.po_id = po.po_id AND cc.coordinator_id = :uid
         WHERE po.status IN ('NEW', 'WIP')
           AND po.style_no LIKE :style
           AND (:vendor_empty = 1 OR sc.subcon_name LIKE :vendor)
         ORDER BY po.style_no ASC, po.export_destination ASC"
    );
    $stSearch->execute([
        ':uid'          => (int)($_SESSION['user_id'] ?? 0),
        ':style'        => '%' . $style . '%',
        ':vendor_empty' => ($vendor === '') ? 1 : 0,
        ':vendor'       => '%' . $vendor . '%',
    ]);
    $rows = $stSearch->fetchAll();
}

// Detect styles that appear in both LOCAL and EXPORT POs
$styleMarketMap   = [];
foreach ($rows as $r) {
    $key = $r['style_no'];
    if ($r['market_type'] === 'local') {
        $styleMarketMap[$key]['local']  = true;
    } else {
        $styleMarketMap[$key]['export'] = true;
    }
}
$conflictKeys = [];
foreach ($styleMarketMap as $key => $m) {
    if (!empty($m['local']) && !empty($m['export'])) {
        $conflictKeys[$key] = true;
    }
}

$validMarkets = ['LOCAL', 'SG', 'MALAYSIA', 'INDO', 'SAUDI', 'SM BALIWAG'];

$marketBadge = [
    'LOCAL'     => 'primary',
    'SG'        => 'success',
    'MALAYSIA'  => 'info',
    'INDO'      => 'warning',
    'SAUDI'     => 'danger',
    'SM BALIWAG'=> 'secondary',
];

$statusBadgeMap = [
    'NEW' => 'secondary',
    'WIP' => 'warning',
];

$pageTitle = 'Merge Report';
include __DIR__ . '/../../includes/header.php';

$flash = getFlash();
if ($flash):
?>
<div class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show mb-3" role="alert">
    <?= h($flash['message']) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div class="d-flex align-items-center gap-2">
        <h5 class="mb-0"><i class="bi bi-clipboard2-data me-1"></i>Merge Report</h5>
        <?php if ($searched): ?>
        <span class="badge bg-secondary"><?= count($rows) ?></span>
        <?php endif; ?>
    </div>
</div>

<!-- ── Search bar ──────────────────────────────────────────────────────────── -->
<form method="get" action="index.php" class="card border-0 shadow-sm p-3 mb-3">
    <div class="row g-2 align-items-end">
        <div class="col-sm-4">
            <label class="form-label small mb-1">Style Number</label>
            <input type="text" name="style" class="form-control form-control-sm"
                   value="<?= h($style) ?>" placeholder="Partial match e.g. ABC123">
        </div>
        <div class="col-sm-4">
            <label class="form-label small mb-1">Subcontractor</label>
            <input type="text" name="vendor" class="form-control form-control-sm"
                   value="<?= h($vendor) ?>" placeholder="Leave blank to show all subcons">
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
    <i class="bi bi-search fs-1 d-block mb-2"></i>
    Enter a style number to search for purchase orders.
</div>

<?php elseif (!$rows): ?>
<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table mb-0">
            <tbody>
                <tr><td class="text-center text-muted py-4">No matching POs found.</td></tr>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<!-- ── Local/Export conflict warning ─────────────────────────────────────── -->
<?php if ($conflictKeys): ?>
<?php
$conflictStyleList = array_keys($conflictKeys);
?>
<div class="alert alert-warning d-flex align-items-start gap-2 mb-3" role="alert">
    <i class="bi bi-exclamation-triangle-fill flex-shrink-0 mt-1"></i>
    <div>
        <strong>Local / Export conflict</strong> —
        <?= h(implode(', ', $conflictStyleList)) ?>
        <?= count($conflictStyleList) === 1 ? 'appears' : 'appear' ?> in both LOCAL and EXPORT POs.
        Make sure Co-op selects the correct market before committing.
    </div>
</div>
<?php endif; ?>
<!-- ── Results table ──────────────────────────────────────────────────────── -->
<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover mb-0 align-middle">
            <thead class="table-light">
                <tr>
                    <th>Style No</th>
                    <th>PO Number</th>
                    <th>Subcon</th>
                    <th>Status</th>
                    <th class="text-end">PO Qty</th>
                    <th>Market</th>
                    <th class="text-end">Committed Qty</th>
                    <th>Notes</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row):
                $sBadge      = $statusBadgeMap[$row['status']] ?? 'secondary';
                $dispMarket  = $row['export_destination'] ?? ($row['market_type'] === 'local' ? 'LOCAL' : 'EXPORT');
                $mColor      = $marketBadge[$dispMarket] ?? 'secondary';
                $hasConflict = !empty($conflictKeys[$row['style_no']]);
                $otherMarket = $row['market_type'] === 'local' ? 'EXPORT' : 'LOCAL';
            ?>
            <tr <?= $hasConflict ? 'class="table-warning"' : '' ?>>
                <td class="fw-semibold"><?= h($row['style_no']) ?></td>
                <td>
                    <a href="<?= BASE_URL ?>/modules/purchase_orders/view.php?id=<?= (int)$row['po_id'] ?>"
                       class="text-decoration-none">
                        <?= h($row['po_number']) ?>
                    </a>
                </td>
                <td><?= $row['subcon_name'] ? h($row['subcon_name']) : '<span class="text-muted">—</span>' ?></td>
                <td><span class="badge bg-<?= $sBadge ?>"><?= h($row['status']) ?></span></td>
                <td class="text-end"><?= number_format((int)$row['po_qty']) ?></td>
                <td style="white-space:nowrap">
                    <span class="badge bg-<?= $mColor ?>"><?= h($dispMarket) ?></span>
                    <?php if ($hasConflict): ?>
                    <i class="bi bi-exclamation-triangle-fill text-warning ms-1"
                       title="This style also exists in a <?= $otherMarket ?> PO — verify market before committing"></i>
                    <?php endif; ?>
                </td>
                <td class="text-end">
                    <?php if ((int)$row['committed_qty'] > 0): ?>
                    <span class="fw-semibold text-success"><?= number_format((int)$row['committed_qty']) ?></span>
                    <?php else: ?>
                    <span class="text-muted">—</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?= $row['commitment_notes'] ? h($row['commitment_notes']) : '<span class="text-muted">—</span>' ?>
                </td>
                <td style="white-space:nowrap; min-width:320px;">
                    <?php if (can('merge_report', 'commit')): ?>
                    <form method="post" action="index.php" class="d-flex gap-1 align-items-center">
                        <?= csrfField() ?>
                        <input type="hidden" name="action"   value="commit">
                        <input type="hidden" name="po_id"    value="<?= (int)$row['po_id'] ?>">
                        <input type="hidden" name="_style"   value="<?= h($style) ?>">
                        <input type="hidden" name="_vendor"  value="<?= h($vendor) ?>">
                        <select name="market" class="form-select form-select-sm" style="width:130px;" required>
                            <?php foreach ($validMarkets as $m): ?>
                            <option value="<?= $m ?>"
                                <?= $m === $dispMarket ? 'selected' : '' ?>>
                                <?= $m ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="number" name="committed_qty"
                               class="form-control form-control-sm" style="width:80px;"
                               value="<?= (int)$row['committed_qty'] ?>"
                               min="0" max="<?= (int)$row['po_qty'] ?>"
                               required placeholder="Qty">
                        <input type="text" name="notes"
                               class="form-control form-control-sm" style="width:120px;"
                               value="<?= h($row['commitment_notes'] ?? '') ?>"
                               placeholder="Notes">
                        <button type="submit" class="btn btn-dark btn-sm">
                            <i class="bi bi-check-lg"></i>
                        </button>
                    </form>
                    <?php else: ?>
                    <span class="text-muted small">View only</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
