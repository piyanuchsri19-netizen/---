<?php
require_once 'config.php';
check_login();

// Export Excel functionality
if (isset($_GET['export']) && $_GET['export'] == 'excel') {
    $report_type = clean_input($_GET['report_type']);
    $start_date = clean_input($_GET['start_date']);
    $end_date = clean_input($_GET['end_date']);
    $department_id = (int)$_GET['department_id'];
    $teacher_id = (int)$_GET['teacher_id'];
    
    // Set headers for Excel download
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="report_' . $report_type . '_' . date('Y-m-d') . '.xls"');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
    echo '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>';
    echo '<body>';
    
    // Build query based on report type
    switch ($report_type) {
        case 'attendance':
            echo '<table border="1">';
            echo '<tr><th>รหัสนักเรียน</th><th>ชื่อ-สกุล</th><th>ระดับห้อง</th><th>วันที่</th><th>เวลาเข้า</th><th>เวลาออก</th></tr>';
            
            $query = "SELECT s.student_code, s.name, d.department_name, 
                            DATE(al.scan_time) as scan_date,
                            MIN(CASE WHEN al.scan_type = 'IN' THEN TIME(al.scan_time) END) as time_in,
                            MAX(CASE WHEN al.scan_type = 'OUT' THEN TIME(al.scan_time) END) as time_out
                      FROM attendance_logs al
                      JOIN students s ON al.student_id = s.id
                      JOIN departments d ON s.department_id = d.id
                      WHERE DATE(al.scan_time) BETWEEN ? AND ?";
            
            if ($_SESSION['user_role'] == 'teacher') {
                $query .= " AND s.teacher_id = " . $_SESSION['user_id'];
            } elseif ($department_id > 0) {
                $query .= " AND s.department_id = " . $department_id;
            }
            if ($teacher_id > 0) {
                $query .= " AND s.teacher_id = " . $teacher_id;
            }
            
            $query .= " GROUP BY s.id, DATE(al.scan_time) ORDER BY scan_date DESC, s.student_code";
            
            $stmt = mysqli_prepare($connection, $query);
            mysqli_stmt_bind_param($stmt, "ss", $start_date, $end_date);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            
            while ($row = mysqli_fetch_assoc($result)) {
                echo '<tr>';
                echo '<td>' . $row['student_code'] . '</td>';
                echo '<td>' . $row['name'] . '</td>';
                echo '<td>' . $row['department_name'] . '</td>';
                echo '<td>' . thai_date(strtotime($row['scan_date'])) . '</td>';
                echo '<td>' . ($row['time_in'] ?: '-') . '</td>';
                echo '<td>' . ($row['time_out'] ?: '-') . '</td>';
                echo '</tr>';
            }
            break;
            
        case 'summary':
            echo '<table border="1">';
            echo '<tr><th>รหัสนักเรียน</th><th>ชื่อ-สกุล</th><th>ระดับชั้น</th><th>วันที่มา</th><th>ครั้งที่เข้า</th><th>ครั้งที่ออก</th></tr>';
            
            $query = "SELECT s.student_code, s.name, d.department_name,
                            COUNT(DISTINCT DATE(al.scan_time)) as days_count,
                            COUNT(CASE WHEN al.scan_type = 'IN' THEN 1 END) as in_count,
                            COUNT(CASE WHEN al.scan_type = 'OUT' THEN 1 END) as out_count
                      FROM students s
                      JOIN departments d ON s.department_id = d.id
                      LEFT JOIN attendance_logs al ON s.id = al.student_id 
                          AND DATE(al.scan_time) BETWEEN ? AND ?
                      WHERE s.is_active = 1";
            
            if ($_SESSION['user_role'] == 'teacher') {
                $query .= " AND s.teacher_id = " . $_SESSION['user_id'];
            } elseif ($department_id > 0) {
                $query .= " AND s.department_id = " . $department_id;
            }
            if ($teacher_id > 0) {
                $query .= " AND s.teacher_id = " . $teacher_id;
            }
            
            $query .= " GROUP BY s.id ORDER BY s.student_code";
            
            $stmt = mysqli_prepare($connection, $query);
            mysqli_stmt_bind_param($stmt, "ss", $start_date, $end_date);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            
            while ($row = mysqli_fetch_assoc($result)) {
                echo '<tr>';
                echo '<td>' . $row['student_code'] . '</td>';
                echo '<td>' . $row['name'] . '</td>';
                echo '<td>' . $row['department_name'] . '</td>';
                echo '<td>' . $row['days_count'] . '</td>';
                echo '<td>' . $row['in_count'] . '</td>';
                echo '<td>' . $row['out_count'] . '</td>';
                echo '</tr>';
            }
            break;
    }
    
    echo '</table></body></html>';
    exit();
}

// Get filters
$start_date = isset($_GET['start_date']) ? clean_input($_GET['start_date']) : date('Y-m-01');
$end_date = isset($_GET['end_date']) ? clean_input($_GET['end_date']) : date('Y-m-d');
$department_id = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$teacher_id = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
$report_type = isset($_GET['report_type']) ? clean_input($_GET['report_type']) : 'attendance';

// Get data for dropdowns
$departments_query = "SELECT * FROM departments WHERE is_active = 1 ORDER BY department_name";
$departments = mysqli_query($connection, $departments_query);

$teachers_query = "SELECT * FROM teachers WHERE is_active = 1 ORDER BY name";
$teachers = mysqli_query($connection, $teachers_query);

// Build reports based on type
$report_data = [];
if ($report_type == 'attendance') {
    // Daily attendance report
    $query = "SELECT s.student_code, s.name, d.department_name, t.name as teacher_name,
                     DATE(al.scan_time) as scan_date,
                     MIN(CASE WHEN al.scan_type = 'IN' THEN al.scan_time END) as time_in,
                     MAX(CASE WHEN al.scan_type = 'OUT' THEN al.scan_time END) as time_out
              FROM attendance_logs al
              JOIN students s ON al.student_id = s.id
              JOIN departments d ON s.department_id = d.id
              JOIN teachers t ON s.teacher_id = t.id
              WHERE DATE(al.scan_time) BETWEEN ? AND ?";
    
    if ($_SESSION['user_role'] == 'teacher') {
        $query .= " AND s.teacher_id = " . $_SESSION['user_id'];
    } elseif ($department_id > 0) {
        $query .= " AND s.department_id = " . $department_id;
    }
    if ($teacher_id > 0) {
        $query .= " AND s.teacher_id = " . $teacher_id;
    }
    
    $query .= " GROUP BY s.id, DATE(al.scan_time) ORDER BY scan_date DESC, s.student_code";
    
    $stmt = mysqli_prepare($connection, $query);
    mysqli_stmt_bind_param($stmt, "ss", $start_date, $end_date);
    mysqli_stmt_execute($stmt);
    $report_data = mysqli_stmt_get_result($stmt);
    
} elseif ($report_type == 'summary') {
    // Summary report
    $query = "SELECT s.student_code, s.name, d.department_name, t.name as teacher_name,
                     COUNT(DISTINCT DATE(al.scan_time)) as days_count,
                     COUNT(CASE WHEN al.scan_type = 'IN' THEN 1 END) as in_count,
                     COUNT(CASE WHEN al.scan_type = 'OUT' THEN 1 END) as out_count
              FROM students s
              JOIN departments d ON s.department_id = d.id
              JOIN teachers t ON s.teacher_id = t.id
              LEFT JOIN attendance_logs al ON s.id = al.student_id 
                  AND DATE(al.scan_time) BETWEEN ? AND ?
              WHERE s.is_active = 1";
    
    if ($_SESSION['user_role'] == 'teacher') {
        $query .= " AND s.teacher_id = " . $_SESSION['user_id'];
    } elseif ($department_id > 0) {
        $query .= " AND s.department_id = " . $department_id;
    }
    if ($teacher_id > 0) {
        $query .= " AND s.teacher_id = " . $teacher_id;
    }
    
    $query .= " GROUP BY s.id ORDER BY s.student_code";
    
    $stmt = mysqli_prepare($connection, $query);
    mysqli_stmt_bind_param($stmt, "ss", $start_date, $end_date);
    mysqli_stmt_execute($stmt);
    $report_data = mysqli_stmt_get_result($stmt);
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>รายงาน - ระบบสแกน RFID โรงเรียนเมืองมุกวิทยาคม</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/lucide@latest/dist/umd/lucide.js"></script>
    <link rel="stylesheet" type="text/css" href="https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css">
    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <style>
        body { font-family: 'Prompt', sans-serif; }
        
        /* DataTables Custom Styling */
        .dataTables_wrapper {
            background: white;
            border-radius: 12px;
        }
        
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter {
            margin-bottom: 1rem;
        }
        
        .dataTables_wrapper .dataTables_length select {
            background-color: #dbeafe !important;
            border: 1px solid #bfdbfe !important;
            color: #1e40af !important;
            border-radius: 6px;
            padding: 4px 8px;
        }
        
        .dataTables_wrapper .dataTables_filter input {
            background-color: #dbeafe !important;
            border: 1px solid #bfdbfe !important;
            color: #1e40af !important;
            border-radius: 6px;
            padding: 6px 12px;
        }
        
        .dataTables_wrapper .dataTables_info {
            color: #1d4ed8 !important;
            font-weight: 500;
        }
        
        .dataTables_wrapper .dataTables_paginate .paginate_button {
            color: #1d4ed8 !important;
            border: 1px solid #bfdbfe !important;
            background: white !important;
            margin: 0 2px;
            border-radius: 6px;
            padding: 6px 12px;
        }
        
        .dataTables_wrapper .dataTables_paginate .paginate_button:hover {
            color: #1e40af !important;
            background: #f0f9ff !important;
            border-color: #93c5fd !important;
        }
        
        .dataTables_wrapper .dataTables_paginate .paginate_button.current {
            color: #1e40af !important;
            background: #dbeafe !important;
            border-color: #93c5fd !important;
            font-weight: 600;
        }
        
        .dataTables_wrapper .dataTables_paginate .paginate_button.disabled {
            color: #bfdbfe !important;
            background: #f0f9ff !important;
            border-color: #dbeafe !important;
        }
        
        /* Override all gray colors */
        .dataTables_wrapper .dataTables_length label,
        .dataTables_wrapper .dataTables_filter label {
            color: #1d4ed8 !important;
            font-weight: 500;
        }
        
        .dataTables_wrapper .dataTables_processing {
            background: #dbeafe !important;
            color: #1e40af !important;
            border-color: #93c5fd !important;
        }
        
        table.dataTable thead th {
            border-bottom: 2px solid #93c5fd !important;
        }
        
        table.dataTable tbody tr {
            border-bottom: 1px solid #dbeafe !important;
        }
        
        table.dataTable tbody tr:hover {
            background-color: #f0f9ff !important;
        }
        
    </style>
</head>
<body class="bg-gray-50">
    <!-- Sidebar -->
    <div class="fixed inset-y-0 left-0 z-50 w-64 bg-white shadow-lg transform -translate-x-full lg:translate-x-0 transition-transform duration-200 ease-in-out" id="sidebar">
        <div class="flex items-center justify-center h-16 bg-blue-500">
            <div class="flex items-center">
                <i data-lucide="credit-card" class="w-8 h-8 text-white mr-3"></i>
                <span class="text-white text-xl font-bold">RFID System</span>
            </div>
        </div>
        
        <nav class="mt-8">
            <div class="px-4 mb-4">
                <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide">เมนูหลัก</p>
            </div>
            
            <a href="index.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
                <i data-lucide="home" class="w-5 h-5 mr-3"></i>
                หน้าแรก
            </a>
            
            <a href="scan.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
                <i data-lucide="scan" class="w-5 h-5 mr-3"></i>
                สแกน RFID
            </a>
            
            <a href="search.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
                <i data-lucide="search" class="w-5 h-5 mr-3"></i>
                ค้นหานักเรียน
            </a>
            
            <?php if ($_SESSION['user_role'] == 'admin'): ?>
            <div class="px-4 mt-8 mb-4">
                <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide">จัดการระบบ</p>
            </div>
            
            <a href="manage_years.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
                <i data-lucide="calendar" class="w-5 h-5 mr-3"></i>
                จัดการปีการศึกษา
            </a>
            
            <a href="manage_departments.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
                <i data-lucide="building" class="w-5 h-5 mr-3"></i>
                จัดการระดับชั้น
            </a>
            
            <a href="manage_teachers.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
                <i data-lucide="users" class="w-5 h-5 mr-3"></i>
                จัดการครู
            </a>
            
            <a href="manage_students.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
                <i data-lucide="user-check" class="w-5 h-5 mr-3"></i>
                จัดการนักเรียน
            </a>
            <?php else: ?>
            <div class="px-4 mt-8 mb-4">
                <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide">จัดการข้อมูล</p>
            </div>
            
            <a href="my_students.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
                <i data-lucide="user-check" class="w-5 h-5 mr-3"></i>
                นักเรียนของฉัน
            </a>
            <?php endif; ?>
            
            <div class="px-4 mt-8 mb-4">
                <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide">รายงาน</p>
            </div>
            
            <a href="reports.php" class="flex items-center px-6 py-3 text-blue-600 bg-blue-50 border-r-4 border-blue-600">
                <i data-lucide="bar-chart-3" class="w-5 h-5 mr-3"></i>
                รายงานต่างๆ
            </a>
        </nav>
        
        <div class="absolute bottom-0 w-full p-4">
            <div class="bg-gray-100 rounded-lg p-3">
                <div class="flex items-center">
                    <div class="w-8 h-8 bg-blue-500 rounded-full flex items-center justify-center">
                        <i data-lucide="user" class="w-4 h-4 text-white"></i>
                    </div>
                    <div class="ml-3">
                        <p class="text-sm font-medium text-gray-900"><?php echo $_SESSION['user_name']; ?></p>
                        <p class="text-xs text-gray-500"><?php echo $_SESSION['user_role'] == 'admin' ? 'ผู้ดูแลระบบ' : 'ครู'; ?></p>
                    </div>
                </div>
                <a href="logout.php" class="mt-3 w-full bg-red-500 hover:bg-red-600 text-white text-sm font-medium py-2 px-4 rounded-lg transition duration-200 flex items-center justify-center">
                    <i data-lucide="log-out" class="w-4 h-4 mr-2"></i>
                    ออกจากระบบ
                </a>
            </div>
        </div>
    </div>

    <!-- Main Content -->
    <div class="lg:ml-64">
        <!-- Top Bar -->
        <header class="bg-white shadow-sm border-b border-gray-200">
            <div class="flex items-center justify-between px-6 py-4">
                <div class="flex items-center">
                    <button class="lg:hidden text-gray-500 hover:text-gray-700" onclick="toggleSidebar()">
                        <i data-lucide="menu" class="w-6 h-6"></i>
                    </button>
                    <h1 class="ml-4 lg:ml-0 text-2xl font-bold text-gray-900">รายงาน</h1>
                </div>
            </div>
        </header>

        <!-- Page Content -->
        <main class="p-6">
            <!-- Filters -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mb-6">
                <h2 class="text-lg font-semibold text-gray-900 mb-4">ตัวกรองรายงาน</h2>
                
                <form method="GET" class="space-y-4">
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div>
                            <label for="report_type" class="block text-sm font-medium text-gray-700 mb-2">ประเภทรายงาน</label>
                            <select id="report_type" name="report_type" 
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                <option value="attendance" <?php echo $report_type == 'attendance' ? 'selected' : ''; ?>>รายงานการเข้าออกรายวัน</option>
                                <option value="summary" <?php echo $report_type == 'summary' ? 'selected' : ''; ?>>รายงานสรุปการเข้าออก</option>
                            </select>
                        </div>
                        
                        <div>
                            <label for="start_date" class="block text-sm font-medium text-gray-700 mb-2">วันที่เริ่ม</label>
                            <input type="date" id="start_date" name="start_date" value="<?php echo $start_date; ?>"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                        </div>
                        
                        <div>
                            <label for="end_date" class="block text-sm font-medium text-gray-700 mb-2">วันที่สิ้นสุด</label>
                            <input type="date" id="end_date" name="end_date" value="<?php echo $end_date; ?>"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                        </div>
                        
                        <?php if ($_SESSION['user_role'] == 'admin'): ?>
                        <div>
                            <label for="department_id" class="block text-sm font-medium text-gray-700 mb-2">ระดับชั้น</label>
                            <select id="department_id" name="department_id" 
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                <option value="0">ทุกระดับชั้น</option>
                                <?php while ($dept = mysqli_fetch_assoc($departments)): ?>
                                <option value="<?php echo $dept['id']; ?>" <?php echo $department_id == $dept['id'] ? 'selected' : ''; ?>>
                                    <?php echo $dept['department_name']; ?>
                                </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <?php if ($_SESSION['user_role'] == 'admin'): ?>
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div>
                            <label for="teacher_id" class="block text-sm font-medium text-gray-700 mb-2">ครู</label>
                            <select id="teacher_id" name="teacher_id" 
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                <option value="0">ทุกครู</option>
                                <?php while ($teacher = mysqli_fetch_assoc($teachers)): ?>
                                <option value="<?php echo $teacher['id']; ?>" <?php echo $teacher_id == $teacher['id'] ? 'selected' : ''; ?>>
                                    <?php echo $teacher['name']; ?>
                                </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <div class="flex space-x-3">
                        <button type="submit" 
                                class="bg-blue-500 hover:bg-blue-600 text-white font-medium py-2 px-4 rounded-lg transition duration-200 flex items-center">
                            <i data-lucide="search" class="w-4 h-4 mr-2"></i>
                            สร้างรายงาน
                        </button>
                        
                        <?php if (mysqli_num_rows($report_data) > 0): ?>
                        <a href="<?php echo '?' . http_build_query(array_merge($_GET, ['export' => 'excel'])); ?>" 
                           class="bg-green-500 hover:bg-green-600 text-white font-medium py-2 px-4 rounded-lg transition duration-200 flex items-center">
                            <i data-lucide="download" class="w-4 h-4 mr-2"></i>
                            Export Excel
                        </a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- Report Results -->
            <?php if (mysqli_num_rows($report_data) > 0): ?>
            <div class="bg-white rounded-xl shadow-sm border border-gray-100">
                <div class="px-6 py-4 border-b border-gray-200">
                    <div class="flex items-center justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-gray-900">
                                <?php echo $report_type == 'attendance' ? 'รายงานการเข้าออกรายวัน' : 'รายงานสรุปการเข้าออก'; ?>
                            </h2>
                            <p class="text-sm text-gray-600">
                                ช่วงวันที่ <?php echo thai_date(strtotime($start_date)); ?> - <?php echo thai_date(strtotime($end_date)); ?>
                            </p>
                        </div>
                        <div class="text-sm text-gray-500">
                            จำนวน <?php echo mysqli_num_rows($report_data); ?> รายการ
                        </div>
                    </div>
                </div>
                
                <div class="p-6">
                    <?php if ($report_type == 'attendance'): ?>
                    <!-- Daily Attendance Report -->
                    <table id="reportTable" class="min-w-full bg-white">
                        <thead class="bg-blue-50">
                            <tr>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">รหัสนักเรียน</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">ชื่อ-สกุล</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">ระดับชั้น</th>
                                <?php if ($_SESSION['user_role'] == 'admin'): ?>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">ครู</th>
                                <?php endif; ?>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">วันที่</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">เวลาเข้า</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">เวลาออก</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">สถานะ</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-blue-100">
                            <?php while ($row = mysqli_fetch_assoc($report_data)): ?>
                            <tr class="hover:bg-blue-25 transition-colors">
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-blue-900">
                                    <?php echo $row['student_code']; ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo $row['name']; ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo $row['department_name']; ?>
                                </td>
                                <?php if ($_SESSION['user_role'] == 'admin'): ?>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo $row['teacher_name']; ?>
                                </td>
                                <?php endif; ?>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo thai_date(strtotime($row['scan_date'])); ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo $row['time_in'] ? thai_time(strtotime($row['time_in'])) : '-'; ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo $row['time_out'] ? thai_time(strtotime($row['time_out'])) : '-'; ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <?php if ($row['time_in'] && $row['time_out']): ?>
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-green-100 text-green-700 border border-green-200">
                                        <i data-lucide="check-circle" class="w-4 h-4 mr-1"></i>
                                        เสร็จสิ้น
                                    </span>
                                    <?php elseif ($row['time_in']): ?>
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-yellow-100 text-yellow-700 border border-yellow-200">
                                        <i data-lucide="clock" class="w-4 h-4 mr-1"></i>
                                        ยังไม่ออก
                                    </span>
                                    <?php else: ?>
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-orange-100 text-orange-700 border border-orange-200">
                                        <i data-lucide="x-circle" class="w-4 h-4 mr-1"></i>
                                        ไม่มีข้อมูล
                                    </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                    
                    <?php else: ?>
                    <!-- Summary Report -->
                    <table id="reportTable" class="min-w-full bg-white">
                        <thead class="bg-blue-50">
                            <tr>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">รหัสนักเรียน</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">ชื่อ-สกุล</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">ระดับชั้น</th>
                                <?php if ($_SESSION['user_role'] == 'admin'): ?>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">ครู</th>
                                <?php endif; ?>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">วันที่มา</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">ครั้งที่เข้า</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">ครั้งที่ออก</th>
                                <th class="px-6 py-4 text-left text-sm font-semibold text-blue-800 uppercase tracking-wider">สถิติ</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-blue-100">
                            <?php while ($row = mysqli_fetch_assoc($report_data)): ?>
                            <tr class="hover:bg-blue-25 transition-colors">
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-blue-900">
                                    <?php echo $row['student_code']; ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo $row['name']; ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo $row['department_name']; ?>
                                </td>
                                <?php if ($_SESSION['user_role'] == 'admin'): ?>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <?php echo $row['teacher_name']; ?>
                                </td>
                                <?php endif; ?>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-blue-100 text-blue-700 border border-blue-200">
                                        <i data-lucide="calendar" class="w-4 h-4 mr-1"></i>
                                        <?php echo number_format($row['days_count']); ?> วัน
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-green-100 text-green-700 border border-green-200">
                                        <i data-lucide="log-in" class="w-4 h-4 mr-1"></i>
                                        <?php echo number_format($row['in_count']); ?> ครั้ง
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-800">
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-red-100 text-red-700 border border-red-200">
                                        <i data-lucide="log-out" class="w-4 h-4 mr-1"></i>
                                        <?php echo number_format($row['out_count']); ?> ครั้ง
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <?php 
                                    $completion_rate = $row['in_count'] > 0 ? ($row['out_count'] / $row['in_count']) * 100 : 0;
                                    if ($completion_rate >= 90): 
                                    ?>
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-green-100 text-green-700 border border-green-200">
                                        <i data-lucide="star" class="w-4 h-4 mr-1"></i>
                                        ดีเยี่ยม
                                    </span>
                                    <?php elseif ($completion_rate >= 70): ?>
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-yellow-100 text-yellow-700 border border-yellow-200">
                                        <i data-lucide="alert-triangle" class="w-4 h-4 mr-1"></i>
                                        พอใช้
                                    </span>
                                    <?php else: ?>
                                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-red-100 text-red-700 border border-red-200">
                                        <i data-lucide="x-circle" class="w-4 h-4 mr-1"></i>
                                        ต้องปรับปรุง
                                    </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php elseif ($_GET): ?>
            <!-- No Data Found -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-12">
                <div class="text-center">
                    <i data-lucide="inbox" class="w-16 h-16 text-gray-400 mx-auto mb-4"></i>
                    <h3 class="text-lg font-medium text-gray-900 mb-2">ไม่พบข้อมูล</h3>
                    <p class="text-gray-600">ไม่มีข้อมูลในช่วงวันที่ที่เลือก กรุณาเลือกช่วงวันที่ใหม่</p>
                </div>
            </div>
            
            <?php else: ?>
            <!-- Welcome Message -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-12">
                <div class="text-center">
                    <i data-lucide="bar-chart-3" class="w-16 h-16 text-blue-500 mx-auto mb-4"></i>
                    <h3 class="text-lg font-medium text-gray-900 mb-2">ระบบรายงาน</h3>
                    <p class="text-gray-600">เลือกตัวกรองและกดสร้างรายงานเพื่อดูข้อมูลการเข้าออก</p>
                </div>
            </div>
            <?php endif; ?>
        </main>
    </div>

    <!-- Mobile Sidebar Overlay -->
    <div class="fixed inset-0 z-40 bg-black bg-opacity-50 hidden" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <script>
        // Initialize Lucide icons
        lucide.createIcons();

        // Initialize DataTable
        $(document).ready(function() {
            if ($('#reportTable').length) {
                $('#reportTable').DataTable({
                    language: {
                        url: 'https://cdn.datatables.net/plug-ins/1.13.6/i18n/th.json'
                    },
                    order: [[<?php echo $report_type == 'attendance' ? ($_SESSION['user_role'] == 'admin' ? '4' : '3') : '0'; ?>, '<?php echo $report_type == 'attendance' ? 'desc' : 'asc'; ?>']],
                    scrollX: true,
                    pageLength: 25,
                    "drawCallback": function() {
                        // Apply custom styling after table draw
                        $('.dataTables_wrapper .dataTables_length select').addClass('bg-blue-50 border-blue-200 text-blue-800');
                        $('.dataTables_wrapper .dataTables_filter input').addClass('bg-blue-50 border-blue-200 text-blue-800');
                        $('.dataTables_wrapper .dataTables_info').addClass('text-blue-700');
                        $('.dataTables_wrapper .dataTables_paginate .paginate_button').addClass('text-blue-700 hover:text-blue-900');
                        $('.dataTables_wrapper .dataTables_paginate .paginate_button.current').addClass('bg-blue-100 text-blue-800 border-blue-200');
                    }
                });
            }
        });

        // Sidebar toggle function
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            
            sidebar.classList.toggle('-translate-x-full');
            overlay.classList.toggle('hidden');
        }

        // Auto-set end date when start date changes
        document.getElementById('start_date').addEventListener('change', function() {
            const startDate = new Date(this.value);
            const endDateInput = document.getElementById('end_date');
            const endDate = new Date(endDateInput.value);
            
            if (endDate < startDate) {
                endDateInput.value = this.value;
            }
        });
    </script>
</body>
</html>