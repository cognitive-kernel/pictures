<?php
declare(strict_types=1);

use Pictures\Database;
use Pictures\ApprovalDatabase;

require_once __DIR__ . '/app/helpers.php';
require_once __DIR__ . '/app/Database.php';
require_once __DIR__ . '/app/ApprovalDatabase.php';

const PAGE_SIZE = 25;
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['approval_csrf'])) $_SESSION['approval_csrf'] = bin2hex(random_bytes(32));

$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$page = ($page !== false && $page !== null && $page > 0) ? $page : 1;

$allowedSorts = ['number' => 'Number', 'name' => 'Name'];
$sort = (string)($_GET['sort'] ?? 'number');
if (!array_key_exists($sort, $allowedSorts)) $sort = 'number';
$direction = strtolower((string)($_GET['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

$products = [];
$total = 0;
$errorMessage = null;
$approvalError = null;
$totalPages = 1;
$search = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($search, 'UTF-8') > 100) {
    $search = mb_substr($search, 0, 100, 'UTF-8');
}
$imageFilter = (string)($_GET['image'] ?? 'all');
if (!in_array($imageFilter, ['all', 'with', 'without'], true)) {
    $imageFilter = 'all';
}
$imageRegistrationFilter = (string)($_GET['image_registration'] ?? 'all');
if (!in_array($imageRegistrationFilter, ['all', 'registered'], true)) {
    $imageRegistrationFilter = 'all';
}
$approvalFilter = (string)($_GET['approval'] ?? 'all');
if (!in_array($approvalFilter, ['all', 'unregistered', 'registered', 'approved', 'rejected', 'rejected_or_unregistered'], true)) {
    $approvalFilter = 'all';
}

try {
    $requestStart = microtime(true);
    $pdo = Database::connection();
    $dbConnectTime = microtime(true);

    // Materialize the recursive location tree once to avoid repeated expansion in OUTER APPLY.
    $pdo->exec('DROP TABLE IF EXISTS #PicturesTree');
    $pdo->exec("
        ;WITH Tree AS (
            SELECT n.StorePositionID, n.ParentRef,
                   CAST(n.Name AS NVARCHAR(MAX)) AS NamePath
            FROM [LGS3].[StorePosition] n
            WHERE n.ParentRef IS NULL
            UNION ALL
            SELECT child.StorePositionID, child.ParentRef,
                   CAST(parent.NamePath + N' > ' + child.Name AS NVARCHAR(MAX))
            FROM [LGS3].[StorePosition] child
            INNER JOIN Tree parent ON parent.StorePositionID = child.ParentRef
        )
        SELECT StorePositionID, ParentRef, NamePath
        INTO #PicturesTree
        FROM Tree
        OPTION (MAXRECURSION 0)
    ");
    $pdo->exec('CREATE UNIQUE CLUSTERED INDEX IX_PicturesTree_Position ON #PicturesTree (StorePositionID)');

    // Load approval states into a local temp table so filtering happens before pagination,
    // even when the Pics database uses a separate SQL Server connection.
    if ($approvalFilter !== 'all') {
        $approvalPdo = ApprovalDatabase::connection();
        $approvalRowsForFilter = $approvalPdo->query(
            'SELECT ProductCode, IsApproved FROM dbo.ProductApproval'
        )->fetchAll(PDO::FETCH_ASSOC);

        $pdo->exec("
            CREATE TABLE #PicturesApproval (
                ProductCode NVARCHAR(100) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY,
                IsApproved BIT NOT NULL
            )
        ");

        $approvalValues = [];
        foreach ($approvalRowsForFilter as $approvalRow) {
            $code = trim((string)($approvalRow['ProductCode'] ?? ''));
            if ($code === '') {
                continue;
            }
            $normalizedCode = mb_strtolower($code, 'UTF-8');
            $approvalValues[$normalizedCode] = [$code, (int)$approvalRow['IsApproved']];
        }

        foreach (array_chunk(array_values($approvalValues), 500) as $approvalChunk) {
            $valueSql = implode(',', array_fill(0, count($approvalChunk), '(?, ?)'));
            $insertApproval = $pdo->prepare(
                "INSERT INTO #PicturesApproval (ProductCode, IsApproved) VALUES {$valueSql}"
            );
            $insertParams = [];
            foreach ($approvalChunk as [$code, $isApproved]) {
                $insertParams[] = $code;
                $insertParams[] = $isApproved;
            }
            $insertApproval->execute($insertParams);
        }
    }

    // Load registered image product codes into a local temp table before pagination.
    // The Pics database may use a separate SQL Server connection from the product database.
    if ($imageRegistrationFilter === 'registered') {
        $registrationPdo = ApprovalDatabase::connection();
        $registeredCodes = $registrationPdo->query(
            'SELECT ProductCode FROM dbo.ProductImageRegistration WHERE IsRegistered = 1'
        )->fetchAll(PDO::FETCH_COLUMN);

        $pdo->exec("
            CREATE TABLE #PicturesImageRegistration (
                ProductCode NVARCHAR(100) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY
            )
        ");

        $registrationValues = [];
        foreach ($registeredCodes as $registeredCode) {
            $code = trim((string)$registeredCode);
            if ($code !== '') {
                $registrationValues[mb_strtolower($code, 'UTF-8')] = $code;
            }
        }

        foreach (array_chunk(array_values($registrationValues), 500) as $registrationChunk) {
            $valueSql = implode(',', array_fill(0, count($registrationChunk), '(?)'));
            $insertRegistration = $pdo->prepare(
                "INSERT INTO #PicturesImageRegistration (ProductCode) VALUES {$valueSql}"
            );
            $insertRegistration->execute($registrationChunk);
        }
    }

    // Filter and paginate products first; fetch all hierarchical paths only for the current page.
    $where = ['p.state = 1'];
    $params = [];

    if ($search !== '') {
        $where[] = '(CONVERT(NVARCHAR(255), gp.Code) LIKE :searchNumber OR gp.Name LIKE :searchName)';
        $params[':searchNumber'] = '%' . $search . '%';
        $params[':searchName'] = '%' . $search . '%';
    }

    if ($imageFilter === 'with') {
        $where[] = 'EXISTS (
            SELECT 1
            FROM [SLS3].[ProductAttachment] pa
            WHERE pa.ProductRef = p.ProductID
              AND pa.FileContent IS NOT NULL
              AND DATALENGTH(pa.FileContent) > 0
        )';
    } elseif ($imageFilter === 'without') {
        $where[] = 'NOT EXISTS (
            SELECT 1
            FROM [SLS3].[ProductAttachment] pa
            WHERE pa.ProductRef = p.ProductID
              AND pa.FileContent IS NOT NULL
              AND DATALENGTH(pa.FileContent) > 0
        )';
    }

    if ($imageRegistrationFilter === 'registered') {
        $where[] = 'EXISTS (
            SELECT 1
            FROM #PicturesImageRegistration imageRegistration
            WHERE imageRegistration.ProductCode = CONVERT(NVARCHAR(100), gp.Code)
        )';
    }

    if ($approvalFilter === 'unregistered') {
        $where[] = 'NOT EXISTS (
            SELECT 1
            FROM #PicturesApproval approval
            WHERE approval.ProductCode = CONVERT(NVARCHAR(100), gp.Code)
        )';
    } elseif ($approvalFilter === 'registered') {
        $where[] = 'EXISTS (
            SELECT 1
            FROM #PicturesApproval approval
            WHERE approval.ProductCode = CONVERT(NVARCHAR(100), gp.Code)
        )';
    } elseif ($approvalFilter === 'approved') {
        $where[] = 'EXISTS (
            SELECT 1
            FROM #PicturesApproval approval
            WHERE approval.ProductCode = CONVERT(NVARCHAR(100), gp.Code)
              AND approval.IsApproved = 1
        )';
    } elseif ($approvalFilter === 'rejected') {
        $where[] = 'EXISTS (
            SELECT 1
            FROM #PicturesApproval approval
            WHERE approval.ProductCode = CONVERT(NVARCHAR(100), gp.Code)
              AND approval.IsApproved = 0
        )';
    } elseif ($approvalFilter === 'rejected_or_unregistered') {
        $where[] = 'NOT EXISTS (
            SELECT 1
            FROM #PicturesApproval approval
            WHERE approval.ProductCode = CONVERT(NVARCHAR(100), gp.Code)
              AND approval.IsApproved = 1
        )';
    }

    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    $sql = "
        ;WITH FilteredProducts AS (
            SELECT
                gp.PartID,
                p.ProductID,
                gp.Code AS Number,
                gp.Name
            FROM [SLS3].[Product] p
            LEFT JOIN [LGS3].[Part] gp ON gp.Code = p.Number
            {$whereSql}
        ),
        PagedProducts AS (
            SELECT
                PartID,
                ProductID,
                Number,
                Name,
                COUNT_BIG(*) OVER() AS TotalRows
            FROM FilteredProducts
            ORDER BY {$allowedSorts[$sort]} " . strtoupper($direction) . ", ProductID ASC
            OFFSET :offset ROWS FETCH NEXT :pageSize ROWS ONLY
        )
        SELECT
            page.ProductID,
            page.Number,
            page.Name,
            CASE WHEN EXISTS (
                SELECT 1
                FROM [SLS3].[ProductAttachment] pa
                WHERE pa.ProductRef = page.ProductID
                  AND pa.FileContent IS NOT NULL
                  AND DATALENGTH(pa.FileContent) > 0
            ) THEN 1 ELSE 0 END AS HasImage,
            page.TotalRows,
            warehouse.WarehouseLocation,
            location.ProductPath
        FROM PagedProducts page
        OUTER APPLY (
            SELECT
                STRING_AGG(locations.WarehouseLocation, N' | ')
                    WITHIN GROUP (ORDER BY locations.WarehouseLocation) AS WarehouseLocation
            FROM (
                SELECT DISTINCT
                    LEFT(tree.NamePath, CHARINDEX(N' > ', tree.NamePath + N' > ') - 1) AS WarehouseLocation
                FROM [LGS3].[PartStore] ps
                INNER JOIN #PicturesTree tree ON tree.StorePositionID = ps.PositionRef
                WHERE ps.PartRef = page.PartID
            ) locations
        ) warehouse
        OUTER APPLY (
            SELECT
                STRING_AGG(paths.NamePath, N' | ')
                    WITHIN GROUP (ORDER BY paths.NamePath) AS ProductPath
            FROM (
                SELECT DISTINCT tree.NamePath
                FROM [LGS3].[PartStore] ps
                INNER JOIN #PicturesTree tree ON tree.StorePositionID = ps.PositionRef
                WHERE ps.PartRef = page.PartID
                  AND tree.ParentRef IS NOT NULL
                  AND NOT EXISTS (
                      SELECT 1
                      FROM [LGS3].[StorePosition] child
                      WHERE child.ParentRef = tree.StorePositionID
                  )
            ) paths
        ) location
        ORDER BY page.{$allowedSorts[$sort]} " . strtoupper($direction) . ", page.ProductID ASC
    ";

    $statement = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $statement->bindValue($key, $value, PDO::PARAM_STR);
    }
    $statement->bindValue(':offset', ($page - 1) * PAGE_SIZE, PDO::PARAM_INT);
    $statement->bindValue(':pageSize', PAGE_SIZE, PDO::PARAM_INT);
    $statement->execute();
    $products = $statement->fetchAll(PDO::FETCH_ASSOC);


    try {
        $codes = array_values(array_unique(array_filter(array_map(static fn(array $row): string => trim((string)($row['Number'] ?? '')), $products), static fn(string $value): bool => $value !== '')));
        $approvalPdo = ApprovalDatabase::connection();
        $approvalMap = [];
        $imageRegistrationMap = [];
        if ($codes) {
            $marks = implode(',', array_fill(0, count($codes), '?'));
            $approvalQuery = $approvalPdo->prepare("SELECT ProductCode, IsApproved, ModifiedAt FROM dbo.ProductApproval WHERE ProductCode IN ({$marks})");
            $approvalQuery->execute($codes);
            foreach ($approvalQuery->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $normalized = array_change_key_case($item, CASE_LOWER);
                $approvalMap[(string)$normalized['productcode']] = $normalized;
            }
            $imageQuery = $approvalPdo->prepare("SELECT ProductCode, IsRegistered, ModifiedAt FROM dbo.ProductImageRegistration WHERE ProductCode IN ({$marks})");
            $imageQuery->execute($codes);
            foreach ($imageQuery->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $normalized = array_change_key_case($item, CASE_LOWER);
                $imageRegistrationMap[(string)$normalized['productcode']] = $normalized;
            }
        }
        $turnOffImage = $approvalPdo->prepare('UPDATE dbo.ProductImageRegistration SET IsRegistered=0 WHERE ProductCode=:code AND IsRegistered=1');
        $turnOffApproval = $approvalPdo->prepare('UPDATE dbo.ProductApproval SET IsApproved=0 WHERE ProductCode=:code AND IsApproved=1');
        foreach ($products as &$product) {
            $code = trim((string)($product['Number'] ?? ''));
            $item = $approvalMap[$code] ?? null;
            $imageRegistration = $imageRegistrationMap[$code] ?? null;
            $approvalTime = $item['modifiedat'] ?? null;
            $imageTime = $imageRegistration['modifiedat'] ?? null;
            $approvalStamp = $approvalTime ? strtotime((string)$approvalTime) : false;
            $imageStamp = $imageTime ? strtotime((string)$imageTime) : false;
            $approvalIsNewer = $approvalStamp !== false && ($imageStamp === false || $approvalStamp > $imageStamp);
            $imageIsNewer = $imageStamp !== false && ($approvalStamp === false || $imageStamp > $approvalStamp);

            $approvalValue = $item === null ? null : (int)$item['isapproved'];
            $imageValue = $imageRegistration === null ? 0 : (int)$imageRegistration['isregistered'];

            // The newer manual action wins. Persist the older switch as OFF without
            // changing its timestamp, so the original event ordering remains intact.
            if ($approvalIsNewer && $imageValue === 1) {
                $turnOffImage->execute([':code' => $code]);
                $imageValue = 0;
            } elseif ($imageIsNewer && $imageValue === 1 && $approvalValue === 1) {
                $turnOffApproval->execute([':code' => $code]);
                $approvalValue = 0;
            }

            $product['IsApproved'] = $approvalValue;
            $product['ApprovalModifiedAt'] = $approvalTime;
            $product['IsImageRegistered'] = $imageValue;
            $product['ImageRegistrationModifiedAt'] = $imageTime;
            $product['ApprovalLabel'] = ($imageIsNewer && $imageRegistration !== null && (int)$imageRegistration['isregistered'] === 1)
                ? 'تصویر اضافه شد'
                : ($item === null ? 'ثبت‌نشده' : ((int)$item['isapproved'] === 1 ? 'تأییدشده' : 'ردشده'));
            $product['ImageRegistrationLabel'] = ($approvalIsNewer && $item !== null)
                ? ((int)$item['isapproved'] === 1 ? 'تأییدشده' : 'تأییدنشده')
                : ($imageValue === 1 ? 'ثبت‌شده' : 'ثبت‌نشده');
        }
        unset($product);
    } catch (Throwable $approvalException) {
        error_log('Pictures approval lookup failed: '.$approvalException->getMessage());
        $approvalError = 'اتصال به دیتابیس تأیید کالا برقرار نشد. تنظیمات Pics را بررسی کنید.';
    }

    $queryEndTime = microtime(true);
    header('X-Debug-DB-Connect: ' . round(($dbConnectTime - $requestStart) * 1000) . ' ms');
    header('X-Debug-SQL: ' . round(($queryEndTime - $dbConnectTime) * 1000) . ' ms');
    header('X-Debug-Total: ' . round(($queryEndTime - $requestStart) * 1000) . ' ms');

    if ($products) {
        $total = (int)$products[0]['TotalRows'];
        $totalPages = max(1, (int)ceil($total / PAGE_SIZE));
    }
} catch (Throwable $exception) {
    error_log('Pictures page failed: ' . $exception->getMessage());
    $errorMessage = $exception instanceof RuntimeException
        ? $exception->getMessage()
        : 'دریافت اطلاعات با خطا مواجه شد. گزارش خطا در لاگ سرور ثبت شده است.';
}
function sortLink(string $column, string $label, string $currentSort, string $currentDirection): string
{
    $nextDirection = ($column === $currentSort && $currentDirection === 'asc') ? 'desc' : 'asc';
    $marker = $column === $currentSort ? ($currentDirection === 'asc' ? ' ▲' : ' ▼') : '';
    return '<a class="sort-link" href="' . e(queryUrl(['sort' => $column, 'dir' => $nextDirection, 'page' => 1])) . '">' .
        e($label . $marker) . '</a>';
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>گالری تصاویر کالاها</title>
    <link rel="stylesheet" href="assets/app.css?v=20261202-column-visibility-sort-2">
    <script src="assets/app.js?v=20261202-column-visibility-sort-2" defer></script>
</head>
<body>
<script>window.PICTURES_APPROVAL_CSRF = <?= json_encode($_SESSION['approval_csrf'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<header class="topbar">
    <div class="container topbar-inner">
        <div>
            <p class="eyebrow">RAHKARAN · SQL SERVER</p>
            <h1>گالری تصاویر کالاها</h1>
            <p class="subtitle">مشاهده کالاها و تصاویر پیوست‌شده در سیستم راهکاران</p>
        </div>
        <nav class="main-nav" aria-label="منوی اصلی">
            <a class="active" href="index.php">گالری کالاها</a>
            <a href="report.php">گزارش تأیید</a>
        </nav>
        <div class="total-box"><span>تعداد نتایج</span><strong><?= e(number_format($total)) ?></strong></div>
    </div>
</header>

<main class="container main-content">
    <?php if ($errorMessage !== null): ?>
        <section class="notice error" role="alert">
            <h2>خطا در دریافت اطلاعات</h2>
            <p><?= e($errorMessage) ?></p>
            <p class="hint">در XAMPP بررسی کنید افزونه pdo_sqlsrv فعال باشد و فایل config/database.local.php تنظیم شده باشد.</p>
        </section>
    <?php else: ?>
        <form class="filters" method="get" action="index.php">
            <div class="filter-search">
                <label for="q">جستجو بر اساس کد یا نام کالا</label>
                <input id="q" name="q" type="search" maxlength="100" value="<?= e($search) ?>" placeholder="کد یا بخشی از نام کالا">
            </div>
            <div class="filter-status">
                <label for="image">وضعیت تصویر</label>
                <select id="image" name="image">
                    <option value="all" <?= $imageFilter === 'all' ? 'selected' : '' ?>>همه کالاها</option>
                    <option value="with" <?= $imageFilter === 'with' ? 'selected' : '' ?>>فقط کالاهای دارای تصویر</option>
                    <option value="without" <?= $imageFilter === 'without' ? 'selected' : '' ?>>فقط کالاهای بدون تصویر</option>
                </select>
            </div>
            <div class="filter-status">
                <label for="image_registration">ثبت تصویر</label>
                <select id="image_registration" name="image_registration">
                    <option value="all" <?= $imageRegistrationFilter === 'all' ? 'selected' : '' ?>>همه کالاها</option>
                    <option value="registered" <?= $imageRegistrationFilter === 'registered' ? 'selected' : '' ?>>فقط تصاویر ثبت‌شده</option>
                </select>
            </div>
            <div class="filter-status">
                <label for="approval">وضعیت ثبت کالا</label>
                <select id="approval" name="approval">
                    <option value="rejected_or_unregistered" <?= $approvalFilter === 'rejected_or_unregistered' ? 'selected' : '' ?>>ردشده‌ها و تعیین‌تکلیف‌نشده‌ها</option>
                    <option value="rejected" <?= $approvalFilter === 'rejected' ? 'selected' : '' ?>>ردشده‌های ثبت‌شده</option>
                    <option value="unregistered" <?= $approvalFilter === 'unregistered' ? 'selected' : '' ?>>تعیین‌تکلیف‌نشده‌ها</option>
                    <option value="registered" <?= $approvalFilter === 'registered' ? 'selected' : '' ?>>ثبت‌شده‌ها (تأییدشده و ردشده)</option>
                    <option value="approved" <?= $approvalFilter === 'approved' ? 'selected' : '' ?>>تأییدشده‌ها</option>
                    <option value="all" <?= $approvalFilter === 'all' ? 'selected' : '' ?>>همه کالاها</option>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="report-link">اعمال فیلتر</button>
                <a class="report-link" href="index.php">پاک کردن</a>
            </div>
        </form>
        <section class="column-visibility" aria-label="تنظیم نمایش ستون‌ها">
            <span class="column-visibility-title">نمایش ستون‌ها:</span>
            <label><input type="checkbox" data-column-toggle="warehouse" checked> محل انبار</label>
            <label><input type="checkbox" data-column-toggle="path" checked> مسیر کامل</label>
            <label><input type="checkbox" data-column-toggle="approval" checked> وضعیت ثبت</label>
            <label><input type="checkbox" data-column-toggle="approval-time" checked> آخرین ثبت/ویرایش</label>
            <label><input type="checkbox" data-column-toggle="image-registration" checked> ثبت تصویر</label>
            <label><input type="checkbox" data-column-toggle="image-time" checked> زمان تغییر وضعیت تصویر</label>
        </section>
        <?php if ($approvalError !== null): ?><section class="notice error" role="alert"><p><?= e($approvalError) ?></p></section><?php endif; ?>
        <section class="toolbar" aria-label="اطلاعات فهرست">
            <p>نمایش <?= e(number_format(count($products))) ?> کالا از <?= e(number_format($total)) ?> نتیجه</p>
            <p>صفحه <?= e(number_format($page)) ?> از <?= e(number_format($totalPages)) ?></p>
        </section>
        <div class="table-wrap">
            <table>
                <thead><tr>
                    <th class="image-col">تصویر</th>
                    <th><?= sortLink('number', 'شماره کالا', $sort, $direction) ?></th>
                    <th><?= sortLink('name', 'نام کالا', $sort, $direction) ?></th>
                    <th data-column="warehouse">محل انبار</th>
                    <th data-column="path">مسیر کامل</th>
                    <th data-column="approval">وضعیت ثبت</th>
                    <th data-column="approval-time">آخرین ثبت/ویرایش</th>
                    <th data-column="image-registration">ثبت تصویر</th>
                    <th data-column="image-time">زمان تغییر وضعیت تصویر</th>
                </tr></thead>
                <tbody>
                <?php if (!$products): ?><tr><td colspan="9" class="empty">رکوردی برای نمایش وجود ندارد.</td></tr><?php endif; ?>
                <?php foreach ($products as $product): ?>
                    <tr>
                        <td class="image-col" data-label="تصویر">
                            <?php if ((int)$product['HasImage'] === 1): ?>
                                <button class="thumbnail-button js-open-image" type="button"
                                        data-image="image.php?id=<?= rawurlencode((string)$product['ProductID']) ?>"
                                        data-title="<?= e($product['Name'] ?? '') ?>"
                                        aria-label="نمایش تصویر <?= e($product['Name'] ?? 'کالا') ?>">
                                    <img src="image.php?id=<?= rawurlencode((string)$product['ProductID']) ?>&thumb=1"
                                         alt="<?= e($product['Name'] ?? 'تصویر کالا') ?>" loading="lazy">
                                </button>
                            <?php else: ?><span class="no-image">بدون تصویر</span><?php endif; ?>
                        </td>
                        <td class="product-number" data-label="شماره کالا"><?= e($product['Number'] ?? '—') ?></td>
                        <td data-label="نام کالا"><?= e($product['Name'] ?? '—') ?></td>
                        <td data-column="warehouse" data-label="محل انبار"><?= e($product['WarehouseLocation'] ?? '—') ?></td>
                        <td data-column="path" data-label="مسیر کامل"><?= e($product['ProductPath'] ?? '—') ?></td>
                        <td data-column="approval" data-label="وضعیت ثبت">
                            <?php $approvalState = $product['IsApproved'] ?? null; $isRegistered = $approvalState !== null; $isApproved = $isRegistered && (int)$approvalState === 1; ?>
                            <div class="approval-control" data-code="<?= e($product['Number'] ?? '') ?>" data-original="<?= $approvalState === null ? '0' : ($isApproved ? '1' : '0') ?>">
                                <button type="button"
                                        class="approval-switch <?= $isApproved ? 'is-approved' : 'is-pending' ?>"
                                        role="switch"
                                        aria-checked="<?= $isApproved ? 'true' : 'false' ?>"
                                        aria-label="وضعیت تأیید کالا"
                                        <?= $approvalError !== null || trim((string)($product['Number'] ?? '')) === '' ? 'disabled' : '' ?>>
                                    <span class="approval-switch-knob"></span>
                                </button>
                                <span class="approval-switch-label"><?= e($product['ApprovalLabel'] ?? (!$isRegistered ? 'ثبت‌نشده' : ($isApproved ? 'تأییدشده' : 'ردشده'))) ?></span>
                            </div>
                        </td>
                        <td class="approval-time" data-column="approval-time" data-label="آخرین ثبت/ویرایش"><?= e(jalaliDateTime($product['ApprovalModifiedAt'] ?? null)) ?></td>
                        <td data-column="image-registration" data-label="ثبت تصویر">
                            <?php $imageRegistered = (int)($product['IsImageRegistered'] ?? 0) === 1; ?>
                            <div class="approval-control image-registration-control" data-code="<?= e($product['Number'] ?? '') ?>" data-original="<?= $imageRegistered ? '1' : '0' ?>">
                                <button type="button" class="approval-switch <?= $imageRegistered ? 'is-approved' : 'is-pending' ?>" role="switch" aria-checked="<?= $imageRegistered ? 'true' : 'false' ?>" aria-label="وضعیت ثبت تصویر" <?= trim((string)($product['Number'] ?? '')) === '' ? 'disabled' : '' ?>>
                                    <span class="approval-switch-knob"></span>
                                </button>
                                <span class="approval-switch-label"><?= e($product['ImageRegistrationLabel'] ?? ($imageRegistered ? 'ثبت‌شده' : 'ثبت‌نشده')) ?></span>
                            </div>
                        </td>
                        <td class="image-registration-time" data-column="image-time" data-label="زمان تغییر وضعیت تصویر"><?= e(jalaliDateTime($product['ImageRegistrationModifiedAt'] ?? null)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <nav class="pagination" aria-label="صفحه‌بندی">
                <?php if ($page > 1): ?><a href="<?= e(queryUrl(['page' => $page - 1])) ?>">قبلی</a>
                <?php else: ?><span class="disabled">قبلی</span><?php endif; ?>
                <?php
                $start = max(1, $page - 2);
                $end = min($totalPages, $page + 2);
                if ($start > 1) {
                    echo '<a href="' . e(queryUrl(['page' => 1])) . '">1</a>';
                    if ($start > 2) echo '<span class="ellipsis">…</span>';
                }
                for ($i = $start; $i <= $end; $i++):
                ?>
                    <?php if ($i === $page): ?><span class="current" aria-current="page"><?= e($i) ?></span>
                    <?php else: ?><a href="<?= e(queryUrl(['page' => $i])) ?>"><?= e($i) ?></a><?php endif; ?>
                <?php endfor;
                if ($end < $totalPages) {
                    if ($end < $totalPages - 1) echo '<span class="ellipsis">…</span>';
                    echo '<a href="' . e(queryUrl(['page' => $totalPages])) . '">' . e($totalPages) . '</a>';
                }
                ?>
                <?php if ($page < $totalPages): ?><a href="<?= e(queryUrl(['page' => $page + 1])) ?>">بعدی</a>
                <?php else: ?><span class="disabled">بعدی</span><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</main>
<div class="lightbox" id="image-lightbox" aria-hidden="true" role="dialog" aria-modal="true" aria-label="نمایش تصویر بزرگ">
    <button type="button" class="lightbox-close" id="lightbox-close" aria-label="بستن تصویر">×</button>
    <p class="lightbox-title" id="lightbox-title"></p>
    <div class="lightbox-stage"><img id="lightbox-image" alt=""></div>
    <p class="lightbox-hint">برای بستن، بیرون تصویر کلیک کنید یا کلید Escape را بزنید.</p>
</div>
<footer class="footer"><div class="container">گالری تصاویر کالاها · اطلاعات راهکاران و ثبت تأیید در Pics</div></footer>
</body>
</html>
