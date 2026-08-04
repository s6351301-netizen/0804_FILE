<?php
// 資料庫連線設定
$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'file0804';

// 建立連線
$conn = new mysqli($db_host, $db_user, $db_pass);
if ($conn->connect_error) {
    die("資料庫連線失敗: " . $conn->connect_error);
}

// 建立資料庫（若不存在）
$conn->query("CREATE DATABASE IF NOT EXISTS `$db_name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$conn->select_db($db_name);
$conn->set_charset("utf8mb4");

$message = "";

// 決定目前顯示的表格與分頁參數
$currentTable = isset($_REQUEST['table']) ? $_REQUEST['table'] : 'taichung_corporation';

// 根據資料表定義欄位對應
if ($currentTable === 'taichung_corporation') {
    $columnsMap = [
        'id_no'        => '編號',
        'corp_name'    => '祭祀公業法人名稱',
        'district'     => '區別',
        'address'      => '住址',
        'reg_date'     => '設立登記日期'
    ];
} else {
    $columnsMap = [
        'stat_year_month' => '統計_年月',
        'city_code'       => '縣市別代碼',
        'city_name'       => '縣市',
        'corp_count'      => '法人家數_人',
        'total_members'   => '派下員總數_人',
        'male_members'    => '派下員-男_人',
        'female_members'  => '派下員-女_人'
    ];
}

// 處理單筆刪除功能
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['auto_id'])) {
    $auto_id = (int)$_GET['auto_id'];
    $stmt = $conn->prepare("DELETE FROM `$currentTable` WHERE `auto_id` = ?");
    $stmt->bind_param("i", $auto_id);
    if ($stmt->execute()) {
        $message = "<div class='alert alert-success'>單筆資料刪除成功！</div>";
    } else {
        $message = "<div class='alert alert-danger'>刪除失敗：{$conn->error}</div>";
    }
    $stmt->close();
}

// 處理單筆修改儲存功能
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update') {
    $auto_id = (int)$_POST['auto_id'];
    $updateFields = [];
    $params = [];
    $types = "";

    foreach (array_keys($columnsMap) as $eng) {
        if (isset($_POST[$eng])) {
            $updateFields[] = "`$eng` = ?";
            $params[] = trim($_POST[$eng]);
            $types .= "s";
        }
    }
    $params[] = $auto_id;
    $types .= "i";

    $sql = "UPDATE `$currentTable` SET " . implode(', ', $updateFields) . " WHERE `auto_id` = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    if ($stmt->execute()) {
        $message = "<div class='alert alert-success'>資料修改成功！</div>";
    } else {
        $message = "<div class='alert alert-danger'>修改失敗：{$conn->error}</div>";
    }
    $stmt->close();
}

// 處理勾選資料匯出 Excel 功能 (使用正規 XML 試算表格式，檔名包含中文與英文)
if (isset($_POST['export_excel']) && isset($_POST['selected_ids'])) {
    $selectedIds = $_POST['selected_ids'];

    if (!empty($selectedIds)) {
        $cleanIds = array_map('intval', $selectedIds);
        $idsString = implode(',', $cleanIds);

        $sql = "SELECT * FROM `$currentTable` WHERE `auto_id` IN ($idsString)";
        $result = $conn->query($sql);

        // 檔名設定：包含中文說明與英文表名及時間戳記
        $tableCnName = ($currentTable === 'taichung_corporation') ? '臺中市祭祀公業法人' : '派下員性別統計';
        $filename = "祭祀公業資料_" . $tableCnName . "_" . $currentTable . "_" . date('Ymd_His') . ".xlsx";
        
        // 設定正規 Excel XML 試算表表頭
        header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($filename));
        header("Pragma: no-cache");
        header("Expires: 0");

        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        echo "<Workbook xmlns=\"urn:schemas-microsoft-com:office:spreadsheet\"\n";
        echo " xmlns:o=\"urn:schemas-microsoft-com:office:office\"\n";
        echo " xmlns:x=\"urn:schemas-microsoft-com:office:excel\"\n";
        echo " xmlns:ss=\"urn:schemas-microsoft-com:office:spreadsheet\"\n";
        echo " xmlns:html=\"http://www.w3.org/TR/REC-html40\">\n";
        echo " <Worksheet ss:Name=\"Sheet1\">\n";
        echo "  <Table>\n";

        // 表頭
        echo "   <Row>\n";
        echo "    <Cell><Data ss:Type=\"String\">#</Data></Cell>\n";
        foreach ($columnsMap as $chi) {
            echo "    <Cell><Data ss:Type=\"String\">" . htmlspecialchars($chi) . "</Data></Cell>\n";
        }
        echo "   </Row>\n";

        // 資料列
        $index = 1;
        while ($row = $result->fetch_assoc()) {
            echo "   <Row>\n";
            echo "    <Cell><Data ss:Type=\"Number\">" . $index++ . "</Data></Cell>\n";
            foreach (array_keys($columnsMap) as $eng) {
                $val = $row[$eng] ?? '';
                echo "    <Cell><Data ss:Type=\"String\">" . htmlspecialchars($val) . "</Data></Cell>\n";
            }
            echo "   </Row>\n";
        }

        echo "  </Table>\n";
        echo " </Worksheet>\n";
        echo "</Workbook>";
        exit;
    }
}

// 處理 CSV 匯入邏輯（含重複資料檢查：若所有欄位完全一樣則略過）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file']) && isset($_POST['table_type'])) {
    $tableType = $_POST['table_type'];
    $fileTmpPath = $_FILES['csv_file']['tmp_name'];
    
    if (is_uploaded_file($fileTmpPath)) {
        $fileContent = file_get_contents($fileTmpPath);
        $encoding = mb_detect_encoding($fileContent, ['UTF-8', 'Big5', 'GBK'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $fileContent = mb_convert_encoding($fileContent, 'UTF-8', $encoding);
        }
        
        $lines = explode("\n", str_replace("\r\n", "\n", $fileContent));
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') continue;
            $rows[] = str_getcsv($line);
        }

        if (count($rows) > 0) {
            $rawHeader = array_shift($rows);
            $rawHeader[0] = preg_replace('/^\x{FEFF}/u', '', $rawHeader[0]);

            if ($tableType === 'taichung_corporation') {
                $tableName = 'taichung_corporation';
                $tempMap = [
                    'id_no'        => '編號',
                    'corp_name'    => '祭祀公業法人名稱',
                    'district'     => '區別',
                    'address'      => '住址',
                    'reg_date'     => '設立登記日期'
                ];
            } else {
                $tableName = 'gender_statistics';
                $tempMap = [
                    'stat_year_month' => '統計_年月',
                    'city_code'       => '縣市別代碼',
                    'city_name'       => '縣市',
                    'corp_count'      => '法人家數_人',
                    'total_members'   => '派下員總數_人',
                    'male_members'    => '派下員-男_人',
                    'female_members'  => '派下員-女_人'
                ];
            }

            $engColumns = array_keys($tempMap);

            // 建立資料表（若不存在）
            $sqlCreate = "CREATE TABLE IF NOT EXISTS `$tableName` (\n`auto_id` INT AUTO_INCREMENT PRIMARY KEY,\n";
            foreach ($engColumns as $col) {
                $sqlCreate .= "`$col` VARCHAR(255) DEFAULT NULL,\n";
            }
            $sqlCreate = rtrim(trim($sqlCreate), ',') . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
            $conn->query($sqlCreate);

            $importedCount = 0;
            $skippedCount = 0;

            // 準備檢查重複與插入的 SQL
            $checkSql = "SELECT COUNT(*) as cnt FROM `$tableName` WHERE " . implode(' AND ', array_map(function($c){ return "`$c` <=> ?"; }, $engColumns));
            $checkStmt = $conn->prepare($checkSql);

            $insertSql = "INSERT INTO `$tableName` (" . implode(', ', array_map(function($c){return "`$c`";}, $engColumns)) . ") VALUES (" . implode(',', array_fill(0, count($engColumns), '?')) . ")";
            $insertStmt = $conn->prepare($insertSql);

            foreach ($rows as $data) {
                $bindValues = [];
                for ($i = 0; $i < count($engColumns); $i++) {
                    $bindValues[] = isset($data[$i]) ? trim($data[$i]) : '';
                }
                
                $types = str_repeat('s', count($engColumns));

                // 檢查是否所有欄位一模一樣
                $checkStmt->bind_param($types, ...$bindValues);
                $checkStmt->execute();
                $existsResult = $checkStmt->get_result()->fetch_assoc();

                if ($existsResult['cnt'] > 0) {
                    // 資料完全一樣，略過不匯入
                    $skippedCount++;
                } else {
                    // 執行新增
                    $insertStmt->bind_param($types, ...$bindValues);
                    $insertStmt->execute();
                    $importedCount++;
                }
            }
            $checkStmt->close();
            $insertStmt->close();
            
            $message = "<div class='alert alert-success'>CSV 匯入處理完成！成功新增 <b>$importedCount</b> 筆資料，略過重複資料 <b>$skippedCount</b> 筆。</div>";
        }
    } else {
        $message = "<div class='alert alert-danger'>檔案上傳失敗！</div>";
    }
}

// AJAX 搜尋要求處理
if (isset($_GET['ajax_search']) && $_GET['ajax_search'] == '1') {
    $table = isset($_GET['table']) ? $_GET['table'] : 'taichung_corporation';
    $field = isset($_GET['field']) ? $_GET['field'] : 'corp_name';
    $keyword = isset($_GET['keyword']) ? $_GET['keyword'] : '';

    $allowedTables = ['taichung_corporation', 'gender_statistics'];
    if (!in_array($table, $allowedTables)) exit(json_encode([]));

    $validFieldsMap = [
        'taichung_corporation' => ['corp_name', 'district', 'address', 'reg_date'],
        'gender_statistics' => ['stat_year_month', 'city_code', 'city_name', 'corp_count', 'total_members', 'male_members', 'female_members']
    ];

    if (!in_array($field, $validFieldsMap[$table])) exit(json_encode([]));

    $stmt = $conn->prepare("SELECT DISTINCT `$field` FROM `$table` WHERE `$field` LIKE ? LIMIT 10");
    $searchTerm = "%" . $keyword . "%";
    $stmt->bind_param("s", $searchTerm);
    $stmt->execute();
    $result = $stmt->get_result();

    $suggestions = [];
    while ($row = $result->fetch_assoc()) {
        $suggestions[] = $row[$field];
    }
    echo json_encode($suggestions);
    exit;
}

// 分頁與搜尋參數
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 100;
$offset = ($page - 1) * $limit;

$searchField = isset($_GET['search_field']) ? $_GET['search_field'] : '';
$searchValue = isset($_GET['search_value']) ? $_GET['search_value'] : '';

$tableExists = $conn->query("SHOW TABLES LIKE '$currentTable'")->num_rows > 0;

$totalRows = 0;
$dataRows = [];

if ($tableExists) {
    $whereSQL = "WHERE 1=1";
    $params = [];
    $types = "";

    if (!empty($searchField) && !empty($searchValue) && array_key_exists($searchField, $columnsMap)) {
        $whereSQL .= " AND `$searchField` LIKE ?";
        $params[] = "%" . $searchValue . "%";
        $types .= "s";
    }

    $countSql = "SELECT COUNT(*) as cnt FROM `$currentTable` $whereSQL";
    $stmt = $conn->prepare($countSql);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $totalRows = $stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();

    $dataSql = "SELECT * FROM `$currentTable` $whereSQL LIMIT $offset, $limit";
    $stmt = $conn->prepare($dataSql);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $dataRows[] = $row;
    }
    $stmt->close();
}

$totalPages = $totalRows > 0 ? ceil($totalRows / $limit) : 1;
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <title>祭祀公業法人資料庫管理系統</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .suggestions-box {
            position: absolute;
            background: #fff;
            border: 1px solid #ced4da;
            z-index: 1000;
            width: 100%;
            max-height: 200px;
            overflow-y: auto;
            display: none;
        }
        .suggestion-item {
            padding: 8px 12px;
            cursor: pointer;
        }
        .suggestion-item:hover {
            background-color: #f8f9fa;
        }
    </style>
</head>
<body class="bg-light">
<div class="container my-5">
    <h1 class="mb-4 text-center">祭祀公業法人資料庫管理系統</h1>

    <?php echo $message; ?>

    <!-- CSV 匯入表單 -->
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-primary text-white">上傳並匯入 CSV 檔案（自動略過完全相同的重複資料）</div>
        <div class="card-body">
            <form action="" method="POST" enctype="multipart/form-data" class="row g-3">
                <div class="col-md-5">
                    <label for="table_type" class="form-label">選擇匯入目標資料表：</label>
                    <select name="table_type" id="table_type" class="form-select" required>
                        <option value="taichung_corporation">臺中市祭祀公業法人一覽表 (taichung_corporation)</option>
                        <option value="gender_statistics">各縣市祭祀公業法人派下員性別統計 (gender_statistics)</option>
                    </select>
                </div>
                <div class="col-md-5">
                    <label for="csv_file" class="form-label">選擇 CSV 檔案：</label>
                    <input type="file" name="csv_file" id="csv_file" class="form-control" accept=".csv" required>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button type="submit" class="btn btn-success w-100">開始匯入</button>
                </div>
            </form>
        </div>
    </div>

    <!-- 資料呈現與搜尋表單 -->
    <div class="card shadow-sm">
        <div class="card-header d-flex justify-content-between align-items-center bg-dark text-white">
            <span>資料瀏覽與查詢</span>
            <div>
                <a href="?table=taichung_corporation" class="btn btn-sm <?php echo $currentTable === 'taichung_corporation' ? 'btn-light' : 'btn-outline-light'; ?>">臺中市一覽表</a>
                <a href="?table=gender_statistics" class="btn btn-sm <?php echo $currentTable === 'gender_statistics' ? 'btn-light' : 'btn-outline-light'; ?>">性別統計</a>
            </div>
        </div>
        <div class="card-body">
            <?php if ($tableExists && !empty($columnsMap)): ?>
                <!-- 搜尋表單 -->
                <form method="GET" action="" class="row g-3 mb-4 position-relative">
                    <input type="hidden" name="table" value="<?php echo $currentTable; ?>">
                    <div class="col-md-4">
                        <label for="search_field" class="form-label">選擇搜尋欄位：</label>
                        <select name="search_field" id="search_field" class="form-select">
                            <option value="">-- 請選擇欄位 --</option>
                            <?php foreach ($columnsMap as $eng => $chi): 
                                if ($eng === 'id_no' || $eng === 'auto_id') continue;
                            ?>
                                <option value="<?php echo $eng; ?>" <?php echo $searchField === $eng ? 'selected' : ''; ?>>
                                    <?php echo $chi; ?> (<?php echo $eng; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 position-relative">
                        <label for="search_value" class="form-label">輸入關鍵字：</label>
                        <input type="text" name="search_value" id="search_value" class="form-control" value="<?php echo htmlspecialchars($searchValue); ?>" autocomplete="off" placeholder="請輸入關鍵字進行模糊查詢...">
                        <div id="suggestions" class="suggestions-box shadow-sm rounded"></div>
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary w-100 me-2">搜尋</button>
                        <a href="?table=<?php echo $currentTable; ?>" class="btn btn-secondary">重置</a>
                    </div>
                </form>

                <!-- 資料表格與勾選匯出表單 -->
                <form method="POST" action="">
                    <input type="hidden" name="current_table" value="<?php echo $currentTable; ?>">
                    <div class="mb-3">
                        <button type="submit" name="export_excel" class="btn btn-warning" onclick="return checkSelected();">匯出勾選資料為 Excel</button>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-bordered table-striped table-hover align-middle">
                            <thead class="table-secondary">
                                <tr>
                                    <th style="width: 40px; text-align: center;">
                                        <input type="checkbox" id="select_all" class="form-check-input">
                                    </th>
                                    <th>#</th>
                                    <?php foreach ($columnsMap as $eng => $chi): ?>
                                        <th><?php echo $chi; ?><br><small class="text-muted fw-normal">(<?php echo $eng; ?>)</small></th>
                                    <?php endforeach; ?>
                                    <th class="text-center" style="width: 120px;">操作</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($dataRows) > 0): ?>
                                    <?php $no = $offset + 1; foreach ($dataRows as $row): ?>
                                        <tr>
                                            <td class="text-center">
                                                <input type="checkbox" name="selected_ids[]" value="<?php echo $row['auto_id']; ?>" class="form-check-input row-checkbox">
                                            </td>
                                            <td><?php echo $no++; ?></td>
                                            <?php foreach (array_keys($columnsMap) as $eng): ?>
                                                <td><?php echo htmlspecialchars($row[$eng] ?? ''); ?></td>
                                            <?php endforeach; ?>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#editModal<?php echo $row['auto_id']; ?>">修改</button>
                                                <a href="?table=<?php echo $currentTable; ?>&action=delete&auto_id=<?php echo $row['auto_id']; ?>&page=<?php echo $page; ?>&search_field=<?php echo urlencode($searchField); ?>&search_value=<?php echo urlencode($searchValue); ?>" class="btn btn-sm btn-danger" onclick="return confirm('確定要刪除這筆資料嗎？');">刪除</a>
                                            </td>
                                        </tr>

                                        <!-- 修改 Modal 視窗 -->
                                        <div class="modal fade" id="editModal<?php echo $row['auto_id']; ?>" tabindex="-1" aria-hidden="true">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <form method="POST" action="">
                                                        <div class="modal-header bg-primary text-white">
                                                            <h5 class="modal-title">修改資料 (ID: <?php echo $row['auto_id']; ?>)</h5>
                                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                        </div>
                                                        <div class="modal-body text-start">
                                                            <input type="hidden" name="action" value="update">
                                                            <input type="hidden" name="table" value="<?php echo $currentTable; ?>">
                                                            <input type="hidden" name="auto_id" value="<?php echo $row['auto_id']; ?>">
                                                            
                                                            <?php foreach ($columnsMap as $eng => $chi): ?>
                                                                <div class="mb-3">
                                                                    <label class="form-label"><?php echo $chi; ?> (<?php echo $eng; ?>)</label>
                                                                    <input type="text" name="<?php echo $eng; ?>" class="form-control" value="<?php echo htmlspecialchars($row[$eng] ?? ''); ?>">
                                                                </div>
                                                            <?php endforeach; ?>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">取消</button>
                                                            <button type="submit" class="btn btn-success">儲存變更</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="<?php echo count($columnsMap) + 3; ?>" class="text-center text-muted">查無相關資料</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </form>

                <!-- 分頁導覽 (每頁 100 筆) -->
                <?php if ($totalPages > 1): ?>
                    <nav aria-label="Page navigation" class="mt-4">
                        <ul class="pagination justify-content-center">
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <li class="page-item <?php echo $page === $i ? 'active' : ''; ?>">
                                    <a class="page-link" href="?table=<?php echo $currentTable; ?>&page=<?php echo $i; ?>&search_field=<?php echo urlencode($searchField); ?>&search_value=<?php echo urlencode($searchValue); ?>">
                                        <?php echo $i; ?>
                                    </a>
                                </li>
                            <?php endfor; ?>
                        </ul>
                    </nav>
                <?php endif; ?>

            <?php else: ?>
                <div class="alert alert-warning text-center">目前尚無此資料表的資料，請先透過上方表單上傳並匯入 CSV 檔案。</div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Bootstrap JS Bundle (包含 Popper 用於 Modal 彈窗) -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<!-- AJAX 即時模糊查詢與勾選全選 Script -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const selectAllCheckbox = document.getElementById('select_all');
    if (selectAllCheckbox) {
        selectAllCheckbox.addEventListener('change', function() {
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(cb => cb.checked = this.checked);
        });
    }

    const searchField = document.getElementById('search_field');
    const searchValue = document.getElementById('search_value');
    const suggestionsBox = document.getElementById('suggestions');
    const currentTable = "<?php echo $currentTable; ?>";

    let debounceTimer;

    if (searchValue) {
        searchValue.addEventListener('input', function() {
            const field = searchField.value;
            const keyword = this.value.trim();

            if (!field || keyword.length === 0) {
                suggestionsBox.style.display = 'none';
                return;
            }

            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => {
                fetch(`?ajax_search=1&table=${currentTable}&field=${field}&keyword=${encodeURIComponent(keyword)}`)
                    .then(response => response.json())
                    .then(data => {
                        suggestionsBox.innerHTML = '';
                        if (data.length > 0) {
                            data.forEach(item => {
                                const div = document.createElement('div');
                                div.className = 'suggestion-item';
                                div.textContent = item;
                                div.addEventListener('click', function() {
                                    searchValue.value = item;
                                    suggestionsBox.style.display = 'none';
                                });
                                suggestionsBox.appendChild(div);
                            });
                            suggestionsBox.style.display = 'block';
                        } else {
                            suggestionsBox.style.display = 'none';
                        }
                    })
                    .catch(err => console.error(err));
            }, 300);
        });
    }

    document.addEventListener('click', function(e) {
        if (searchValue && suggestionsBox && !searchValue.contains(e.target) && !suggestionsBox.contains(e.target)) {
            suggestionsBox.style.display = 'none';
        }
    });
});

function checkSelected() {
    const checkedBoxes = document.querySelectorAll('.row-checkbox:checked');
    if (checkedBoxes.length === 0) {
        alert('請至少勾選一筆要匯出的資料！');
        return false;
    }
    return true;
}
</script>
</body>
</html>