<?php
declare(strict_types=1);
use Pictures\ApprovalDatabase;
require_once __DIR__ . '/app/ApprovalDatabase.php';
require_once __DIR__ . '/app/helpers.php';

header('Content-Type: application/json; charset=utf-8');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

function respond(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['success' => false, 'message' => 'روش درخواست مجاز نیست.']);
}

$csrf = (string)($_POST['csrf'] ?? '');
if (empty($_SESSION['approval_csrf']) || !hash_equals($_SESSION['approval_csrf'], $csrf)) {
    respond(403, ['success' => false, 'message' => 'اعتبار درخواست منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
}

$code = trim((string)($_POST['code'] ?? ''));
$approved = filter_var($_POST['approved'] ?? null, FILTER_VALIDATE_INT);
if ($code === '' || mb_strlen($code, 'UTF-8') > 100 || !in_array($approved, [0, 1], true)) {
    respond(422, ['success' => false, 'message' => 'کد کالا یا وضعیت تأیید معتبر نیست.']);
}

try {
    $pdo = ApprovalDatabase::connection();
    $pdo->beginTransaction();

    $update = $pdo->prepare(
        'UPDATE dbo.ProductApproval WITH (UPDLOCK, SERIALIZABLE)
         SET IsApproved = :approved, ModifiedAt = SYSDATETIME()
         WHERE ProductCode = :code'
    );
    $update->execute([':approved' => $approved, ':code' => $code]);

    if ($update->rowCount() === 0) {
        $exists = $pdo->prepare('SELECT 1 FROM dbo.ProductApproval WITH (UPDLOCK, SERIALIZABLE) WHERE ProductCode = :code');
        $exists->execute([':code' => $code]);
        if (!$exists->fetchColumn()) {
            $insert = $pdo->prepare(
                'INSERT INTO dbo.ProductApproval (ProductCode, IsApproved, CreatedAt, ModifiedAt)
                 VALUES (:code, :approved, SYSDATETIME(), SYSDATETIME())'
            );
            $insert->execute([':code' => $code, ':approved' => $approved]);
        }
    }

    // The approval action is the newest event, so an active image-registration
    // switch is turned off. Its original timestamp is intentionally preserved.
    $imageUpdate = $pdo->prepare(
        'UPDATE dbo.ProductImageRegistration
         SET IsRegistered = 0
         WHERE ProductCode = :code AND IsRegistered = 1'
    );
    $imageUpdate->execute([':code' => $code]);

    $approvalQuery = $pdo->prepare(
        'SELECT IsApproved, CONVERT(varchar(19), ModifiedAt, 120) AS ModifiedAt
         FROM dbo.ProductApproval WHERE ProductCode = :code'
    );
    $approvalQuery->execute([':code' => $code]);
    $approvalData = $approvalQuery->fetch(PDO::FETCH_ASSOC);
    $approvalRow = is_array($approvalData) ? array_change_key_case($approvalData, CASE_LOWER) : false;

    $imageQuery = $pdo->prepare(
        'SELECT IsRegistered, CONVERT(varchar(19), ModifiedAt, 120) AS ModifiedAt
         FROM dbo.ProductImageRegistration WHERE ProductCode = :code'
    );
    $imageQuery->execute([':code' => $code]);
    $imageData = $imageQuery->fetch(PDO::FETCH_ASSOC);
    $imageRow = is_array($imageData) ? array_change_key_case($imageData, CASE_LOWER) : false;

    $pdo->commit();

    $approvalValue = (int)$approvalRow['isapproved'];
    $approvalLabel = $approvalValue === 1 ? 'تأییدشده' : 'ردشده';

    respond(200, [
        'success' => true,
        'approval' => [
            'value' => $approvalValue,
            'label' => $approvalLabel,
            'modified_at' => jalaliDateTime($approvalRow['modifiedat'] ?? null),
        ],
        'image_registration' => [
            'value' => 0,
            'label' => $approvalValue === 1 ? 'تأییدشده' : 'تأییدنشده',
            'modified_at' => jalaliDateTime($imageRow['modifiedat'] ?? null),
        ],
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Pictures approval save failed: ' . $e->getMessage());
    respond(500, ['success' => false, 'message' => 'ذخیره وضعیت تأیید در دیتابیس Pics ناموفق بود.']);
}
