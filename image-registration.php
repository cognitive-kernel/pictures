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
if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['success'=>false,'message'=>'روش درخواست مجاز نیست.']);
$csrf = (string)($_POST['csrf'] ?? '');
if (empty($_SESSION['approval_csrf']) || !hash_equals($_SESSION['approval_csrf'], $csrf)) respond(403, ['success'=>false,'message'=>'اعتبار درخواست منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
$code = trim((string)($_POST['code'] ?? ''));
$registered = filter_var($_POST['registered'] ?? null, FILTER_VALIDATE_INT);
if ($code === '' || mb_strlen($code, 'UTF-8') > 100 || !in_array($registered, [0, 1], true)) respond(422, ['success'=>false,'message'=>'کد کالا یا وضعیت ثبت تصویر معتبر نیست.']);
try {
    $pdo = ApprovalDatabase::connection();
    $pdo->beginTransaction();
    $q = $pdo->prepare('UPDATE dbo.ProductImageRegistration WITH (UPDLOCK, SERIALIZABLE) SET IsRegistered=:registered, ModifiedAt=SYSDATETIME() WHERE ProductCode=:code');
    $q->execute([':registered'=>$registered, ':code'=>$code]);
    if ($q->rowCount() === 0) {
        $q = $pdo->prepare('INSERT INTO dbo.ProductImageRegistration (ProductCode, IsRegistered, CreatedAt, ModifiedAt) VALUES (:code, :registered, SYSDATETIME(), SYSDATETIME())');
        $q->execute([':code'=>$code, ':registered'=>$registered]);
    }
    $q = $pdo->prepare('SELECT CONVERT(varchar(19), ModifiedAt, 120) FROM dbo.ProductImageRegistration WHERE ProductCode=:code');
    $q->execute([':code'=>$code]);
    $modified = $q->fetchColumn();

    // A newly registered image invalidates an older approval switch.
    if ($registered === 1) {
        $q = $pdo->prepare('SELECT IsApproved, ModifiedAt FROM dbo.ProductApproval WHERE ProductCode=:code');
        $q->execute([':code'=>$code]);
        $approvalRow = $q->fetch(PDO::FETCH_ASSOC);
        if ($approvalRow && (int)$approvalRow['IsApproved'] === 1) {
            $approvalTime = strtotime((string)$approvalRow['ModifiedAt']);
            $imageTime = strtotime((string)$modified);
            if ($imageTime !== false && ($approvalTime === false || $imageTime > $approvalTime)) {
                $off = $pdo->prepare('UPDATE dbo.ProductApproval SET IsApproved=0 WHERE ProductCode=:code');
                $off->execute([':code'=>$code]);
            }
        }
    }
    $pdo->commit();
    respond(200, ['success'=>true, 'modified_at'=>jalaliDateTime($modified)]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Pictures image registration save failed: '.$e->getMessage());
    respond(500, ['success'=>false,'message'=>'ذخیره وضعیت ثبت تصویر در دیتابیس Pics ناموفق بود.']);
}
