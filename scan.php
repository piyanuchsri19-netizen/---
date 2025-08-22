<?php
require_once 'config.php';
check_login();

$scan_result = null;
$error_message = '';

// ฟังก์ชันส่งข้อความไป Telegram
function sendTelegramMessage($chat_id, $text, $bot_token = null) {
    global $telegram_bot_token;
    
    // ใช้ bot token ของครู หากมี ถ้าไม่มีใช้ bot token หลัก
    $token = !empty($bot_token) ? $bot_token : $telegram_bot_token;
    
    if (empty($chat_id) || empty($token)) {
        return false;
    }
    
    $url = "https://api.telegram.org/bot{$token}/sendMessage";
    $data = [
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'HTML'
    ];
    
    $options = [
        'http' => [
            'header' => "Content-type: application/x-www-form-urlencoded\r\n",
            'method' => 'POST',
            'content' => http_build_query($data)
        ]
    ];
    
    $context = stream_context_create($options);
    $result = @file_get_contents($url, false, $context);
    
    return $result !== false;
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $rfid_input = clean_input($_POST['rfid_input']);
    $student_code_input = clean_input($_POST['student_code_input']);
    
    $student = null;
    
    // ค้นหานักเรียนจาก RFID หรือรหัสนักเรียน พร้อมข้อมูลครู
    if (!empty($rfid_input)) {
        $query = "SELECT s.*, d.department_name, t.telegram_chat_id as teacher_telegram, t.telegram_bot_token as teacher_bot_token 
                  FROM students s 
                  JOIN departments d ON s.department_id = d.id 
                  LEFT JOIN teachers t ON s.teacher_id = t.id
                  WHERE s.rfid_card = ? AND s.is_active = 1";
        $stmt = mysqli_prepare($connection, $query);
        mysqli_stmt_bind_param($stmt, "s", $rfid_input);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $student = mysqli_fetch_assoc($result);
    } elseif (!empty($student_code_input)) {
        $query = "SELECT s.*, d.department_name, t.telegram_chat_id as teacher_telegram, t.telegram_bot_token as teacher_bot_token 
                  FROM students s 
                  JOIN departments d ON s.department_id = d.id 
                  LEFT JOIN teachers t ON s.teacher_id = t.id
                  WHERE s.student_code = ? AND s.is_active = 1";
        $stmt = mysqli_prepare($connection, $query);
        mysqli_stmt_bind_param($stmt, "s", $student_code_input);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $student = mysqli_fetch_assoc($result);
    }
    
    if ($student) {
        // ตรวจสอบสถานะการเข้าออกล่าสุด
        $today = date('Y-m-d');
        $query = "SELECT scan_type FROM attendance_logs 
                  WHERE student_id = ? AND scan_date = ? 
                  ORDER BY scan_time DESC LIMIT 1";
        $stmt = mysqli_prepare($connection, $query);
        mysqli_stmt_bind_param($stmt, "is", $student['id'], $today);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $last_scan = mysqli_fetch_assoc($result);
        
        // กำหนดประเภทการสแกนถัดไป
        $scan_type = 'IN';
        if ($last_scan && $last_scan['scan_type'] == 'IN') {
            $scan_type = 'OUT';
        }
        
        // บันทึกการเข้าออก
        $query = "INSERT INTO attendance_logs (student_id, scan_type) VALUES (?, ?)";
        $stmt = mysqli_prepare($connection, $query);
        mysqli_stmt_bind_param($stmt, "is", $student['id'], $scan_type);
        
        if (mysqli_stmt_execute($stmt)) {
            $scan_result = array(
                'success' => true,
                'student' => $student,
                'scan_type' => $scan_type,
                'scan_time' => date('Y-m-d H:i:s')
            );
            
            // ส่งการแจ้งเตือน Telegram ถ้าครูมี Chat ID
            if (!empty($student['teacher_telegram'])) {
                $time = date('H:i', strtotime($scan_result['scan_time']));
                $thai_date = thai_date();
                
                if ($scan_type === 'IN') {
                    $emoji = '🟢';
                    $action = 'เข้าโรงเรียน';
                } else {
                    $emoji = '🔴';
                    $action = 'ออกจากโรงเรียน';
                }
                
                $message = "{$emoji} <b>แจ้งเตือนการเข้าออก</b>\n\n";
                $message .= "👤 <b>นักเรียน:</b> {$student['name']}\n";
                $message .= "🆔 <b>รหัส:</b> {$student['student_code']}\n";
                $message .= "🏫 <b>ระดับชั้น:</b> {$student['department_name']}\n";
                $message .= "📅 <b>วันที่:</b> {$thai_date}\n";
                $message .= "⏰ <b>เวลา:</b> {$time}\n";
                $message .= "📍 <b>สถานะ:</b> {$action}";
                
                sendTelegramMessage($student['teacher_telegram'], $message, $student['teacher_bot_token']);
            }
        } else {
            $error_message = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล';
        }
    } else {
        $error_message = 'ไม่พบข้อมูลนักเรียน';
    }
}

// ดึงข้อมูลการเข้าออกล่าสุดของวันนี้
$today = date('Y-m-d');
$query = "SELECT al.*, s.student_code, s.name as student_name, s.photo, 
                 d.department_name, al.scan_time, al.scan_type
          FROM attendance_logs al
          JOIN students s ON al.student_id = s.id
          JOIN departments d ON s.department_id = d.id
          WHERE al.scan_date = '$today'";
if ($_SESSION['user_role'] == 'teacher') {
    $query .= " AND s.teacher_id = " . $_SESSION['user_id'];
}
$query .= " ORDER BY al.scan_time DESC LIMIT 10";
$recent_scans = mysqli_query($connection, $query);
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สแกน RFID - ระบบสแกน RFID โรงเรียนเมืองมุกวิทยาคม</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/lucide@latest/dist/umd/lucide.js"></script>
    <style>
        body { font-family: 'Prompt', sans-serif; }
        .scan-animation {
            animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;
        }
    </style>
</head>
<body class="bg-gray-50">
    <!-- Sidebar (เหมือนกับ index.php) -->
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
            
            <a href="scan.php" class="flex items-center px-6 py-3 text-blue-600 bg-blue-50 border-r-4 border-blue-600">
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
            
            <a href="reports.php" class="flex items-center px-6 py-3 text-gray-600 hover:bg-gray-50 hover:text-gray-900">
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
                    <h1 class="ml-4 lg:ml-0 text-2xl font-bold text-gray-900">สแกน RFID โรงเรียนเมืองมุกวิทยาคม</h1>
                </div>
                <div class="flex items-center space-x-4">
                    <div class="flex items-center text-sm text-green-600 bg-green-50 px-3 py-1 rounded-lg">
                        <i data-lucide="message-circle" class="w-4 h-4 mr-2"></i>
                        <span>Telegram แจ้งเตือนอัตโนมัติ</span>
                    </div>
                    <div class="text-sm text-gray-500" id="currentTime">
                        <?php echo thai_datetime(); ?>
                    </div>
                </div>
            </div>
        </header>

        <!-- Page Content -->
        <main class="p-6">
            <!-- Scan Section -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
                <!-- Scan Form -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                    <div class="text-center mb-6">
                        <div class="scan-animation w-20 h-20 bg-blue-500 rounded-full flex items-center justify-center mx-auto mb-4">
                            <i data-lucide="scan" class="w-10 h-10 text-white"></i>
                        </div>
                        <h2 class="text-xl font-bold text-gray-900 mb-2">สแกนบัตร RFID โรงเรียนเมืองมุกวิทยาคม</h2>
                        <p class="text-gray-600">กดแตะบัตรที่เครื่องอ่าน หรือกรอกรหัสนักเรียน</p>
                    </div>

                    <form method="POST" class="space-y-4">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label for="rfid_input" class="block text-sm font-medium text-gray-700 mb-2">
                                    สแกน RFID
                                </label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i data-lucide="credit-card" class="w-5 h-5 text-gray-400"></i>
                                    </div>
                                    <input type="text" id="rfid_input" name="rfid_input" 
                                           class="block w-full pl-10 pr-3 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                                           placeholder="แตะบัตร RFID" autofocus>
                                </div>
                            </div>

                            <div>
                                <label for="student_code_input" class="block text-sm font-medium text-gray-700 mb-2">
                                    รหัสนักเรียน
                                </label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i data-lucide="hash" class="w-5 h-5 text-gray-400"></i>
                                    </div>
                                    <input type="text" id="student_code_input" name="student_code_input" 
                                           class="block w-full pl-10 pr-3 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                                           placeholder="กรอกรหัสนักเรียน">
                                </div>
                            </div>
                        </div>

                        <button type="submit" 
                                class="w-full bg-blue-500 hover:bg-blue-600 text-white font-medium py-3 px-4 rounded-lg transition duration-200 flex items-center justify-center">
                            <i data-lucide="scan" class="w-5 h-5 mr-2"></i>
                            บันทึกการเข้าออก
                        </button>
                    </form>
                </div>

                <!-- Scan Result -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                    <?php if ($scan_result): ?>
                    <div class="text-center">
                        <div class="w-20 h-20 bg-<?php echo $scan_result['scan_type'] == 'IN' ? 'green' : 'red'; ?>-500 rounded-full flex items-center justify-center mx-auto mb-4">
                            <i data-lucide="<?php echo $scan_result['scan_type'] == 'IN' ? 'log-in' : 'log-out'; ?>" class="w-10 h-10 text-white"></i>
                        </div>
                        
                        <h3 class="text-xl font-bold text-<?php echo $scan_result['scan_type'] == 'IN' ? 'green' : 'red'; ?>-600 mb-2">
                            <?php echo $scan_result['scan_type'] == 'IN' ? 'เข้าโรงเรียน' : 'ออกจากโรงเรียน'; ?> สำเร็จ
                        </h3>
                        
                        <div class="bg-gray-50 rounded-lg p-4 mb-4">
                            <div class="flex items-center justify-center mb-4">
                                <?php if ($scan_result['student']['photo'] && file_exists(UPLOAD_PATH . 'students/' . $scan_result['student']['photo'])): ?>
                                <img src="<?php echo UPLOAD_PATH . 'students/' . $scan_result['student']['photo']; ?>" 
                                     alt="<?php echo $scan_result['student']['name']; ?>" 
                                     class="w-20 h-20 rounded-full object-cover">
                                <?php else: ?>
                                <div class="w-20 h-20 bg-blue-500 rounded-full flex items-center justify-center">
                                    <i data-lucide="user" class="w-10 h-10 text-white"></i>
                                </div>
                                <?php endif; ?>
                            </div>
                            
                            <div class="text-center">
                                <p class="text-lg font-bold text-gray-900"><?php echo $scan_result['student']['name']; ?></p>
                                <p class="text-sm text-gray-600"><?php echo $scan_result['student']['department_name']; ?></p>
                                <p class="text-xs text-gray-500 mt-2"><?php echo thai_datetime(strtotime($scan_result['scan_time'])); ?></p>
                                <?php if (!empty($scan_result['student']['teacher_telegram'])): ?>
                                <div class="mt-3 flex items-center justify-center text-xs text-green-600">
                                    <i data-lucide="message-circle-check" class="w-4 h-4 mr-1"></i>
                                    <span>แจ้งเตือนครูแล้ว</span>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php elseif ($error_message): ?>
                    <div class="text-center">
                        <div class="w-20 h-20 bg-red-500 rounded-full flex items-center justify-center mx-auto mb-4">
                            <i data-lucide="alert-circle" class="w-10 h-10 text-white"></i>
                        </div>
                        <h3 class="text-xl font-bold text-red-600 mb-2">เกิดข้อผิดพลาด</h3>
                        <p class="text-gray-600"><?php echo $error_message; ?></p>
                    </div>
                    <?php else: ?>
                    <div class="text-center">
                        <div class="w-20 h-20 bg-gray-200 rounded-full flex items-center justify-center mx-auto mb-4">
                            <i data-lucide="scan" class="w-10 h-10 text-gray-400"></i>
                        </div>
                        <h3 class="text-xl font-bold text-gray-900 mb-2">พร้อมสแกน</h3>
                        <p class="text-gray-600">แตะบัตร RFID หรือกรอกรหัสนักเรียน</p>
                        <div class="mt-4 p-3 bg-blue-50 rounded-lg">
                            <div class="flex items-center justify-center text-sm text-blue-600">
                                <i data-lucide="info" class="w-4 h-4 mr-2"></i>
                                <span>ระบบจะแจ้งเตือนครูอัตโนมัติผ่าน Telegram</span>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Recent Scans -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-100">
                <div class="px-6 py-4 border-b border-gray-200">
                    <h2 class="text-lg font-semibold text-gray-900">การเข้าออกล่าสุดวันนี้</h2>
                    <p class="text-sm text-gray-600">แสดงผล 10 รายการล่าสุด - อัปเดตแบบ Realtime</p>
                </div>
                
                <div class="p-6">
                    <?php if (mysqli_num_rows($recent_scans) > 0): ?>
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2 gap-4">
                        <?php while ($scan = mysqli_fetch_assoc($recent_scans)): ?>
                        <div class="flex items-center p-4 border border-gray-200 rounded-lg hover:bg-gray-50 transition duration-200">
                            <div class="flex-shrink-0">
                                <?php if ($scan['photo'] && file_exists(UPLOAD_PATH . 'students/' . $scan['photo'])): ?>
                                <img src="<?php echo UPLOAD_PATH . 'students/' . $scan['photo']; ?>" 
                                     alt="<?php echo $scan['student_name']; ?>" 
                                     class="w-16 h-16 rounded-full object-cover">
                                <?php else: ?>
                                <div class="w-16 h-16 bg-blue-500 rounded-full flex items-center justify-center">
                                    <i data-lucide="user" class="w-8 h-8 text-white"></i>
                                </div>
                                <?php endif; ?>
                            </div>
                            
                            <div class="ml-4 flex-1">
                                <div class="flex items-start justify-between">
                                    <div>
                                        <p class="font-medium text-gray-900"><?php echo $scan['student_name']; ?></p>
                                        <p class="text-sm text-gray-600"><?php echo $scan['student_code']; ?></p>
                                        <p class="text-sm text-gray-500"><?php echo $scan['department_name']; ?></p>
                                    </div>
                                    <div class="text-right ml-4">
                                        <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium <?php echo $scan['scan_type'] == 'IN' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'; ?>">
                                            <i data-lucide="<?php echo $scan['scan_type'] == 'IN' ? 'log-in' : 'log-out'; ?>" class="w-4 h-4 mr-1"></i>
                                            <?php echo $scan['scan_type'] == 'IN' ? 'เข้า' : 'ออก'; ?>
                                        </span>
                                        <p class="text-sm text-gray-500 mt-1"><?php echo thai_time(strtotime($scan['scan_time'])); ?></p>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endwhile; ?>
                    </div>
                    <?php else: ?>
                    <div class="text-center py-12">
                        <i data-lucide="inbox" class="w-16 h-16 text-gray-400 mx-auto mb-4"></i>
                        <p class="text-lg text-gray-500 mb-2">ยังไม่มีการเข้าออกวันนี้</p>
                        <p class="text-sm text-gray-400">เริ่มสแกนบัตร RFID เพื่อบันทึกการเข้าออก</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <!-- Mobile Sidebar Overlay -->
    <div class="fixed inset-0 z-40 bg-black bg-opacity-50 hidden" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <script>
        // Initialize Lucide icons
        lucide.createIcons();

        // Sidebar toggle function
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            
            sidebar.classList.toggle('-translate-x-full');
            overlay.classList.toggle('hidden');
        }

        // Update current time
        function updateTime() {
            const now = new Date();
            const options = {
                year: 'numeric',
                month: 'long',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                timeZone: 'Asia/Bangkok'
            };
            
            const thaiTime = now.toLocaleDateString('th-TH', options);
            document.getElementById('currentTime').textContent = thaiTime;
        }

        // Update time every second
        setInterval(updateTime, 1000);
        updateTime();

        // Auto-refresh page every 30 seconds for real-time updates
        setInterval(function() {
            // Only refresh if no form data is being entered
            const rfidInput = document.getElementById('rfid_input');
            const codeInput = document.getElementById('student_code_input');
            
            if (!rfidInput.value && !codeInput.value) {
                location.reload();
            }
        }, 30000);

        // Clear inputs when scan is successful
        <?php if ($scan_result): ?>
        document.getElementById('rfid_input').value = '';
        document.getElementById('student_code_input').value = '';
        document.getElementById('rfid_input').focus();
        <?php endif; ?>

        // Auto-focus RFID input
        document.getElementById('rfid_input').focus();

        // Clear other input when typing in one
        document.getElementById('rfid_input').addEventListener('input', function() {
            if (this.value) {
                document.getElementById('student_code_input').value = '';
            }
        });

        document.getElementById('student_code_input').addEventListener('input', function() {
            if (this.value) {
                document.getElementById('rfid_input').value = '';
            }
        });
    </script>
</body>
</html>