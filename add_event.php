<?php
include "config.php";
include_once "includes/quote_item_types.php";
include "api/process_function.php";
include "header.php";
access_control(['Admin', 'GM', 'Staff', 'Viewer']);


// 1. ดึงข้อมูลบริษัท/โรงแรม
$query_companies = "SELECT id, company_name, logo_path FROM companies ORDER BY company_name ASC";
$res_companies = $conn->query($query_companies);

// 2. ดึงข้อมูลประเภทงาน (Function Types)
$query_types = "SELECT id, type_name FROM function_types ORDER BY id ASC";
$res_types = $conn->query($query_types);

// 1. รับค่า ID บริษัทที่เลือก (เช่น จาก URL หรือตัวแปรที่จารย์มี)
$target_company_id = isset($_GET['company_id']) ? intval($_GET['company_id']) : 0;

// 2. ปรับ SQL ให้ดึงเฉพาะห้องของบริษัทนั้น
// ถ้า $target_company_id เป็น 0 อาจจะให้ดึงทั้งหมด หรือไม่ดึงเลยก็ได้ครับ
$sql_rooms = "SELECT * FROM meeting_rooms WHERE company_id = '$target_company_id' AND status = 'active' ORDER BY room_name ASC";
$res_rooms = $conn->query($sql_rooms);

// 4. ดึงประเภทเมนูอาหาร (Master Menu Types)
$query_menu_types = "SELECT id, type_name FROM master_menu_types ORDER BY id ASC";
$res_menu_sets = $conn->query($query_menu_types);

// ดึงข้อมูลประเภทใหญ่ (Menu Categories)
$query_categories = "SELECT id, category_name FROM master_menu_categories ORDER BY sort_order ASC, id ASC";
$res_categories = $conn->query($query_categories);

// ดึงข้อมูลประเภทเมนูพร้อม category
$menu_types_with_cat = $conn->query("SELECT mmt.id, mmt.type_name, mmt.category_id, mmc.category_name, mmc.set_price 
    FROM master_menu_types mmt 
    LEFT JOIN master_menu_categories mmc ON mmt.category_id = mmc.id 
    ORDER BY mmc.sort_order ASC, mmt.id ASC");
$menu_types_array = [];
while ($mt = $menu_types_with_cat->fetch_assoc()) {
    $menu_types_array[] = $mt;
}

// 5. ดึงข้อมูลลูกค้า
$query_customers = "SELECT id, cust_name, cust_phone, cust_address FROM customers ORDER BY cust_name ASC";
$res_customers = $conn->query($query_customers);

// 6. ดึงข้อมูลประเภท Break (จากตารางที่จารให้มา)
$query_breaks = "SELECT id, type_name FROM master_break_types ORDER BY id ASC";
$res_breaks = $conn->query($query_breaks);

// ดึงข้อมูลประเภท Break สำหรับ Modal Picker
$break_types_array = [];
$res_break_array = $conn->query("SELECT id, type_name, break_price FROM master_break_types ORDER BY id ASC");
while ($bt = $res_break_array->fetch_assoc()) {
    $break_types_array[] = $bt;
}

// --- [เพิ่มใหม่] ดึงข้อมูลจากใบเสนอราคา (ถ้ามี) ---
$quote_id = isset($_GET['quote_id']) ? intval($_GET['quote_id']) : 0;
$quote_data = null;
$quote_items = [];
$quote_menu_items = [];
$quote_break_items = [];
$quote_room_items = [];

if ($quote_id > 0) {
    $sql_quote = "SELECT q.*, c.cust_name, c.cust_phone, c.cust_address 
                  FROM quotations q 
                  LEFT JOIN customers c ON q.customer_id = c.id 
                   WHERE q.id = $quote_id AND q.status != 'Cancelled'";
    $res_quote = $conn->query($sql_quote);
    if ($res_quote && $res_quote->num_rows > 0) {
        $quote_data = $res_quote->fetch_assoc();
        // ถ้ามีข้อมูลใบเสนอราคา ให้เอาค่าจากใบเสนอราคามาเป็นค่าเริ่มต้น
        $target_company_id = $quote_data['company_id'];
        
        $sql_items = "SELECT * FROM quotation_items WHERE quote_id = $quote_id";
        $res_items = $conn->query($sql_items);
        while ($item = $res_items->fetch_assoc()) {
            $quote_items[] = $item;
        }

        // แยก items ในใบเสนอราคา: เมนูหลัก กับ รายการเบรก
        $quote_menu_items = [];
        $quote_break_items = [];
        foreach ($quote_items as $item) {
            // ห้องพัก/ห้องประชุมแยกไปตารางห้องของ EO ไม่ปนกับเมนูอาหาร
            if (isset(EO_ROOM_TYPES[$item['item_type'] ?? ''])) {
                $quote_room_items[] = $item;
                continue;
            }
            $parsed_breaks = parseQuoteBreakItem($item['item_name'], $break_types_array);
            if ($parsed_breaks) {
                foreach ($parsed_breaks as $br) {
                    $br['quantity'] = $item['quantity'];
                    $br['unit_price'] = $item['unit_price'];
                    $quote_break_items[] = $br;
                }
            } else {
                $quote_menu_items[] = $item;
            }
        }
    }
}
// ------------------------------------------

// ต่อท้ายส่วนที่รับค่า $target_company_id
$current_logo = 'assets/img/default-company.png'; // ค่าเริ่มต้น
if ($target_company_id > 0) {
    // ดึงโลโก้ออกมา
    $res_companies->data_seek(0);
    while ($row = $res_companies->fetch_assoc()) {
        if ($row['id'] == $target_company_id) {
            $current_logo = !empty($row['logo_path']) ? $row['logo_path'] : 'assets/img/default-company.png';
            break;
        }
    }
}
?>
<?php
// ดึงข้อมูลห้องประชุมทั้งหมด พร้อมเช็กสถานะการจอง (Join ทีเดียวจบ)
$all_rooms_query = "SELECT r.*,
    (SELECT CONCAT(DATE_FORMAT(start_time, '%d/%m %H:%i'), ' - ', DATE_FORMAT(end_time, '%d/%m %H:%i'), ' — ', COALESCE(function_name, '-')) FROM functions
     WHERE room_id = r.id AND approve = 1 AND end_time >= NOW()
     ORDER BY end_time ASC LIMIT 1) as active_booking_end
    FROM meeting_rooms r WHERE r.status = 'active'";
$all_rooms_res = $conn->query($all_rooms_query);

$rooms_data = [];
while ($row = $all_rooms_res->fetch_assoc()) {
    $rooms_data[] = $row;
}
?>

<?php
function renderMenuTypeOptions($menu_types_array, $selected_id = '') {
    $html = '<option value="" disabled selected>-- เลือกเซตเมนู --</option>';
    $current_cat_id = null;
    $hasoptgroup = false;
    foreach ($menu_types_array as $m) {
        $cat_id = $m['category_id'] ?? 0;
        $cat_name = $m['category_name'] ?? '';
        if ($cat_id != $current_cat_id) {
            if ($hasoptgroup) $html .= '</optgroup>';
            if ($cat_id > 0 && $cat_name) {
                $html .= '<optgroup label="' . htmlspecialchars($cat_name) . '">';
                $hasoptgroup = true;
            } else {
                $hasoptgroup = false;
            }
            $current_cat_id = $cat_id;
        }
        $label = ($m['category_name'] ?? '') !== '' ? ($m['category_name'] . '/' . ($m['type_name'] ?? '')) : ($m['type_name'] ?? '');
        $sel = ($selected_id && $m['id'] == $selected_id) ? 'selected' : '';
        $html .= '<option value="' . $m['id'] . '" ' . $sel . '>' . htmlspecialchars($label) . '</option>';
    }
    if ($hasoptgroup) $html .= '</optgroup>';
    return $html;
}

function stripQuoteMenuHeading($text, $categories) {
    if (!$text) return $text;
    $lines = preg_split('/\r\n|\r|\n/', trim($text));
    if (count($lines) > 1 && isset($categories[trim($lines[0])])) {
        array_shift($lines);
    }
    return implode("\n", $lines);
}

function resolveMenuSetIdFromHeading($text, $menu_types_array) {
    if (!$text) return '';
    $lines = preg_split('/\r\n|\r|\n/', trim($text));
    $heading = trim($lines[0]);
    foreach ($menu_types_array as $mt) {
        if (trim($mt['category_name'] ?? '') === $heading) {
            return $mt['id'];
        }
    }
    return '';
}

function parseQuoteBreakItem($text, $break_types) {
    if (!$text) return null;
    $lines = preg_split('/\r\n|\r|\n/', trim($text));
    $sections = [];
    $current = -1;
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '') continue;
        $matched = null;
        foreach ($break_types as $bt) {
            if (mb_strpos($t, $bt['type_name']) === 0) { $matched = $bt; break; }
        }
        if ($matched) {
            $current = count($sections);
            $sections[$current] = [
                'type_id' => $matched['id'],
                'type_name' => $matched['type_name'],
                'heading_items' => [],
                'lines' => []
            ];
            $rest = trim(mb_substr($t, mb_strlen($matched['type_name'])));
            $rest = preg_replace('/^[:：]\s*/', '', $rest);
            if ($rest !== '') {
                $sections[$current]['lines'][] = $rest;
                foreach (preg_split('/[,，、]/', $rest) as $ni) {
                    $ni = trim($ni);
                    if ($ni !== '') $sections[$current]['heading_items'][] = $ni;
                }
            }
        } elseif ($current >= 0) {
            $sections[$current]['lines'][] = $t;
        }
    }
    if (empty($sections)) return null;

    $notes = [];
    foreach ($sections as $gi => $g) {
        $kept = [];
        foreach ($g['lines'] as $ln) {
            if (preg_match('/^หมายเหตุ\s*[:：]?$/u', $ln)) continue;
            if (preg_match('/^[-•]\s*(.+)$/', $ln, $m)) {
                $full = $m[1];
                $itemName = trim(preg_replace('/\s*[:：]\s*.*$/', '', $full));
                $notes[] = ['item' => $itemName, 'text' => $ln];
                continue;
            }
            $kept[] = $ln;
        }
        $sections[$gi]['lines'] = $kept;
    }

    foreach ($notes as $note) {
        $target = -1;
        foreach ($sections as $gi => $g) {
            foreach ($g['heading_items'] as $hi) {
                if ($hi === $note['item'] || mb_strpos($hi, $note['item']) !== false || mb_strpos($note['item'], $hi) !== false) {
                    $target = $gi;
                    break 2;
                }
            }
        }
        if ($target < 0) $target = count($sections) - 1;
        $sections[$target]['lines'][] = $note['text'];
    }

    $result = [];
    foreach ($sections as $g) {
        $result[] = [
            'type_id' => $g['type_id'],
            'type_name' => $g['type_name'],
            'items' => implode("\n", $g['lines'])
        ];
    }
    return $result;
}
?>
<?php
$known_categories = [];
foreach ($menu_types_array as $mt) {
    if (!empty($mt['category_name'])) $known_categories[$mt['category_name']] = true;
}
?>
<style>
    /* ===== Function Form — Hotel Gold/Dark reskin (plain) ===== */
    .function-form .card {
        border-radius: 10px;
        box-shadow: 0 1px 4px rgba(0, 0, 0, .06);
    }

    .function-form .main-header {
        background: #fff;
        border-bottom: 1px solid var(--line, #e8eaee);
    }

    .function-form .main-header h4 {
        color: #1a1a1a;
    }

    .function-form .main-header .form-header-sub {
        color: #6b6b6b;
        font-size: var(--fs-xs);
        margin-top: 2px;
    }

    .function-form .section-title {
        font-weight: 700;
        font-size: var(--fs-md);
        color: #262626;
        padding-bottom: .5rem;
        margin-bottom: 1rem !important;
        border-bottom: 1px solid #e9e9e9;
    }

    .function-form .section-title i:first-child {
        color: var(--hotel-gold, #b89441);
        margin-right: .4rem;
    }

    .function-form .bg-sidebar {
        background: #faf7f0;
        border: 1px solid #efe3c4;
    }

    .function-form .btn-hotel-outline {
        border: 1px solid var(--hotel-gold, #b89441);
        color: var(--hotel-gold, #b89441);
        background: #fff;
        font-weight: 600;
        font-size: var(--fs-sm);
    }

    .function-form .btn-hotel-outline:hover {
        background: var(--hotel-gold, #b89441);
        color: #fff;
    }

    .function-form .form-control:focus,
    .function-form .form-select:focus {
        border-color: var(--hotel-gold, #b89441);
        box-shadow: 0 0 0 .12rem rgba(184, 148, 65, .18);
    }

    .function-form .bg-light {
        background-color: #f7f7f9 !important;
    }

    /* Unify the tracking/financial mini-cards to one color family instead of mixed blue/cyan/green */
    .function-form .bg-primary.bg-opacity-10,
    .function-form .bg-secondary.bg-opacity-10,
    .function-form .bg-info.bg-opacity-10,
    .function-form .bg-success.bg-opacity-10 {
        background-color: #faf7f0 !important;
        border: 1px solid #efe3c4;
    }

    .function-form .bg-primary.bg-opacity-10 .text-primary,
    .function-form .bg-secondary.bg-opacity-10 .text-secondary,
    .function-form .bg-info.bg-opacity-10 .text-info,
    .function-form .bg-success.bg-opacity-10 .text-success {
        color: #7a5c1e !important;
    }

    /* Room picker */
    .function-form .room-card {
        cursor: pointer;
        transition: border-color .15s ease;
    }

    .function-form .room-card:hover {
        border-color: var(--hotel-gold, #b89441) !important;
    }

    .room-card.selected {
        border: 2px solid #198754 !important;
        background-color: #f8fffb !important;
    }

    .room-card.selected .check-icon {
        display: block !important;
    }

    .bg-light {
        background-color: #f8f9fa !important;
    }

    /* Tables */
    .function-form table thead th {
        font-weight: 700;
        background: #faf7f0;
    }

    .function-form .table-responsive {
        border-radius: 8px;
        overflow: hidden;
        border: 1px solid #eee;
    }

    .function-form tfoot th {
        background: #f5f0e4 !important;
        color: #7a5c1e;
    }

    .function-form .kitchen-grand-total,
    .function-form .menu-grand-total {
        font-size: var(--fs-xs);
        white-space: nowrap;
        padding-left: .35rem !important;
        padding-right: .35rem !important;
    }

    /* Give the auto-growing table textareas a taller starting height */
    .function-form .break-menu-input,
    .function-form .menu-detail-input {
        min-height: 3.4rem !important;
    }

    /* Section tabs — plain underline style */
    .function-form .function-tabs {
        border-bottom: 1px solid #e2e2e2;
        flex-wrap: nowrap;
    }

    .function-form .function-tabs .nav-link {
        border: none;
        border-bottom: 2px solid transparent;
        border-radius: 0;
        color: #666;
        font-weight: 600;
        font-size: var(--fs-base);
        padding: .55rem .9rem;
        white-space: nowrap;
    }

    .function-form .function-tabs .nav-link:hover {
        color: var(--hotel-gold, #b89441);
    }

    .function-form .function-tabs .nav-link.active {
        color: var(--hotel-gold, #b89441);
        background: transparent;
        border-bottom-color: var(--hotel-gold, #b89441);
    }
</style>

<script>
    // ส่งข้อมูลจาก PHP ไปเป็นตัวแปร JavaScript JSON
    const allRooms = <?= json_encode($rooms_data); ?>;
    const menuTypeOptions = <?= json_encode($menu_types_array) ?>;
</script>

<div class="container-fluid p-0 function-form">
    <form method="POST" enctype="multipart/form-data">
        <div class="card  border-0">
            <div class="card-header main-header p-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h4 class="mb-0 fw-bold">
                            <i class="bi bi-building-check me-2 text-gold"></i> FUNCTION MEETING
                        </h4>
                        <div class="form-header-sub">เพิ่มรายการจองห้องประชุม / จัดเลี้ยง</div>
                    </div>

                    <div style="width: 100%; max-width: 450px;">
                        <div class="d-flex align-items-center justify-content-end">

                            <?php
                            // แปลงเป็นตัวเล็กเพื่อกันพลาด และเช็คว่าไม่ใช่ viewer
                            $current_role = strtolower($_SESSION['role'] ?? '');

                            // ถ้า role ไม่ใช่ viewer ให้แสดงปุ่มบันทึก
                            if ($current_role !== 'viewer'):
                                ?>
                                <button type="button" class="btn btn-outline-success btn-sm px-3 flex-shrink-0 me-2" id="pickupImportBtn">
                                    <i class="bi bi-cloud-download me-1"></i> ดึงจากระบบ
                                </button>
                                <button name="save" type="submit"
                                    class="btn btn-success btn-sm px-3 flex-shrink-0 shadow-sm">
                                    <i class="bi bi-cloud-check-fill me-2"></i> บันทึกข้อมูลฟังชั่น
                                </button>
                            <?php else: ?>
                                <button type="button" class="btn btn-secondary btn-sm px-3 flex-shrink-0 opacity-50"
                                    disabled>
                                    <i class="bi bi-eye me-2"></i> โหมดอ่านอย่างเดียว
                                </button>
                            <?php endif; ?>

                        </div>
                    </div>
                </div>
            </div>

            <div class="card-body p-4 p-lg-5">
                <ul class="nav nav-tabs function-tabs mb-4 flex-nowrap overflow-auto" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-general" type="button" role="tab">
                            <i class="bi bi-person-lines-fill me-1"></i> ข้อมูลทั่วไป
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-schedule" type="button" role="tab">
                            <i class="bi bi-calendar3 me-1"></i> กำหนดการ
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-break" type="button" role="tab">
                            <i class="bi bi-egg-fried me-1"></i> รายการเบรก
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-menu" type="button" role="tab">
                            <i class="bi bi-cup-hot-fill me-1"></i> เมนูอาหาร
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-room" type="button" role="tab">
                            <i class="bi bi-door-closed-fill me-1"></i> ห้องพัก/ห้องประชุม
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-setup" type="button" role="tab">
                            <i class="bi bi-building me-1"></i> SET-UP
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-technical" type="button" role="tab">
                            <i class="bi bi-gear-wide-connected me-1"></i> TECHNICAL
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-decor" type="button" role="tab">
                            <i class="bi bi-palette-fill me-1"></i> ตกแต่ง
                        </button>
                    </li>
                </ul>
                <div class="tab-content">
                <div class="tab-pane fade show active" id="tab-general" role="tabpanel">
                <h5 class="section-title mb-4"><i class="bi bi-person-lines-fill"></i> 1. ข้อมูลการจองทั่วไป (General
                    Information)</h5>

                <!-- Row: Company + Customer + Basic Info -->
                <div class="row g-3 mb-4">
                    <div class="col-lg-3">
                        <div class="p-3 rounded-4 bg-white border h-100">
                            <label class="small fw-bold text-secondary mb-2 d-block">
                                <i class="bi bi-building me-1 text-primary"></i> เลือกโรงแรม
                            </label>
                            <select name="company_id" class="form-select border-0 bg-light mb-2"
                                id="company_select"
                                onchange="updateCompanyLogo(this); renderRooms(this.value);" required
                                style="border-radius: 10px; height: 38px; font-size: var(--fs-base);">
                                <option value="">-- เลือกโรงแรม --</option>
                                <?php
                                $res_companies->data_seek(0);
                                while ($row = $res_companies->fetch_assoc()): 
                                    $selected = ($row['id'] == $target_company_id) ? 'selected' : '';
                                ?>
                                    <option value="<?= $row['id']; ?>" <?= $selected ?>
                                        data-logo="<?= !empty($row['logo_path']) ? $row['logo_path'] : 'assets/img/default-company.png'; ?>">
                                        <?= htmlspecialchars($row['company_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                            <script>
                                window.addEventListener('DOMContentLoaded', (event) => {
                                    const companySelect = document.getElementById('company_select');
                                    if(companySelect && companySelect.value) {
                                        renderRooms(companySelect.value);
                                    }
                                });
                            </script>
                            <div class="company-logo-preview border rounded-3 bg-light d-flex align-items-center justify-content-center mx-auto"
                                style="width: 70px; height: 70px; overflow: hidden;">
                                <img id="companyLogo" src="<?= $current_logo; ?>" class="img-fluid p-2"
                                    alt="Company Logo">
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4">
                        <div class="p-3 rounded-4 bg-white border h-100">
                            <label class="small fw-bold text-secondary mb-2 d-block">
                                <i class="bi bi-person-lines-fill me-1 text-primary"></i> ข้อมูลลูกค้า
                            </label>
                            <input type="hidden" name="customer_id" id="customer_id_hidden" value="<?= $quote_data['customer_id'] ?? '' ?>">
                            <input type="hidden" name="quotation_id" value="<?= $quote_id ?>">
                            <input type="hidden" name="project_id" value="<?= $quote_data['project_id'] ?? '' ?>">
                            <input type="hidden" id="pickupQuoteNo" value="<?= htmlspecialchars($quote_data['quote_no'] ?? '') ?>">
                            <div class="mb-2">
                                <select id="customer_selector" name="customer_id"
                                    class="form-select border-0 bg-light select2-ajax-customer"
                                    style="border-radius: 10px; height: 38px; font-size: var(--fs-base);">
                                    <?php if ($quote_data['customer_id']): ?>
                                        <option value="<?= $quote_data['customer_id'] ?>" selected>
                                            <?= htmlspecialchars($quote_data['cust_name']) ?>
                                        </option>
                                    <?php else: ?>
                                        <option value="">-- ค้นหาลูกค้า --</option>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="row g-1">
                                <div class="col-6">
                                    <input type="text" id="booking_name" name="booking_name"
                                        class="form-control border-0 bg-light rounded-3" placeholder="ชื่อ-นามสกุล" required
                                        value="<?= htmlspecialchars($quote_data['cust_name'] ?? '') ?>"
                                        style="height: 36px; font-size: var(--fs-sm);">
                                </div>
                                <div class="col-6">
                                    <input type="text" id="customer_phone" name="phone"
                                        class="form-control border-0 bg-light rounded-3" placeholder="เบอร์โทร"
                                        value="<?= htmlspecialchars($quote_data['cust_phone'] ?? '') ?>"
                                        style="height: 36px; font-size: var(--fs-sm);">
                                </div>
                                <div class="col-12 mt-1">
                                    <textarea id="customer_address" name="organization"
                                        class="form-control border-0 bg-light rounded-3" placeholder="ที่อยู่ลูกค้า..."
                                        rows="3" style="font-size: var(--fs-sm); resize: none;"><?= htmlspecialchars($quote_data['cust_address'] ?? '') ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-5">
                        <div class="p-3 rounded-4 bg-white border h-100">
                            <label class="small fw-bold text-secondary mb-2 d-block">
                                <i class="bi bi-info-circle me-1 text-primary"></i> รายละเอียดการจอง
                            </label>
                            <div class="row g-1">
                                <div class="col-7">
                                    <input name="function_name" class="form-control border-0 bg-light"
                                        placeholder="ชื่องาน" required
                                        value="<?= htmlspecialchars($quote_data['event_name'] ?? '') ?>"
                                        style="border-radius: 10px; height: 36px; font-size: var(--fs-sm);">
                                </div>
                                <div class="col-5">
                                    <select name="function_type_id" class="form-select border-0 bg-light" required
                                        style="border-radius: 10px; height: 36px; font-size: var(--fs-sm);">
                                        <option value="" disabled selected>ประเภทงาน</option>
                                        <?php 
                                        $res_types->data_seek(0);
                                        while ($t = $res_types->fetch_assoc()): ?>
                                            <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['type_name']) ?>
                                            </option>
                                        <?php endwhile; ?>
                                    </select>
                                </div>
                                <div class="col-6 mt-1">
                                    <label class="small text-muted mb-0" style="font-size: var(--fs-xs);">เริ่มงาน</label>
                                    <input type="datetime-local" name="start_time"
                                        class="form-control border-0 bg-light" required
                                        value="<?= isset($quote_data['event_date']) ? $quote_data['event_date'].'T08:00' : '' ?>"
                                        style="border-radius: 10px; height: 36px; font-size: var(--fs-sm);">
                                </div>
                                <div class="col-6 mt-1">
                                    <label class="small text-muted mb-0" style="font-size: var(--fs-xs);">สิ้นสุด</label>
                                    <input type="datetime-local" name="end_time"
                                        class="form-control border-0 bg-light" required
                                        value="<?= isset($quote_data['event_date']) ? $quote_data['event_date'].'T17:00' : '' ?>"
                                        style="border-radius: 10px; height: 36px; font-size: var(--fs-sm);">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Row: Room Selection -->
                <div class="row g-3 mb-4">
                    <div class="col-12">
                        <div class="p-3 rounded-4 bg-white border">
                            <label class="small fw-bold text-secondary mb-2 d-block">
                                <i class="bi bi-grid-3x3-gap-fill me-1 text-primary"></i> เลือกห้องประชุม (Select Venue)
                            </label>
                            <div class="row g-2" id="roomContainer">
                                <div class="col-12 text-center py-4 text-muted small">
                                    โปรดเลือกบริษัทก่อนเพื่อแสดงรายชื่อห้องประชุม
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Row: Financial + Tracking -->
                <div class="row g-2 mb-4">
                    <div class="col-md-2">
                        <div class="p-2 rounded-3 bg-primary bg-opacity-10 h-100">
                            <label class="small fw-bold text-primary mb-0" style="font-size: var(--fs-xs);">Booking No.</label>
                            <input name="booking_room" value="<?php echo $quote_data['booking_room'] ?? ''; ?>"
                                                                        class="form-control border-0 bg-transparent fw-bold text-primary p-0 fs-6"
                                placeholder="BK-XXXX" style="height: 32px;">
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="p-2 rounded-3 bg-info bg-opacity-10 h-100">
                            <label class="small fw-bold text-info mb-0" style="font-size: var(--fs-xs);">จำนวน (PAX)</label>
                            <div class="input-group">
                                <input type="number" name="pax" value="<?php echo $quote_data['pax'] ?? ''; ?>"
                                    class="form-control border-0 bg-transparent fw-bold text-info p-0 fs-6"
                                    placeholder="0" style="height: 32px;">
                                <span class="input-group-text border-0 bg-transparent text-info p-0 small">คน</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="p-2 rounded-3 bg-success bg-opacity-10 h-100">
                            <label class="small fw-bold text-success mb-0" style="font-size: var(--fs-xs);">มัดจำ (Deposit)</label>
                            <div class="input-group">
                                <span class="input-group-text border-0 bg-transparent text-success fw-bold p-0">฿</span>
                                <input type="number" step="0.01" name="deposit"
                                    value="<?php echo $quote_data['deposit'] ?? ''; ?>"
                                    class="form-control border-0 bg-transparent fw-bold text-success p-0 fs-6"
                                    placeholder="0.00" style="height: 32px;">
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="p-2 rounded-3 bg-secondary bg-opacity-10 h-100">
                            <label class="small fw-bold text-secondary mb-0" style="font-size: var(--fs-xs);">มูลค่างานทั้งหมด</label>
                            <div class="input-group">
                                <span class="input-group-text border-0 bg-transparent text-secondary fw-bold p-0">฿</span>
                                <input type="number" step="0.01" name="total_amount"
                                    class="form-control border-0 bg-transparent fw-bold text-secondary p-0 fs-6"
                                    placeholder="0.00" style="height: 32px;"
                                    value="<?= isset($quote_data['grand_total']) ? number_format($quote_data['grand_total'], 2, '.', '') : '0.00' ?>">
                            </div>
                        </div>
                    </div>

                    <div class="col-md-3">
                        <div class="p-2 rounded-3 bg-secondary bg-opacity-10 h-100">
                            <label class="small fw-bold text-secondary mb-0" style="font-size: var(--fs-xs);"><i class="bi bi-paperclip"></i> ไฟล์แนบ</label>
                            <div class="d-flex gap-1">
                                <?php for ($i = 1; $i <= 3; $i++): ?>
                                    <input type="file" name="file_attachment<?= $i ?>"
                                        class="form-control form-control-sm border-0 bg-transparent p-0"
                                        style="font-size: var(--fs-xs);">
                                <?php endfor; ?>
                            </div>
                        </div>
                    </div>
                </div>
                </div><!-- /tab-general -->

                <div class="tab-pane fade" id="tab-schedule" role="tabpanel">
                    <div class="row mb-5">
                        <div class="col-12 mb-4">
                            <h5 class="section-title mb-4"><i class="bi bi-calendar3"></i> 2. ตารางกำหนดการ (Schedule)
                            </h5>
                            <div class="table-responsive mb-4">
                                <table class="table table-sm table-hover align-middle" id="scheduleTable">
                                    <thead class="small text-center text-secondary">
                                        <tr>
                                            <th width="20%">วันที่</th>
                                            <th width="20%">เวลา</th>
                                            <th>รายละเอียด</th>
                                            <th width="15%">จำนวน</th>
                                            <th width="5%"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td><input type="date" name="schedule_date[]"
                                                    class="form-control form-control-sm border-0 bg-light"></td>
                                            <td><input type="text" name="schedule_hour[]"
                                                    class="form-control form-control-sm border-0 bg-light"
                                                    placeholder="00:00 - 00:00"></td>
                                            <td><textarea name="schedule_function[]"
                                                    class="form-control form-control-sm border-0 bg-light"
                                                    rows="3"></textarea></td>
                                            <td><input type="number" name="schedule_guarantee[]"
                                                    class="form-control form-control-sm border-0 bg-light"></td>
                                            <td><button type="button" class="btn text-danger btn-sm border-0"
                                                    onclick="removeRow(this)"><i class="bi bi-dash-circle"></i></button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                                <button type="button" class="btn btn-hotel-outline btn-sm mt-1"
                                    onclick="addScheduleRow()"><i class="bi bi-plus-lg me-1"></i> เพิ่มกำหนดการ</button>
                            </div>
                        </div>
                    </div>
                </div><!-- /tab-schedule -->

                <div class="tab-pane fade" id="tab-break" role="tabpanel">
                    <div class="row mb-5">
                        <div class="col-12 mb-4">
                            <h5 class="section-title mb-4"><i class="bi bi-egg-fried"></i> 3. รายการเบรก
                                <button type="button" class="btn btn-sm btn-outline-primary ms-2" id="breakModalBtn"
                                    onclick="openTemplateModal('template-break', 'onBreakSectionSelect')">
                                    <i class="bi bi-grid-3x3-gap me-1"></i>เลือกเบรก
                                </button>
                                <label class="form-check form-switch d-inline-block ms-3 mb-0 align-middle">
                                    <input class="form-check-input" type="checkbox" role="switch" id="breakModalToggle" checked
                                        onchange="toggleBreakPicker(this.checked)">
                                    <span class="form-check-label" style="font-size: var(--fs-base);">ดึงเมนู</span>
                                </label>
                            </h5>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover align-middle" id="kitchenTable">
                                    <thead class="small text-center text-secondary">
                                        <tr>
                                            <th width="13%">วันที่</th>
                                            <th width="18%">ประเภทเบรก</th>
                                            <th>รายการรายละเอียด</th>
                                            <th width="10%">จำนวน (PAX)</th>
                                            <th width="13%">ราคาขาย/หน่วย</th>
                                            <th width="10%">ราคาทุน/หน่วย</th>
                                            <th width="12%">ยอดรวม</th>
                                            <th width="5%"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($quote_break_items)): ?>
                                            <?php foreach ($quote_break_items as $br):
                                                $k_qty = (float)($br['quantity'] ?? 0);
                                                $k_price = (float)($br['unit_price'] ?? 0);
                                                $k_total = $k_qty * $k_price;
                                            ?>
                                                <tr>
                                                    <td>
                                                        <input type="date" name="k_date[]"
                                                            class="form-control form-control-sm border-0 bg-light"
                                                            value="<?= htmlspecialchars($quote_data['event_date'] ?? '') ?>">
                                                    </td>
                                                    <td>
                                                        <select name="k_type_id[]"
                                                            class="form-select form-select-sm border-0 bg-light break-type-select"
                                                            onchange="fetchBreakMenu(this)">
                                                            <option value="" disabled>-- เลือกประเภท Break --</option>
                                                            <?php if ($res_breaks && $res_breaks->num_rows > 0):
                                                                $res_breaks->data_seek(0);
                                                                while ($b = $res_breaks->fetch_assoc()): ?>
                                                                    <option value="<?= $b['id'] ?>" <?= ($b['id'] == $br['type_id']) ? 'selected' : '' ?>>
                                                                        <?= htmlspecialchars($b['type_name']) ?>
                                                                    </option>
                                                                <?php endwhile; endif; ?>
                                                        </select>
                                                    </td>
                                                    <td>
                                                        <textarea name="k_item[]"
                                                            class="form-control form-control-sm border-0 bg-light break-menu-input"
                                                            rows="3" onfocus="initFirstLine(this)"><?= htmlspecialchars($br['items']) ?></textarea>
                                                    </td>
                                                    <td>
                                                        <input type="number" name="k_qty[]"
                                                            class="form-control form-control-sm border-0 bg-light text-center kitchen-qty"
                                                            placeholder="0" value="<?= $k_qty ?>"
                                                            oninput="updateKitchenRowTotal(this)">
                                                    </td>
                                                    <td>
                                                        <input type="number" name="k_price[]"
                                                            class="form-control form-control-sm border-0 bg-light text-end kitchen-price"
                                                            placeholder="0.00" step="0.01" value="<?= $k_price ?>"
                                                            oninput="updateKitchenRowTotal(this)">
                                                    </td>
                                                    <td>
                                                        <input type="number" name="k_cost[]"
                                                            class="form-control form-control-sm border-0 bg-light text-end kitchen-cost"
                                                            placeholder="0.00" step="0.01">
                                                    </td>
                                                    <td class="text-end fw-bold kitchen-row-total"><?php echo number_format($k_total, 2); ?></td>
                                                    <td>
                                                        <button type="button" class="btn text-danger btn-sm border-0"
                                                            onclick="removeRow(this)">
                                                            <i class="bi bi-dash-circle"></i>
                                                        </button>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td>
                                                <input type="date" name="k_date[]"
                                                    class="form-control form-control-sm border-0 bg-light">
                                            </td>
                                            <td>
                                                <select name="k_type_id[]"
                                                    class="form-select form-select-sm border-0 bg-light break-type-select"
                                                    onchange="fetchBreakMenu(this)">
                                                    <option value="" disabled selected>-- เลือกประเภท Break --</option>
                                                    <?php if ($res_breaks && $res_breaks->num_rows > 0):
                                                        $res_breaks->data_seek(0);
                                                        while ($b = $res_breaks->fetch_assoc()): ?>
                                                            <option value="<?= $b['id'] ?>">
                                                                <?= htmlspecialchars($b['type_name']) ?>
                                                            </option>
                                                        <?php endwhile; endif; ?>
                                                </select>
                                            </td>
                                            <td>
                                                <textarea name="k_item[]"
                                                    class="form-control form-control-sm border-0 bg-light break-menu-input"
                                                    rows="3" placeholder="1. รายการอาหาร..."
                                                    onfocus="initFirstLine(this)"></textarea>
                                            </td>
                                            <td>
                                                <input type="number" name="k_qty[]"
                                                    class="form-control form-control-sm border-0 bg-light text-center kitchen-qty"
                                                    placeholder="0" oninput="updateKitchenRowTotal(this)">
                                            </td>
                                            <td>
                                                <input type="number" name="k_price[]"
                                                    class="form-control form-control-sm border-0 bg-light text-end kitchen-price"
                                                    placeholder="0.00" step="0.01" oninput="updateKitchenRowTotal(this)">
                                            </td>
                                            <td>
                                                <input type="number" name="k_cost[]"
                                                    class="form-control form-control-sm border-0 bg-light text-end kitchen-cost"
                                                    placeholder="0.00" step="0.01">
                                            </td>
                                            <td class="text-end fw-bold kitchen-row-total">0.00</td>
                                            <td>
                                                <button type="button" class="btn text-danger btn-sm border-0"
                                                    onclick="removeRow(this)">
                                                    <i class="bi bi-dash-circle"></i>
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                    <tfoot class="table-light">
                                        <tr>
                                            <th colspan="7" class="text-end fw-bold">รวมทั้งหมด (Grand Total)</th>
                                            <th class="text-end fw-bold kitchen-grand-total">0.00</th>
                                        </tr>
                                    </tfoot>
                                </table>
                                <button type="button" class="btn btn-hotel-outline btn-sm mt-1"
                                    onclick="addKitchenRow()">
                                    <i class="bi bi-plus-lg me-1"></i> เพิ่มรายการครัว
                                </button>
                            </div>

                            <textarea name="main_kitchen_remark" class="form-control form-control-sm mt-2" rows="4"
                                placeholder="หมายเหตุเพิ่มเติม..."></textarea>
                        </div>
                    </div>
                </div><!-- /tab-break -->

                <div class="tab-pane fade" id="tab-menu" role="tabpanel">
                    <h5 class="section-title mb-4"><i class="bi bi-cup-hot-fill"></i> 4.
                        รายละเอียดเมนูอาหารและเครื่องดื่ม
                        <button type="button" class="btn btn-sm btn-outline-primary ms-2" id="menuModalBtn"
                            onclick="openTemplateModal('template-menu', 'onMenuSectionSelect', 'set')">
                            <i class="bi bi-grid-3x3-gap me-1"></i>เลือกเมนู
                        </button>
                        <label class="form-check form-switch d-inline-block ms-3 mb-0 align-middle">
                            <input class="form-check-input" type="checkbox" role="switch" id="menuModalToggle" checked
                                onchange="toggleMenuPicker(this.checked)">
                            <span class="form-check-label" style="font-size: var(--fs-base);">ดึงเมนู</span>
                        </label>
                    </h5>
                    <div class="table-responsive mb-5">
                        <table class="table table-sm table-hover align-middle border" id="menuTable">
                            <thead class="text-center text-secondary bg-light">
                                <tr>
                                    <th width="10%">เวลา</th>
                                    <th width="14%">ประเภทเมนู</th>
                                    <th>รายละเอียด</th>
                                    <th width="10%">จำนวน</th>
                                    <th width="12%">ราคาขาย/หน่วย</th>
                                    <th width="10%">ราคาทุน/หน่วย</th>
                                    <th width="12%">ยอดรวม</th>
                                    <th width="5%"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($quote_menu_items)): ?>
                                    <?php foreach ($quote_menu_items as $item): 
                                        $menu_qty = (float)($item['quantity'] ?? 0);
                                        $menu_price = (float)($item['unit_price'] ?? 0);
                                        $menu_total = $menu_qty * $menu_price;
                                    ?>
                                        <tr>
                                            <td><input type="date" name="menu_time[]"
                                                    class="form-control form-control-sm border-0" 
                                                    value="<?= $quote_data['event_date'] ?>"></td>
                                            <td>
                                                <select name="menu_set_id[]"
                                                    class="form-select form-select-sm border-0 bg-light menu-type-select"
                                                    onchange="fetchMenuDetail(this)">
                                                    <?php
                                                    $menu_set_val = !empty($item['menu_set_id'])
                                                        ? $item['menu_set_id']
                                                        : resolveMenuSetIdFromHeading($item['item_name'], $menu_types_array);
                                                    echo renderMenuTypeOptions($menu_types_array, $menu_set_val);
                                                    ?>
                                                </select>
                                            </td>
                                            <td>
                                                <textarea name="menu_detail[]"
                                                    class="form-control form-control-sm border-0 menu-detail-input"
                                                    rows="1"><?= htmlspecialchars(stripQuoteMenuHeading($item['item_name'], $known_categories)) ?></textarea>
                                            </td>
                                            <td><input type="text" name="menu_qty[]"
                                                    class="form-control form-control-sm border-0 menu-qty"
                                                    value="<?= $item['quantity'] ?>"
                                                    oninput="updateMenuRowTotal(this)">
                                            </td>
                                            <td><input type="text" name="menu_price[]"
                                                    class="form-control form-control-sm border-0 menu-price"
                                                    value="<?= number_format($item['unit_price'], 2, '.', '') ?>"
                                                    oninput="updateMenuRowTotal(this)"></td>
                                            <td><input type="number" name="menu_cost[]"
                                                    class="form-control form-control-sm border-0 menu-cost"
                                                    placeholder="0.00" step="0.01"></td>
                                            <td class="text-end fw-bold menu-row-total"><?php echo number_format($menu_total, 2); ?></td>
                                            <td class="text-center"><button type="button"
                                                    class="btn text-danger btn-sm border-0" onclick="removeRow(this)"><i
                                                        class="bi bi-dash-circle"></i></button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td><input type="date" name="menu_time[]"
                                                class="form-control form-control-sm border-0" placeholder="10:30"></td>
                                        <td>
                                            <select name="menu_set_id[]"
                                                class="form-select form-select-sm border-0 bg-light menu-type-select"
                                                onchange="fetchMenuDetail(this)">
                                                <?php echo renderMenuTypeOptions($menu_types_array); ?>
                                            </select>
                                        </td>
                                        <td>
                                            <textarea name="menu_detail[]"
                                                class="form-control form-control-sm border-0 menu-detail-input"
                                                rows="1"></textarea>
                                        </td>
                                        <td><input type="text" name="menu_qty[]"
                                                class="form-control form-control-sm border-0 menu-qty"
                                                oninput="updateMenuRowTotal(this)">
                                        </td>
                                        <td><input type="text" name="menu_price[]"
                                                class="form-control form-control-sm border-0 menu-price"
                                                placeholder="0.00" oninput="updateMenuRowTotal(this)"></td>
                                        <td><input type="number" name="menu_cost[]"
                                                class="form-control form-control-sm border-0 menu-cost"
                                                placeholder="0.00" step="0.01"></td>
                                        <td class="text-end fw-bold menu-row-total">0.00</td>
                                        <td class="text-center"><button type="button"
                                                class="btn text-danger btn-sm border-0" onclick="removeRow(this)"><i
                                                    class="bi bi-dash-circle"></i></button></td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                            <tfoot class="table-light bg-light">
                                <tr>
                                    <th colspan="7" class="text-end fw-bold">รวมทั้งหมด (Grand Total)</th>
                                    <th class="text-end fw-bold menu-grand-total">0.00</th>
                                </tr>
                            </tfoot>
                        </table>
                        <button type="button" class="btn btn-hotel-outline btn-sm mt-1" onclick="addMenuRow()"><i
                                class="bi bi-plus-lg me-1"></i> เพิ่มรายการอาหาร</button>
                    </div>
                </div><!-- /tab-menu -->

                <div class="tab-pane fade" id="tab-room" role="tabpanel">
                    <h5 class="section-title mb-4"><i class="bi bi-door-closed-fill"></i> รายการห้องพัก / ห้องประชุม</h5>
                    <div class="table-responsive mb-5">
                        <table class="table table-sm table-hover align-middle border" id="roomTable">
                            <thead class="text-center text-secondary bg-light">
                                <tr>
                                    <th width="12%">วันที่</th>
                                    <th width="13%">ประเภท</th>
                                    <th>รายละเอียด</th>
                                    <th width="10%">จำนวน</th>
                                    <th width="12%">ราคาขาย/หน่วย</th>
                                    <th width="10%">ราคาทุน/หน่วย</th>
                                    <th width="12%">ยอดรวม</th>
                                    <th width="5%"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($quote_room_items as $item):
                                    $room_total = (float) $item['quantity'] * (float) $item['unit_price'];
                                ?>
                                    <tr>
                                        <td><input type="date" name="room_date[]" class="form-control form-control-sm border-0"
                                                value="<?= htmlspecialchars($quote_data['event_date'] ?? '') ?>"></td>
                                        <td><select name="room_type[]" class="form-select form-select-sm border-0 bg-light"><?= eoRoomTypeOptions($item['item_type']) ?></select></td>
                                        <td><textarea name="room_detail[]" class="form-control form-control-sm border-0"
                                                rows="1"><?= htmlspecialchars($item['item_name']) ?></textarea></td>
                                        <td><input type="number" name="room_qty[]" class="form-control form-control-sm border-0 text-center room-qty"
                                                value="<?= (int) $item['quantity'] ?>" oninput="updateRoomRowTotal(this)"></td>
                                        <td><input type="number" step="0.01" name="room_price[]" class="form-control form-control-sm border-0 text-end room-price"
                                                value="<?= number_format($item['unit_price'], 2, '.', '') ?>" oninput="updateRoomRowTotal(this)"></td>
                                        <td><input type="number" step="0.01" name="room_cost[]" class="form-control form-control-sm border-0 text-end"
                                                placeholder="0.00"></td>
                                        <td class="text-end fw-bold room-row-total"><?= number_format($room_total, 2) ?></td>
                                        <td class="text-center"><button type="button" class="btn text-danger btn-sm border-0"
                                                onclick="removeRow(this)"><i class="bi bi-dash-circle"></i></button></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="table-light bg-light">
                                <tr>
                                    <th colspan="6" class="text-end fw-bold">รวมค่าห้อง</th>
                                    <th class="text-end fw-bold room-grand-total">0.00</th>
                                    <th></th>
                                </tr>
                            </tfoot>
                        </table>
                        <button type="button" class="btn btn-hotel-outline btn-sm mt-1" onclick="addRoomRow()"><i
                                class="bi bi-plus-lg me-1"></i> เพิ่มรายการห้อง</button>
                    </div>
                </div><!-- /tab-room -->

                <div class="tab-pane fade" id="tab-setup" role="tabpanel">
                    <div class="bg-sidebar p-4 rounded-4">
                        <h5 class="section-title mb-4"><i class="bi bi-building"></i> 5. รูปแบบการจัดงาน (SET-UP)</h5>
                        <div class="mb-0">
                            <label class="fw-bold small text-muted">การจัดงานเลี้ยง:</label>
                            <textarea name="banquet_style" class="form-control form-control-sm bg-white"
                                rows="9"></textarea>
                        </div>
                    </div>
                </div><!-- /tab-setup -->

                <div class="tab-pane fade" id="tab-technical" role="tabpanel">
                    <div class="bg-sidebar p-4 rounded-4">
                        <h5 class="section-title mb-4"><i class="bi bi-gear-wide-connected"></i> 6. ระบบวิศวกรรม (TECHNICAL)</h5>
                        <div class="mb-4">
                            <label class="fw-bold small text-muted">งานช่างและภาพเสียง:</label>
                            <textarea name="equipment" class="form-control form-control-sm bg-white"
                                rows="5"></textarea>
                        </div>
                        <div class="mb-0">
                            <label class="fw-bold small text-muted">หมายเหตุเพิ่มเติม:</label>
                            <textarea name="remark" class="form-control form-control-sm bg-white"
                                rows="4"></textarea>
                        </div>
                    </div>
                </div><!-- /tab-technical -->

                <div class="tab-pane fade" id="tab-decor" role="tabpanel">
                    <h5 class="section-title"><i class="bi bi-palette-fill"></i> 7. การตกแต่งและการดูแลทำความสะอาด
                    </h5>
                    <div class="p-4 border rounded-4 bg-white mb-4">
                        <label class="fw-bold small text-muted mb-3">รายละเอียดฉากหลังและป้าย:</label>
                        <textarea name="backdrop_detail" class="form-control form-control-sm mb-3"
                            rows="4"></textarea>
                        <div class="p-3 border-dashed text-center bg-light rounded-3">
                            <input type="file" name="backdrop_img" id="backdropInput"
                                class="form-control form-control-sm mb-2" accept="image/*"
                                onchange="previewImage(this)">
                            <input type="hidden" name="backdrop_img_path_ai" id="backdrop_img_path_ai">
                            <div id="imagePreviewContainer" class="text-center d-none">
                                <img id="imagePreview" src="#" class="img-thumbnail mt-2"
                                    style="max-height: 150px;">
                                <button type="button"
                                    class="btn btn-sm btn-link text-danger d-block mx-auto mt-2"
                                    onclick="clearPreview()">ลบรูปภาพ</button>
                            </div>
                        </div>
                    </div>
                    <div class="p-4 border rounded-4 bg-white">
                        <label class="fw-bold small text-muted mb-3">พนักงานทำความสะอาดและพนักงานจัดดอกไม้:</label>
                        <textarea name="hk_florist_detail" class="form-control form-control-sm"
                            rows="9"></textarea>
                    </div>
                </div><!-- /tab-decor -->
                </div><!-- /tab-content -->
            </div>
    </form>
</div>

<!-- ===== Modal: ดึงรายการที่ลูกค้าเลือกไว้ (food-pick) จากระบบภายนอก ===== -->
<div class="modal fade" id="pickupImportModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-cloud-download me-2 text-success"></i>รายการเมนู/เบรกที่ลูกค้าเลือกไว้</h5>
                <button type="button" class="btn btn-sm btn-outline-secondary ms-auto me-2" id="pickupRefreshBtn">
                    <i class="bi bi-arrow-clockwise me-1"></i>โหลดใหม่
                </button>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                    <input type="text" class="form-control" id="pickupSearch" style="flex:1;min-width:220px;"
                        placeholder="ค้นหาเลขที่อ้างอิง, ชื่อลูกค้า, ชื่องาน, เบอร์โทร...">
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="pickupShowPending" checked>
                        <label class="form-check-label small" for="pickupShowPending">แสดงเฉพาะที่ลูกค้าเลือกแล้ว</label>
                    </div>
                </div>

                <div id="pickupLoading" class="text-center text-muted py-5">
                    <div class="spinner-border text-secondary mb-2" role="status"></div>
                    <div>กำลังดึงข้อมูลจากระบบ...</div>
                </div>
                <div id="pickupError" class="alert alert-danger d-none"></div>

                <div class="table-responsive d-none" id="pickupTableWrap">
                    <table class="table table-hover align-middle mb-0" style="width:100%">
                        <thead>
                            <tr>
                                <th>เลขที่อ้างอิง</th>
                                <th>ลูกค้า</th>
                                <th>ชื่องาน</th>
                                <th>วันที่จัดงาน</th>
                                <th class="text-center">สถานะ</th>
                                <th>วันที่เลือก</th>
                                <th class="text-center" style="min-width:120px;">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody id="pickupTableBody"></tbody>
                    </table>
                </div>
                <div id="pickupEmpty" class="text-center text-muted py-5 d-none">
                    <i class="bi bi-inbox fs-1 d-block mb-2"></i>ไม่พบรายการที่ตรงกับคำค้นหา
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    /**
     * SECTION 1: MEDIA & UI LOGIC
     * จัดการรูปภาพ, โลโก้ และการเลือกห้อง
     */
    function previewImage(input) {
        const container = document.getElementById('imagePreviewContainer');
        const preview = document.getElementById('imagePreview');
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = e => {
                preview.src = e.target.result;
                container.classList.remove('d-none');
            }
            reader.readAsDataURL(input.files[0]);
        }
    }

    function clearPreview() {
        document.getElementById('backdropInput').value = "";
        document.getElementById('imagePreviewContainer').classList.add('d-none');
    }

    function updateCompanyLogo(select) {
        const logoImg = document.getElementById('companyLogo');
        const selectedOption = select.options[select.selectedIndex];
        const logoPath = selectedOption.getAttribute('data-logo');
        logoImg.src = logoPath ? logoPath : 'assets/img/default-company.png';
    }

    function selectRoom(element, roomId) {
        document.querySelectorAll('.room-card').forEach(card => {
            card.classList.remove('selected');
        });
        element.classList.add('selected');
        const radio = element.querySelector('input[type="radio"]');
        radio.checked = true;
        console.log("Selected Room ID:", roomId);
    }

    /**
     * SECTION 2: CUSTOMER & DATA FETCHING
     * ดึงข้อมูลลูกค้า และดึงเมนูเบรกจาก Database (AJAX)
     */
    function fillCustomerInfo(select) {
        const selectedOption = select.options[select.selectedIndex];

        // ดึงค่าจาก data attributes
        const customerId = select.value; // ค่า ID จาก value ของ option
        const customerName = selectedOption.getAttribute('data-name');
        const customerPhone = selectedOption.getAttribute('data-phone');
        const customerAddress = selectedOption.getAttribute('data-address');

        // นำค่าไปใส่ในฟิลด์ต่างๆ
        document.getElementById('customer_id_hidden').value = customerId; // ใส่ ID ในฟิลด์ที่ซ่อนไว้
        document.getElementById('booking_name').value = customerName || '';
        document.getElementById('customer_phone').value = customerPhone || '';
        document.getElementById('customer_address').value = customerAddress || '';
    }

    let menuPickerOn = true;
    let breakPickerOn = true;

    function toggleMenuPicker(on) {
        menuPickerOn = on;
        const btn = document.getElementById('menuModalBtn');
        if (btn) btn.style.display = on ? '' : 'none';
    }

    function toggleBreakPicker(on) {
        breakPickerOn = on;
        const btn = document.getElementById('breakModalBtn');
        if (btn) btn.style.display = on ? '' : 'none';
    }

    function shortenMenuTypeLabel(selectEl) {
        const opt = selectEl.options[selectEl.selectedIndex];
        if (opt && opt.text.indexOf('/') > 0) {
            opt.text = opt.text.substring(0, opt.text.indexOf('/'));
        }
    }

    document.addEventListener('change', function(e) {
        if (e.target && e.target.classList.contains('menu-type-select')) {
            shortenMenuTypeLabel(e.target);
        }
    });

    document.querySelectorAll('.menu-type-select').forEach(function(sel) {
        if (sel.selectedIndex > 0) shortenMenuTypeLabel(sel);
    });

    function autoResizeTextarea(ta) {
        if (!ta) return;
        ta.style.height = 'auto';
        ta.style.height = (ta.scrollHeight) + 'px';
    }
    document.querySelectorAll('.menu-detail-input, .break-menu-input').forEach(autoResizeTextarea);

    if (typeof updateMenuGrandTotal === 'function') updateMenuGrandTotal();
    if (typeof updateKitchenGrandTotal === 'function') updateKitchenGrandTotal();

    async function fetchBreakMenu(selectEl) {
        if (!breakPickerOn) return;
        const row = selectEl.closest('tr');
        const textarea = row.querySelector('.break-menu-input');
        const typeId = selectEl.value;

        if (!typeId) return;
        textarea.placeholder = "กำลังดึงข้อมูล...";

        try {
            const response = await fetch(`api/get_menu_ajax.php?type_id=${typeId}`);
            const data = await response.text();
            textarea.value = data;
            textarea.style.height = 'auto';
            textarea.style.height = (textarea.scrollHeight) + 'px';
        } catch (error) {
            console.error("Error:", error);
            textarea.value = "1. ";
        }
    }

    /**
     * SECTION 3: DYNAMIC ROW MANAGEMENT
     * ฟังก์ชันเพิ่ม/ลบแถวของทุกตาราง
     */
    function removeRow(btn) {
        const tbody = btn.closest("tbody");
        const rowCount = tbody.querySelectorAll("tr").length;
        // ตารางห้องพักลบจนว่างได้ (งานส่วนใหญ่ไม่มีห้องพัก)
        if (rowCount > 1 || tbody.closest('#roomTable')) {
            btn.closest("tr").remove();
            if (typeof updateKitchenGrandTotal === 'function') updateKitchenGrandTotal();
            if (typeof updateMenuGrandTotal === 'function') updateMenuGrandTotal();
            updateRoomGrandTotal();
        } else {
            UI.alert("ต้องมีอย่างน้อย 1 แถวครับจาร");
        }
    }

    function addScheduleRow() {
        const table = document.querySelector("#scheduleTable tbody");
        const row = table.insertRow();
        row.innerHTML = `
        <td><input type="date" name="schedule_date[]" class="form-control form-control-sm border-0 bg-light"></td>
        <td><input type="text" name="schedule_hour[]" class="form-control form-control-sm border-0 bg-light" placeholder="00:00 - 00:00"></td>
        <td><textarea name="schedule_function[]" class="form-control form-control-sm border-0 bg-light" rows="3"></textarea></td>
        <td><input type="number" name="schedule_guarantee[]" class="form-control form-control-sm border-0 bg-light"></td>
        <td><button type="button" class="btn text-danger btn-sm border-0" onclick="removeRow(this)"><i class="bi bi-dash-circle"></i></button></td>`;
    }

    function addMenuRow() {
        const table = document.querySelector("#menuTable tbody");
        const row = table.insertRow();
        row.className = "align-top";

        const menuOptions = `
        <option value="" disabled selected>-- เลือกเซตเมนู --</option>
        <?php foreach ($menu_types_array as $mt): ?>
            <option value="<?= $mt['id'] ?>"><?= htmlspecialchars(($mt['category_name'] ?? '') !== '' ? ($mt['category_name'] . '/' . ($mt['type_name'] ?? '')) : ($mt['type_name'] ?? '')) ?></option>
        <?php endforeach; ?>`;

        row.innerHTML = `
        <td width="150"><input type="date" name="menu_time[]" class="form-control form-control-sm border-0 bg-light"></td>
        <td width="200">
            <select name="menu_set_id[]" class="form-select form-select-sm border-0 bg-light menu-type-select" onchange="fetchMenuDetail(this)">${menuOptions}</select>
        </td>
        <td>
            <textarea name="menu_detail[]"
                class="form-control form-control-sm border-0 menu-detail-input"
                rows="1"></textarea>
        </td>
        <td><input type="text" name="menu_qty[]" class="form-control form-control-sm border-0 menu-qty" oninput="updateMenuRowTotal(this)"></td>
        <td><input type="text" name="menu_price[]" class="form-control form-control-sm border-0 menu-price"
                placeholder="0.00" oninput="updateMenuRowTotal(this)"></td>
        <td><input type="number" name="menu_cost[]" class="form-control form-control-sm border-0 menu-cost"
                placeholder="0.00" step="0.01"></td>
        <td class="text-end fw-bold menu-row-total">0.00</td>
        <td class="text-center"><button type="button" class="btn text-danger btn-sm border-0"
                onclick="removeRow(this)"><i class="bi bi-dash-circle"></i></button></td>
    `;
    }

    function addKitchenRow() {
        const table = document.querySelector("#kitchenTable tbody");
        const newRow = table.insertRow();

        // ดึง Options จาก PHP มาเตรียมไว้
        const breakOptions = `
        <option value="" disabled selected>-- เลือกประเภท Break --</option>
        <?php if ($res_breaks && $res_breaks->num_rows > 0):
            $res_breaks->data_seek(0);
            while ($b = $res_breaks->fetch_assoc()): ?>
            <option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['type_name']) ?></option>
        <?php endwhile; endif; ?>`;

        newRow.innerHTML = `
        <td><input type="date" name="k_date[]" class="form-control form-control-sm border-0 bg-light"></td>
        <td><select name="k_type_id[]" class="form-select form-select-sm border-0 bg-light break-type-select" onchange="fetchBreakMenu(this)">${breakOptions}</select></td>
        <td><textarea name="k_item[]" class="form-control form-control-sm border-0 bg-light break-menu-input" rows="3" onfocus="initFirstLine(this)"></textarea></td>
        <td><input type="number" name="k_qty[]" class="form-control form-control-sm border-0 bg-light text-center kitchen-qty" placeholder="0" oninput="updateKitchenRowTotal(this)"></td>
        <td><input type="number" name="k_price[]" class="form-control form-control-sm border-0 bg-light text-end kitchen-price" placeholder="0.00" step="0.01" oninput="updateKitchenRowTotal(this)"></td>
        <td><input type="number" name="k_cost[]" class="form-control form-control-sm border-0 bg-light text-end kitchen-cost" placeholder="0.00" step="0.01"></td>
        <td class="text-end fw-bold kitchen-row-total">0.00</td>
        <td> <button type="button" class="btn text-danger btn-sm border-0"
                                                onclick="removeRow(this)">
                                                <i class="bi bi-dash-circle"></i>
                                            </button></td>`;
    }

    function updateKitchenRowTotal(el) {
        const row = el.closest('tr');
        const qty = parseFloat(row.querySelector('.kitchen-qty').value) || 0;
        const price = parseFloat(row.querySelector('.kitchen-price').value) || 0;
        const total = qty * price;
        const totalCell = row.querySelector('.kitchen-row-total');
        if (totalCell) totalCell.textContent = total.toFixed(2);
        updateKitchenGrandTotal();
    }

    function updateKitchenGrandTotal() {
        const table = document.getElementById('kitchenTable');
        let grandTotal = 0;
        table.querySelectorAll('.kitchen-row-total').forEach(function(el) {
            grandTotal += parseFloat(el.textContent.replace(/,/g, '')) || 0;
        });
        const footer = table.querySelector('.kitchen-grand-total');
        if (footer) footer.textContent = grandTotal.toFixed(2);
    }

    function updateMenuRowTotal(el) {
        const row = el.closest('tr');
        const qty = parseFloat(row.querySelector('.menu-qty').value) || 0;
        const price = parseFloat(row.querySelector('.menu-price').value) || 0;
        const total = qty * price;
        const totalCell = row.querySelector('.menu-row-total');
        if (totalCell) totalCell.textContent = total.toFixed(2);
        updateMenuGrandTotal();
    }

    function updateMenuGrandTotal() {
        const table = document.getElementById('menuTable');
        let grandTotal = 0;
        table.querySelectorAll('.menu-row-total').forEach(function(el) {
            grandTotal += parseFloat(el.textContent.replace(/,/g, '')) || 0;
        });
        const footer = table.querySelector('.menu-grand-total');
        if (footer) footer.textContent = grandTotal.toFixed(2);
    }

    function addRoomRow() {
        const row = document.querySelector("#roomTable tbody").insertRow();
        row.innerHTML = `
        <td><input type="date" name="room_date[]" class="form-control form-control-sm border-0 bg-light"></td>
        <td><select name="room_type[]" class="form-select form-select-sm border-0 bg-light"><?= eoRoomTypeOptions() ?></select></td>
        <td><textarea name="room_detail[]" class="form-control form-control-sm border-0" rows="1" placeholder="เช่น ห้อง Deluxe 2 คืน / ห้องประชุม A ครึ่งวัน"></textarea></td>
        <td><input type="number" name="room_qty[]" class="form-control form-control-sm border-0 text-center room-qty" oninput="updateRoomRowTotal(this)"></td>
        <td><input type="number" step="0.01" name="room_price[]" class="form-control form-control-sm border-0 text-end room-price" placeholder="0.00" oninput="updateRoomRowTotal(this)"></td>
        <td><input type="number" step="0.01" name="room_cost[]" class="form-control form-control-sm border-0 text-end" placeholder="0.00"></td>
        <td class="text-end fw-bold room-row-total">0.00</td>
        <td class="text-center"><button type="button" class="btn text-danger btn-sm border-0" onclick="removeRow(this)"><i class="bi bi-dash-circle"></i></button></td>`;
    }

    function updateRoomRowTotal(el) {
        const row = el.closest('tr');
        const qty = parseFloat(row.querySelector('.room-qty').value) || 0;
        const price = parseFloat(row.querySelector('.room-price').value) || 0;
        row.querySelector('.room-row-total').textContent = (qty * price).toFixed(2);
        updateRoomGrandTotal();
    }

    function updateRoomGrandTotal() {
        const table = document.getElementById('roomTable');
        let grandTotal = 0;
        table.querySelectorAll('.room-row-total').forEach(el => grandTotal += parseFloat(el.textContent.replace(/,/g, '')) || 0);
        table.querySelector('.room-grand-total').textContent = grandTotal.toFixed(2);
    }
    document.addEventListener('DOMContentLoaded', updateRoomGrandTotal);

    /**
     * SECTION 4: TEXTAREA UX (Auto-numbering)
     */
    function initFirstLine(el) {
        if (el.value.trim() === "") {
            el.value = "1. ";
        }
    }

    document.addEventListener('keydown', function (e) {
        if (e.target && e.target.classList.contains('break-menu-input')) {
            if (e.key === 'Enter') {
                e.preventDefault();
                const el = e.target;
                const content = el.value;
                const lines = content.split('\n');
                const nextNum = lines.length + 1;
                el.value = content + '\n' + nextNum + ". ";
                el.scrollTop = el.scrollHeight;
            }
        }
    });

    async function fetchMenuDetail(selectEl) {
        if (!menuPickerOn) return;
        shortenMenuTypeLabel(selectEl);
        const row = selectEl.closest('tr');
        const textarea = row.querySelector('.menu-detail-input'); // มั่นใจว่าคลาสตรงกัน
        const setId = selectEl.value;

        if (!setId) return;
        textarea.placeholder = "กำลังดึงรายละเอียดเมนู...";

        try {
            // วิ่งไปหาไฟล์ AJAX สำหรับดึงรายละเอียดเมนูหลัก
            const response = await fetch(`api/get_menu_detail_ajax.php?set_id=${setId}`);
            const data = await response.text();
            textarea.value = data;

            // แถม: ปรับความสูง textarea ตามเนื้อหาอัตโนมัติ
            textarea.style.height = 'auto';
            textarea.style.height = (textarea.scrollHeight) + 'px';
        } catch (error) {
            console.error("Fetch Menu Error:", error);
        }
    }

    function renderRooms(companyId) {
        const container = document.getElementById('roomContainer');
        if (!companyId) {
            container.innerHTML = '<div class="col-12 text-center py-5 text-muted">โปรดเลือกบริษัทก่อน</div>';
            return;
        }

        // กรองเอาเฉพาะห้องของบริษัทที่เลือก
        const filteredRooms = allRooms.filter(room => room.company_id == companyId);

        if (filteredRooms.length === 0) {
            container.innerHTML = '<div class="col-12 text-center py-5 text-muted">ไม่พบข้อมูลห้องประชุมสำหรับบริษัทนี้</div>';
            return;
        }

        // สร้าง HTML
        let html = '';
        filteredRooms.forEach(r => {
            const bookingStatus = r.active_booking_end
                ? `<span class="badge bg-danger"><i class="bi bi-calendar-x me-1"></i> จองแล้ว: ${r.active_booking_end}</span>`
                : `<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i> ว่าง / พร้อมใช้งาน</span>`;

            html += `
            <div class="col-lg-3 col-md-4">

                <div class="room-card p-3 rounded-4 border bg-white h-100 position-relative"
                    style="cursor: pointer;" onclick="selectRoom(this, '${r.id}')">
                    <input type="radio" name="room_id" value="${r.id}" class="d-none room-radio">
                    <div class="check-icon position-absolute" style="top: 10px; right: 10px; display: none;">
                        <i class="bi bi-check-circle-fill text-success fs-5"></i>
                    </div>
                    <h6 class="fw-bold mb-1">${r.room_name}</h6>
                    <div class="mb-2">
                        <p class="text-muted small mb-1">
                            <i class="bi bi-layers me-1"></i> ชั้น: ${r.floor || '-'} |
                            <i class="bi bi-aspect-ratio me-1"></i> พื้นที่: ${parseFloat(r.total_sqm).toFixed(2)} ตร.ม.
                        </p>
                        <p class="text-muted small mb-1">
                            <i class="bi bi-people me-1"></i> Banquet: <b>${r.cap_banquet}</b> | Theatre: <b>${r.cap_theatre}</b>
                        </p>
                        <p class="mb-0">${bookingStatus}</p>
                    </div>
                </div>
            </div>`;
        });

        container.innerHTML = html;
    }

    // --- Select2 AJAX for customer search ---
    function initCustomerSelect() {
        var $sel = $('#customer_selector');
        if (!$sel.length) return;
        if (!$.fn.select2) { setTimeout(initCustomerSelect, 200); return; }
        $sel.select2({
            width: '100%',
            placeholder: '-- ค้นหาลูกค้า --',
            allowClear: true,
            minimumInputLength: 0,
            ajax: {
                url: 'api/search_customers.php?t=' + new Date().getTime(),
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return { q: params.term };
                },
                processResults: function (data) {
                    return { results: data.results.map(function(item) {
                        return {
                            id: item.id,
                            text: item.text,
                            cust_name: item.cust_name,
                            cust_phone: item.cust_phone,
                            cust_address: item.cust_address
                        };
                    })};
                }
            },
            templateSelection: function(data) {
                return data.text || data.cust_name || '-- ค้นหาลูกค้า --';
            }
        }).on('select2:select', function(e) {
            var data = e.params.data;
            document.getElementById('customer_id_hidden').value = data.id;
            document.getElementById('booking_name').value = data.cust_name || data.text || '';
            document.getElementById('customer_phone').value = data.cust_phone || '';
            document.getElementById('customer_address').value = data.cust_address || '';
        }).on('select2:clear', function() {
            document.getElementById('customer_id_hidden').value = '';
            document.getElementById('booking_name').value = '';
            document.getElementById('customer_phone').value = '';
            document.getElementById('customer_address').value = '';
        });
    }
    initCustomerSelect();

    function getEmptyMenuRow() {
        const rows = document.querySelectorAll('#menuTable tbody tr');
        for (const r of rows) {
            const sel = r.querySelector('.menu-type-select');
            const detail = r.querySelector('.menu-detail-input');
            const qty = r.querySelector('.menu-qty');
            if ((!sel || !sel.value) && (!detail || !detail.value.trim()) && (!qty || !qty.value)) {
                return r;
            }
        }
        addMenuRow();
        return document.querySelector('#menuTable tbody tr:last-child');
    }

    function getEmptyKitchenRow() {
        const rows = document.querySelectorAll('#kitchenTable tbody tr');
        for (const r of rows) {
            const sel = r.querySelector('.break-type-select');
            const item = r.querySelector('.break-menu-input');
            const qty = r.querySelector('.kitchen-qty');
            if ((!sel || !sel.value) && (!item || !item.value.trim()) && (!qty || !qty.value)) {
                return r;
            }
        }
        addKitchenRow();
        return document.querySelector('#kitchenTable tbody tr:last-child');
    }

    function onMenuSectionSelect(result) {
        const list = (Array.isArray(result) && result.set_price !== undefined) ? result : (Array.isArray(result) ? result : [result]);
        if (list.length === 0) return;
        const first = list[0];
        const row = getEmptyMenuRow();

        const select = row.querySelector('.menu-type-select');
        if (select) {
            if (first.type_id) {
                select.value = first.type_id;
            } else if (first.type_name) {
                Array.prototype.forEach.call(select.options, function(opt) {
                    if (opt.text.trim() === first.type_name || opt.text.trim().endsWith('/' + first.type_name)) opt.selected = true;
                });
            }
            shortenMenuTypeLabel(select);
        }

        const detail = row.querySelector('.menu-detail-input');
        if (detail) {
            detail.value = list.map(it => (it.description || it.name || '')).filter(Boolean).join('\n');
            detail.style.height = 'auto';
            detail.style.height = detail.scrollHeight + 'px';
        }

        const price = row.querySelector('.menu-price');
        if (price && first.price !== undefined) price.value = parseFloat(first.price).toFixed(2);
        const cost = row.querySelector('.menu-cost');
        if (cost && first.cost !== undefined) cost.value = parseFloat(first.cost).toFixed(2);
        const qty = row.querySelector('.menu-qty');
        if (qty && first.qty) qty.value = first.qty;

        const qtyEl = row.querySelector('.menu-qty');
        if (qtyEl && typeof updateMenuRowTotal === 'function') updateMenuRowTotal(qtyEl);
    }

    function onBreakSectionSelect(data) {
        const list = (Array.isArray(data) && data.set_price !== undefined) ? data : (Array.isArray(data) ? data : [data]);
        if (list.length === 0) return;

        const groups = {};
        list.forEach(function(it) {
            const key = it.type_name || 'รายการเบรก';
            if (!groups[key]) groups[key] = [];
            groups[key].push(it);
        });

        Object.keys(groups).forEach(function(typeName) {
            const items = groups[typeName];
            const first = items[0];
            const row = getEmptyKitchenRow();

            const select = row.querySelector('.break-type-select');
            if (select) {
                Array.prototype.forEach.call(select.options, function(opt) {
                    if (opt.text.trim() === typeName) opt.selected = true;
                });
            }

            const item = row.querySelector('.break-menu-input');
            if (item) item.value = items.map(it => (it.description || it.name || '')).filter(Boolean).join('\n');

            const price = row.querySelector('.kitchen-price');
            if (price && first.price !== undefined) price.value = parseFloat(first.price).toFixed(2);
            const cost = row.querySelector('.kitchen-cost');
            if (cost && first.cost !== undefined) cost.value = parseFloat(first.cost).toFixed(2);
            const qty = row.querySelector('.kitchen-qty');
            if (qty && first.qty) qty.value = first.qty;

            if (typeof updateKitchenRowTotal === 'function' && price) updateKitchenRowTotal(price);
        });
    }

    // ถ้ามีช่องที่ต้องกรอกแต่ซ่อนอยู่ใน tab อื่น ให้สลับไปแสดง tab นั้นก่อน validate
    document.querySelector('.function-form form').addEventListener('submit', function(e) {
        const invalid = this.querySelector(':invalid');
        if (!invalid) return;
        const pane = invalid.closest('.tab-pane');
        if (pane && !pane.classList.contains('active')) {
            e.preventDefault();
            const tabBtn = document.querySelector(`[data-bs-target="#${pane.id}"]`);
            if (tabBtn) {
                bootstrap.Tab.getOrCreateInstance(tabBtn).show();
                setTimeout(() => invalid.reportValidity(), 150);
            }
        }
    });

    // ===== ดึงรายการที่ลูกค้าเลือกไว้ (food-pick) จากระบบภายนอก =====
    (function initPickupImport() {
        var pickupData = null;
        var pickupLoaded = false;
        var pickupMap = {};

        var pickupStatusMap = {
            pending: { text: 'รอลูกค้าเลือก', class: 'bg-warning-subtle text-warning' },
            submitted: { text: 'เลือกแล้ว', class: 'bg-success-subtle text-success' }
        };

        function escapeHtml(text) {
            var d = document.createElement('div');
            d.appendChild(document.createTextNode(text == null ? '' : text));
            return d.innerHTML;
        }

        function fmtDateTH(d) {
            if (!d) return '-';
            var dt = new Date(d);
            if (isNaN(dt)) return escapeHtml(d);
            return dt.toLocaleDateString('th-TH', { day: '2-digit', month: '2-digit', year: 'numeric' });
        }

        function fmtDateTimeTH(d) {
            if (!d) return '-';
            var dt = new Date(d);
            if (isNaN(dt)) return escapeHtml(d);
            return dt.toLocaleString('th-TH', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
        }

        // ตัดป้ายชื่อคอร์สออก เหลือแค่ชื่อเมนู
        function pickupPackageDescription(desc) {
            if (!desc) return '';
            return desc.split('\n').map(function (line) {
                var m = line.match(/^(?!-\s)[^:\n]+:\s*(.+)$/);
                return m ? m[1] : line;
            }).join('\n');
        }

        // ตัดอักขระที่ไม่ใช่ตัวอักษร/ตัวเลขออกแล้วแปลงเป็นตัวพิมพ์เล็ก เพื่อเทียบชื่อแบบคร่าวๆ
        function normalizePickupName(s) {
            return (s || '').toString().toLowerCase().replace(/[^a-z0-9฀-๿]/g, '');
        }

        // เดาราคาแพ็กเกจแบบ Best-effort โดยเทียบชื่อกับหมวดราคาเซ็ตที่ตั้งไว้ในระบบเรา (master_menu_categories)
        // ข้อมูลจาก API ภายนอกไม่มีราคามาด้วย จึงเป็นแค่การเดา ต้องให้พนักงานตรวจสอบอีกครั้งเสมอ
        function guessPickupPackagePrice(packageName) {
            var norm = normalizePickupName(packageName);
            if (!norm || typeof _menuTypesData === 'undefined') return null;
            for (var i = 0; i < _menuTypesData.length; i++) {
                var mt = _menuTypesData[i];
                if (normalizePickupName(mt.category_name) === norm) {
                    var price = parseFloat(mt.set_price);
                    if (!isNaN(price) && price > 0) {
                        return { price: price, matchedName: mt.category_name };
                    }
                }
            }
            return null;
        }

        function pickupHasData(p) {
            return (p.selections && p.selections.length) || (p.extra_items && p.extra_items.length);
        }

        // นำเข้าแพ็กเกจ (selections) ลงแท็บ "เมนูอาหาร" และรายการเสริม (extra_items) ลงแท็บ "รายการเบรก"
        // เพราะ 2 แท็บนี้ใช้โครงสร้างตารางคนละแบบกับ add_quote.php/edit_quotation.php
        function applyPickupImport(entry, opts) {
            if (!entry) return;
            opts = opts || {};
            var selections = entry.selections || [];
            var extraItems = entry.extra_items || [];
            if (selections.length === 0 && extraItems.length === 0) {
                Swal.fire('ไม่มีข้อมูล', 'ลิงก์นี้ยังไม่มีรายการที่ลูกค้าเลือกไว้', 'info');
                return;
            }

            var guessedCount = 0;

            selections.forEach(function (sel) {
                var lines = [];
                if (sel.package_name) lines.push(sel.package_name);
                var desc = pickupPackageDescription(sel.description);
                if (desc) lines.push(desc);
                if (sel.note) lines.push('หมายเหตุ: ' + sel.note);

                var row = getEmptyMenuRow();
                var detailEl = row.querySelector('.menu-detail-input');
                if (detailEl) {
                    detailEl.value = lines.join('\n');
                    detailEl.style.height = 'auto';
                    detailEl.style.height = detailEl.scrollHeight + 'px';
                }
                var qtyEl = row.querySelector('.menu-qty');
                if (qtyEl) qtyEl.value = 1;

                var guess = guessPickupPackagePrice(sel.package_name);
                if (guess) {
                    guessedCount++;
                    var priceEl = row.querySelector('.menu-price');
                    if (priceEl) {
                        priceEl.value = guess.price.toFixed(2);
                        priceEl.classList.add('border-warning');
                        priceEl.title = 'ราคาโดยประมาณ เทียบจากหมวด "' + guess.matchedName + '" ในระบบเรา กรุณาตรวจสอบ';
                    }
                    row.classList.add('table-warning');
                }
                if (qtyEl && typeof updateMenuRowTotal === 'function') updateMenuRowTotal(qtyEl);
            });

            extraItems.forEach(function (ei) {
                var row = getEmptyKitchenRow();
                var itemEl = row.querySelector('.break-menu-input');
                if (itemEl) itemEl.value = (ei.name || '') + (ei.unit ? ' (' + ei.unit + ')' : '');
                var qtyEl = row.querySelector('.kitchen-qty');
                if (qtyEl) qtyEl.value = ei.qty || 1;
                if (qtyEl && typeof updateKitchenRowTotal === 'function') updateKitchenRowTotal(qtyEl);
            });

            var modalEl = document.getElementById('pickupImportModal');
            var modal = bootstrap.Modal.getInstance(modalEl);
            if (modal) modal.hide();

            var title = opts.autoMatched ? 'พบข้อมูลตรงกัน นำเข้าอัตโนมัติ' : 'นำเข้าสำเร็จ';
            var text = 'เพิ่มรายการเมนู (แท็บ "เมนูอาหาร") และรายการเสริม (แท็บ "รายการเบรก") จากลิงก์ที่ลูกค้าเลือกไว้เรียบร้อยแล้ว';
            if (guessedCount > 0) {
                text += ' ระบบเดาราคาแพ็กเกจให้ ' + guessedCount + ' รายการ (แถวสีเหลือง) กรุณาตรวจสอบราคาก่อนบันทึก';
            }
            text += ' และกรอกราคาของรายการอื่นให้ครบ';
            Swal.fire({ icon: 'success', title: title, text: text, timer: guessedCount > 0 ? 4500 : 3500, showConfirmButton: false });
        }

        function renderPickupTable(list) {
            var tbody = $('#pickupTableBody');
            tbody.empty();
            pickupMap = {};

            if (!list.length) {
                $('#pickupTableWrap').addClass('d-none');
                $('#pickupEmpty').removeClass('d-none');
                return;
            }
            $('#pickupEmpty').addClass('d-none');
            $('#pickupTableWrap').removeClass('d-none');

            list.forEach(function (p) {
                var st = pickupStatusMap[p.status] || { text: escapeHtml(p.status || '-'), class: 'bg-secondary-subtle text-secondary' };
                var hasData = pickupHasData(p);
                pickupMap[String(p.token)] = p;
                tbody.append(
                    '<tr>'
                    + '<td class="fw-bold text-primary">' + escapeHtml(p.external_quote_no || '-') + '</td>'
                    + '<td>'
                        + '<div class="fw-bold text-dark">' + escapeHtml(p.customer_name || '-') + '</div>'
                        + (p.phone ? '<div class="text-muted small"><i class="bi bi-telephone me-1"></i>' + escapeHtml(p.phone) + '</div>' : '')
                    + '</td>'
                    + '<td>' + escapeHtml(p.event_name || '-') + '</td>'
                    + '<td>' + fmtDateTH(p.event_date) + '</td>'
                    + '<td class="text-center"><span class="badge border ' + st.class + ' px-2 py-1">' + st.text + '</span></td>'
                    + '<td>' + fmtDateTimeTH(p.submitted_at || p.created_at) + '</td>'
                    + '<td class="text-center">'
                        + '<button type="button" class="btn btn-sm btn-outline-success pickup-import-btn" data-token="' + escapeHtml(p.token) + '"' + (hasData ? '' : ' disabled title="ยังไม่มีรายการที่เลือก"') + '>'
                            + '<i class="bi bi-download me-1"></i>นำเข้า'
                        + '</button>'
                    + '</td>'
                    + '</tr>'
                );
            });
        }

        function filterPickupList() {
            if (!pickupData) return;
            var kw = $('#pickupSearch').val().trim().toLowerCase();
            var onlySubmitted = $('#pickupShowPending').is(':checked');
            var filtered = pickupData.filter(function (p) {
                if (onlySubmitted && p.status !== 'submitted') return false;
                if (!kw) return true;
                return [p.external_quote_no, p.customer_name, p.event_name, p.phone].some(function (f) {
                    return (f || '').toString().toLowerCase().indexOf(kw) !== -1;
                });
            });
            renderPickupTable(filtered);
        }

        // ดึงข้อมูลจากเซิร์ฟเวอร์ครั้งเดียว แคชไว้ใน pickupData แล้วแจ้งผลผ่าน callback(err, data)
        function fetchPickupData(callback) {
            if (pickupLoaded) { callback(null, pickupData); return; }
            $.ajax({
                url: 'api/fetch_pickup_selections.php',
                type: 'GET',
                dataType: 'json',
                success: function (res) {
                    if (res.status === 'success') {
                        pickupData = res.data || [];
                        pickupLoaded = true;
                        callback(null, pickupData);
                    } else {
                        callback(res.message || 'เกิดข้อผิดพลาด');
                    }
                },
                error: function () {
                    callback('ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้');
                }
            });
        }

        function loadPickupSelections() {
            $('#pickupLoading').removeClass('d-none');
            $('#pickupError').addClass('d-none');
            $('#pickupTableWrap').addClass('d-none');
            $('#pickupEmpty').addClass('d-none');
            pickupLoaded = false;

            fetchPickupData(function (err) {
                $('#pickupLoading').addClass('d-none');
                if (err) {
                    $('#pickupError').removeClass('d-none').text(err);
                } else {
                    filterPickupList();
                }
            });
        }

        function pickupOpenModal(prefillSearch) {
            if (typeof prefillSearch === 'string') {
                $('#pickupSearch').val(prefillSearch);
            }
            var modalEl = document.getElementById('pickupImportModal');
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
            if (pickupLoaded) filterPickupList();
            else loadPickupSelections();
        }

        // เลขที่ใบเสนอราคาที่ผูกกับฟังก์ชันนี้ (ถ้าสร้างมาจากใบเสนอราคา)
        function getCurrentQuoteNo() {
            return ($('#pickupQuoteNo').val() || '').trim();
        }

        // ชื่อลูกค้าที่เลือกไว้ในฟอร์มตอนนี้
        function getSelectedCustomerName() {
            var text = $('#customer_selector option:selected').text() || '';
            text = text.trim();
            if (!text || text.indexOf('---') !== -1) return '';
            return text;
        }

        // กดปุ่ม "ดึงจากระบบ": จับคู่ด้วยเลขที่ใบเสนอราคา (external_quote_no) ก่อนเป็นอันดับแรก
        // เพราะแม่นยำกว่า ถ้าไม่พบค่อย fallback มาใช้ชื่อลูกค้า ถ้าพบพอดี 1 รายการ นำเข้าให้ทันที
        // ถ้าไม่พบ/พบหลายรายการ ให้เปิด modal ตามปกติ
        function handlePickupImportClick() {
            var $btn = $('#pickupImportBtn');
            if ($btn.prop('disabled')) return;

            var quoteNo = getCurrentQuoteNo();
            var custName = getSelectedCustomerName();
            if (!quoteNo && !custName) {
                pickupOpenModal();
                return;
            }

            var originalHtml = $btn.html();
            $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> กำลังตรวจสอบ...');

            fetchPickupData(function (err, data) {
                $btn.prop('disabled', false).html(originalHtml);
                if (err) {
                    Swal.fire('ผิดพลาด!', err, 'error');
                    pickupOpenModal();
                    return;
                }

                var matches = [];
                if (quoteNo) {
                    matches = data.filter(function (p) {
                        return p.status === 'submitted' && (p.external_quote_no || '').trim() === quoteNo && pickupHasData(p);
                    });
                }
                if (matches.length === 0 && custName) {
                    var kw = custName.toLowerCase();
                    matches = data.filter(function (p) {
                        return p.status === 'submitted' && (p.customer_name || '').trim().toLowerCase() === kw && pickupHasData(p);
                    });
                }

                var prefill = quoteNo || custName;
                if (matches.length === 1) {
                    applyPickupImport(matches[0], { autoMatched: true });
                } else if (matches.length > 1) {
                    Swal.fire({ icon: 'info', title: 'พบหลายรายการ', text: 'พบข้อมูลที่ตรงกัน "' + prefill + '" มากกว่า 1 รายการ กรุณาเลือกจากรายการด้านล่าง' });
                    pickupOpenModal(prefill);
                } else {
                    pickupOpenModal(prefill);
                }
            });
        }

        $('#pickupImportBtn').on('click', handlePickupImportClick);

        $('#pickupRefreshBtn').on('click', function () {
            loadPickupSelections();
        });

        $('#pickupSearch').on('input', filterPickupList);
        $('#pickupShowPending').on('change', filterPickupList);

        $(document).on('click', '.pickup-import-btn', function () {
            var token = String($(this).data('token'));
            var entry = pickupMap[token];
            if (!entry) {
                Swal.fire('ผิดพลาด!', 'ไม่พบข้อมูลรายการนี้', 'error');
                return;
            }
            applyPickupImport(entry);
        });
    })();
</script>
<?php include "includes/menu_type_modal.php"; ?>
<?php include "footer.php"; ?>