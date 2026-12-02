<?php
if (!function_exists('navActive')) {
    function navActive($dir, $script, $currentDir, $currentScript) {
        return ($dir === $currentDir && $script === $currentScript) ? 'active' : '';
    }
}

$pageTitle   = $pageTitle ?? 'Dashboard';
$companyName = setting('company_name', 'Gingersnaps Warehouse');
$currentScript = basename($_SERVER['SCRIPT_NAME']);
$currentDir    = basename(dirname($_SERVER['SCRIPT_NAME']));

$canOperations    = can('priorities','view') || can('purchase_orders','view') || can('receiving','view') || can('grn','view') || can('qc','view') || can('putaway','view') || can('gatepass','view') || can('rss','view') || can('subcons','view') || can('tickets','view') || can('output','view') || can('fob_shipment','view') || can('locations','view') || can('stock','view') || can('smart_buys','view') || can('dc_receiving','view') || can('dc_putaway','view') || can('dbased','view') || can('wip','view') || can('dispatching_priority','view') || can('merge_report','view');
$canCatalog       = can('items','view') || can('parties','view');
$canAdministration = can('users','view') || can('roles','view') || can('alerts','view') || can('backup','view') || can('performance','edit') || can('api','manage') || can('subcontractors','view') || can('audit','view');

$userInitials = '';
foreach (array_slice(explode(' ', trim($_SESSION['full_name'] ?? 'U')), 0, 2) as $p) {
    $userInitials .= strtoupper(mb_substr($p, 0, 1));
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark" data-accent="copper">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($pageTitle) ?> &middot; <?= h($companyName) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vessa/vessa.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/vessa/vessa.css') ?>" rel="stylesheet">
</head>
<body>
<a class="skip" href="#gwMain">Skip to content</a>

<!-- ── Rail sidebar ── -->
<nav id="gwRail" class="rail" aria-label="Main navigation">

<?php if (can('dashboard', 'view')): ?>
<div class="nav-icon-wrap">
<a href="<?= BASE_URL ?>/" class="nav-icon <?= $currentDir==='dashboard'?'active':'' ?>" title="Dashboard"><i class="bi bi-speedometer2"></i></a>
</div>
<?php endif; ?>

<?php if ($canOperations): ?>
<div class="nav-icon-wrap">
<a href="#" class="nav-icon <?= in_array($currentDir,['priorities','po','purchase_orders','grn','receiving','qc','putaway','gatepass','rss','subcon','subcons','tickets','output','fob','locations','stock','smart_buys','dc_receiving','dc_putaway','dbased','wip','dispatching_priority','merge_report','subcon_monitoring'])?'active':'' ?>" title="Operations"><i class="bi bi-gear-wide-connected"></i></a>
<div class="flyout">
<div class="flyout-card">
<div class="flyout-title">Operations</div>
<div class="flyout-cols">
<div class="flyout-col">
<?php if (can('purchase_orders','view')): ?><a href="<?= BASE_URL ?>/modules/purchase_orders/list.php" class="<?= navActive('purchase_orders','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-bag-check"></i>Purchase Orders</a><?php endif; ?>
<?php if (can('grn','view')): ?><a href="<?= BASE_URL ?>/modules/grn/list.php" class="<?= navActive('grn','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-box-arrow-in-down"></i>GRN / Receiving</a><?php endif; ?>
<?php if (can('qc','view')): ?><a href="<?= BASE_URL ?>/modules/qc/list.php" class="<?= navActive('qc','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-clipboard-check"></i>QC Inspection</a><?php endif; ?>
<?php if (can('gatepass','view')): ?><a href="<?= BASE_URL ?>/modules/gatepass/list.php" class="<?= navActive('gatepass','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-truck"></i>Gatepass</a><?php endif; ?>
<?php if (can('rss','view')): ?><a href="<?= BASE_URL ?>/modules/rss/list.php" class="<?= navActive('rss','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-arrow-repeat"></i>RSS / Other-Process</a><?php endif; ?>
<?php if (can('subcons','view')): ?><a href="<?= BASE_URL ?>/modules/subcons/list.php" class="<?= navActive('subcons','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-buildings"></i>Subcontractors</a><?php endif; ?>
</div>
<div class="flyout-col">
<?php if (can('dc_receiving','view')): ?><a href="<?= BASE_URL ?>/modules/dc_receiving/list.php" class="<?= navActive('dc_receiving','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-building-check"></i>DC Receiving</a><?php endif; ?>
<?php if (can('dc_putaway','view')): ?><a href="<?= BASE_URL ?>/modules/dc_putaway/list.php" class="<?= navActive('dc_putaway','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-box-seam"></i>DC Putaway</a><?php endif; ?>
<?php if (can('dbased','view')): ?><a href="<?= BASE_URL ?>/modules/dbased/list.php" class="<?= navActive('dbased','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-table"></i>DBASED</a><?php endif; ?>
<?php if (can('tickets','view')): ?><a href="<?= BASE_URL ?>/modules/tickets/list.php" class="<?= navActive('tickets','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-ticket-perforated"></i>Tickets</a><?php endif; ?>
<?php if (can('smart_buys','view')): ?><a href="<?= BASE_URL ?>/modules/smart_buys/list.php" class="<?= navActive('smart_buys','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-tags"></i>SMART Buys</a><?php endif; ?>
<?php if (can('wip','view')): ?><a href="<?= BASE_URL ?>/modules/wip/list.php" class="<?= navActive('wip','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-bar-chart-steps"></i>WIP Matrix</a><?php endif; ?>
</div>
<div class="flyout-col">
<?php if (can('dispatching_priority','view')): ?><a href="<?= BASE_URL ?>/modules/dispatching_priority/list.php" class="<?= navActive('dispatching_priority','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-list-ol"></i>Dispatching Priority</a><?php endif; ?>
<?php if (can('merge_report','view')): ?><a href="<?= BASE_URL ?>/modules/merge_report/index.php" class="<?= navActive('merge_report','index.php',$currentDir,$currentScript) ?>"><i class="bi bi-clipboard2-data"></i>Merge Report</a><?php endif; ?>
<a href="<?= BASE_URL ?>/modules/subcon_monitoring/index.php" class="<?= navActive('subcon_monitoring','index.php',$currentDir,$currentScript) ?>"><i class="bi bi-clipboard2-check"></i>Subcon Monitoring</a>
<?php if (can('output','view')): ?><a href="<?= BASE_URL ?>/modules/output/list.php" class="<?= navActive('output','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-check2-circle"></i>Output Records</a><?php endif; ?>
<?php if (can('fob_shipment','view')): ?><a href="<?= BASE_URL ?>/modules/fob/list.php" class="<?= navActive('fob','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-ship"></i>FOB Shipment</a><?php endif; ?>
<?php if (can('locations','view')): ?><a href="<?= BASE_URL ?>/modules/locations/list.php" class="<?= navActive('locations','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-geo"></i>Locations</a><?php endif; ?>
<?php if (can('stock','view')): ?><a href="<?= BASE_URL ?>/modules/stock/list.php" class="<?= navActive('stock','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-boxes"></i>Stock Ledger</a><?php endif; ?>
<?php if (can('stock','view')): ?><a href="<?= BASE_URL ?>/modules/stock/ledger.php" class="<?= navActive('stock','ledger.php',$currentDir,$currentScript) ?>"><i class="bi bi-journal-text"></i>Movement Ledger</a><?php endif; ?>
<?php if (can('stock','create')): ?><a href="<?= BASE_URL ?>/modules/stock/move.php" class="<?= navActive('stock','move.php',$currentDir,$currentScript) ?>"><i class="bi bi-arrow-left-right"></i>Record Movement</a><?php endif; ?>
</div>
</div>
</div>
</div>
</div>
<?php endif; ?>

<?php if (can('reports','view')): ?>
<div class="nav-icon-wrap">
<a href="<?= BASE_URL ?>/modules/reports/list.php" class="nav-icon <?= $currentDir==='reports'?'active':'' ?>" title="Reports"><i class="bi bi-bar-chart"></i></a>
<div class="flyout">
<div class="flyout-card">
<div class="flyout-title">Reports</div>
<div class="flyout-cols">
<div class="flyout-col">
<a href="<?= BASE_URL ?>/modules/reports/list.php" class="<?= navActive('reports','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-grid"></i>All Reports</a>
<a href="<?= BASE_URL ?>/modules/reports/wip_status.php" class="<?= navActive('reports','wip_status.php',$currentDir,$currentScript) ?>"><i class="bi bi-diagram-3"></i>WIP Status</a>
<a href="<?= BASE_URL ?>/modules/reports/grn_report.php" class="<?= navActive('reports','grn_report.php',$currentDir,$currentScript) ?>"><i class="bi bi-box-arrow-in-down"></i>GRN Report</a>
<a href="<?= BASE_URL ?>/modules/reports/stock_report.php" class="<?= navActive('reports','stock_report.php',$currentDir,$currentScript) ?>"><i class="bi bi-boxes"></i>Stock Report</a>
<a href="<?= BASE_URL ?>/modules/reports/stock_summary.php" class="<?= navActive('reports','stock_summary.php',$currentDir,$currentScript) ?>"><i class="bi bi-geo-alt"></i>Stock Summary</a>
<a href="<?= BASE_URL ?>/modules/reports/po_aging.php" class="<?= navActive('reports','po_aging.php',$currentDir,$currentScript) ?>"><i class="bi bi-hourglass-split"></i>PO Aging</a>
<a href="<?= BASE_URL ?>/modules/reports/movement_summary.php" class="<?= navActive('reports','movement_summary.php',$currentDir,$currentScript) ?>"><i class="bi bi-arrow-left-right"></i>Movement Summary</a>
</div>
</div>
</div>
</div>
</div>
<?php endif; ?>

<?php if ($canCatalog): ?>
<div class="nav-icon-wrap">
<a href="#" class="nav-icon <?= $currentDir==='items'||$currentDir==='parties'?'active':'' ?>" title="Catalog"><i class="bi bi-tags"></i></a>
<div class="flyout">
<div class="flyout-card">
<div class="flyout-title">Catalog</div>
<div class="flyout-cols">
<div class="flyout-col">
<?php if (can('items','view')): ?><a href="<?= BASE_URL ?>/modules/items/list.php" class="<?= navActive('items','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-tags"></i>Items / SKU Master</a><?php endif; ?>
</div>
</div>
</div>
</div>
</div>
<?php endif; ?>

<?php if ($canAdministration): ?>
<div class="nav-icon-wrap">
<a href="#" class="nav-icon <?= in_array($currentDir,['admin','alerts','users','roles','audit','subcontractors'])?'active':'' ?>" title="Administration"><i class="bi bi-shield-lock"></i></a>
<div class="flyout">
<div class="flyout-card">
<div class="flyout-title">Administration</div>
<div class="flyout-cols">
<div class="flyout-col">
<?php if (can('users','view')): ?><a href="<?= BASE_URL ?>/modules/users/list.php" class="<?= navActive('users','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-people"></i>User Management</a><?php endif; ?>
<?php if (can('roles','view')): ?><a href="<?= BASE_URL ?>/modules/roles/list.php" class="<?= navActive('roles','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-shield-check"></i>Roles &amp; Permissions</a><?php endif; ?>
<?php if (can('backup','view')): ?><a href="<?= BASE_URL ?>/modules/admin/backup.php" class="<?= navActive('admin','backup.php',$currentDir,$currentScript) ?>"><i class="bi bi-hdd-network"></i>Backup &amp; Restore</a><?php endif; ?>
<?php if (can('performance','edit')): ?><a href="<?= BASE_URL ?>/modules/admin/criteria.php" class="<?= navActive('admin','criteria.php',$currentDir,$currentScript) ?>"><i class="bi bi-star"></i>Performance Criteria</a><?php endif; ?>
<?php if (can('api','manage')): ?><a href="<?= BASE_URL ?>/modules/admin/api_tokens.php" class="<?= navActive('admin','api_tokens.php',$currentDir,$currentScript) ?>"><i class="bi bi-key"></i>API Tokens</a><?php endif; ?>
<?php if (can('users','view')): ?><a href="<?= BASE_URL ?>/modules/admin/import.php" class="<?= navActive('admin','import.php',$currentDir,$currentScript) ?>"><i class="bi bi-upload"></i>Import CSV</a><?php endif; ?>
<?php if (can('subcontractors','view')): ?><a href="<?= BASE_URL ?>/modules/subcontractors/list.php" class="<?= navActive('subcontractors','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-people"></i>Subcontractors</a><?php endif; ?>
<?php if (can('audit','view')): ?><a href="<?= BASE_URL ?>/modules/audit/list.php" class="<?= navActive('audit','list.php',$currentDir,$currentScript) ?>"><i class="bi bi-journal-text"></i>Audit Log</a><?php endif; ?>
</div>
</div>
</div>
</div>
</div>
<?php endif; ?>

<div class="sp"></div>

<!-- Settings flyout -->
<div class="nav-icon-wrap">
<button class="nav-icon" title="Appearance"><i class="bi bi-palette2"></i></button>
<div class="flyout">
<div class="flyout-card" style="min-width:200px;padding:16px">
<div class="flyout-title">Appearance</div>
<div class="d-flex flex-column gap-2 mt-2">
<button id="gwTheme" class="ibtn d-flex align-items-center gap-2 w-100 px-3" style="width:auto!important;border-radius:12px;height:36px;justify-content:flex-start">
  <i class="bi bi-sun"></i><i class="bi bi-moon-stars"></i><span class="ms-1 small fw-semibold">Toggle Theme</span>
</button>
<button id="gwMotion" class="ibtn d-flex align-items-center gap-2 w-100 px-3" style="width:auto!important;border-radius:12px;height:36px;justify-content:flex-start">
  <i class="bi bi-stars"></i><span class="ms-1 small fw-semibold">Animations: <b>on</b></span>
</button>
<div class="lab mt-2">Accent</div>
<div id="gwSwatches" class="d-flex gap-2 flex-wrap"></div>
</div>
</div>
</div>
</div>

</nav>

<!-- ── Shell wrapper ── -->
<div class="shell">
<header class="top">
<a href="<?= BASE_URL ?>/" class="brand text-decoration-none">
<div class="mark"><i class="bi bi-box-seam"></i></div>
<div class="brand-t">
<b><?= h($companyName) ?></b>
<span>Warehouse System</span>
</div>
</a>
<div class="top-title"><?= h($pageTitle) ?></div>
<div class="tools">
<div class="dropdown">
<button class="usr dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
<div class="avatar"><?= h($userInitials) ?></div>
<div class="usr-t">
<span><?= h($_SESSION['full_name'] ?? 'User') ?></span>
<small><?= h($_SESSION['role_name'] ?? '') ?></small>
</div>
</button>
<ul class="dropdown-menu dropdown-menu-end">
<li><a class="dropdown-item <?= $currentDir==='profile'?'active':'' ?>" href="<?= BASE_URL ?>/modules/profile/index.php"><i class="bi bi-person me-2"></i>My Profile</a></li>
<li><hr class="dropdown-divider"></li>
<li><a class="dropdown-item" href="<?= BASE_URL ?>/logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
</ul>
</div>
</div>
</header>
<main id="gwMain" tabindex="-1">
