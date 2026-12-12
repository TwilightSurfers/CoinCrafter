<?php
// /craft/admin/database-management.php - MODIFIED VERSION FOR HTML FORM_OPTIONS WITH DESCRIPTIVE PLACEHOLDERS
define('ABSPATH', dirname(__DIR__) . '/');
require_once '../config.php';
require_once '../classes/SecurityManager.php';
require_once '../classes/CSRFProtection.php';
require_once '../classes/InputSanitizer.php';

session_start();

// Generate CSRF token ONCE at top of page - only if needed
if (!isset($_SESSION['csrf_token']) || !isset($_SESSION['csrf_token_time']) || 
    (time() - $_SESSION['csrf_token_time']) > 3600) {
    $csrfToken = CSRFProtection::generateToken();
} else {
    $csrfToken = $_SESSION['csrf_token'];
}
$csrfField = "<input type='hidden' name='csrf_token' value='{$csrfToken}'>";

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

$tables = ['chains', 'tiers', 'contract_templates', 'available_contracts', 'deployments', 'admin_users', 'secure_settings', 'gas_prices', 'email_logs', 'system_logs', 'admin_audit_log', 'deployment_errors', 'error_translations'];
$selectedTable = $_GET['table'] ?? 'chains';
if (!in_array($selectedTable, $tables)) {
    $selectedTable = 'chains';
}

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && CSRFProtection::validateToken($_POST['csrf_token'] ?? '')) {
    $action = $_POST['action'] ?? '';
    $security = new SecurityManager();

    try {
        if ($action === 'update') {
            error_log("=== UPDATE DEBUG START ===");
            
            // Define tables that use string IDs instead of numeric
            $stringIdTables = ['chains', 'tiers', 'contract_templates'];
            
            // Use appropriate sanitization based on table type
            if (in_array($selectedTable, $stringIdTables)) {
                $id = InputSanitizer::sanitizeString($_POST['id'], 50);
            } else {
                $id = InputSanitizer::sanitizeNumeric($_POST['id']);
            }
            
            $fields = $_POST['fields'] ?? [];
            
            $updateFields = [];
            $params = [];
            // Define JSON fields (excluding form_options)
            $jsonFields = ['training_guide_text', 'context', 'details', 'validation_rules'];

            foreach ($fields as $key => $value) {
                if ($key === 'id') continue;
                
                error_log("Processing update field: $key = " . substr($value, 0, 100) . (strlen($value) > 100 ? '...' : ''));
                
                // Handle form_options as HTML
                if ($key === 'form_options') {
                    $sanitizedValue = InputSanitizer::sanitizeString($value);
                    error_log("HTML field sanitized for update: $key");
                } elseif (in_array($key, $jsonFields)) {
                    error_log("Processing JSON field for update: $key");
                    
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $sanitizedValue = $value;
                        error_log("Valid JSON field for update: $key");
                    } else {
                        error_log("Converting placeholder text to JSON for update field: $key");
                        
                        if ($key === 'training_guide_text') {
                            if (empty($value) || trim($value) === '') {
                                $sanitizedValue = json_encode([
                                    'contract' => 'N/A (IN DEVELOPMENT)',
                                    'liquidity' => 'N/A (IN DEVELOPMENT)'
                                ]);
                            } else {
                                $sanitizedValue = json_encode([
                                    'contract' => trim($value),
                                    'liquidity' => trim($value)
                                ]);
                            }
                            error_log("Converted training_guide_text for update to: " . $sanitizedValue);
                        } else {
                            if (empty($value) || trim($value) === '') {
                                $sanitizedValue = json_encode('N/A (IN DEVELOPMENT)');
                            } else {
                                $sanitizedValue = json_encode(trim($value));
                            }
                            error_log("Converted text to JSON string for update $key: " . $sanitizedValue);
                        }
                    }
                    
                    $finalCheck = json_decode($sanitizedValue, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        throw new Exception("Failed to create valid JSON for field '$key': " . json_last_error_msg());
                    }
                    
                    error_log("JSON field processed successfully for update: $key");
                } else {
                    $sanitizedValue = InputSanitizer::sanitizeString($value);
                    error_log("Regular field sanitized for update: $key");
                }
                
                // Special handling for encrypted fields
                if ($selectedTable === 'admin_users' && $key === 'email') {
                    $sanitizedValue = $security->encryptData(InputSanitizer::sanitizeEmail($value));
                    error_log("Email field encrypted for update: $key");
                } elseif ($selectedTable === 'admin_users' && $key === 'password_hash' && !empty($value)) {
                    $sanitizedValue = $security->hashPassword($value);
                    error_log("Password field hashed for update: $key");
                } elseif ($selectedTable === 'secure_settings' && $key === 'setting_value') {
                    $sanitizedValue = $security->encryptData($value);
                    error_log("Setting value encrypted for update: $key");
                }
                
                $updateFields[] = "`$key` = ?";
                $params[] = $sanitizedValue;
                
                error_log("Added to update query - Column: $key, Value length: " . strlen($sanitizedValue));
            }
            $params[] = $id;

            if (!empty($updateFields)) {
                $sql = "UPDATE `$selectedTable` SET " . implode(', ', $updateFields) . " WHERE id = ?";
                error_log("Update SQL to execute: " . $sql);
                error_log("Update parameter count: " . count($params));
                
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                
                error_log("Update successful! Affected rows: " . $stmt->rowCount());
                $message = "Record updated successfully.";
                $messageType = "success";
            } else {
                error_log("ERROR: No fields to update");
                $message = "Error: No fields to update.";
                $messageType = "danger";
            }
            
        } elseif ($action === 'delete') {
            $stringIdTables = ['chains', 'tiers', 'contract_templates'];
            if (in_array($selectedTable, $stringIdTables)) {
                $id = InputSanitizer::sanitizeString($_POST['id'], 50);
            } else {
                $id = InputSanitizer::sanitizeNumeric($_POST['id']);
            }
            
            $stmt = $pdo->prepare("DELETE FROM `$selectedTable` WHERE id = ?");
            $stmt->execute([$id]);
            $message = "Record deleted successfully.";
            $messageType = "success";
            
        } elseif ($action === 'insert') {
            error_log("=== INSERT DEBUG START ===");
            $fields = $_POST['fields'] ?? [];
            
            $columns = [];
            $placeholders = [];
            $params = [];
            // Define JSON fields (excluding form_options)
            $jsonFields = ['training_guide_text', 'context', 'details', 'validation_rules'];

            foreach ($fields as $key => $value) {
                error_log("Processing field: $key = " . substr($value, 0, 100) . (strlen($value) > 100 ? '...' : ''));
                
                if (empty($value) && $key !== 'description') {
                    error_log("Skipping empty field: $key");
                    continue;
                }
                
                error_log("Including field: $key");
                
                // Handle form_options as HTML
                if ($key === 'form_options') {
                    $sanitizedValue = InputSanitizer::sanitizeString($value);
                    error_log("HTML field sanitized: $key");
                } elseif (in_array($key, $jsonFields)) {
                    error_log("Processing JSON field: $key");
                    
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $sanitizedValue = $value;
                        error_log("Valid JSON field: $key");
                    } else {
                        error_log("Converting placeholder text to JSON for field: $key");
                        
                        if ($key === 'training_guide_text') {
                            if (empty($value) || trim($value) === '') {
                                $sanitizedValue = json_encode([
                                    'contract' => 'N/A (IN DEVELOPMENT)',
                                    'liquidity' => 'N/A (IN DEVELOPMENT)'
                                ]);
                            } else {
                                $sanitizedValue = json_encode([
                                    'contract' => trim($value),
                                    'liquidity' => trim($value)
                                ]);
                            }
                            error_log("Converted training_guide_text to: " . $sanitizedValue);
                        } else {
                            if (empty($value) || trim($value) === '') {
                                $sanitizedValue = json_encode('N/A (IN DEVELOPMENT)');
                            } else {
                                $sanitizedValue = json_encode(trim($value));
                            }
                            error_log("Converted text to JSON string for $key: " . $sanitizedValue);
                        }
                        
                        $finalCheck = json_decode($sanitizedValue, true);
                        if (json_last_error() !== JSON_ERROR_NONE) {
                            throw new Exception("Failed to create valid JSON for field '$key': " . json_last_error_msg());
                        }
                        
                        error_log("JSON field processed successfully: $key");
                    }
                } else {
                    $sanitizedValue = InputSanitizer::sanitizeString($value);
                    error_log("Regular field sanitized: $key");
                }
                
                // Special handling for encrypted fields
                if ($selectedTable === 'admin_users' && $key === 'email') {
                    $sanitizedValue = $security->encryptData(InputSanitizer::sanitizeEmail($value));
                    error_log("Email field encrypted: $key");
                } elseif ($selectedTable === 'admin_users' && $key === 'password_hash' && !empty($value)) {
                    $sanitizedValue = $security->hashPassword($value);
                    error_log("Password field hashed: $key");
                } elseif ($selectedTable === 'secure_settings' && $key === 'setting_value') {
                    $sanitizedValue = $security->encryptData($value);
                    error_log("Setting value encrypted: $key");
                }
                
                $columns[] = "`$key`";
                $placeholders[] = "?";
                $params[] = $sanitizedValue;
                
                error_log("Added to query - Column: $key, Value length: " . strlen($sanitizedValue));
            }

            if (!empty($columns)) {
                $sql = "INSERT INTO `$selectedTable` (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $placeholders) . ")";
                error_log("SQL to execute: " . $sql);
                error_log("Parameter count: " . count($params));
                
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $insertId = $pdo->lastInsertId();
                
                error_log("Insert successful! New ID: " . $insertId);
                $message = "Record added successfully.";
                $messageType = "success";
            } else {
                error_log("ERROR: No columns to insert - all fields were empty or filtered out");
                $message = "Error: No valid fields provided.";
                $messageType = "danger";
            }
        }
    } catch (Exception $e) {
        error_log("Database operation failed: " . $e->getMessage());
        error_log("Stack trace: " . $e->getTraceAsString());
        $message = "Error: " . $e->getMessage();
        $messageType = "danger";
    }

    if ($message) {
        $_SESSION['flash_message'] = $message;
        $_SESSION['flash_type'] = $messageType;
    }
    header("Location: database-management.php?table=$selectedTable");
    exit;
}

// Get flash message
if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    $messageType = $_SESSION['flash_type'];
    unset($_SESSION['flash_message'], $_SESSION['flash_type']);
}

// Get table structure
$columns = [];
if ($selectedTable) {
    $stmt = $pdo->prepare("DESCRIBE `$selectedTable`");
    $stmt->execute();
    $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Get table data
$data = [];
if ($selectedTable) {
    if ($selectedTable === 'secure_settings') {
        $stmt = $pdo->prepare("SELECT * FROM `$selectedTable` ORDER BY setting_key");
    } elseif ($selectedTable === 'gas_prices') {
        $stmt = $pdo->prepare("SELECT * FROM `$selectedTable` ORDER BY chain_id");
    } else {
        $stmt = $pdo->prepare("SELECT * FROM `$selectedTable` ORDER BY id");
    }
    $stmt->execute();
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hasData = !empty($data);
    
    // Decrypt sensitive data and preprocess form_options for display
    if ($hasData) {
        $security = new SecurityManager();
        // Mapping for descriptive form_options labels
        $templateLabels = [
            'BASIC_ERC20' => 'Basic ERC20',
            'BASIC_REFLECTION' => 'Basic Reflection',
            'SPL_TOKEN' => 'SPL Token',
            'TOKEN_2022' => 'Token-2022',
            'ERC_4626' => 'ERC-4626',
            'EVERGROW_DIVIDENDS' => 'EverGrow Dividends',
            'GOVERNANCE_YIELD' => 'Governance + Yield',
            'OPENZEPPELIN_GOVERNOR' => 'OpenZeppelin Governor',
            'SAFEMOON_ENHANCED' => 'SafeMoon Enhanced',
            'ERC20PAUSABLE' => 'ERC20 Pausable'
        ];
        $tierLabels = [
            'BASIC' => 'Basic',
            'ADVANCED' => 'Advanced',
            'PREMIUM' => 'Premium'
        ];
        foreach ($data as &$row) {
            if ($selectedTable === 'admin_users' && isset($row['email'])) {
                try {
                    $row['email'] = $security->decryptData($row['email']);
                } catch (Exception $e) {
                    $row['email'] = '[Encrypted]';
                }
                if (isset($row['password_hash'])) {
                    $row['password_hash'] = '[Hidden]';
                }
            } elseif ($selectedTable === 'secure_settings' && isset($row['setting_value'])) {
                try {
                    $row['setting_value'] = $security->decryptData($row['setting_value']);
                } catch (Exception $e) {
                    $row['setting_value'] = '[Encrypted]';
                }
            } elseif ($selectedTable === 'available_contracts' && isset($row['form_options'])) {
                // Use descriptive placeholder for form_options
                $template = $row['template_id'] ?? 'Unknown';
                $tier = $row['tier_id'] ?? 'Unknown';
                $templateLabel = $templateLabels[$template] ?? $template;
                $tierLabel = $tierLabels[$tier] ?? $tier;
                $row['form_options'] = "{$tierLabel} {$templateLabel} Form";
            }
        }
    }
}

// Create column headers from table structure
$tableHeaders = [];
if (!empty($columns)) {
    foreach ($columns as $column) {
        $tableHeaders[] = $column['Field'];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">   
    <title>Database Management - Coin Crafter Pro</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="../assets/vendor/tabulator-master/dist/css/tabulator.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.4.0/css/all.min.css">
    <link href="../assets/css/admin.css" rel="stylesheet">
</head>
<body>
    <?php include 'templates/header.php'; ?>
    <div class="container-fluid mt-4">
        <div class="row">
            <div class="col-12">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h1>Database Management</h1>
                    <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#insertModal">
                        <i class="fas fa-plus"></i> Add New Record
                    </button>
                </div>

                <?php if ($message): ?>
                    <div class="alert alert-<?php echo htmlspecialchars($messageType); ?> alert-dismissible fade show" role="alert">
                        <?php echo htmlspecialchars($message); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <div class="row mb-3">
                    <div class="col-md-4">
                        <label for="tableSelect" class="form-label">Select Table</label>
                        <select id="tableSelect" class="form-select">
                            <?php foreach ($tables as $table): ?>
                                <option value="<?php echo htmlspecialchars(trim($table)); ?>" <?php echo $selectedTable === $table ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($table); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Selected Row Actions</label>
                        <div>
                            <button id="editBtn" class="btn btn-primary btn-action action-buttons" disabled>
                                <i class="fas fa-edit"></i> Edit
                            </button>
                            <button id="deleteBtn" class="btn btn-danger btn-action action-buttons" disabled>
                                <i class="fas fa-trash"></i> Delete
                            </button>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Table Info</label>
                        <div class="small text-muted">
                            Records: <?php echo count($data); ?> | 
                            Columns: <?php echo count($columns); ?>
                            <?php if (!$hasData): ?>
                                <br><span class="text-warning"><i class="fas fa-exclamation-triangle"></i> No data in this table</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="table-container">
                    <div id="dataTable"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="editModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form id="editForm" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title">Edit Record</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body" id="editModalBody">
                        </div>
                    <div class="modal-footer">
                        <?php echo $csrfField; ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" id="editId">
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="insertModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form id="insertForm" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title">Add New Record to <?php echo htmlspecialchars($selectedTable); ?></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <?php foreach ($columns as $column): ?>
                                <?php if ($column['Field'] !== 'id' && 
                                          strpos($column['Field'], 'created_at') === false && 
                                          strpos($column['Field'], 'updated_at') === false): ?>
                                    <div class="col-md-6 mb-3">
                                        <label for="insert_<?php echo htmlspecialchars(trim($column['Field'])); ?>" class="form-label">
                                            <?php echo htmlspecialchars(trim($column['Field'])); ?>
                                            <?php if ($column['Null'] === 'NO'): ?>
                                                <span class="text-danger">*</span>
                                            <?php endif; ?>
                                        </label>
                                        <?php if (strpos($column['Type'], 'text') !== false || strpos($column['Type'], 'json') !== false || $column['Field'] === 'form_options'): ?>
                                            <textarea class="form-control" name="fields[<?php echo htmlspecialchars(trim($column['Field'])); ?>]" 
                                                      id="insert_<?php echo htmlspecialchars(trim($column['Field'])); ?>" 
                                                      rows="3" <?php echo $column['Null'] === 'NO' ? 'required' : ''; ?>></textarea>
                                        <?php else: ?>
                                            <input type="text" class="form-control" 
                                                   name="fields[<?php echo htmlspecialchars(trim($column['Field'])); ?>]" 
                                                   id="insert_<?php echo htmlspecialchars(trim($column['Field'])); ?>"
                                                   <?php echo $column['Null'] === 'NO' ? 'required' : ''; ?>>
                                        <?php endif; ?>
                                        <small class="form-text text-muted"><?php echo htmlspecialchars(trim($column['Type'])); ?></small>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <?php echo $csrfField; ?>
                        <input type="hidden" name="action" value="insert">
                        <button type="submit" class="btn btn-success">Add Record</button>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Confirm Delete</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Are you sure you want to delete this record? This action cannot be undone.</p>
                    <div id="deleteRecordInfo"></div>
                </div>
                <div class="modal-footer">
                    <form id="deleteForm" method="POST" class="d-inline">
                        <?php echo $csrfField; ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" id="deleteId">
                        <button type="submit" class="btn btn-danger">Delete</button>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <?php include 'templates/footer.php'; ?>
    
    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <script src="../assets/vendor/tabulator-master/dist/js/tabulator.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.min.js" integrity="sha384-89aa4glufciPv46aKltztWQEmk+Tu9W2RhzXr6VcnUUEub7F8+06RcL2RYLCOHUq" crossorigin="anonymous"></script>
    <script>
        // Pass PHP data to JavaScript
        const hasData = <?php echo $hasData ? 'true' : 'false'; ?>;
        const tableHeaders = <?php echo json_encode($tableHeaders); ?>;
        const tableData = <?php echo json_encode($data); ?>;
        const selectedTable = <?php echo json_encode($selectedTable); ?>;
    </script>
    <script src="../assets/js/database-management.js"></script>
</body>
</html>