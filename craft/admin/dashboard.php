<?php
// /craft/admin/dashboard.php
define('ABSPATH', dirname(__DIR__) . '/');
require_once '../config.php';

session_start();  // ← After config.php

if (!isset($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - Coin Crafter Pro</title>
    <link rel="icon" type="image/svg+xml" href="../assets/images/favicon.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css" integrity="sha384-nRgPTkuX86pH8yjPJUAFuASXQSSl2/bBUiNV47vSYpKFxHJhbcrGnmlYpYJMeD7a" crossorigin="anonymous">
    <link href="https://fonts.googleapis.com/css2?family=Arvo:wght@400;700&family=Lato:wght@400;700&display=swap" rel="stylesheet">
    <link href="../assets/css/admin.css" rel="stylesheet">
</head>
<body>
    <?php include 'templates/header.php'; ?>
    <div class="container mt-4">
        <h1 class="mb-4"><i class="fas fa-gauge me-2"></i>Admin Dashboard</h1>
        <div class="row row-cols-1 row-cols-md-3 g-4">
            <div class="col">
                <div class="card h-100">
                    <div class="card-body d-flex flex-column">
                        <h5 class="card-title"><i class="fas fa-database me-2 text-primary"></i>Database Management</h5>
                        <p class="card-text">Browse and edit all database tables — chains, tiers, contracts, gas prices, and more. Full add, edit, and delete support for every record.</p>
                        <div class="mt-auto">
                            <a href="database-management.php" class="btn btn-primary"><i class="fas fa-database me-1"></i> Manage Tables</a>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card h-100">
                    <div class="card-body d-flex flex-column">
                        <h5 class="card-title"><i class="fas fa-history me-2 text-primary"></i>Deployment History</h5>
                        <p class="card-text">Browse all token deployments, filter by chain or status, and view fee totals.</p>
                        <div class="mt-auto">
                            <a href="deployment-history.php" class="btn btn-primary"><i class="fas fa-history me-1"></i> View Deployments</a>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card h-100">
                    <div class="card-body d-flex flex-column">
                        <h5 class="card-title"><i class="fas fa-gear me-2 text-primary"></i>Settings</h5>
                        <p class="card-text">Configure API keys, fee and donation wallet addresses for EVM and Solana, and SMTP email notifications for the platform.</p>
                        <div class="mt-auto">
                            <a href="settings.php" class="btn btn-primary"><i class="fas fa-gear me-1"></i> Configure Settings</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php include 'templates/footer.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" integrity="sha384-I7E8VVD/ismYTF4hNIPjVp/Zjvgyol6VFvRkX/vR+Vc4jQkC+hVqc2pM8ODewa9r" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.min.js" integrity="sha384-89aa4glufciPv46aKltztWQEmk+Tu9W2RhzXr6VcnUUEub7F8+06RcL2RYLCOHUq" crossorigin="anonymous"></script>
</body>
</html>