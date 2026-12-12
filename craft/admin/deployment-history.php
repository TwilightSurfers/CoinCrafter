<?php
// /craft/admin/deployment-history.php
define('ABSPATH', dirname(__DIR__) . '/');
require_once '../config.php';
require_once '../includes/solana.php';

session_start();

if (!isset($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

$pdo = new PDO(
    "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

// Filters
$filterStatus = $_GET['status'] ?? '';
$filterChain  = $_GET['chain']  ?? '';
$filterTier   = $_GET['tier']   ?? '';
$search       = trim($_GET['search'] ?? '');

// Pagination
$perPage     = 25;
$currentPage = max(1, (int)($_GET['page'] ?? 1));
$offset      = ($currentPage - 1) * $perPage;

// Build WHERE clause
$where  = [];
$params = [];

if ($filterStatus !== '') {
    $where[]  = 'd.status = ?';
    $params[] = $filterStatus;
}
if ($filterChain !== '') {
    $where[]  = 'd.chain_id = ?';
    $params[] = $filterChain;
}
if ($filterTier !== '') {
    $where[]  = 'd.tier_id = ?';
    $params[] = $filterTier;
}
if ($search !== '') {
    $where[]  = '(d.token_name LIKE ? OR d.token_symbol LIKE ? OR d.contract_address LIKE ? OR d.user_wallet LIKE ?)';
    $like     = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Total count for pagination
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM deployments d $whereSQL");
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$currentPage = min($currentPage, $totalPages);

// Fetch rows
$stmt = $pdo->prepare("
    SELECT d.id, d.token_name, d.token_symbol, d.chain_id, d.tier_id, d.template_id,
           d.contract_address, d.transaction_hash, d.user_wallet,
           d.platform_fee_usd, d.status, d.created_at, d.deployed_at,
           c.explorer_url, c.name AS chain_name
    FROM deployments d
    LEFT JOIN chains c ON c.id = d.chain_id
    $whereSQL
    ORDER BY d.created_at DESC
    LIMIT $perPage OFFSET $offset
");
$stmt->execute($params);
$deployments = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($deployments as &$row) {
    // '?cluster=devnet' for Solana Devnet links; empty for every other chain.
    $row['explorer_suffix'] = cc_explorer_suffix((string) $row['chain_id']);
}
unset($row);

// Distinct chains and tiers for filter dropdowns
$chains = $pdo->query("SELECT id, name FROM chains ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$tiers  = $pdo->query("SELECT id, name FROM tiers ORDER BY platform_fee_usd")->fetchAll(PDO::FETCH_ASSOC);

// Summary stats
$stats = $pdo->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(status = 'SUCCESS'), 0) AS success,
        COALESCE(SUM(status = 'FAILED'),  0) AS failed,
        COALESCE(SUM(status = 'PENDING'), 0) AS pending,
        COALESCE(SUM(CASE WHEN status = 'SUCCESS' THEN platform_fee_usd END), 0) AS total_fees
    FROM deployments
")->fetch(PDO::FETCH_ASSOC);

// Build query string helper (preserves all filters except page)
function buildQuery(array $overrides = []): string {
    $base = array_filter([
        'status' => $_GET['status'] ?? '',
        'chain'  => $_GET['chain']  ?? '',
        'tier'   => $_GET['tier']   ?? '',
        'search' => $_GET['search'] ?? '',
        'page'   => $_GET['page']   ?? '',
    ]);
    $merged = array_merge($base, $overrides);
    $merged = array_filter($merged, fn($v) => $v !== '');
    return $merged ? '?' . http_build_query($merged) : '?';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Deployment History - Coin Crafter Pro</title>
    <link rel="icon" type="image/svg+xml" href="../assets/images/favicon.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css" integrity="sha384-nRgPTkuX86pH8yjPJUAFuASXQSSl2/bBUiNV47vSYpKFxHJhbcrGnmlYpYJMeD7a" crossorigin="anonymous">
    <link href="../assets/css/admin.css" rel="stylesheet">
    <style>
        .wallet-truncated { font-family: monospace; font-size: 0.8rem; }
        .contract-truncated { font-family: monospace; font-size: 0.8rem; }
        .stat-card .display-6 { font-size: 1.8rem; }
        .table-hover tbody tr:hover { background-color: #f0f4ff; }
        .filter-bar { background: #f8f9fa; border-radius: .5rem; padding: 1rem; margin-bottom: 1.5rem; }
    </style>
</head>
<body>
    <?php include 'templates/header.php'; ?>

    <div class="container-fluid mt-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1><i class="fas fa-history"></i> Deployment History</h1>
            <span class="text-muted"><?php echo number_format($totalRows); ?> record<?php echo $totalRows !== 1 ? 's' : ''; ?> found</span>
        </div>

        <!-- Summary Stats -->
        <div class="row mb-4">
            <div class="col-6 col-md-3 mb-3">
                <div class="card stat-card text-center h-100">
                    <div class="card-body">
                        <div class="display-6 fw-bold text-primary"><?php echo number_format($stats['total']); ?></div>
                        <div class="text-muted small">Total Deployments</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3 mb-3">
                <div class="card stat-card text-center h-100">
                    <div class="card-body">
                        <div class="display-6 fw-bold text-success"><?php echo number_format($stats['success']); ?></div>
                        <div class="text-muted small">Successful</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3 mb-3">
                <div class="card stat-card text-center h-100">
                    <div class="card-body">
                        <div class="display-6 fw-bold text-danger"><?php echo number_format($stats['failed']); ?></div>
                        <div class="text-muted small">Failed</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3 mb-3">
                <div class="card stat-card text-center h-100">
                    <div class="card-body">
                        <div class="display-6 fw-bold text-warning">$<?php echo number_format((float)$stats['total_fees'], 2); ?></div>
                        <div class="text-muted small">Total Fees Collected</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filters -->
        <div class="filter-bar">
            <form method="GET" class="row g-2 align-items-end">
                <div class="col-12 col-md-4">
                    <label class="form-label mb-1 small fw-semibold">Search</label>
                    <input type="text" class="form-control form-control-sm" name="search"
                           value="<?php echo htmlspecialchars($search); ?>"
                           placeholder="Token name, symbol, contract, wallet…">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label mb-1 small fw-semibold">Status</label>
                    <select class="form-select form-select-sm" name="status">
                        <option value="">All</option>
                        <?php foreach (['SUCCESS', 'FAILED', 'PENDING'] as $s): ?>
                            <option value="<?php echo $s; ?>" <?php echo $filterStatus === $s ? 'selected' : ''; ?>><?php echo ucfirst(strtolower($s)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label mb-1 small fw-semibold">Chain</label>
                    <select class="form-select form-select-sm" name="chain">
                        <option value="">All Chains</option>
                        <?php foreach ($chains as $c): ?>
                            <option value="<?php echo htmlspecialchars($c['id']); ?>" <?php echo $filterChain === $c['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label mb-1 small fw-semibold">Tier</label>
                    <select class="form-select form-select-sm" name="tier">
                        <option value="">All Tiers</option>
                        <?php foreach ($tiers as $t): ?>
                            <option value="<?php echo htmlspecialchars($t['id']); ?>" <?php echo $filterTier === $t['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($t['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2 d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm w-100">
                        <i class="fas fa-filter"></i> Filter
                    </button>
                    <a href="deployment-history.php" class="btn btn-outline-secondary btn-sm w-100">
                        <i class="fas fa-times"></i> Clear
                    </a>
                </div>
            </form>
        </div>

        <!-- Results Table -->
        <?php if (empty($deployments)): ?>
            <div class="alert alert-info"><i class="fas fa-info-circle"></i> No deployments match the selected filters.</div>
        <?php else: ?>
        <div class="card">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-sm mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th>#</th>
                                <th>Date</th>
                                <th>Token</th>
                                <th>Chain</th>
                                <th>Tier</th>
                                <th>Contract Address</th>
                                <th>User Wallet</th>
                                <th>Fee (USD)</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($deployments as $row): ?>
                            <tr>
                                <td class="text-muted small"><?php echo htmlspecialchars($row['id']); ?></td>
                                <td class="small text-nowrap">
                                    <?php echo $row['deployed_at']
                                        ? date('M j, Y', strtotime($row['deployed_at']))
                                        : date('M j, Y', strtotime($row['created_at'])); ?>
                                    <br>
                                    <span class="text-muted" style="font-size:0.75rem;">
                                        <?php echo $row['deployed_at']
                                            ? date('g:i A', strtotime($row['deployed_at']))
                                            : date('g:i A', strtotime($row['created_at'])); ?>
                                    </span>
                                </td>
                                <td>
                                    <strong><?php echo htmlspecialchars($row['token_name']); ?></strong>
                                    <br><span class="badge bg-light text-dark"><?php echo htmlspecialchars($row['token_symbol']); ?></span>
                                </td>
                                <td><span class="badge bg-secondary"><?php echo htmlspecialchars($row['chain_id']); ?></span></td>
                                <td>
                                    <?php
                                    $tierColors = ['BASIC' => 'info', 'ADVANCED' => 'primary', 'PREMIUM' => 'warning'];
                                    $tc = $tierColors[$row['tier_id']] ?? 'secondary';
                                    ?>
                                    <span class="badge bg-<?php echo $tc; ?>"><?php echo htmlspecialchars($row['tier_id']); ?></span>
                                </td>
                                <td class="contract-truncated">
                                    <?php if ($row['contract_address'] && $row['contract_address'] !== 'N/A'): ?>
                                        <?php $addr = $row['contract_address']; ?>
                                        <span title="<?php echo htmlspecialchars($addr); ?>">
                                            <?php echo substr($addr, 0, 8) . '…' . substr($addr, -6); ?>
                                        </span>
                                        <?php if ($row['explorer_url']): ?>
                                            <a href="<?php echo htmlspecialchars(cc_explorer_link($row['explorer_url'], (string) $row['chain_id'], 'address', $addr)); ?>"
                                               target="_blank" rel="noopener" class="ms-1 text-primary" title="View on explorer">
                                                <i class="fas fa-external-link-alt" style="font-size:0.7rem;"></i>
                                            </a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="wallet-truncated">
                                    <?php $w = $row['user_wallet']; ?>
                                    <span title="<?php echo htmlspecialchars($w); ?>">
                                        <?php echo substr($w, 0, 6) . '…' . substr($w, -4); ?>
                                    </span>
                                </td>
                                <td class="text-end">
                                    <?php echo $row['platform_fee_usd'] > 0
                                        ? '$' . number_format((float)$row['platform_fee_usd'], 2)
                                        : '<span class="text-muted">—</span>'; ?>
                                </td>
                                <td>
                                    <?php
                                    $statusMap = [
                                        'SUCCESS' => 'success',
                                        'FAILED'  => 'danger',
                                        'PENDING' => 'warning',
                                    ];
                                    $sc = $statusMap[$row['status']] ?? 'secondary';
                                    ?>
                                    <span class="badge bg-<?php echo $sc; ?>"><?php echo htmlspecialchars($row['status']); ?></span>
                                </td>
                                <td>
                                    <button class="btn btn-outline-secondary btn-sm"
                                            onclick="showDetail(<?php echo (int)$row['id']; ?>)"
                                            title="View details">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
        <nav class="mt-3">
            <ul class="pagination pagination-sm justify-content-center mb-0">
                <li class="page-item <?php echo $currentPage <= 1 ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo buildQuery(['page' => $currentPage - 1]); ?>">
                        <i class="fas fa-chevron-left"></i>
                    </a>
                </li>
                <?php
                $start = max(1, $currentPage - 2);
                $end   = min($totalPages, $currentPage + 2);
                if ($start > 1): ?>
                    <li class="page-item"><a class="page-link" href="<?php echo buildQuery(['page' => 1]); ?>">1</a></li>
                    <?php if ($start > 2): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                <?php endif; ?>
                <?php for ($p = $start; $p <= $end; $p++): ?>
                    <li class="page-item <?php echo $p === $currentPage ? 'active' : ''; ?>">
                        <a class="page-link" href="<?php echo buildQuery(['page' => $p]); ?>"><?php echo $p; ?></a>
                    </li>
                <?php endfor; ?>
                <?php if ($end < $totalPages): ?>
                    <?php if ($end < $totalPages - 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                    <li class="page-item"><a class="page-link" href="<?php echo buildQuery(['page' => $totalPages]); ?>"><?php echo $totalPages; ?></a></li>
                <?php endif; ?>
                <li class="page-item <?php echo $currentPage >= $totalPages ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo buildQuery(['page' => $currentPage + 1]); ?>">
                        <i class="fas fa-chevron-right"></i>
                    </a>
                </li>
            </ul>
            <p class="text-center text-muted small mt-1">
                Page <?php echo $currentPage; ?> of <?php echo $totalPages; ?>
                &nbsp;&middot;&nbsp; <?php echo number_format($totalRows); ?> total records
            </p>
        </nav>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Detail Modal -->
    <div class="modal fade" id="detailModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-info-circle"></i> Deployment Detail</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="detailModalBody">
                    <div class="text-center py-4"><i class="fas fa-spinner fa-spin fa-2x text-muted"></i></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <?php include 'templates/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" integrity="sha384-I7E8VVD/ismYTF4hNIPjVp/Zjvgyol6VFvRkX/vR+Vc4jQkC+hVqc2pM8ODewa9r" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.min.js" integrity="sha384-89aa4glufciPv46aKltztWQEmk+Tu9W2RhzXr6VcnUUEub7F8+06RcL2RYLCOHUq" crossorigin="anonymous"></script>
    <script>
    // Embed row data for the detail modal
    const deploymentRows = <?php echo json_encode(array_column($deployments, null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    function showDetail(id) {
        const d = deploymentRows[id];
        if (!d) return;

        const explorerLink = d.explorer_url && d.contract_address && d.contract_address !== 'N/A'
            ? `<a href="${d.explorer_url}/address/${d.contract_address}${d.explorer_suffix || ''}" target="_blank" rel="noopener">${d.contract_address} <i class="fas fa-external-link-alt"></i></a>`
            : (d.contract_address || '—');

        const txLink = d.transaction_hash && d.transaction_hash !== 'N/A' && d.explorer_url
            ? `<a href="${d.explorer_url}/tx/${d.transaction_hash}${d.explorer_suffix || ''}" target="_blank" rel="noopener">${d.transaction_hash} <i class="fas fa-external-link-alt"></i></a>`
            : (d.transaction_hash || '—');

        const statusColors = { SUCCESS: 'success', FAILED: 'danger', PENDING: 'warning' };
        const sc = statusColors[d.status] || 'secondary';

        document.getElementById('detailModalBody').innerHTML = `
            <div class="row g-3">
                <div class="col-md-6">
                    <table class="table table-sm table-bordered mb-0">
                        <tr><th>ID</th><td>${d.id}</td></tr>
                        <tr><th>Token Name</th><td>${d.token_name}</td></tr>
                        <tr><th>Symbol</th><td>${d.token_symbol}</td></tr>
                        <tr><th>Chain</th><td><span class="badge bg-secondary">${d.chain_id}</span> ${d.chain_name || ''}</td></tr>
                        <tr><th>Tier</th><td>${d.tier_id}</td></tr>
                        <tr><th>Template</th><td><small>${d.template_id || '—'}</small></td></tr>
                        <tr><th>Status</th><td><span class="badge bg-${sc}">${d.status}</span></td></tr>
                        <tr><th>Platform Fee</th><td>${d.platform_fee_usd > 0 ? '$' + parseFloat(d.platform_fee_usd).toFixed(2) : '—'}</td></tr>
                    </table>
                </div>
                <div class="col-md-6">
                    <table class="table table-sm table-bordered mb-0">
                        <tr><th>User Wallet</th><td><small class="font-monospace">${d.user_wallet}</small></td></tr>
                        <tr><th>Contract</th><td><small class="font-monospace">${explorerLink}</small></td></tr>
                        <tr><th>Tx Hash</th><td><small class="font-monospace">${txLink}</small></td></tr>
                        <tr><th>Created</th><td><small>${d.created_at || '—'}</small></td></tr>
                        <tr><th>Deployed At</th><td><small>${d.deployed_at || '—'}</small></td></tr>
                        <tr><th>Fee Tx Hash</th><td><small class="font-monospace">${d.platform_fee_tx_hash || '—'}</small></td></tr>
                        <tr><th>Donation Tx</th><td><small class="font-monospace">${d.donation_tx_hash || '—'}</small></td></tr>
                    </table>
                </div>
            </div>
        `;
        new bootstrap.Modal(document.getElementById('detailModal')).show();
    }
    </script>
</body>
</html>
