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

// 處理 CSV 匯入邏輯
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file']) && isset($_POST['table_type'])) {
    $tableType = $_POST['table_type'];
    $fileTmpPath = $_FILES['csv_file']['tmp_name'];
    
    if (is_uploaded_file($fileTmpPath)) {
        // 讀取 CSV 內容，處理編碼問題 (支援 UTF-8 / Big5)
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
            // 清除 BOM 字元
            $rawHeader[0] = preg_replace('/^\x{FEFF}/u', '', $rawHeader[0]);

            // 根據選擇的資料表設定英文檔名與中文對應欄位
            if ($tableType === 'taichung_corporation') {
                $tableName = 'taichung_corporation';
                // 英文欄位名稱 => 中文說明
                $columnsMap = [
                    'id_no'        => '編號',
                    'corp_name'    => '祭祀公業法人名稱',
                    'district'     => '區別',
                    'address'      => '住址',
                    'reg_date'     => '設立登記日期'
                ];
            } else {
                $tableName = 'gender_statistics';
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

            $engColumns = array_keys($columnsMap);
            $chiColumns = array_values($columnsMap);

            // 自動建立資料表（若不存在）
            $sqlCreate = "CREATE TABLE IF NOT EXISTS `$tableName` (
                `auto_id` INT AUTO_INCREMENT PRIMARY KEY,";
            foreach ($engColumns as $col) {
                $sqlCreate .= "`$col` VARCHAR(255) DEFAULT NULL,";
            }
            $sqlCreate = r2l_trim($sqlCreate) . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
            // 修正結尾逗號
            $sqlCreate = preg_replace('/,\s*$/, '', $sqlCreate) . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
            $conn->query($sqlCreate);

            // 清空舊資料重新匯入（或改為 Append，此處依照常見需求覆蓋或附加，此處示範直接清空舊資料）
            $conn->query("TRUNCATE TABLE `$tableName`");

            // 批次插入資料
            $stmt = $conn->prepare("INSERT INTO `$tableName` (" . implode(', ', array_map(function($c){return "`$c`";}, $engColumns)) . ") VALUES (" . implode(',', array_fill(0, count($engColumns), '?')) . ")");

            foreach ($rows as $data) {
                // 補齊或裁切欄位以符合對應數量
                $bindValues = [];
                for ($i = 0; $i < count($engColumns); $i++) {
                    $bindValues[] = isset($data[$i]) ? trim($data[$i]) : '';
                }
                
                $types = str_repeat('s', count($engColumns));
                $bindParams = array_merge([$types], ...array_map(function(&$v) { return [$v]; }, $bindValues));
                
                // 兼容 PHP 8+ call_user_func_array 參考傳遞
                $tmp = [];
                foreach($bindParams as $key => $value) $tmp[$key] = &$bindParams[$key];
                call_user_func_array([$stmt, 'bind_param'], $tmp);
                
                $stmt->execute();
            }
            $stmt->close();
            
            $message = "<div class='alert alert-success'>匯入成功！資料表 <b>$tableName</b> 已自動建立並完成資料匯入。</div>";
        }
    } else {
        $message = "<div class='alert alert-danger'>檔案上傳失敗！</div>";
    }
}

// 輔助函式：去除結尾逗號
function r2l_trim($str) {
    return rtrim(trim($str), ',');
}

// AJAX 搜尋要求處理
if (isset($_GET['ajax_search']) && $_GET['ajax_search'] == '1') {
    $table = isset($_GET['table']) ? $_GET['table'] : 'taichung_corporation';
    $field = isset($_GET['field']) ? $_GET['field'] : 'corp_name';
    $keyword = isset($_GET['keyword']) ? $_GET['keyword'] : '';

    // 安全檢查：過濾表名與欄位名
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

// 決定目前顯示的表格與分頁參數
$currentTable = isset($_GET['table']) ? $_GET['table'] : 'taichung_corporation';
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 100;
$offset = ($page - 1) * $limit;

// 取得搜尋篩選參數
$searchField = isset($_GET['search_field']) ? $_GET['search_field'] : '';
$searchValue = isset($_GET['search_value']) ? $_GET['search_value'] : '';

// 檢查資料表是否存在
$tableExists = $conn->query("SHOW TABLES LIKE '$currentTable'")->num_rows > 0;

$totalRows = 0;
$dataRows = [];
$columnsMeta = [];

if ($tableExists) {
    // 取得欄位中英文對照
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

    // 建立查詢條件
    $whereSQL = "WHERE 1=1";
    $params = [];
    $types = "";

    if (!empty($searchField) && !empty($searchValue) && array_key_exists($searchField, $columnsMap)) {
        $whereSQL .= " AND `$searchField` LIKE ?";
        $params[] = "%" . $searchValue . "%";
        $types .= "s";
    }

    // 計算總筆數
    $countSql = "SELECT COUNT(*) as cnt FROM `$currentTable` $whereSQL";
    $stmt = $conn->prepare($countSql);
    if (!empty($params)) {
        $tmp = [];
        $bindParams = array_merge([$types], ...array_map(function(&$v) { return [$v]; }, $params));
        foreach($bindParams as $key => $value) $tmp[$key] = &$bindParams[$key];
        call_user_func_array([$stmt, 'bind_param'], $tmp);
    }
    $stmt->execute();
    $totalRows = $stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();

    // 查詢分頁資料
    $dataSql = "SELECT * FROM `$currentTable` $whereSQL LIMIT $offset, $limit";
    $stmt = $conn->prepare($dataSql);
    if (!empty($params)) {
        $tmp = [];
        $bindParams = array_merge([$types], ...array_map(function(&$v) { return [$v]; }, $params));
        foreach($bindParams as $key => $value) $tmp[$key] = &$bindParams[$key];
        call_user_func_array([$stmt, 'bind_param'], $tmp);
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
    <title>祭祀公業法人資料匯入與管理系統</title>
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
        <div class="card-header bg-primary text-white">上傳並匯入 CSV 檔案</div>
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
                <!-- 搜尋表單 (除了編號外皆可搜尋) -->
                <form method="GET" action="" class="row g-3 mb-4 position-relative">
                    <input type="hidden" name="table" value="<?php echo $currentTable; ?>">
                    <div class="col-md-4">
                        <label for="search_field" class="form-label">選擇搜尋欄位：</label>
                        <select name="search_field" id="search_field" class="form-select">
                            <option value="">-- 請選擇欄位 --</option>
                            <?php 
                            $firstKey = true;
                            foreach ($columnsMap as $eng => $chi): 
                                // 排除編號欄位 (假設編號為 auto_id 或 id_no)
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

                <!-- 資料表格 -->
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-hover">
                        <thead class="table-secondary">
                            <tr>
                                <th>#</th>
                                <?php foreach ($columnsMap as $eng => $chi): ?>
                                    <th><?php echo $chi; ?><br><small class="text-muted fw-normal">(<?php echo $eng; ?>)</small></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($dataRows) > 0): ?>
                                <?php $no = $offset + 1; foreach ($dataRows as $row): ?>
                                    <tr>
                                        <td><?php echo $no++; ?></td>
                                        <?php foreach (array_keys($columnsMap) as $eng): ?>
                                            <td><?php echo htmlspecialchars($row[$eng] ?? ''); ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="<?php echo count($columnsMap) + 1; ?>" class="text-center text-muted">查無相關資料</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- 分頁導覽 (每頁 100 筆) -->
                <?php if ($totalPages > 1): ?>
                    <nav aria-label="Page navigation">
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

<!-- AJAX 即時模糊查詢 Script -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const searchField = document.getElementById('search_field');
    const searchValue = document.getElementById('search_value');
    const suggestionsBox = document.getElementById('suggestions');
    const currentTable = "<?php echo $currentTable; ?>";

    let debounceTimer;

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

    // 點擊頁面其他地方關閉下拉建議選單
    document.addEventListener('click', function(e) {
        if (!searchValue.contains(e.target) && !suggestionsBox.contains(e.target)) {
            suggestionsBox.style.display = 'none';
        }
    });
});
</script>
</body>
</html>