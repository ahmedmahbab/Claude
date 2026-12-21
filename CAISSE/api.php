<?php
// api.php - Minimal API for user management and operations logging only
error_reporting(E_ALL);
ini_set('display_errors', 0); // Don't display errors in production
ini_set('log_errors', 1);

// Clear any existing output buffers to prevent conflicts
while (ob_get_level()) {
    ob_end_clean();
}

// Start session with error handling
try {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
} catch (Exception $e) {
    error_log("Session start error: " . $e->getMessage());
}

require_once 'db.php';

// Advance deposits (رصيد مقدّم): a customer pays in advance for ads, then consumes it over time.
define('DEPOSIT_STATUS', 'إيداع مقدم');     // cash in, opens a balance with its own code
define('CONSUME_STATUS', 'استهلاك مقدم');   // service taken from the balance (not new cash)
define('REFUND_STATUS', 'استرجاع');          // cash out (stored negative)
define('DEPOSIT_SERVICE', 'ADS META');
define('DEPOSIT_CODE_PREFIX', 'dep_');

function validRecordStatuses() {
    return ['دفع', 'لم يدفع', REFUND_STATUS, DEPOSIT_STATUS, CONSUME_STATUS];
}

// Set JSON response headers
header('Content-Type: application/json');

// CORS: this app is expected to be same-origin. Only allow local origins if a browser sends an Origin header.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin) {
    $host = parse_url($origin, PHP_URL_HOST);
    if (in_array($host, ['localhost', '127.0.0.1'], true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
}
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// Fail fast with a JSON response if the database is not reachable (common when DB was deleted).
if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
    http_response_code(500);
    $err = (isset($conn) && $conn instanceof mysqli) ? $conn->connect_error : 'No DB connection object';
    error_log("API DB connection error: " . $err);
    echo json_encode([
        'success' => false,
        'message' => 'لا يمكن الاتصال بقاعدة البيانات. إذا قمت بحذفها، استورد الملف database/alnoure1_db_ane.sql عبر phpMyAdmin ثم أعد المحاولة.'
    ]);
    exit;
}

// Get JSON input
$raw_input = file_get_contents('php://input');
$input = json_decode($raw_input, true);

// If JSON decode fails or input is empty, try to get from POST
if (!$input || !is_array($input)) {
    $input = $_POST;
}

$action = $input['action'] ?? '';

// Log API calls for debugging (redact secrets like passwords)
$logInput = $input;
foreach (['password', 'current_password', 'new_password', 'confirm_password', 'csrf_token'] as $secret) {
    unset($logInput[$secret]);
}
error_log("API Call: " . $action . " - " . json_encode($logInput));

// Add more detailed error handling
if (empty($action)) {
    error_log("Empty action received. Raw input length: " . strlen($raw_input) . ", POST keys: " . implode(',', array_keys($_POST)));
    echo json_encode(['success' => false, 'message' => 'No action specified']);
    exit;
}

try {
    switch ($action) {
        case 'get_profile':
        case 'update_profile':
        case 'change_password':
            require_once __DIR__ . '/profile_api.php';
            handleOwnAccount($action, $input);
            break;
        case 'login':
            handleLogin($input);
            break;
        case 'logout':
            handleLogout();
            break;
        case 'check_session':
            handleCheckSession();
            break;
        case 'add_record':
            handleAddRecord($input);
            break;
        case 'filter_records':
            handleFilterRecords($input);
            break;
        case 'get_transaction_by_id':
            handleGetTransactionById($input);
            break;
        case 'get_installment_info':
            handleGetInstallmentInfo($input);
            break;
        case 'update_record':
            handleUpdateRecord($input);
            break;
        case 'delete_record':
            handleDeleteRecord($input);
            break;
        case 'get_unpaid_count':
            handleGetUnpaidCount();
            break;
        case 'get_users':
            handleGetUsers();
            break;
        case 'add_user':
            handleAddUser($input);
            break;
        case 'get_user_details':
            handleGetUserDetails($input);
            break;
        case 'update_user':
            handleUpdateUser($input);
            break;
        case 'delete_user':
            handleDeleteUser($input);
            break;
        case 'toggle_user_status':
            handleToggleUserStatus($input);
            break;
        case 'get_customer_names':
            handleGetCustomerNames();
            break;
        case 'search_customer_names':
            handleSearchCustomerNames($input);
            break;
        case 'get_deposits':
            handleGetDeposits($input);
            break;
        case 'get_deposit_info':
            handleGetDepositInfo($input);
            break;
        case 'request_deposit_refund':
            handleRequestDepositRefund($input);
            break;
        case 'get_change_requests':
            handleGetChangeRequests($input);
            break;
        case 'review_change_request':
            handleReviewChangeRequest($input);
            break;
        case 'get_pending_requests_count':
            handleGetPendingRequestsCount();
            break;
        case 'get_prices':
            handleGetPrices();
            break;
        case 'save_price':
            handleSavePrice($input);
            break;
        case 'delete_price':
            handleDeletePrice($input);
            break;
        default:
            throw new Exception('Unknown action: ' . $action);
    }
} catch (Exception $e) {
    error_log("API Error: " . $e->getMessage());
    $isAuthError = ($e->getMessage() === 'Authentication required');
    echo json_encode([
        'success' => false,
        'message' => $isAuthError ? 'انتهت الجلسة. يرجى تسجيل الدخول من جديد.' : $e->getMessage(),
        'auth_required' => $isAuthError
    ]);
}

function handleLogin($input) {
    global $conn;
    
    try {
        // Ensure session is started
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        $username = $input['username'] ?? '';
        $password = $input['password'] ?? '';
        
        if (empty($username) || empty($password)) {
            echo json_encode(['success' => false, 'message' => 'اسم المستخدم وكلمة المرور مطلوبان']);
            exit;
        }
        
        $stmt = $conn->prepare("SELECT * FROM users WHERE username = ? AND is_active = 1");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 1) {
            $user = $result->fetch_assoc();
            // Check if password is hashed (starts with $2y$) or plain text
            $passwordVerified = false;
            $passwordNeedsRehash = false;
            
            if (strpos($user['password'], '$2y$') === 0) {
                // Password is already hashed
                $passwordVerified = password_verify($password, $user['password']);
            } else {
                // Password is plain text (old format)
                $passwordVerified = ($password === $user['password']);
                $passwordNeedsRehash = true;
            }
            
            if ($passwordVerified) {
                // If password is plain text, update it to hashed format
                if ($passwordNeedsRehash) {
                    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                    $update_stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                    $update_stmt->bind_param("si", $hashed_password, $user['id']);
                    $update_stmt->execute();
                    $update_stmt->close();
                    // Update the user array with the new hashed password
                    $user['password'] = $hashed_password;
                }

                // Prevent session fixation on successful login
                session_regenerate_id(true);
                
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['full_name'] = $user['full_name'];
                
                // Close session before output
                session_write_close();
                
                // Log successful login
                file_put_contents('login_log.txt', date('Y-m-d H:i:s') . " - Login successful: {$user['username']}\n", FILE_APPEND);
                
                echo json_encode([
                    'success' => true,
                    'user' => [
                        'id' => $user['id'],
                        'username' => $user['username'],
                        'full_name' => $user['full_name'],
                        'role' => $user['role']
                    ]
                ]);
                exit;
            } else {
                file_put_contents('login_log.txt', date('Y-m-d H:i:s') . " - Login failed (wrong password): $username\n", FILE_APPEND);
                echo json_encode(['success' => false, 'message' => 'اسم المستخدم أو كلمة المرور غير صحيحة']);
                exit;
            }
        } else {
            file_put_contents('login_log.txt', date('Y-m-d H:i:s') . " - Login failed (user not found): $username\n", FILE_APPEND);
            echo json_encode(['success' => false, 'message' => 'اسم المستخدم أو كلمة المرور غير صحيحة']);
            exit;
        }
    } catch (Exception $e) {
        error_log("handleLogin error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Login error: ' . $e->getMessage()]);
        exit;
    }
}

function handleLogout() {
    try {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        if (isset($_SESSION['username'])) {
            file_put_contents('login_log.txt', date('Y-m-d H:i:s') . " - Logout: {$_SESSION['username']}\n", FILE_APPEND);
        }
        
        session_destroy();
        echo json_encode(['success' => true]);
        exit;
    } catch (Exception $e) {
        error_log("handleLogout error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Logout error: ' . $e->getMessage()]);
        exit;
    }
}

function handleCheckSession() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['user_id'])) {
        echo json_encode(['success' => false, 'message' => 'No active session']);
        exit;
    }
    requireAuth();
    try {
        // Clear any output buffers
        while (ob_get_level()) {
            ob_end_clean();
        }
        
        // Ensure session is started
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        // Check if session variables exist and are valid
        if (isset($_SESSION['user_id']) && !empty($_SESSION['user_id'])) {
            $response = [
                'success' => true,
                'user' => [
                    'id' => $_SESSION['user_id'],
                    'username' => $_SESSION['username'] ?? '',
                    'full_name' => $_SESSION['full_name'] ?? '',
                    'role' => $_SESSION['role'] ?? 'user'
                ]
            ];
            
            // Make sure to close session before output
            session_write_close();
            
            // Clear any headers that might interfere
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            
            // Send response
            echo json_encode($response);
            exit; // Important: exit after sending response
        } else {
            echo json_encode(['success' => false, 'message' => 'No active session']);
            exit;
        }
    } catch (Exception $e) {
        error_log("handleCheckSession error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Session error: ' . $e->getMessage()]);
        exit;
    }
}

function requireAuth() {
    global $conn;
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (!empty($_SESSION['user_id'])) {
        $stmt = $conn->prepare("SELECT username, full_name, role FROM users WHERE id = ? AND is_active = 1");
        $stmt->bind_param("i", $_SESSION['user_id']);
        $stmt->execute();
        $activeUser = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$activeUser) {
            $_SESSION = [];
            throw new Exception('Authentication required');
        }
        foreach ($activeUser as $key => $value) $_SESSION[$key] = $value;
    }
    try {
        // Ensure session is started
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
            error_log("requireAuth: Authentication failed - no user_id in session");
            throw new Exception('Authentication required');
        }
        
        error_log("requireAuth: Authentication successful for user " . $_SESSION['username']);
    } catch (Exception $e) {
        error_log("requireAuth error: " . $e->getMessage());
        throw $e;
    }
}

function requireAdmin() {
    requireAuth();
    if (($_SESSION['role'] ?? '') !== 'admin') {
        error_log("requireAdmin: Admin privileges required for user " . ($_SESSION['username'] ?? 'unknown'));
        throw new Exception('Admin privileges required');
    }
}

function generateOperationId($date, $userId, $username, $sequenceOffset = 0) {
    // New format: userId-YYYY-DD-MM-seq (example: 1-2026-31-01-001).
    // Sequence is computed from matching prefixes only, so legacy IDs
    // do not block inserts.
    global $conn;

    $dateObj = new DateTime($date);
    $datePattern = $dateObj->format('Y-m-d');
    $userIdStr = strval($userId);
    $year = $dateObj->format('Y');
    $day = $dateObj->format('d');
    $month = $dateObj->format('m');
    $prefix = $userIdStr . '-' . $year . '-' . $day . '-' . $month . '-';

    $stmt = $conn->prepare("SELECT `رقم العملية` FROM operations WHERE `التاريخ` = ? AND `المحرر` = ? AND `رقم العملية` LIKE ?");
    if (!$stmt) {
        throw new Exception('Failed to prepare operation id query: ' . $conn->error);
    }

    $likePattern = $prefix . '%';
    $stmt->bind_param("sss", $datePattern, $username, $likePattern);
    $stmt->execute();
    $result = $stmt->get_result();

    $maxSequence = 0;
    while ($row = $result->fetch_assoc()) {
        $existingId = strval($row['رقم العملية'] ?? '');
        if (strpos($existingId, $prefix) !== 0) {
            continue;
        }

        $sequencePart = substr($existingId, strlen($prefix));
        if ($sequencePart !== '' && ctype_digit($sequencePart)) {
            $seq = intval($sequencePart);
            if ($seq > $maxSequence) {
                $maxSequence = $seq;
            }
        }
    }
    $stmt->close();

    $sequence = $maxSequence + 1 + max(0, intval($sequenceOffset));
    $sequencePadded = str_pad(strval($sequence), 3, '0', STR_PAD_LEFT);
    return $prefix . $sequencePadded;
}

function normalizeMatchValue($value) {
    $normalized = trim((string)$value);
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($normalized, 'UTF-8');
    }
    return strtolower($normalized);
}

function extractTotalAmountFromDetails($details) {
    $detailsText = (string)$details;
    if (preg_match('/إجمالي المشروع:\s*([0-9]+(?:\.[0-9]+)?)/u', $detailsText, $m)) {
        return floatval($m[1]);
    }
    return null;
}

function getInstallmentGroupInfo($groupId) {
    global $conn;

    $stmt = $conn->prepare("SELECT `إسم الزبون` AS customer, `الخدمة` AS service, `المبلغ` AS amount, `تفصيل` AS details FROM operations WHERE `project_id` = ? ORDER BY `التاريخ` ASC, `رقم العملية` ASC");
    if (!$stmt) {
        throw new Exception('فشل تحميل بيانات التقسيط: ' . $conn->error);
    }

    $stmt->bind_param("s", $groupId);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows === 0) {
        $stmt->close();
        throw new Exception('رمز المتابعة غير موجود');
    }

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();

    $first = $rows[0];
    $customer = trim((string)($first['customer'] ?? ''));
    $service = trim((string)($first['service'] ?? ''));

    $totalAmount = null;
    $paidAmount = 0.0;
    $secondExists = false;

    foreach ($rows as $row) {
        $paidAmount += floatval($row['amount'] ?? 0);
        $detailsText = (string)($row['details'] ?? '');

        if ($totalAmount === null) {
            $parsedTotal = extractTotalAmountFromDetails($detailsText);
            if ($parsedTotal !== null && $parsedTotal > 0) {
                $totalAmount = $parsedTotal;
            }
        }

        $hasSecondMarker = function_exists('mb_strpos')
            ? (mb_strpos($detailsText, 'الشطر الثاني', 0, 'UTF-8') !== false)
            : (strpos($detailsText, 'الشطر الثاني') !== false);
        if ($hasSecondMarker) {
            $secondExists = true;
        }
    }

    if ($totalAmount === null || $totalAmount <= 0) {
        // Backward compatibility: old records may not have total amount saved.
        // If both halves already exist, treat total as fully paid amount.
        // If only one installment exists, assume two equal halves.
        if ($secondExists) {
            $totalAmount = $paidAmount;
        } elseif (count($rows) === 1) {
            $totalAmount = $paidAmount * 2;
        } else {
            throw new Exception('لا يمكن تحديد المبلغ الإجمالي من العملية الأولى');
        }
    }

    $remainingAmount = max(0.0, $totalAmount - $paidAmount);

    return [
        'customer' => $customer,
        'service' => $service,
        'total_amount' => round($totalAmount, 2),
        'paid_amount' => round($paidAmount, 2),
        'remaining_amount' => round($remainingAmount, 2),
        'second_exists' => $secondExists
    ];
}

function handleAddRecord($input) {
    global $conn;
    requireAuth();
    
    $date = trim((string)($input['date'] ?? ''));
    $customer = trim((string)($input['customer'] ?? ''));
    $amount = floatval($input['amount'] ?? 0);
    $source = trim((string)($input['source'] ?? ''));
    $service = trim((string)($input['service'] ?? ''));
    $details = trim((string)($input['details'] ?? ''));
    $status = trim((string)($input['status'] ?? ''));
    $transactionType = 'بيع';
    $editor = $_SESSION['username'];
    $userId = $_SESSION['user_id'];

    if (empty($date)) {
        $date = date('Y-m-d');
    }

    if (!in_array($status, validRecordStatuses(), true)) {
        throw new Exception('الحالة غير صالحة');
    }

    if ($status === DEPOSIT_STATUS || $status === CONSUME_STATUS) {
        handleAddDepositRecord($status, $date, $customer, $amount, $source, $details, $input);
        return;
    }

    if (empty($customer) || empty($source) || empty($service) || empty($status)) {
        throw new Exception('جميع الحقول مطلوبة');
    }

    if ($amount <= 0) {
        throw new Exception('المبلغ غير صحيح');
    }

    // الاسترجاع: عملية تُخرج أموالاً، تُسجَّل بالسالب مع ذكر السبب في التفاصيل.
    $isRefund = ($status === 'استرجاع');
    if ($isRefund && $details === '') {
        throw new Exception('يرجى ذكر سبب الاسترجاع في التفاصيل');
    }

    // A refund takes money out of the cash box: sales staff request it, an admin approves it.
    if ($isRefund && ($_SESSION['role'] ?? '') !== 'admin') {
        createRefundRequest($date, $customer, $amount, $source, $service, $details);
        return;
    }

    // Split-payment tracking data (uses existing project_id column)
    $project_id = null;
    $supplier_name = null;
    $supplier_cost = 0.0;
    $installment_group_id = trim((string)($input['installment_group_id'] ?? ''));
    $installment_part = trim((string)($input['installment_part'] ?? ''));
    $total_amount = floatval($input['total_amount'] ?? 0);
    
    if (($input['is_installment'] ?? false) && !$isRefund) {
        if ($installment_part === '') {
            $installment_part = 'full';
        }

        if (!in_array($installment_part, ['first', 'second', 'full'], true)) {
            throw new Exception('نوع الشطر غير صالح');
        }

        if ($installment_part === 'first') {
            if ($total_amount <= 0) {
                throw new Exception('المبلغ الإجمالي للمشروع مطلوب');
            }
            if ($amount >= $total_amount) {
                throw new Exception('الشطر الأول يجب أن يكون أقل من المبلغ الإجمالي');
            }
            $project_id = uniqid('proj_');
            $details = $details ? ($details . ' | الشطر الأول') : 'الشطر الأول';
        } else if ($installment_part === 'second') {
            if ($installment_group_id === '') {
                throw new Exception('رمز متابعة الشطر الأول مطلوب');
            }

            $groupInfo = getInstallmentGroupInfo($installment_group_id);

            if (normalizeMatchValue($customer) !== normalizeMatchValue($groupInfo['customer'])) {
                throw new Exception('رمز المتابعة لا يخص نفس العميل');
            }

            if (normalizeMatchValue($service) !== normalizeMatchValue($groupInfo['service'])) {
                throw new Exception('رمز المتابعة لا يخص نفس الخدمة');
            }

            if ($groupInfo['second_exists']) {
                throw new Exception('تم تسجيل الشطر الثاني مسبقًا لهذا الرمز');
            }

            $remainingAmount = floatval($groupInfo['remaining_amount']);
            if ($remainingAmount <= 0) {
                throw new Exception('لا يوجد مبلغ متبقي لهذا الرمز');
            }

            if (abs($amount - $remainingAmount) > 0.01) {
                throw new Exception('مبلغ الشطر الثاني يجب أن يساوي المبلغ المتبقي');
            }

            $project_id = $installment_group_id;
            $total_amount = floatval($groupInfo['total_amount']);
            $details = $details ? ($details . ' | الشطر الثاني') : 'الشطر الثاني';
        } else {
            if ($total_amount <= 0) {
                throw new Exception('المبلغ الإجمالي للمشروع مطلوب');
            }

            if (abs($amount - $total_amount) > 0.01) {
                throw new Exception('في الدفع الكامل يجب أن يساوي المبلغ الإجمالي');
            }

            $details = $details ? ($details . ' | دفع كامل') : 'دفع كامل';
        }

        if ($project_id && strpos($details, "رمز متابعة: {$project_id}") === false) {
            $details = $details ? ($details . " | رمز متابعة: {$project_id}") : "رمز متابعة: {$project_id}";
        }

        if ($total_amount > 0 && strpos($details, 'إجمالي المشروع:') === false) {
            $details = $details ? ($details . ' | إجمالي المشروع: ' . number_format($total_amount, 2, '.', '')) : ('إجمالي المشروع: ' . number_format($total_amount, 2, '.', ''));
        }
    }

    if ($isRefund) {
        $amount = -abs($amount);
    }

    $operationId = insertOperationRecord($date, $customer, $amount, $source, $service, $details, $status, $editor, $userId, $project_id, $supplier_name, $supplier_cost);
    echo json_encode([
        'success' => true,
        'message' => 'تم إضافة السجل بنجاح',
        'operation_id' => $operationId,
        'project_id' => $project_id,
        'installment_part' => $installment_part
    ]);
}

// Inserts one operation and returns its generated id (retries on a concurrent duplicate id).
function insertOperationRecord($date, $customer, $amount, $source, $service, $details, $status, $editor, $userId, $project_id = null, $supplier_name = null, $supplier_cost = 0.0) {
    global $conn;
    $transactionType = 'بيع';
    $maxAttempts = 5;
    for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
        $operationId = generateOperationId($date, $userId, $editor, $attempt);
        $stmt = $conn->prepare("INSERT INTO operations (`رقم العملية`, `التاريخ`, `إسم الزبون`, `المبلغ`, `الصندوق`, `الخدمة`, `تفصيل`, `حالة الدفع`, `العملية`, `المحرر`, `project_id`, `supplier_name`, `supplier_cost`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        if (!$stmt) {
            throw new Exception('Failed to prepare insert statement: ' . $conn->error);
        }

        $stmt->bind_param("sssdssssssssd", $operationId, $date, $customer, $amount, $source, $service, $details, $status, $transactionType, $editor, $project_id, $supplier_name, $supplier_cost);

        if ($stmt->execute()) {
            $stmt->close();
            return $operationId;
        }

        $stmtError = $stmt->error;
        $stmtErrno = intval($stmt->errno);
        $stmt->close();

        // Duplicate key can happen when two requests submit at the same instant.
        if ($stmtErrno === 1062) {
            error_log("insertOperationRecord duplicate operation id on attempt " . ($attempt + 1) . " for user {$editor}");
            continue;
        }

        throw new Exception('فشل إضافة السجل: ' . $stmtError);
    }

    throw new Exception('تعذر إنشاء رقم عملية فريد. يرجى إعادة المحاولة.');
}

function handleFilterRecords($input) {
    global $conn;
    requireAuth();
    
    $conditions = [];
    $params = [];
    $types = "";
    
    if (!empty($input['id'])) {
        $conditions[] = "`رقم العملية` = ?";
        $params[] = $input['id'];
        $types .= "s";
    }
    
    // A search by operation id or tracking code must find the record whatever its date.
    $ignoreDates = !empty($input['id']) || !empty($input['project_id']);

    if (!$ignoreDates && !empty($input['fromDate'])) {
        $conditions[] = "`التاريخ` >= ?";
        $params[] = $input['fromDate'];
        $types .= "s";
    }
    
    if (!$ignoreDates && !empty($input['toDate'])) {
        $conditions[] = "`التاريخ` <= ?";
        $params[] = $input['toDate'];
        $types .= "s";
    }
    
    if (!empty($input['source'])) {
        $conditions[] = "`الصندوق` = ?";
        $params[] = $input['source'];
        $types .= "s";
    }
    
    if (!empty($input['service'])) {
        $conditions[] = "`الخدمة` = ?";
        $params[] = $input['service'];
        $types .= "s";
    }
    
    if (!empty($input['status'])) {
        $conditions[] = "`حالة الدفع` = ?";
        $params[] = $input['status'];
        $types .= "s";
    }
    
    if (!empty($input['customer'])) {
        $conditions[] = "`إسم الزبون` LIKE ?";
        $params[] = '%' . $input['customer'] . '%';
        $types .= "s";
    }
    
    if (!empty($input['transactionType'])) {
        $conditions[] = "`العملية` = ?";
        $params[] = $input['transactionType'];
        $types .= "s";
    }
    
    // Add editor filter - only available to admin users
    if (!empty($input['editor']) && $_SESSION['role'] === 'admin') {
        $conditions[] = "`المحرر` = ?";
        $params[] = $input['editor'];
        $types .= "s";
    }
    
    if (!empty($input['project_id'])) {
        $conditions[] = "`project_id` = ?";
        $params[] = $input['project_id'];
        $types .= "s";
    }
    
    $sql = "SELECT *, (SELECT full_name FROM users WHERE username = operations.`المحرر`) as editor_full_name FROM operations";
    if (!empty($conditions)) {
        $sql .= " WHERE " . implode(" AND ", $conditions);
    }
    // Order by date first because operation id is now a string (new format may not sort chronologically).
    $sql .= " ORDER BY `التاريخ` DESC, `رقم العملية` DESC";
    
    if (!empty($params)) {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
    } else {
        $result = $conn->query($sql);
    }
    
    $records = [];
    while ($row = $result->fetch_assoc()) {
        $records[] = $row;
    }
    
    echo json_encode($records);
}

function handleGetTransactionById($input) {
    global $conn;
    requireAuth();
    
    $id = $input['id'] ?? '';
    
    if (empty($id)) {
        echo json_encode(['success' => false, 'message' => 'معرف العملية مطلوب']);
        return;
    }
    
    $stmt = $conn->prepare("SELECT * FROM operations WHERE `رقم العملية` = ?");
    $stmt->bind_param("s", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 1) {
        echo json_encode(['success' => true, 'data' => $result->fetch_assoc()]);
    } else {
        echo json_encode(['success' => false, 'message' => 'السجل غير موجود']);
    }
}

function handleGetInstallmentInfo($input) {
    requireAuth();

    $groupId = trim((string)($input['installment_group_id'] ?? ''));
    if ($groupId === '') {
        echo json_encode(['success' => false, 'message' => 'رمز المتابعة مطلوب']);
        return;
    }

    $info = getInstallmentGroupInfo($groupId);
    echo json_encode([
        'success' => true,
        'installment_group_id' => $groupId,
        'customer' => $info['customer'],
        'service' => $info['service'],
        'total_amount' => $info['total_amount'],
        'paid_amount' => $info['paid_amount'],
        'remaining_amount' => $info['remaining_amount'],
        'second_exists' => $info['second_exists']
    ]);
}

function handleUpdateRecord($input) {
    global $conn;
    requireAuth();

    $id = trim((string)($input['id'] ?? ''));
    if ($id === '') {
        throw new Exception('معرف العملية مطلوب');
    }

    // Sales staff cannot change a record directly: their change goes to the admin for approval.
    if (($_SESSION['role'] ?? '') !== 'admin') {
        createEditRequest($id, $input);
        return;
    }

    $conn->begin_transaction();
    try {
        applyRecordUpdate($id, $input);
        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        throw $e;
    }
    echo json_encode(['success' => true, 'message' => 'تم تحديث السجل بنجاح']);
}

function recordUpdateFields($input) {
    return [
        'date' => trim((string)($input['date'] ?? '')),
        'customer' => trim((string)($input['customer'] ?? '')),
        'amount' => floatval($input['amount'] ?? 0),
        'source' => trim((string)($input['source'] ?? '')),
        'service' => trim((string)($input['service'] ?? '')),
        'details' => trim((string)($input['details'] ?? '')),
        'status' => trim((string)($input['status'] ?? '')),
    ];
}

function fetchOperation($id, $forUpdate = false) {
    global $conn;
    $stmt = $conn->prepare("SELECT * FROM operations WHERE `رقم العملية` = ?" . ($forUpdate ? " FOR UPDATE" : ""));
    $stmt->bind_param("s", $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function isDepositCode($code) {
    return is_string($code) && strpos($code, DEPOSIT_CODE_PREFIX) === 0;
}

// Applies an edit to an operation. The caller owns the transaction.
function applyRecordUpdate($id, $input) {
    global $conn;

    $existing = fetchOperation($id, true);
    if (!$existing) {
        throw new Exception('السجل غير موجود');
    }

    $f = recordUpdateFields($input);
    $date = $f['date'] !== '' ? $f['date'] : date('Y-m-d');
    $customer = $f['customer'];
    $amount = $f['amount'];
    $source = $f['source'];
    $service = $f['service'];
    $details = $f['details'];
    $status = $f['status'];
    $transactionType = 'بيع';

    if ($customer === '' || $source === '' || $service === '' || $status === '') {
        throw new Exception('جميع الحقول مطلوبة');
    }
    if (!in_array($status, validRecordStatuses(), true)) {
        throw new Exception('الحالة غير صالحة');
    }
    if ($amount <= 0) {
        throw new Exception('المبلغ غير صحيح');
    }

    // الاسترجاع: يُخزَّن بالسالب مع وجوب ذكر السبب في التفاصيل.
    if ($status === REFUND_STATUS) {
        if ($details === '') {
            throw new Exception('يرجى ذكر سبب الاسترجاع في التفاصيل');
        }
        $amount = -abs($amount);
    }

    // Handle project total amount update
    if (isset($input['new_total_amount']) && $input['new_total_amount'] > 0) {
        $new_total = floatval($input['new_total_amount']);
        $details = preg_replace('/إجمالي المشروع:\s*\d+(?:\.\d+)?/u', 'إجمالي المشروع: ' . number_format($new_total, 2, '.', ''), $details);
    }

    $code = $existing['project_id'] ?? '';
    $oldStatus = $existing['حالة الدفع'];
    $cascadeDeposit = false;

    if (isDepositCode($code)) {
        if ($status !== $oldStatus) {
            throw new Exception('لا يمكن تغيير حالة عمليات المقدّم');
        }
        $service = DEPOSIT_SERVICE;
        $balance = getDepositBalance($code, true);
        if (!$balance) {
            throw new Exception('حساب المقدّم غير موجود');
        }
        $oldAbs = abs(floatval($existing['المبلغ']));
        $newAbs = abs($amount);
        $used = $balance['consumed'] + $balance['refunded'] + $balance['pending_refund'];

        if ($oldStatus === DEPOSIT_STATUS) {
            $newDeposited = $balance['deposited'] - $oldAbs + $newAbs;
            if ($newDeposited + 0.005 < $used) {
                throw new Exception('لا يمكن أن يكون مبلغ المقدّم أقل مما استُهلك واسترجع منه (' . number_format($used, 2, '.', '') . ')');
            }
            $cascadeDeposit = ($customer !== $existing['إسم الزبون'] || $source !== $existing['الصندوق']);
        } else {
            // Consumption and refund always follow the deposit's customer and cash box.
            $customer = $balance['customer'];
            $source = $balance['source'];
            if ($used - $oldAbs + $newAbs > $balance['deposited'] + 0.005) {
                throw new Exception('المبلغ يتجاوز رصيد المقدّم المتاح (' . number_format($balance['deposited'] - $used + $oldAbs, 2, '.', '') . ')');
            }
        }
    } elseif ($status === DEPOSIT_STATUS || $status === CONSUME_STATUS) {
        throw new Exception('لا يمكن تحويل عملية عادية إلى عملية مقدّم. سجّلها كعملية جديدة.');
    }

    $stmt = $conn->prepare("UPDATE operations SET `التاريخ` = ?, `إسم الزبون` = ?, `المبلغ` = ?, `الصندوق` = ?, `الخدمة` = ?, `تفصيل` = ?, `حالة الدفع` = ?, `العملية` = ? WHERE `رقم العملية` = ?");
    if (!$stmt) {
        throw new Exception('فشل في إعداد الاستعلام: ' . $conn->error);
    }
    // Operation ID may be numeric (legacy) or string (new format); always bind as string.
    $stmt->bind_param("ssdssssss", $date, $customer, $amount, $source, $service, $details, $status, $transactionType, $id);
    if (!$stmt->execute()) {
        throw new Exception('فشل تحديث السجل: ' . $stmt->error);
    }
    $stmt->close();

    if ($cascadeDeposit) {
        $stmt = $conn->prepare("UPDATE operations SET `إسم الزبون` = ?, `الصندوق` = ? WHERE `project_id` = ?");
        $stmt->bind_param("sss", $customer, $source, $code);
        $stmt->execute();
        $stmt->close();
    }
}

function handleDeleteRecord($input) {
    global $conn;
    requireAdmin();
    
    $id = $input['id'] ?? '';
    
    if (empty($id)) {
        echo json_encode(['success' => false, 'message' => 'معرف العملية مطلوب']);
        return;
    }
    
    $existing = fetchOperation($id);
    if ($existing && $existing['حالة الدفع'] === DEPOSIT_STATUS && isDepositCode($existing['project_id'] ?? '')) {
        $check = $conn->prepare("SELECT COUNT(*) AS c FROM operations WHERE `project_id` = ? AND `رقم العملية` <> ?");
        $check->bind_param("ss", $existing['project_id'], $id);
        $check->execute();
        $others = intval($check->get_result()->fetch_assoc()['c']);
        $check->close();
        if ($others > 0) {
            throw new Exception('لا يمكن حذف مقدّم عليه عمليات استهلاك أو استرجاع. احذف تلك العمليات أولاً.');
        }
    }

    $stmt = $conn->prepare("DELETE FROM operations WHERE `رقم العملية` = ?");
    $stmt->bind_param("s", $id);
    
    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'message' => 'تم حذف السجل بنجاح']);
    } else {
        throw new Exception('فشل حذف السجل: ' . $conn->error);
    }
}

function handleGetUnpaidCount() {
    global $conn;
    requireAuth();
    
    $current_month = date('Y-m');
    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM operations WHERE `حالة الدفع` = 'لم يدفع' AND `التاريخ` LIKE ?");
    $month_pattern = $current_month . '%';
    $stmt->bind_param("s", $month_pattern);
    $stmt->execute();
    $result = $stmt->get_result();
    
    echo json_encode($result->fetch_assoc());
}

// User management functions
function handleGetUsers() {
    global $conn;
    requireAdmin();
    
    $result = $conn->query("SELECT id, username, full_name, role, is_active, created_at FROM users ORDER BY id");
    $users = [];
    while ($row = $result->fetch_assoc()) {
        $users[] = $row;
    }
    
    echo json_encode(['success' => true, 'users' => $users]);
}

function handleAddUser($input) {
    global $conn;
    requireAdmin();
    
    $username = $input['username'] ?? '';
    $password = $input['password'] ?? '';
    $full_name = $input['full_name'] ?? '';
    $role = $input['role'] ?? 'user';
    
    if (empty($username) || empty($password) || empty($full_name)) {
        throw new Exception('جميع الحقول مطلوبة');
    }
    if (!in_array($role, ['admin', 'user'], true)) {
        throw new Exception('الصلاحية غير صالحة');
    }
    
    // Check if username already exists
    $stmt = $conn->prepare("SELECT id FROM users WHERE username = ?");
    $stmt->bind_param("s", $username);
    $stmt->execute();
    if ($stmt->get_result()->num_rows > 0) {
        throw new Exception('اسم المستخدم موجود بالفعل');
    }
    
    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
    
    $stmt = $conn->prepare("INSERT INTO users (username, password, full_name, role) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("ssss", $username, $hashed_password, $full_name, $role);
    
    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'message' => 'تم إضافة المستخدم بنجاح']);
    } else {
        throw new Exception('فشل إضافة المستخدم: ' . $conn->error);
    }
}

function handleGetUserDetails($input) {
    global $conn;
    requireAdmin();
    
    $id = intval($input['id'] ?? 0);
    
    $stmt = $conn->prepare("SELECT id, username, full_name, role, is_active FROM users WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 1) {
        echo json_encode(['success' => true, 'user' => $result->fetch_assoc()]);
    } else {
        echo json_encode(['success' => false, 'message' => 'المستخدم غير موجود']);
    }
}

function handleUpdateUser($input) {
    global $conn;
    requireAdmin();
    
    $id = intval($input['id'] ?? 0);
    $username = $input['username'] ?? '';
    $full_name = $input['full_name'] ?? '';
    $role = $input['role'] ?? 'user';
    $password = $input['password'] ?? '';
    
    if (empty($username) || empty($full_name)) {
        throw new Exception('اسم المستخدم والاسم الكامل مطلوبان');
    }
    if (!in_array($role, ['admin', 'user'], true)) {
        throw new Exception('الصلاحية غير صالحة');
    }
    // Prevent the admin from removing their own admin role (would lock them out).
    if ($id == $_SESSION['user_id'] && $role !== 'admin') {
        throw new Exception('لا يمكنك إزالة صلاحية المدير من حسابك الخاص');
    }
    
    // Check if username is taken by another user
    $stmt = $conn->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
    $stmt->bind_param("si", $username, $id);
    $stmt->execute();
    if ($stmt->get_result()->num_rows > 0) {
        throw new Exception('اسم المستخدم موجود بالفعل');
    }
    
    if (!empty($password)) {
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("UPDATE users SET username = ?, password = ?, full_name = ?, role = ? WHERE id = ?");
        $stmt->bind_param("ssssi", $username, $hashed_password, $full_name, $role, $id);
    } else {
        $stmt = $conn->prepare("UPDATE users SET username = ?, full_name = ?, role = ? WHERE id = ?");
        $stmt->bind_param("sssi", $username, $full_name, $role, $id);
    }
    
    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'message' => 'تم تحديث المستخدم بنجاح']);
    } else {
        throw new Exception('فشل تحديث المستخدم: ' . $conn->error);
    }
}

function handleDeleteUser($input) {
    global $conn;
    requireAdmin();
    
    $id = intval($input['id'] ?? 0);
    
    // Prevent admin from deleting themselves
    if ($id == $_SESSION['user_id']) {
        throw new Exception('لا يمكنك حذف حسابك الخاص');
    }
    
    $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
    $stmt->bind_param("i", $id);
    
    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'message' => 'تم حذف المستخدم بنجاح']);
    } else {
        throw new Exception('فشل حذف المستخدم: ' . $conn->error);
    }
}

function handleToggleUserStatus($input) {
    global $conn;
    requireAdmin();
    
    $id = intval($input['id'] ?? 0);
    
    // Prevent admin from deactivating themselves
    if ($id == $_SESSION['user_id']) {
        throw new Exception('لا يمكنك تعطيل حسابك الخاص');
    }
    
    $stmt = $conn->prepare("UPDATE users SET is_active = NOT is_active WHERE id = ?");
    $stmt->bind_param("i", $id);
    
    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'message' => 'تم تحديث حالة المستخدم بنجاح']);
    } else {
        throw new Exception('فشل تحديث حالة المستخدم: ' . $conn->error);
    }
}

function handleGetCustomerNames() {
    global $conn;
    requireAuth();
    
    $stmt = $conn->prepare("SELECT DISTINCT `إسم الزبون` FROM operations WHERE `إسم الزبون` IS NOT NULL AND `إسم الزبون` != '' ORDER BY `إسم الزبون`");
    $stmt->execute();
    $result = $stmt->get_result();
    
    $customerNames = [];
    while ($row = $result->fetch_assoc()) {
        $customerNames[] = $row['إسم الزبون'];
    }
    
    echo json_encode(['success' => true, 'customerNames' => $customerNames]);
}

function handleSearchCustomerNames($input) {
    global $conn;
    requireAuth();
    
    $searchTerm = $input['search'] ?? '';
    
    if (empty($searchTerm)) {
        // If no search term, return all customer names (like the existing function)
        $stmt = $conn->prepare("SELECT DISTINCT `إسم الزبون` FROM operations WHERE `إسم الزبون` IS NOT NULL AND `إسم الزبون` != '' ORDER BY `إسم الزبون`");
        $stmt->execute();
    } else {
        // Search for customer names that contain the search term
        $searchTerm = '%' . $searchTerm . '%';
        $stmt = $conn->prepare("SELECT DISTINCT `إسم الزبون` FROM operations WHERE `إسم الزبون` IS NOT NULL AND `إسم الزبون` != '' AND `إسم الزبون` LIKE ? ORDER BY `إسم الزبون`");
        $stmt->bind_param("s", $searchTerm);
        $stmt->execute();
    }
    
    $result = $stmt->get_result();
    
    $customerNames = [];
    while ($row = $result->fetch_assoc()) {
        $customerNames[] = $row['إسم الزبون'];
    }
    
    echo json_encode(['success' => true, 'customerNames' => $customerNames]);
}

// Pricing (price list) functions
// A function (not a const) because the dispatcher above runs before this line is reached.
function priceServices() {
    return ['ADS META', 'CREATION VIDEOS', 'DEVELOPMENT', 'GRAPHIC DESIGN', 'Al Nour Site', 'Al Nour NFC', 'Pack marketing', 'Gestion de page'];
}

function ensurePricesTable() {
    global $conn;
    // Existing installations were created before the price list existed, so create the table on demand.
    $sql = "CREATE TABLE IF NOT EXISTS `prices` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `service` VARCHAR(100) NOT NULL,
        `package_name` VARCHAR(255) NOT NULL,
        `price` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `description` TEXT DEFAULT NULL,
        `sort_order` INT NOT NULL DEFAULT 0,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_service` (`service`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
    if (!$conn->query($sql)) {
        throw new Exception('تعذر تجهيز جدول الأسعار: ' . $conn->error);
    }
}

function handleGetPrices() {
    global $conn;
    requireAuth();
    ensurePricesTable();

    $isAdmin = ($_SESSION['role'] ?? '') === 'admin';
    $sql = "SELECT id, service, package_name, price, description, sort_order, is_active, updated_at FROM prices";
    if (!$isAdmin) {
        $sql .= " WHERE is_active = 1";
    }
    $sql .= " ORDER BY service, sort_order, price, id";

    $result = $conn->query($sql);
    if (!$result) {
        throw new Exception('تعذر تحميل الأسعار: ' . $conn->error);
    }
    $prices = [];
    while ($row = $result->fetch_assoc()) {
        $row['id'] = intval($row['id']);
        $row['price'] = floatval($row['price']);
        $row['sort_order'] = intval($row['sort_order']);
        $row['is_active'] = intval($row['is_active']);
        $prices[] = $row;
    }

    echo json_encode(['success' => true, 'prices' => $prices, 'services' => priceServices()]);
}

function handleSavePrice($input) {
    global $conn;
    requireAdmin();
    ensurePricesTable();

    $id = intval($input['id'] ?? 0);
    $service = trim((string)($input['service'] ?? ''));
    $packageName = trim((string)($input['package_name'] ?? ''));
    $priceRaw = $input['price'] ?? '';
    $description = trim((string)($input['description'] ?? ''));
    $sortOrder = intval($input['sort_order'] ?? 0);
    $isActive = !empty($input['is_active']) ? 1 : 0;

    if (!in_array($service, priceServices(), true)) {
        throw new Exception('الخدمة غير صالحة');
    }
    if ($packageName === '' || mb_strlen($packageName, 'UTF-8') > 255) {
        throw new Exception('اسم الباقة مطلوب (حتى 255 حرفاً)');
    }
    if (!is_numeric($priceRaw) || floatval($priceRaw) < 0) {
        throw new Exception('السعر غير صحيح');
    }
    $price = round(floatval($priceRaw), 2);

    if ($id > 0) {
        $stmt = $conn->prepare("UPDATE prices SET service = ?, package_name = ?, price = ?, description = ?, sort_order = ?, is_active = ? WHERE id = ?");
        $stmt->bind_param("ssdsiii", $service, $packageName, $price, $description, $sortOrder, $isActive, $id);
    } else {
        $stmt = $conn->prepare("INSERT INTO prices (service, package_name, price, description, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssdsii", $service, $packageName, $price, $description, $sortOrder, $isActive);
    }

    if (!$stmt->execute()) {
        throw new Exception('فشل حفظ السعر: ' . $stmt->error);
    }
    if ($id > 0 && $stmt->affected_rows === 0) {
        $check = $conn->prepare("SELECT 1 FROM prices WHERE id = ?");
        $check->bind_param("i", $id);
        $check->execute();
        if ($check->get_result()->num_rows === 0) {
            throw new Exception('السعر غير موجود');
        }
    }

    echo json_encode(['success' => true, 'message' => $id > 0 ? 'تم تحديث السعر بنجاح' : 'تمت إضافة السعر بنجاح']);
}

function handleDeletePrice($input) {
    global $conn;
    requireAdmin();
    ensurePricesTable();

    $id = intval($input['id'] ?? 0);
    if ($id <= 0) {
        throw new Exception('معرف السعر مطلوب');
    }

    $stmt = $conn->prepare("DELETE FROM prices WHERE id = ?");
    $stmt->bind_param("i", $id);
    if (!$stmt->execute()) {
        throw new Exception('فشل حذف السعر: ' . $stmt->error);
    }

    echo json_encode(['success' => true, 'message' => 'تم حذف السعر بنجاح']);
}

// ===================== Advance deposits & change requests =====================

function ensureChangeRequestsTable() {
    global $conn;
    static $done = false;
    if ($done) return;
    $sql = "CREATE TABLE IF NOT EXISTS `change_requests` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `request_type` VARCHAR(30) NOT NULL,
        `operation_id` VARCHAR(50) DEFAULT NULL,
        `deposit_code` VARCHAR(255) DEFAULT NULL,
        `amount` DECIMAL(15,2) DEFAULT NULL,
        `payload` TEXT DEFAULT NULL,
        `original` TEXT DEFAULT NULL,
        `requested_by_id` INT NOT NULL,
        `requested_by` VARCHAR(50) NOT NULL,
        `requested_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
        `reviewed_by` VARCHAR(50) DEFAULT NULL,
        `reviewed_at` DATETIME DEFAULT NULL,
        `review_note` TEXT DEFAULT NULL,
        `result_operation_id` VARCHAR(50) DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_status` (`status`),
        KEY `idx_deposit_code` (`deposit_code`),
        KEY `idx_operation_id` (`operation_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
    if (!$conn->query($sql)) {
        throw new Exception('تعذر تجهيز جدول الطلبات: ' . $conn->error);
    }
    $done = true;
}

// Balance of one advance deposit. Returns null when the code is not a deposit.
function getDepositBalance($code, $forUpdate = false) {
    global $conn;
    if (!isDepositCode($code)) return null;
    ensureChangeRequestsTable();

    $stmt = $conn->prepare("SELECT `رقم العملية` AS op_id, `التاريخ` AS date, `إسم الزبون` AS customer, `المبلغ` AS amount, `الصندوق` AS source, `حالة الدفع` AS status FROM operations WHERE `project_id` = ? ORDER BY `التاريخ`, `رقم العملية`" . ($forUpdate ? " FOR UPDATE" : ""));
    $stmt->bind_param("s", $code);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $deposit = null;
    $deposited = 0.0; $consumed = 0.0; $refunded = 0.0;
    foreach ($rows as $r) {
        $amt = floatval($r['amount']);
        if ($r['status'] === DEPOSIT_STATUS) {
            $deposited += $amt;
            if (!$deposit) $deposit = $r;
        } elseif ($r['status'] === CONSUME_STATUS) {
            $consumed += abs($amt);
        } elseif ($r['status'] === REFUND_STATUS) {
            $refunded += abs($amt);
        }
    }
    if (!$deposit) return null;

    $stmt = $conn->prepare("SELECT COALESCE(SUM(`amount`), 0) AS s FROM change_requests WHERE `request_type` = 'deposit_refund' AND `deposit_code` = ? AND `status` = 'pending'");
    $stmt->bind_param("s", $code);
    $stmt->execute();
    $pending = floatval($stmt->get_result()->fetch_assoc()['s']);
    $stmt->close();

    $remaining = $deposited - $consumed - $refunded;
    return [
        'code' => $code,
        'deposit_operation_id' => $deposit['op_id'],
        'date' => $deposit['date'],
        'customer' => $deposit['customer'],
        'source' => $deposit['source'],
        'deposited' => round($deposited, 2),
        'consumed' => round($consumed, 2),
        'refunded' => round($refunded, 2),
        'pending_refund' => round($pending, 2),
        'remaining' => round($remaining, 2),
        'available' => round($remaining - $pending, 2),
    ];
}

function handleAddDepositRecord($status, $date, $customer, $amount, $source, $details, $input) {
    global $conn;
    $editor = $_SESSION['username'];
    $userId = $_SESSION['user_id'];
    if ($date === '') $date = date('Y-m-d');
    if ($amount <= 0) {
        throw new Exception('المبلغ غير صحيح');
    }

    if ($status === DEPOSIT_STATUS) {
        if ($customer === '' || $source === '') {
            throw new Exception('اسم الزبون والصندوق مطلوبان');
        }
        // Every deposit opens its own balance with a new code.
        $code = uniqid(DEPOSIT_CODE_PREFIX);
        $details = $details ? ($details . " | رمز المقدّم: {$code}") : "رمز المقدّم: {$code}";
        $operationId = insertOperationRecord($date, $customer, $amount, $source, DEPOSIT_SERVICE, $details, DEPOSIT_STATUS, $editor, $userId, $code);
        echo json_encode([
            'success' => true,
            'message' => "تم تسجيل المقدّم. رمز المقدّم: {$code}",
            'operation_id' => $operationId,
            'project_id' => $code,
            'remaining' => round($amount, 2)
        ]);
        return;
    }

    // Consumption from an existing deposit
    $code = trim((string)($input['deposit_code'] ?? ''));
    if ($code === '') {
        throw new Exception('اختر المقدّم الذي سيُخصم منه');
    }
    $conn->begin_transaction();
    try {
        $balance = getDepositBalance($code, true);
        if (!$balance) {
            throw new Exception('رمز المقدّم غير موجود');
        }
        if ($amount > $balance['available'] + 0.005) {
            throw new Exception('المبلغ أكبر من الرصيد المتاح (' . number_format($balance['available'], 2, '.', '') . ' د.ج)');
        }
        $details = $details ? ($details . " | رمز المقدّم: {$code}") : "رمز المقدّم: {$code}";
        $operationId = insertOperationRecord($date, $balance['customer'], $amount, $balance['source'], DEPOSIT_SERVICE, $details, CONSUME_STATUS, $editor, $userId, $code);
        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        throw $e;
    }
    $remaining = round($balance['available'] - $amount, 2);
    echo json_encode([
        'success' => true,
        'message' => 'تم تسجيل الاستهلاك. الرصيد المتبقي: ' . number_format($remaining, 2, '.', '') . ' د.ج',
        'operation_id' => $operationId,
        'project_id' => $code,
        'remaining' => $remaining
    ]);
}

function handleGetDepositInfo($input) {
    requireAuth();
    $code = trim((string)($input['deposit_code'] ?? ''));
    $balance = getDepositBalance($code);
    if (!$balance) {
        echo json_encode(['success' => false, 'message' => 'رمز المقدّم غير موجود']);
        return;
    }
    echo json_encode(['success' => true, 'deposit' => $balance]);
}

function handleGetDeposits($input) {
    global $conn;
    requireAuth();
    ensureChangeRequestsTable();

    $onlyOpen = !empty($input['only_open']);
    $search = trim((string)($input['search'] ?? ''));

    $sql = "SELECT DISTINCT `project_id` FROM operations WHERE `project_id` LIKE 'dep\\_%' AND `حالة الدفع` = ?";
    $types = "s";
    $params = [DEPOSIT_STATUS];
    if ($search !== '') {
        $sql .= " AND (`إسم الزبون` LIKE ? OR `project_id` LIKE ?)";
        $types .= "ss";
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $codes = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'project_id');
    $stmt->close();

    $deposits = [];
    foreach ($codes as $code) {
        $b = getDepositBalance($code);
        if (!$b) continue;
        if ($onlyOpen && $b['available'] <= 0.005) continue;
        $deposits[] = $b;
    }
    usort($deposits, function ($a, $b) {
        return strcmp($b['date'] . $b['code'], $a['date'] . $a['code']);
    });

    $totals = ['deposited' => 0, 'consumed' => 0, 'refunded' => 0, 'remaining' => 0];
    foreach ($deposits as $d) {
        foreach ($totals as $k => $v) $totals[$k] = round($v + $d[$k], 2);
    }
    echo json_encode(['success' => true, 'deposits' => $deposits, 'totals' => $totals]);
}

function handleRequestDepositRefund($input) {
    global $conn;
    requireAuth();
    ensureChangeRequestsTable();

    $code = trim((string)($input['deposit_code'] ?? ''));
    $amount = round(abs(floatval($input['amount'] ?? 0)), 2);
    $details = trim((string)($input['details'] ?? ''));
    $date = trim((string)($input['date'] ?? '')) ?: date('Y-m-d');
    $isAdmin = ($_SESSION['role'] ?? '') === 'admin';

    if ($code === '') throw new Exception('اختر المقدّم المراد استرجاع باقيه');
    if ($amount <= 0) throw new Exception('المبلغ غير صحيح');
    if ($details === '') throw new Exception('يرجى ذكر سبب الاسترجاع في التفاصيل');

    $conn->begin_transaction();
    try {
        $balance = getDepositBalance($code, true);
        if (!$balance) throw new Exception('رمز المقدّم غير موجود');
        if ($amount > $balance['available'] + 0.005) {
            throw new Exception('المبلغ أكبر من الرصيد المتاح للاسترجاع (' . number_format($balance['available'], 2, '.', '') . ' د.ج)');
        }

        if ($isAdmin) {
            // The admin is the approver, so his refund applies at once.
            $operationId = insertDepositRefund($balance, $amount, $date, $details, $_SESSION['username'], $_SESSION['user_id'], $_SESSION['username']);
            $conn->commit();
            echo json_encode(['success' => true, 'pending' => false, 'operation_id' => $operationId,
                'message' => 'تم تسجيل الاسترجاع. الرصيد المتبقي: ' . number_format($balance['available'] - $amount, 2, '.', '') . ' د.ج']);
            return;
        }

        $payload = json_encode(['date' => $date, 'details' => $details], JSON_UNESCAPED_UNICODE);
        $original = json_encode($balance, JSON_UNESCAPED_UNICODE);
        $stmt = $conn->prepare("INSERT INTO change_requests (`request_type`, `deposit_code`, `amount`, `payload`, `original`, `requested_by_id`, `requested_by`) VALUES ('deposit_refund', ?, ?, ?, ?, ?, ?)");
        $uid = intval($_SESSION['user_id']);
        $uname = $_SESSION['username'];
        $stmt->bind_param("sdssis", $code, $amount, $payload, $original, $uid, $uname);
        if (!$stmt->execute()) throw new Exception('فشل إرسال الطلب: ' . $stmt->error);
        $stmt->close();
        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        throw $e;
    }
    echo json_encode(['success' => true, 'pending' => true, 'message' => 'تم إرسال طلب الاسترجاع إلى المدير للموافقة']);
}

function createRefundRequest($date, $customer, $amount, $source, $service, $details) {
    global $conn;
    ensureChangeRequestsTable();
    $amount = round(abs($amount), 2);
    $payload = json_encode(['date' => $date, 'customer' => $customer, 'source' => $source, 'service' => $service, 'details' => $details], JSON_UNESCAPED_UNICODE);
    $uid = intval($_SESSION['user_id']);
    $uname = $_SESSION['username'];
    $stmt = $conn->prepare("INSERT INTO change_requests (`request_type`, `amount`, `payload`, `requested_by_id`, `requested_by`) VALUES ('refund', ?, ?, ?, ?)");
    $stmt->bind_param("dsis", $amount, $payload, $uid, $uname);
    if (!$stmt->execute()) throw new Exception('فشل إرسال طلب الاسترجاع: ' . $stmt->error);
    $stmt->close();
    echo json_encode(['success' => true, 'pending' => true, 'message' => 'تم إرسال طلب الاسترجاع إلى المدير. لا يخرج المبلغ من الصندوق إلا بعد موافقته.']);
}

function insertDepositRefund($balance, $amount, $date, $details, $editor, $editorId, $approver) {
    $details = $details . " | رمز المقدّم: {$balance['code']} | وافق عليه: {$approver}";
    return insertOperationRecord($date, $balance['customer'], -abs($amount), $balance['source'], DEPOSIT_SERVICE, $details, REFUND_STATUS, $editor, $editorId, $balance['code']);
}

function createEditRequest($id, $input) {
    global $conn;
    ensureChangeRequestsTable();

    $existing = fetchOperation($id);
    if (!$existing) throw new Exception('السجل غير موجود');

    $f = recordUpdateFields($input);
    if ($f['customer'] === '' || $f['source'] === '' || $f['service'] === '' || $f['status'] === '') {
        throw new Exception('جميع الحقول مطلوبة');
    }
    if ($f['amount'] <= 0) throw new Exception('المبلغ غير صحيح');
    if (!in_array($f['status'], validRecordStatuses(), true)) throw new Exception('الحالة غير صالحة');
    if ($f['status'] === REFUND_STATUS && $f['details'] === '') {
        throw new Exception('يرجى ذكر سبب الاسترجاع في التفاصيل');
    }

    $stmt = $conn->prepare("SELECT id FROM change_requests WHERE `request_type` = 'edit' AND `operation_id` = ? AND `status` = 'pending' LIMIT 1");
    $stmt->bind_param("s", $id);
    $stmt->execute();
    $hasPending = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if ($hasPending) {
        throw new Exception('يوجد طلب تعديل قيد المراجعة لهذه العملية. انتظر قرار المدير.');
    }

    $payload = json_encode($f, JSON_UNESCAPED_UNICODE);
    $original = json_encode($existing, JSON_UNESCAPED_UNICODE);
    $code = $existing['project_id'] ?? null;
    $uid = intval($_SESSION['user_id']);
    $uname = $_SESSION['username'];
    $stmt = $conn->prepare("INSERT INTO change_requests (`request_type`, `operation_id`, `deposit_code`, `payload`, `original`, `requested_by_id`, `requested_by`) VALUES ('edit', ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssssis", $id, $code, $payload, $original, $uid, $uname);
    if (!$stmt->execute()) throw new Exception('فشل إرسال طلب التعديل: ' . $stmt->error);
    $stmt->close();

    echo json_encode(['success' => true, 'pending' => true, 'message' => 'تم إرسال طلب التعديل إلى المدير. سيُطبَّق بعد موافقته.']);
}

function handleGetChangeRequests($input) {
    global $conn;
    requireAuth();
    ensureChangeRequestsTable();

    $isAdmin = ($_SESSION['role'] ?? '') === 'admin';
    $status = trim((string)($input['status'] ?? 'pending'));

    $sql = "SELECT cr.*, u.full_name AS requested_by_name FROM change_requests cr LEFT JOIN users u ON u.id = cr.requested_by_id";
    $conditions = [];
    $types = "";
    $params = [];
    if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
        $conditions[] = "cr.status = ?";
        $types .= "s";
        $params[] = $status;
    }
    if (!$isAdmin) {
        $conditions[] = "cr.requested_by_id = ?";
        $types .= "i";
        $params[] = intval($_SESSION['user_id']);
    }
    if ($conditions) $sql .= " WHERE " . implode(" AND ", $conditions);
    $sql .= " ORDER BY (cr.status = 'pending') DESC, cr.requested_at DESC, cr.id DESC LIMIT 300";

    $stmt = $conn->prepare($sql);
    if ($params) $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($rows as &$r) {
        $r['id'] = intval($r['id']);
        $r['amount'] = $r['amount'] !== null ? floatval($r['amount']) : null;
        $r['payload'] = json_decode($r['payload'] ?? 'null', true);
        $r['original'] = json_decode($r['original'] ?? 'null', true);
        $r['current'] = null;
        $r['balance'] = null;
        if ($r['status'] === 'pending') {
            if ($r['request_type'] === 'edit' && $r['operation_id'] !== null) {
                $r['current'] = fetchOperation($r['operation_id']);
            }
            if ($r['request_type'] === 'deposit_refund') {
                $r['balance'] = getDepositBalance($r['deposit_code']);
            }
        }
    }
    unset($r);
    echo json_encode(['success' => true, 'requests' => $rows, 'is_admin' => $isAdmin]);
}

function handleReviewChangeRequest($input) {
    global $conn;
    requireAdmin();
    ensureChangeRequestsTable();

    $id = intval($input['id'] ?? 0);
    $decision = trim((string)($input['decision'] ?? ''));
    $note = trim((string)($input['note'] ?? ''));
    if ($id <= 0) throw new Exception('معرف الطلب مطلوب');
    if (!in_array($decision, ['approve', 'reject'], true)) throw new Exception('القرار غير صالح');
    if ($decision === 'reject' && $note === '') throw new Exception('اكتب سبب الرفض ليعرفه صاحب الطلب');

    $admin = $_SESSION['username'];
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT * FROM change_requests WHERE id = ? FOR UPDATE");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $req = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$req) throw new Exception('الطلب غير موجود');
        if ($req['status'] !== 'pending') throw new Exception('تمت مراجعة هذا الطلب مسبقاً');

        $resultOp = null;
        if ($decision === 'approve') {
            $payload = json_decode($req['payload'] ?? '{}', true) ?: [];
            if ($req['request_type'] === 'edit') {
                applyRecordUpdate($req['operation_id'], $payload);
                $resultOp = $req['operation_id'];
            } elseif ($req['request_type'] === 'refund') {
                $uStmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
                $uid = intval($req['requested_by_id']);
                $uStmt->bind_param("i", $uid);
                $uStmt->execute();
                $requester = $uStmt->get_result()->fetch_assoc();
                $uStmt->close();
                $editor = $requester ? $requester['username'] : $req['requested_by'];
                $editorId = $requester ? $uid : $_SESSION['user_id'];
                $details = trim((string)($payload['details'] ?? '')) . " | وافق عليه: {$admin}";
                $resultOp = insertOperationRecord(
                    $payload['date'] ?? date('Y-m-d'), (string)($payload['customer'] ?? ''), -abs(floatval($req['amount'])),
                    (string)($payload['source'] ?? ''), (string)($payload['service'] ?? ''), $details, REFUND_STATUS, $editor, $editorId
                );
            } elseif ($req['request_type'] === 'deposit_refund') {
                // Free this request's reservation first, then check the balance it would leave.
                $upd = $conn->prepare("UPDATE change_requests SET status = 'processing' WHERE id = ?");
                $upd->bind_param("i", $id);
                $upd->execute();
                $upd->close();
                $balance = getDepositBalance($req['deposit_code'], true);
                if (!$balance) throw new Exception('رمز المقدّم غير موجود');
                $amount = floatval($req['amount']);
                if ($amount > $balance['available'] + 0.005) {
                    throw new Exception('الرصيد المتاح الآن (' . number_format($balance['available'], 2, '.', '') . ' د.ج) أقل من مبلغ الاسترجاع المطلوب');
                }
                $uStmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
                $uid = intval($req['requested_by_id']);
                $uStmt->bind_param("i", $uid);
                $uStmt->execute();
                $requester = $uStmt->get_result()->fetch_assoc();
                $uStmt->close();
                $editor = $requester ? $requester['username'] : $req['requested_by'];
                $editorId = $requester ? $uid : $_SESSION['user_id'];
                $resultOp = insertDepositRefund($balance, $amount, $payload['date'] ?? date('Y-m-d'), (string)($payload['details'] ?? ''), $editor, $editorId, $admin);
            } else {
                throw new Exception('نوع الطلب غير معروف');
            }
        }

        $newStatus = $decision === 'approve' ? 'approved' : 'rejected';
        $stmt = $conn->prepare("UPDATE change_requests SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ?, result_operation_id = ? WHERE id = ?");
        $stmt->bind_param("ssssi", $newStatus, $admin, $note, $resultOp, $id);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        throw $e;
    }

    echo json_encode(['success' => true, 'message' => $decision === 'approve' ? 'تمت الموافقة وتطبيق الطلب' : 'تم رفض الطلب']);
}

function handleGetPendingRequestsCount() {
    global $conn;
    requireAuth();
    ensureChangeRequestsTable();
    if (($_SESSION['role'] ?? '') === 'admin') {
        $result = $conn->query("SELECT COUNT(*) AS c FROM change_requests WHERE status = 'pending'");
        $count = intval($result->fetch_assoc()['c']);
    } else {
        $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM change_requests WHERE status = 'pending' AND requested_by_id = ?");
        $uid = intval($_SESSION['user_id']);
        $stmt->bind_param("i", $uid);
        $stmt->execute();
        $count = intval($stmt->get_result()->fetch_assoc()['c']);
        $stmt->close();
    }
    echo json_encode(['success' => true, 'count' => $count]);
}
?>
