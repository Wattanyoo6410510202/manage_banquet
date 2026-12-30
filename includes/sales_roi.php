<?php
/**
 * Sales ROI Calculator — ตามไฟล์ Hotel_S_Sales_ROI_Calculator.xlsx (ชีท "ฝ่ายขาย")
 *
 * ข้อมูลหลักอยู่ในฐานข้อมูล (แก้ที่ sales_roi_setting.php):
 *   sroi_packages  = ชีท "แพ็กเกจ"
 *   sroi_settings  = ชีท "ต้นทุนกลาง"
 *   sroi_rooms     = ชีท "ห้องแถม"
 *   sroi_event_inputs = ช่องสีฟ้าที่ฝ่ายขายกรอก ต่อ EO / ใบเสนอราคา
 *
 * ชื่อตัวแปรในฟังก์ชันคำนวณอ้างอิงเซลล์ใน Excel (B5, E8, H20 ...) เพื่อเทียบสูตรได้ตรงๆ
 */

if (defined('SALES_ROI_LOADED')) return;
define('SALES_ROI_LOADED', true);

const SROI_TIME_SLOTS = ['ครึ่งวันเช้า', 'ครึ่งวันบ่าย', 'เต็มวัน', 'เย็น', 'เหมาทั้งวัน'];
// ค่าใช้จ่ายเพิ่มเติมที่เรียกเก็บลูกค้า
const SROI_ADDONS = [
    'karaoke'      => 'คาราโอเกะ',
    'beer_byo'     => 'ลูกค้านำเบียร์เข้าเอง – ค่า service',
    'liquor_byo'   => 'ลูกค้านำแอลกอฮอล์อื่นเข้าเอง – ค่า service',
    'beer_hotel'   => 'โรงแรมจัดหาเบียร์ – ค่าเบียร์',
    'liquor_hotel' => 'โรงแรมจัดหาแอลกอฮอล์ – ค่าแอลกอฮอล์',
    'band_full'    => 'นำเครื่องดนตรีเข้า – วงเต็มวง',
    'band_small'   => 'นำเครื่องดนตรีเข้า – วงไม่เต็มวง',
    'other1'       => 'อื่น ๆ 1',
    'other2'       => 'อื่น ๆ 2',
    'other3'       => 'อื่น ๆ 3',
    // แพ็กเกจย่อย (แสดงแยกใต้แพ็กเกจหลัก เก็บรวมใน addons)
    'sub_room1'    => 'ห้องจัดเลี้ยง/ประชุม 1',
    'sub_room2'    => 'ห้องจัดเลี้ยง/ประชุม 2',
    'sub_guest1'   => 'ห้องพักโรงแรม 1',
    'sub_guest2'   => 'ห้องพักโรงแรม 2',
    'sub_guest3'   => 'ห้องพักโรงแรม 3',
    'sub_guest4'   => 'ห้องพักโรงแรม 4',
    'sub_guest5'   => 'ห้องพักโรงแรม 5',
    'sub_drink'    => 'SOFT DRINK',
    'sub_other'    => 'อื่น ๆ',
];
// แถวที่ผู้ใช้กดเพิ่มเอง ต่อจากแถวตายตัวด้านบน: คีย์ = ชนิด + ลำดับ เช่น sub_guest6, other4
const SROI_EXTRA_TYPES = ['sub_room' => 'ห้องจัดเลี้ยง/ประชุม', 'sub_guest' => 'ห้องพักโรงแรม', 'sub_other' => 'อื่น ๆ', 'other' => 'อื่น ๆ'];
const SROI_EXTRA_MAX = 50;
const SROI_LABOR_ROWS = ['แรงงานครัว', 'แรงงานบริการ', 'แรงงานอื่น ๆ'];
const SROI_COSTS = [
    'food' => 'อาหาร', 'utilities' => 'ค่าพลังงาน (น้ำ ไฟ แอร์)', 'cleaning' => 'ทำความสะอาด', 'consumables' => 'วัสดุสิ้นเปลือง',
    'av' => 'AV/จัดสถานที่', 'decor' => 'ตกแต่งงานแต่ง', 'fixed' => 'ค่าใช้จ่ายคงที่จัดสรร', 'payment_fee' => 'ค่ารับชำระ',
    'risk' => 'สำรองความเสี่ยง', 'comp_room' => 'ห้องแถม (ต้นทุนเพิ่ม)', 'breakfast' => 'อาหารเช้าแถม',
    'labor' => 'แรงงาน (กรอกเอง)', 'addons' => 'ต้นทุนค่าใช้จ่ายเพิ่มเติม',
];
// ROI ตามจริง: ช่องที่บัญชีกรอก
const SROI_ACTUAL_FIELDS = [
    'net_revenue' => 'รายได้สุทธิจริง (ก่อน VAT)', 'food' => 'อาหาร', 'beverage' => 'เครื่องดื่ม/แอลกอฮอล์', 'energy' => 'ค่าพลังงาน',
    'cleaning' => 'ทำความสะอาด', 'labor' => 'แรงงาน', 'payment_fee' => 'ค่ารับชำระ', 'decor_av' => 'ตกแต่ง/AV', 'other' => 'อื่น ๆ',
];
const SROI_CERTIFIED  = 'รับรองแล้ว';
const SROI_STATUSES   = ['ตรวจสอบ', 'รับรองแล้ว'];

/** ตาราง sroi_* ถูกสร้างแล้วหรือยัง (ยังไม่รัน migration = ยังไม่มี) */
function sroiReady(mysqli $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        // ต้องรัน migration v2 แล้ว (มีตาราง sroi_actuals) จึงจะใช้สูตรใหม่ได้
        $res = $conn->query("SHOW TABLES LIKE 'sroi_actuals'");
        $ready = $res && $res->num_rows > 0;
    }
    return $ready;
}

/** โหลดข้อมูลหลักทั้งหมด (ต้นทุนกลาง / แพ็กเกจ / ห้องแถม) */
function sroiMaster(mysqli $conn): array
{
    static $m = null;
    if ($m !== null) return $m;

    $settings = [];
    $res = $conn->query("SELECT * FROM sroi_settings ORDER BY sort_order, skey");
    while ($r = $res->fetch_assoc()) {
        $settings[$r['skey']] = $r;
    }
    $s = [];
    foreach ($settings as $k => $r) {
        $s[$k] = $k === 'cost_status' ? $r['value'] : (float) $r['value'];
    }

    $packages = [];
    $res = $conn->query("SELECT * FROM sroi_packages ORDER BY sort_order, id");
    while ($r = $res->fetch_assoc()) {
        $packages[(int) $r['id']] = $r;
    }

    $rooms = [];
    $res = $conn->query("SELECT * FROM sroi_rooms ORDER BY sort_order, id");
    while ($r = $res->fetch_assoc()) {
        $r['incremental'] = (float) $r['amenities'] + (float) $r['laundry'] + (float) $r['utilities'];
        $rooms[(int) $r['id']] = $r;
    }

    // ห้องจัดเลี้ยง/ประชุมของระบบ ใช้เป็นตัวเลือก "เพิ่มห้อง"
    $halls = [];
    try {
        $res = $conn->query("SELECT room_name FROM meeting_rooms WHERE status = 'active' ORDER BY room_name");
        while ($res && $r = $res->fetch_assoc()) $halls[] = trim($r['room_name']);
    } catch (mysqli_sql_exception $e) {
        $halls = [];
    }
    return $m = ['criteria' => sroiCriteria($conn), 'halls' => $halls, 's' => $s, 'settings' => $settings, 'packages' => $packages, 'rooms' => $rooms];
}

/** ช่วงเวลาจากเวลาเริ่ม/จบของงาน */
function sroiSlotFor(?string $start, ?string $end = null): string
{
    $s = $start ? strtotime($start) : false;
    if ($s === false || date('H:i', $s) === '00:00') return 'เต็มวัน';
    $e = $end ? strtotime($end) : false;
    $sh = (int) date('G', $s);
    $eh = $e ? (int) date('G', $e) : null;
    if ($sh >= 16) return 'เย็น';
    if ($sh >= 12) return 'ครึ่งวันบ่าย';
    if ($eh === null) return 'เต็มวัน';
    if ($eh <= 13) return 'ครึ่งวันเช้า';
    return ($e - $s) >= 10 * 3600 ? 'เหมาทั้งวัน' : 'เต็มวัน';
}

/** ค่าเริ่มต้นของช่องสีฟ้า */
function sroiBlankInputs(): array
{
    return [
        'price_basis'       => 'package',
        'package_id'        => null,
        'guests'            => 0,
        'guest_tables'      => null,   // กรอกเป็นโต๊ะ; null = กรอกเป็นคน
        'time_slot'         => 'เย็น',
        'price_unit'        => null,   // null = ใช้ค่าจากแพ็กเกจ
        'food_cost_unit'    => null,
        'room_fee'          => null,
        'discount_pct'      => 0.0,
        'cash_discount_vat' => 0.0,
        'room_id'           => null,
        'room_nights'       => 0,
        'breakfasts'        => 0,
        'extra_cost'        => 0.0,
        'extra_income_vat'  => 0.0,
        'addons'            => [],
        'labor'             => [],
        'overrides'         => [],
        'venue_confirmed'   => 0,
        'rate_confirmed'    => 0,
        'prior_min_price'   => 0.0,
        'updated_by'        => null,
        'updated_at'        => null,
        'saved'             => false,
    ];
}

/** ช่องว่าง = null (ใช้ค่าอัตโนมัติ) */
function sroiOptional($v): ?float
{
    return ($v === null || !is_scalar($v) || trim((string) $v) === '') ? null : (float) $v;
}

/** 1 โต๊ะ = กี่คน (0 = ยังไม่ได้อัพเดทฐานข้อมูล ใช้หน่วยโต๊ะไม่ได้) */
function sroiPaxPerTable(array $m): int
{
    return isset($m['s']['pax_per_table']) ? max(1, (int) $m['s']['pax_per_table']) : 0;
}

/** กรอกเป็นโต๊ะ → จำนวนแขก = โต๊ะ × คนต่อโต๊ะตามค่าปัจจุบันในตั้งค่า */
function sroiApplyTables(array $m, array $in): array
{
    $per_table = sroiPaxPerTable($m);
    if (!$per_table) $in['guest_tables'] = null;
    if ($in['guest_tables'] !== null) $in['guests'] = $in['guest_tables'] * $per_table;
    return $in;
}

/** "200 คน" หรือ "200 คน (20 โต๊ะ)" */
function sroiGuestText(array $in): string
{
    return number_format($in['guests']) . ' คน' . ($in['guest_tables'] !== null ? ' (' . number_format($in['guest_tables']) . ' โต๊ะ)' : '');
}

/** คีย์ของแถวแพ็กเกจย่อย/ค่าใช้จ่ายเพิ่มเติมทั้งหมด: แถวตายตัว แล้วตามด้วยแถวที่เพิ่มเอง */
function sroiAddonKeys(array $addons): array
{
    $extra = preg_grep('/^(' . implode('|', array_keys(SROI_EXTRA_TYPES)) . ')[1-9]\d{0,2}$/D', array_map('strval', array_keys($addons)));
    return [...array_keys(SROI_ADDONS), ...array_slice(array_values(array_diff($extra, array_keys(SROI_ADDONS))), 0, SROI_EXTRA_MAX)];
}

/** ชื่อแถว (แถวที่เพิ่มเองใช้ชื่อชนิด) */
function sroiAddonLabel(string $key): string
{
    return SROI_ADDONS[$key] ?? SROI_EXTRA_TYPES[rtrim($key, '0123456789')];
}

/** แปลงค่าจากฟอร์ม/DB ให้เป็นชนิดที่ถูกต้อง */
function sroiNormalizeInputs(array $in): array
{
    $b = sroiBlankInputs();
    $out = array_merge($b, array_intersect_key($in, $b));
    // ฟอร์มกรอกส่วนลดเป็น % ; ฐานข้อมูลเก็บเป็นสัดส่วน
    if (isset($in['discount_percent'])) $out['discount_pct'] = (float) $in['discount_percent'] / 100;
    // ฟอร์มเลือกหน่วยเป็นโต๊ะ: ตัวเลขในช่องจำนวนแขกคือจำนวนโต๊ะ
    if (isset($in['guest_unit'])) $out['guest_tables'] = $in['guest_unit'] === 'table' ? (float) $out['guests'] : null;
    $out['guest_tables'] = sroiOptional($out['guest_tables']);
    $out['price_basis'] = ($out['price_basis'] ?? '') === 'actual' ? 'actual' : 'package';
    $out['package_id']  = (int) ($out['package_id'] ?? 0) ?: null;
    $out['room_id']     = (int) ($out['room_id'] ?? 0) ?: null;
    $out['time_slot']   = in_array($out['time_slot'], SROI_TIME_SLOTS, true) ? $out['time_slot'] : 'เย็น';
    foreach (['discount_pct', 'cash_discount_vat', 'extra_cost', 'extra_income_vat', 'prior_min_price'] as $k) {
        $out[$k] = (float) $out[$k];
    }
    foreach (['price_unit', 'food_cost_unit', 'room_fee'] as $k) {
        $out[$k] = sroiOptional($out[$k]);
    }
    // จำนวนคน/ห้อง/มื้อ เก็บเป็นทศนิยมไว้ก่อน เพื่อให้สถานะจับ "ข้อมูลผิด" ได้เหมือน Excel
    foreach (['guests', 'room_nights', 'breakfasts'] as $k) {
        $out[$k] = (float) $out[$k];
    }
    foreach (['addons', 'labor', 'overrides'] as $k) {
        if (is_string($out[$k])) $out[$k] = json_decode($out[$k], true);
        if (!is_array($out[$k])) $out[$k] = [];
    }

    $addons = [];
    foreach (sroiAddonKeys($out['addons']) as $key) {
        $a = is_array($out['addons'][$key] ?? null) ? $out['addons'][$key] : [];
        $row = ['qty' => sroiOptional($a['qty'] ?? null), 'price' => sroiOptional($a['price'] ?? null), 'cost' => sroiOptional($a['cost'] ?? null),
            'name' => (str_starts_with($key, 'other') || str_starts_with($key, 'sub_')) ? mb_substr(trim((string) ($a['name'] ?? '')), 0, 80) : ''];
        // เลือกห้องแล้วไม่ใส่จำนวน = 1 ห้อง
        if (preg_match('/^sub_(room|guest)/', $key) && $row['name'] !== '' && $row['qty'] === null) $row['qty'] = 1.0;
        // SOFT DRINK ชื่อตายตัว ใส่ชื่อให้เมื่อมีการกรอกตัวเลข
        if ($key === 'sub_drink') $row['name'] = ($row['qty'] ?? $row['price'] ?? $row['cost']) !== null ? SROI_ADDONS[$key] : '';
        if ($row['qty'] !== null || $row['price'] !== null || $row['cost'] !== null || $row['name'] !== '') $addons[$key] = $row;
    }
    $out['addons'] = $addons;

    $labor = [];
    foreach (array_keys(SROI_LABOR_ROWS) as $i) {
        $l = is_array($out['labor'][$i] ?? null) ? $out['labor'][$i] : [];
        $labor[$i] = ['qty' => sroiOptional($l['qty'] ?? null), 'rate' => sroiOptional($l['rate'] ?? null)];
    }
    $out['labor'] = $labor;

    $ov = [];
    foreach (SROI_COSTS as $key => $label) {
        $v = sroiOptional($out['overrides'][$key] ?? null);
        if ($v !== null) $ov[$key] = $v;
    }
    $out['overrides'] = $ov;

    $out['venue_confirmed'] = !empty($out['venue_confirmed']) ? 1 : 0;
    $out['rate_confirmed']  = !empty($out['rate_confirmed']) ? 1 : 0;
    return $out;
}

/**
 * ค่าที่กรอกของงานนี้ — ถ้ายังไม่เคยบันทึก ให้เติมค่าจากข้อมูลงาน
 * EO ที่แปลงจากใบเสนอราคาและยังไม่เคยบันทึก จะยืมค่าของใบเสนอราคามาใช้ก่อน
 *
 * @param array $data แถวงาน (finance.php เตรียมไว้แล้ว: pax, start_time, quotation_id ...)
 * @param array $rev  roiRevenueBase(): ['gross','discount','net'] ไม่รวม VAT
 */
function sroiLoadInputs(mysqli $conn, int $function_id, int $quotation_id, array $data, array $rev): array
{
    $row = null;
    if ($function_id > 0) {
        $row = db_query($conn, "SELECT * FROM sroi_event_inputs WHERE function_id = ?", "i", $function_id)->fetch_assoc();
        if (!$row && !empty($data['quotation_id'])) {
            $row = db_query($conn, "SELECT * FROM sroi_event_inputs WHERE quotation_id = ?", "i", (int) $data['quotation_id'])->fetch_assoc();
            if ($row) $row['borrowed'] = true;
        }
    } elseif ($quotation_id > 0) {
        $row = db_query($conn, "SELECT * FROM sroi_event_inputs WHERE quotation_id = ?", "i", $quotation_id)->fetch_assoc();
    }

    $slot = sroiSlotFor($data['start_time'] ?? null, $data['end_time'] ?? null);
    if ($row) {
        if (empty($row['time_slot'])) $row['time_slot'] = $slot;   // ข้อมูลเก่าที่บันทึกก่อนมีช่วงเวลา
        $in = sroiNormalizeInputs($row);
        $in['updated_by'] = $row['updated_by'];
        $in['updated_at'] = $row['updated_at'];
        $in['saved'] = empty($row['borrowed']);
        $in['borrowed'] = !empty($row['borrowed']);
        return $in;
    }

    $vat = (float) (sroiMaster($conn)['s']['vat'] ?? 0.07);
    $in = sroiNormalizeInputs(['time_slot' => $slot]);

    $guests = (int) ($data['pax'] ?? 0);
    if ($guests <= 0 && $quotation_id > 0) {
        // ใบเสนอราคาไม่มีช่องจำนวนแขก ใช้จำนวนสูงสุดของรายการอาหารแทน
        $r = db_query($conn, "SELECT MAX(quantity) AS q FROM quotation_items WHERE quote_id = ? AND item_type = 'Food'", "i", $quotation_id);
        $guests = (int) (($r ? $r->fetch_assoc()['q'] : 0) ?? 0);
    }
    $in['guests'] = (float) $guests;

    // มีราคาขายในระบบแล้ว = ใช้ราคาจริงเป็นฐาน และส่วนลดตามใบเสนอราคา (แปลงเป็นรวม VAT)
    if (($rev['gross'] ?? 0) > 0) {
        $in['price_basis'] = 'actual';
        $in['cash_discount_vat'] = round(($rev['discount'] ?? 0) * (1 + $vat), 2);
    }
    return $in;
}

/** บันทึกค่าที่กรอก (upsert ตาม function_id หรือ quotation_id) */
function sroiSaveInputs(mysqli $conn, int $function_id, int $quotation_id, array $in, string $user): bool
{
    $m = sroiMaster($conn);
    $in = sroiApplyTables($m, sroiNormalizeInputs($in));
    $fid = $function_id > 0 ? $function_id : null;
    $qid = $function_id > 0 ? null : ($quotation_id > 0 ? $quotation_id : null);
    if (!$fid && !$qid) return false;

    $cols = [
        'function_id' => $fid, 'quotation_id' => $qid, 'price_basis' => $in['price_basis'], 'package_id' => $in['package_id'],
        'guests' => (int) round($in['guests']), 'time_slot' => $in['time_slot'], 'price_unit' => $in['price_unit'],
        'food_cost_unit' => $in['food_cost_unit'], 'room_fee' => $in['room_fee'], 'discount_pct' => $in['discount_pct'],
        'cash_discount_vat' => $in['cash_discount_vat'], 'room_id' => $in['room_id'],
        'room_nights' => (int) round($in['room_nights']), 'breakfasts' => (int) round($in['breakfasts']),
        'extra_cost' => $in['extra_cost'], 'extra_income_vat' => $in['extra_income_vat'],
        'addons' => json_encode($in['addons'], JSON_UNESCAPED_UNICODE), 'labor' => json_encode($in['labor']),
        'overrides' => json_encode($in['overrides']), 'venue_confirmed' => $in['venue_confirmed'],
        'rate_confirmed' => $in['rate_confirmed'], 'prior_min_price' => $in['prior_min_price'], 'updated_by' => $user,
    ];
    if (sroiPaxPerTable($m)) $cols['guest_tables'] = $in['guest_tables'];   // คอลัมน์มาพร้อมค่าตั้งใน migration เดียวกัน
    $names = array_keys($cols);
    $update = implode(', ', array_map(fn($c) => "$c = VALUES($c)", array_diff($names, ['function_id', 'quotation_id'])));
    $sql = "INSERT INTO sroi_event_inputs (" . implode(', ', $names) . ") VALUES (" . implode(', ', array_fill(0, count($names), '?')) . ")
            ON DUPLICATE KEY UPDATE $update";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return false;
    $values = array_values($cols);
    $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    return $stmt->execute();
}

/** ค่าพลัง 0–100 จาก Margin (ถึงเกณฑ์ A+ = เต็ม) */
function sroiScore(array $s, float $margin): int
{
    $full = (float) $s['grade_aplus'];
    return $full > 0 ? (int) max(0, min(100, round($margin / $full * 100))) : 0;
}

/** ระดับงาน F / D / C / B / A / A+ */
function sroiGrade(array $s, float $margin): string
{
    $grade = 'F';
    foreach (['D' => 'board_min_margin', 'C' => 'grade_c', 'B' => 'grade_b', 'A' => 'grade_a', 'A+' => 'grade_aplus'] as $g => $k) {
        if ($margin >= $s[$k] - 1e-9) $grade = $g;
    }
    return $grade;
}

/** ROI ตามจริงของงาน (บัญชีกรอก) */
function sroiActual(mysqli $conn, int $function_id, array $s): array
{
    $row = $function_id > 0 ? db_query($conn, "SELECT * FROM sroi_actuals WHERE function_id = ?", "i", $function_id)->fetch_assoc() : null;
    return sroiActualResult($row ?: [], $s);
}

function sroiActualResult(array $row, array $s): array
{
    $values = [];
    foreach (SROI_ACTUAL_FIELDS as $k => $label) $values[$k] = sroiOptional($row[$k] ?? null);
    $costs = array_filter(array_diff_key($values, ['net_revenue' => 1]), fn($v) => $v !== null);
    $out = ['values' => $values, 'done' => false, 'cost' => null, 'profit' => null, 'margin' => null, 'roi' => null, 'score' => null,
        'updated_by' => $row['updated_by'] ?? null, 'updated_at' => $row['updated_at'] ?? null];
    $net = (float) $values['net_revenue'];
    if ($net > 0 && $costs) {
        $cost = array_sum($costs);
        $out = array_merge($out, ['done' => true, 'cost' => $cost, 'profit' => $net - $cost, 'margin' => ($net - $cost) / $net,
            'roi' => $cost > 0 ? ($net - $cost) / $cost : null, 'score' => sroiScore($s, ($net - $cost) / $net)]);
    }
    return $out;
}

/** บันทึกตัวเลขจริงของบัญชี */
function sroiSaveActual(mysqli $conn, int $function_id, array $in, string $user): bool
{
    if ($function_id <= 0) return false;
    $cols = ['function_id' => $function_id];
    foreach (SROI_ACTUAL_FIELDS as $k => $label) {
        $v = sroiOptional($in[$k] ?? null);
        $cols[$k] = $v === null ? null : max(0, $v);
    }
    $cols['updated_by'] = $user;
    $names = array_keys($cols);
    $update = implode(', ', array_map(fn($c) => "$c = VALUES($c)", array_slice($names, 1)));
    $stmt = $conn->prepare("INSERT INTO sroi_actuals (" . implode(', ', $names) . ") VALUES (" . implode(', ', array_fill(0, count($names), '?')) . ")
                            ON DUPLICATE KEY UPDATE $update");
    if (!$stmt) return false;
    $values = array_values($cols);
    $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    return $stmt->execute();
}

/** ยอดจากบัญชีงาน: รายรับเพิ่ม (ไม่นับมัดจำ) และรายจ่าย */
function sroiLedgerTotals(mysqli $conn, int $function_id, int $quotation_id): array
{
    if ($function_id > 0) {
        $res = db_query($conn, "SELECT type, SUM(amount) AS s FROM function_finance WHERE function_id = ? GROUP BY type", "i", $function_id);
    } elseif ($quotation_id > 0) {
        $res = db_query($conn, "SELECT type, SUM(amount) AS s FROM function_finance WHERE quotation_id = ? GROUP BY type", "i", $quotation_id);
    } else {
        return ['income' => 0.0, 'deposit' => 0.0, 'cost' => 0.0];
    }
    $t = ['income' => 0.0, 'deposit' => 0.0, 'cost' => 0.0];
    while ($res && ($r = $res->fetch_assoc())) {
        if (isset($t[$r['type']])) $t[$r['type']] = (float) $r['s'];
    }
    return $t;
}

/**
 * คำนวณตามชีท "ฝ่ายขาย"
 *
 * @param array $in  ช่องสีฟ้า (sroiNormalizeInputs)
 * @param array $ctx ['actual_gross_vat' => ราคาขายจริงก่อนลด รวม VAT (ใช้เมื่อ price_basis = actual),
 *                    'ledger_income' => รายรับเพิ่มในบัญชี (รวม VAT), 'ledger_cost' => รายจ่ายในบัญชี]
 */
function sroiCalculate(array $m, array $in, array $ctx = []): array
{
    $s   = $m['s'];
    $vat = $s['vat'];
    $in  = sroiApplyTables($m, $in);
    $pkg = $in['package_id'] ? ($m['packages'][$in['package_id']] ?? null) : null;
    $room = $in['room_id'] ? ($m['rooms'][$in['room_id']] ?? null) : null;

    $out = ['ok' => false, 'inputs' => $in, 'package' => $pkg, 'room' => $room, 'errors' => []];
    if (!$pkg) {
        $out['status'] = 'เลือกแพ็กเกจก่อน';
        $out['status_class'] = 'secondary';
        return $out;
    }

    $B5  = $in['guests'];
    $slot_no = array_search($in['time_slot'], SROI_TIME_SLOTS, true) + 1;
    $B9  = $in['room_nights'];
    $B10 = $in['breakfasts'];
    $B15 = $in['prior_min_price'];
    $ledger_cost   = (float) ($ctx['ledger_cost'] ?? 0);
    $ledger_income = (float) ($ctx['ledger_income'] ?? 0);

    $per_unit   = max(1, (int) $pkg['pax_per_unit']);
    $food_price = $in['price_unit'] ?? (float) $pkg['food_price_vat'];
    $food_cost  = $in['food_cost_unit'] ?? (float) $pkg['food_cost_unit'];
    $room_fee   = $in['room_fee'] ?? (float) $pkg['room_fee_vat'];
    $room_inc   = $room ? (float) $room['incremental'] : 0.0;
    $slot_min   = (float) $s["slot_min_$slot_no"];
    $slot_cap   = (float) $s["slot_cap_$slot_no"];

    // ค่าใช้จ่ายเพิ่มเติม
    $addon_rev = 0.0;
    $addon_cost = 0.0;
    $missing_price = false;
    $negative = false;
    foreach ($in['addons'] as $key => $a) {
        $a = sroiAddonDefaults($m, $key, $a);
        $addon_rev  += (float) $a['qty'] * (float) $a['price'];
        $addon_cost += (float) $a['qty'] * (float) $a['cost'];
        if ($a['qty'] > 0 && $a['price'] === null) $missing_price = true;
        if (min((float) $a['qty'], (float) $a['price'], (float) $a['cost']) < 0) $negative = true;
    }
    $labor_cost = 0.0;
    foreach ($in['labor'] as $l) {
        $labor_cost += (float) $l['qty'] * (float) $l['rate'];
        if (min((float) $l['qty'], (float) $l['rate']) < 0) $negative = true;
    }

    // 02 สรุปผล (ส่วนต้น)
    // จำนวนหน่วยอาหาร: แพ็กเกจที่ขายเป็นโต๊ะและกรอกมาเป็นโต๊ะ ใช้จำนวนโต๊ะตรงๆ
    $by_table = $per_unit > 1 && $in['guest_tables'] !== null;
    $E4 = $B5 > 0 ? (int) ceil($by_table ? $in['guest_tables'] : $B5 / $per_unit) : 0;
    $package_price_vat = $E4 * $food_price + $room_fee;
    $base_vat = $in['price_basis'] === 'actual' ? (float) ($ctx['actual_gross_vat'] ?? 0) : $package_price_vat;
    $extra_income_all = $addon_rev + $in['extra_income_vat'] + $ledger_income;
    $E5 = $base_vat + $extra_income_all;                                      // ราคาขายรวม VAT ก่อนลด
    $discount_vat = $base_vat * $in['discount_pct'] + $in['cash_discount_vat'];
    $E6 = $E5 / (1 + $vat);
    $E7 = $discount_vat / (1 + $vat);
    $E8 = $E6 - $E7;

    // 03 รายละเอียดต้นทุน: ค่าอัตโนมัติ แล้วแทนด้วยค่า "แก้เอง"
    $auto = [
        'food'        => $E4 * $food_cost,
        'utilities'   => (float) $s["slot_energy_$slot_no"],
        'cleaning'    => $s['cleaning'],
        'consumables' => $B5 * $s['consumables'],
        'av'          => $s['av_setup'],
        'decor'       => $pkg['event_type'] === 'งานแต่ง' ? $s['wedding_decor'] : 0,
        'fixed'       => $s['fixed_alloc'],
        'payment_fee' => max(0, $E8) * $s['payment_fee_pct'],
        'risk'        => max(0, $E8) * $s['risk_pct'],
        'comp_room'   => $B9 * $room_inc,
        'breakfast'   => $B10 * $s['breakfast_cost'],
        'labor'       => $labor_cost,
        'addons'      => $addon_cost,
    ];
    $H = [];
    foreach ($auto as $k => $v) $H[$k] = $in['overrides'][$k] ?? $v;
    $H['extra'] = $in['extra_cost'] + $ledger_cost;
    $H20 = array_sum($H);                                                       // รวมต้นทุน
    $gifts = $H['comp_room'] + $H['breakfast'];

    // ส่วนที่คิดเป็น % ของรายได้ (ถ้าแก้เองแล้วถือเป็นยอดคงที่)
    $pct_sum = 0.0;
    $fixed_costs = $H20;
    foreach (['payment_fee' => 'payment_fee_pct', 'risk' => 'risk_pct'] as $k => $rate) {
        if (!isset($in['overrides'][$k])) { $pct_sum += $s[$rate]; $fixed_costs -= $H[$k]; }
    }
    $H21 = $fixed_costs - $gifts;                                              // ต้นทุนฐาน ไม่รวม % รายได้/ของแถม

    $E9  = $H20;
    $E10 = $E8 - $E9;
    $E11 = $E8 > 0 ? $E10 / $E8 : 0;
    $E12 = $E9 > 0 ? $E10 / $E9 : 0;
    $E13 = (float) $pkg['target_margin'];
    $E14 = (float) $pkg['min_margin'];

    $denom = 1 - $E14 - $pct_sum;
    $E15 = max($slot_min, $B15, $denom > 0 ? $fixed_costs / $denom : 0);     // ยอดขั้นต่ำก่อน VAT

    $E19 = $E6 * (1 - $pct_sum) - $H21;                                        // กำไรก่อนส่วนลด/ของแถม
    $E20 = $E6 > 0 ? $E19 / $E6 : 0;
    $tier = 0.0;
    for ($i = 1; $i <= 5; $i++) {
        if ($E20 >= $s["tier_margin_$i"] - 1e-9) $tier = (float) $s["tier_cap_$i"];
    }
    $E18 = $E6 * min($slot_cap, $tier);                                        // งบส่วนลด+ของแถม
    $E16 = max(0, min($E18 - $E7 - $gifts, $E8 - $E15) * (1 + $vat));          // ส่วนลดสูงสุดเพิ่มได้ (รวม VAT)

    // สถานะอนุมัติ (E17) — เรียงเงื่อนไขเหมือน Excel
    $errors = [];
    if ($B5 < (int) $pkg['min_pax'])  $errors[] = 'จำนวนแขกต่ำกว่าขั้นต่ำของแพ็กเกจ (' . (int) $pkg['min_pax'] . ' คน)';
    if ($B5 > (int) $pkg['max_pax'])  $errors[] = 'จำนวนแขกเกินสูงสุดของแพ็กเกจ (' . (int) $pkg['max_pax'] . ' คน)';
    if ($B5 != floor($B5) || (float) $in['guest_tables'] != floor((float) $in['guest_tables'])) $errors[] = 'จำนวนแขก/โต๊ะต้องเป็นจำนวนเต็ม';
    if ($negative || min($in['cash_discount_vat'], $in['discount_pct'], $B9, $B10, $in['extra_cost'], $in['extra_income_vat'], $B15,
        $food_price, $food_cost, $room_fee, ...array_values($in['overrides'] ?: [0])) < 0) $errors[] = 'มีช่องที่ติดลบ';
    if ($B9 != floor($B9) || $B10 != floor($B10)) $errors[] = 'จำนวนห้อง-คืน/อาหารเช้าต้องเป็นจำนวนเต็ม';
    if ($in['discount_pct'] > 1)       $errors[] = 'ส่วนลดต้องไม่เกิน 100%';
    if ($E8 <= 0)                      $errors[] = 'รายได้สุทธิต้องมากกว่า 0';

    $min_sale = max($slot_min, $B15);
    $reasons = [];
    if ($errors) {
        $status = ['ห้ามขาย / ข้อมูลผิด', 'danger'];
        $reasons = $errors;
    } elseif ($E11 < $s['board_min_margin']) {
        $status = ['ห้ามขาย', 'danger'];
        $reasons[] = 'Margin ต่ำกว่าขั้นต่ำกรรมการ ' . sroiPct($s['board_min_margin'], 0);
    } elseif ($pkg['status'] !== SROI_CERTIFIED || $s['cost_status'] !== SROI_CERTIFIED || !$in['venue_confirmed'] || !$in['rate_confirmed'] || $missing_price) {
        $status = ['รอตรวจสอบ / ห้ามยืนยัน', 'warning'];
        if ($pkg['status'] !== SROI_CERTIFIED)    $reasons[] = 'บัญชียังไม่รับรองแพ็กเกจนี้';
        if ($s['cost_status'] !== SROI_CERTIFIED) $reasons[] = 'บัญชียังไม่รับรองต้นทุนกลาง';
        if (!$in['venue_confirmed'])              $reasons[] = 'ยังไม่ยืนยันห้องว่าง/ไม่มีงานชน';
        if (!$in['rate_confirmed'])               $reasons[] = 'ยังไม่ยืนยันเรตเดิมและรูปแบบห้อง';
        if ($missing_price)                       $reasons[] = 'มีค่าใช้จ่ายเพิ่มเติมที่ยังไม่ใส่ราคา';
    } elseif ($E8 < $min_sale || $E11 < $E14) {
        $status = ['ขอกรรมการ', 'orange'];
        if ($E8 < $min_sale) $reasons[] = 'รายได้สุทธิต่ำกว่ายอดขั้นต่ำ ' . number_format($min_sale, 0);
        if ($E11 < $E14)     $reasons[] = 'Margin ต่ำกว่าขั้นต่ำของแพ็กเกจ ' . sroiPct($E14, 0);
    } elseif ($E7 + $gifts > $E18 + 0.005) {
        $status = ['ขอ GM', 'info'];
        $reasons[] = 'ส่วนลด+ของแถมเกินงบ ' . number_format($E18, 2);
    } else {
        $status = ['ฝ่ายขายขายได้', 'success'];
    }

    // ค่าพลัง: ควรขายไหม
    if ($errors)                                 $verdict = ['ตรวจข้อมูลก่อน', 'secondary'];
    elseif ($E11 < $s['board_min_margin'])       $verdict = ['ไม่ควรขาย', 'danger'];
    elseif ($E8 < $min_sale || $E11 < $E14)      $verdict = ['ยังไม่ควรขาย – ปรับราคา/ต้นทุน หรือขออนุมัติ', 'warning'];
    elseif ($E11 < $E13)                         $verdict = ['ควรขาย', 'success'];
    else                                         $verdict = ['ควรขายมาก', 'success'];

    $out = array_merge($out, [
        'ok' => true, 'missing_price' => $missing_price,
        'E4' => $E4, 'E5' => $E5, 'E6' => $E6, 'E7' => $E7, 'E8' => $E8, 'E9' => $E9, 'E10' => $E10,
        'E11' => $E11, 'E12' => $E12, 'E13' => $E13, 'E14' => $E14, 'E15' => $E15, 'E16' => $E16,
        'E18' => $E18, 'E19' => $E19, 'E20' => $E20,
        'H' => $H, 'auto' => $auto, 'H20' => $H20, 'H21' => $H21, 'gifts' => $gifts,
        'package_price_vat' => $package_price_vat, 'addon_rev' => $addon_rev,
        // ตัวเลขที่ใช้ในสูตร (แสดงตอนชี้เมาส์)
        'calc' => ['by_table' => $by_table, 'per_table' => sroiPaxPerTable($m), 'vat' => $vat, 'per_unit' => $per_unit, 'food_price' => $food_price, 'room_fee' => $room_fee, 'base_vat' => $base_vat,
            'extra_income' => $in['extra_income_vat'], 'discount_vat' => $discount_vat, 'fixed_costs' => $fixed_costs, 'pct_sum' => $pct_sum,
            'slot_min' => $slot_min, 'prior_min' => $B15, 'food_cost' => $food_cost, 'room_inc' => $room_inc,
            'rates' => array_intersect_key($s, array_flip(['consumables', 'payment_fee_pct', 'risk_pct', 'breakfast_cost']))],
        'ledger_cost' => $ledger_cost, 'ledger_income' => $ledger_income,
        'day_min' => $slot_min, 'day_cap' => $slot_cap, 'tier_cap' => $tier,
        'score' => $errors ? 0 : sroiScore($s, $E11), 'grade' => $errors ? '-' : sroiGrade($s, $E11),
        'verdict' => $verdict[0], 'verdict_class' => $verdict[1], 'gap' => max(0, $E15 - $E8),
        'status' => $status[0], 'status_class' => $status[1], 'reasons' => $reasons, 'errors' => $errors,
    ]);
    $out['guide'] = sroiGuide($m, $out);
    return $out;
}

/**
 * คำแนะนำตามระดับงาน: ใครอนุมัติ และต้องทำอะไรให้ผ่าน (ฝ่ายขายปิดเองได้)
 * ผู้อนุมัติของแต่ละระดับมาจากตารางเกณฑ์การวัดที่แก้ได้บนเว็บ
 *
 * @return array ['approver' => ผู้อนุมัติตามระดับ, 'extra' => เงื่อนไขอื่นที่ต้องขออนุมัติเพิ่ม, 'passed' => bool, 'steps' => string[]]
 */
function sroiGuide(array $m, array $r): array
{
    if ($r['errors']) {
        return ['approver' => '-', 'extra' => '', 'passed' => false, 'steps' => array_map(fn($e) => "แก้ข้อมูล: $e", $r['errors'])];
    }
    $s = $m['s'];
    $c = $r['calc'];
    $grades = array_keys(SROI_GRADE_KEYS);                       // A+ → D (F = ต่ำกว่า D)
    $names  = $m['criteria']['approvers'] ?? [];
    $who    = fn(int $i) => trim($names[$i] ?? '') !== '' ? trim($names[$i]) : '-';
    $now    = array_search($r['grade'], $grades, true);
    if ($now === false) $now = count($grades);
    $baht   = fn($n) => number_format(ceil($n - 1e-6));
    $pct    = fn($n) => rtrim(rtrim(number_format($n * 100, 2), '0'), '.') . '%';
    $over   = $r['E7'] + $r['gifts'] - $r['E18'];                // ส่วนลด+ของแถมที่เกินงบ (ก่อน VAT)
    $min_sale = max($c['slot_min'], $c['prior_min']);

    // เงื่อนไขนอกเหนือจากระดับ ที่ทำให้ฝ่ายขายปิดเองไม่ได้
    $extra = [];
    if ($now < count($grades)) {
        if ($r['E8'] < $min_sale)    $extra[] = 'ขอกรรมการ: ยอดต่ำกว่าขั้นต่ำ';
        if ($r['E11'] < $r['E14'])   $extra[] = 'ขอกรรมการ: Margin ต่ำกว่าขั้นต่ำของแพ็กเกจ ' . $pct($r['E14']);
        if (!$extra && $over > 0.005) $extra[] = 'ขอ GM: ส่วนลด+ของแถมเกินงบ';
    }

    // ต้องได้ Margin/ยอดเท่านี้ ขาดอีกเท่าไร (null = ถึงแล้ว)
    $need = function (float $margin, float $sale) use ($r, $c, $baht): ?string {
        $short_margin = $r['E11'] < $margin - 1e-9;
        if (!$short_margin && $r['E8'] >= $sale - 0.005) return null;
        $denom = 1 - $margin - $c['pct_sum'];
        $ways = [];
        if ($denom > 0) $ways[] = 'เพิ่มยอดหลังหักส่วนลดอีก ' . $baht((max($c['fixed_costs'] / $denom, $sale) - $r['E8']) * (1 + $c['vat'])) . ' บาท รวม VAT (ขึ้นราคา/ขายเพิ่ม/ลดส่วนลด)';
        if ($r['E8'] >= $sale - 0.005) $ways[] = 'ลดต้นทุนลง ' . $baht($margin * $r['E8'] - $r['E10']) . ' บาท';
        return implode(' หรือ ', $ways) ?: 'ลดต้นทุน และเพิ่มยอดให้ถึงขั้นต่ำ';
    };

    $steps = [];
    // ระดับต่ำสุดที่ผู้อนุมัติยังเป็นคนเดียวกับ A+ (ฝ่ายขาย) = ระดับที่ถือว่าผ่าน
    $pass = 0;
    while ($pass + 1 < count($grades) && $who($pass + 1) === $who(0)) $pass++;
    // ระดับถัดขึ้นไปที่ผู้อนุมัติเปลี่ยน ก่อนถึงระดับที่ผ่าน
    for ($i = $now - 1; $i > $pass; $i--) {
        if ($who($i) === $who($i + 1)) continue;
        $how = $need((float) $s[SROI_GRADE_KEYS[$grades[$i]]], 0);
        if ($how) $steps[] = "ให้ถึงระดับ {$grades[$i]} ({$who($i)} อนุมัติ): $how";
    }
    $margin = max((float) $s[SROI_GRADE_KEYS[$grades[$pass]]], $r['E14']);
    $how = $need($margin, $min_sale);
    if ($how) $steps[] = "ให้{$who(0)}ปิดเองได้ (Margin " . $pct($margin) . ' และยอดถึงขั้นต่ำ ' . number_format($min_sale) . "): $how";
    if ($over > 0.005) {
        $steps[] = 'ลดส่วนลด+ของแถมลง ' . $baht($over) . ' บาท (ก่อน VAT) ให้อยู่ในงบ ' . number_format($r['E18'], 2);
    }

    if ($r['missing_price'])                             $steps[] = 'ใส่ราคาขายของแพ็กเกจย่อย/ค่าใช้จ่ายเพิ่มเติมให้ครบ';
    if (!$r['inputs']['venue_confirmed'])                $steps[] = 'ตรวจแล้วเลือก "ยืนยันห้องว่าง/ไม่มีงานชน"';
    if (!$r['inputs']['rate_confirmed'])                 $steps[] = 'ตรวจแล้วเลือก "ยืนยันเรตเดิมและรูปแบบห้อง"';
    if ($r['package']['status'] !== SROI_CERTIFIED)      $steps[] = 'ให้ฝ่ายบัญชีรับรองแพ็กเกจนี้ (ข้อมูลหลัก Sales ROI → แพ็กเกจ)';
    if ($s['cost_status'] !== SROI_CERTIFIED)            $steps[] = 'ให้ฝ่ายบัญชีรับรองต้นทุนกลาง (ข้อมูลหลัก Sales ROI → ต้นทุนกลาง)';

    return ['approver' => $who($now), 'extra' => implode(' · ', $extra), 'passed' => !$steps, 'steps' => $steps];
}

/**
 * คำนวณ Sales ROI ของงานหนึ่งงาน (ใช้ร่วมกันใน finance.php / พิมพ์รายงาน / Export Excel / รายงานพนักงานขาย)
 * ต้องเรียก roi_policy.php ก่อน (ใช้ roiRevenueBase)
 *
 * @param array $data       แถวงาน: EO (functions) หรือใบเสนอราคาที่แปลงชื่อฟิลด์แล้ว (id, total_amount, pax, start_time, quotation_id ...)
 * @param float $ledger_income รายรับเพิ่มในบัญชีงาน (ไม่รวมมัดจำ)
 * @param float $ledger_cost   รายจ่ายในบัญชีงาน
 * @return array|null null = ยังไม่ได้รัน migration
 */
function sroiEvaluateEvent(mysqli $conn, array $data, bool $is_quote, float $ledger_income, float $ledger_cost): ?array
{
    if (!sroiReady($conn)) return null;
    $m   = sroiMaster($conn);
    $vat = (float) $m['s']['vat'];
    $rev = roiRevenueBase($conn, $data, $is_quote);
    $id  = (int) ($data['id'] ?? 0);
    $in  = sroiLoadInputs($conn, $is_quote ? 0 : $id, $is_quote ? $id : 0, $data, $rev);
    $ctx = [
        'actual_gross_vat' => $rev['gross'] * (1 + $vat),
        'ledger_income'    => $ledger_income,
        'ledger_cost'      => $ledger_cost,
    ];
    $r = sroiCalculate($m, $in, $ctx);
    $r['ctx'] = $ctx;
    $r['master'] = $m;
    $r['actual'] = sroiActual($conn, $is_quote ? 0 : $id, $m['s']);
    return $r;
}

/** ห้องพักโรงแรม: ไม่กรอกราคา = ราคากลุ่ม, ไม่กรอกต้นทุน = ต้นทุนเพิ่มของห้อง */
function sroiAddonDefaults(array $m, string $key, array $a): array
{
    $room = str_starts_with($key, 'sub_guest') ? (array_column($m['rooms'], null, 'name')[$a['name']] ?? null) : null;
    if ($room) {
        $a['price'] ??= (float) $room['group_rate_vat'];
        $a['cost']  ??= (float) $room['incremental'];
    }
    return $a;
}

/** ข้อความสรุปแพ็กเกจย่อยที่เลือก */
function sroiSubText(array $addons): string
{
    $out = [];
    foreach ($addons as $key => $a) {
        if (!str_starts_with($key, 'sub_') || $a['name'] === '') continue;
        $out[] = $a['name'] . ($a['qty'] > 0 ? ' × ' . number_format($a['qty']) : '');
    }
    return $out ? implode(', ', $out) : '-';
}

/** คู่ [หัวข้อ, ค่า] ของส่วนสรุป (02) สำหรับรายงาน/Excel */
function sroiSummaryPairs(array $r): array
{
    $money = fn($n) => number_format((float) $n, 2);
    if (!$r['ok']) return [];
    $in = $r['inputs'];
    $room = $r['room'] && $in['room_nights'] > 0 ? $r['room']['name'] . ' × ' . number_format($in['room_nights']) . ' คืน' : '-';
    return [
        ['แพ็กเกจ', $r['package']['name']],
        ['จำนวนแขก / หน่วยอาหาร', sroiGuestText($in) . ' / ' . number_format($r['E4']) . ' หน่วย'],
        ['ช่วงเวลา', $in['time_slot']],
        ['ฐานราคาขาย', $in['price_basis'] === 'actual' ? 'ราคาจริงในระบบ' : 'ราคาตามแพ็กเกจ'],
        ['แพ็กเกจย่อย', sroiSubText($in['addons'])],
        ['ห้องแถม', $room],
        ['อาหารเช้าแถม', number_format($in['breakfasts']) . ' คน-มื้อ'],
        ['แพ็กเกจย่อย + ค่าใช้จ่ายเพิ่มเติม รวม VAT', $money($r['addon_rev'])],
        ['ราคาขายรวม VAT', $money($r['E5'])],
        ['รายได้ก่อน VAT ก่อนลด', $money($r['E6'])],
        ['ส่วนลดก่อน VAT', $money($r['E7'])],
        ['งบส่วนลด+ของแถม', $money($r['E18'])],
        ['รายได้สุทธิ', $money($r['E8'])],
        ['ต้นทุนรวม', $money($r['E9'])],
        ['กำไรหลังต้นทุน', $money($r['E10'])],
        ['Margin', sroiPct($r['E11'])],
        ['ROI', sroiPct($r['E12'])],
        ['Margin เป้าหมาย / ขั้นต่ำ', sroiPct($r['E13'], 0) . ' / ' . sroiPct($r['E14'], 0)],
        ['Margin ก่อนส่วนลด/ของแถม', sroiPct($r['E20'])],
        ['ยอดขั้นต่ำก่อน VAT', $money($r['E15'])],
        ['ส่วนลดสูงสุดเพิ่มได้ (รวม VAT)', $money($r['E16'])],
        ['ค่าพลัง / ระดับงาน', $r['score'] . '/100 (' . $r['grade'] . ')'],
        ['ผู้อนุมัติตามระดับ', $r['guide']['approver']],
        ['ควรขายไหม', $r['verdict']],
        ['ROI ตามจริง', !empty($r['actual']['done']) ? sroiPct($r['actual']['roi']) : 'รอบัญชีกรอก'],
        ['ยืนยันห้องว่าง / เรตเดิม', ($in['venue_confirmed'] ? 'ยืนยันแล้ว' : 'ยังไม่ยืนยัน') . ' / ' . ($in['rate_confirmed'] ? 'ยืนยันแล้ว' : 'ยังไม่ยืนยัน')],
    ];
}

/** คู่ [หัวข้อ, ค่า] ของรายละเอียดต้นทุน (03) */
function sroiCostPairs(array $r): array
{
    if (!$r['ok']) return [];
    $out = [];
    foreach (SROI_COSTS as $k => $label) $out[] = [$label, number_format($r['H'][$k], 2)];
    $out[] = ['ต้นทุนพิเศษ (รวมรายจ่ายในบัญชี)', number_format($r['H']['extra'], 2)];
    return $out;
}

/** ผลคำนวณแบบย่อสำหรับส่งออกเป็น JSON (api/export_sales_roi.php → manage_dashboard) */
function sroiExportShape(array $sr): array
{
    $r2 = fn($n) => round((float) $n, 2);
    $r4 = fn($n) => round((float) $n, 4);
    $in = $sr['inputs'];
    return [
        'status' => $sr['status'], 'cls' => $sr['status_class'], 'reasons' => $sr['reasons'],
        'saved' => !empty($in['saved']), 'updated_by' => $in['updated_by'] ?? null, 'updated_at' => $in['updated_at'] ?? null,
        'in' => [
            'basis' => $in['price_basis'], 'package' => $sr['package']['name'], 'pkg_status' => $sr['package']['status'],
            'guests' => $in['guests'], 'day' => $in['time_slot'], 'time_slot' => $in['time_slot'], 'discount' => $r2($in['cash_discount_vat']),
            'discount_pct' => $r4($in['discount_pct']),
            'room' => $sr['room']['name'] ?? null, 'nights' => $in['room_nights'], 'breakfasts' => $in['breakfasts'],
            'extra_cost' => $r2($in['extra_cost']), 'extra_income' => $r2($in['extra_income_vat']),
            'venue' => (bool) $in['venue_confirmed'], 'rate' => (bool) $in['rate_confirmed'], 'prior_min' => $r2($in['prior_min_price']),
        ],
        'E4' => $sr['E4'], 'E5' => $r2($sr['E5']), 'E6' => $r2($sr['E6']), 'E7' => $r2($sr['E7']), 'E8' => $r2($sr['E8']),
        'E9' => $r2($sr['E9']), 'E10' => $r2($sr['E10']), 'E11' => $r4($sr['E11']), 'E12' => $r4($sr['E12']),
        'E13' => $r4($sr['E13']), 'E14' => $r4($sr['E14']), 'E15' => $r2($sr['E15']), 'E16' => $r2($sr['E16']),
        'E18' => $r2($sr['E18']), 'E19' => $r2($sr['E19']), 'E20' => $r4($sr['E20']),
        'cap' => $r4(min($sr['day_cap'], $sr['tier_cap'])), 'pax_per_unit' => (int) $sr['package']['pax_per_unit'],
        'pkg_price' => $r2($sr['package_price_vat']), 'actual_price' => $r2($sr['ctx']['actual_gross_vat'] ?? 0),
        'score' => $sr['score'], 'grade' => $sr['grade'], 'verdict' => $sr['verdict'],
        'actual' => !empty($sr['actual']['done']) ? ['cost' => $r2($sr['actual']['cost']), 'profit' => $r2($sr['actual']['profit']),
            'margin' => $r4($sr['actual']['margin']), 'roi' => $sr['actual']['roi'] === null ? null : $r4($sr['actual']['roi']), 'score' => $sr['actual']['score']] : null,
        // service/kitchen/commission/room_opp ถูกเอาออกแล้ว คงคีย์เป็น 0 ให้ระบบที่ดึงข้อมูลไม่พัง
        'H' => array_map($r2, $sr['H'] + ['service' => 0, 'kitchen' => 0, 'commission' => 0, 'room_opp' => 0]), 'H20' => $r2($sr['H20']), 'H21' => $r2($sr['H21']),
        'ledger_cost' => $r2($sr['ledger_cost']), 'ledger_income' => $r2($sr['ledger_income']),
    ];
}

/** สีตัวอักษรของสถานะอนุมัติ (ใช้ในรายงาน) */
function sroiStatusColor(string $class): string
{
    return ['success' => '#0f5132', 'info' => '#055160', 'orange' => '#c25400', 'warning' => '#8a6d00', 'danger' => '#c00000'][$class] ?? '#6c757d';
}

function sroiPct(?float $ratio, int $dec = 2): string
{
    return $ratio === null ? '-' : number_format($ratio * 100, $dec) . '%';
}

/** 1 แถวของตารางแพ็กเกจย่อย/ค่าใช้จ่ายเพิ่มเติม ($key ลงท้าย __N__ = ต้นแบบของปุ่มเพิ่มบรรทัด) */
function sroiRenderAddonRow(array $m, string $key, array $a, bool $ro): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $dis = $ro ? 'disabled' : '';
    $extra = !isset(SROI_ADDONS[$key]);
    $label = sroiAddonLabel(str_replace('__N__', '', $key));
    $guest = str_starts_with($key, 'sub_guest');
    $hint = $guest ? ['qty' => 'ห้อง-คืน', 'price' => 'อัตโนมัติ', 'cost' => 'อัตโนมัติ'] : [];
    $select = $guest || str_starts_with($key, 'sub_room');
    $text = preg_match('/^(sub_)?other/', $key);
    ?>
    <tr<?= $extra ? ' data-extra="' . $h($key) . '"' : '' ?>>
        <td<?= $select || $text ? ' class="sroi-in"' : '' ?>><?php if ($extra): ?><div class="d-flex"><?php endif; ?>
        <?php if ($select):
            $names = $guest ? array_column($m['rooms'], 'name') : ($m['halls'] ?? []);
            // ห้องที่เคยเลือกไว้แต่ถูกปิดใช้งานแล้ว ต้องยังแสดงอยู่
            if ($a['name'] !== '' && !in_array($a['name'], $names, true)) $names[] = $a['name']; ?>
            <select name="addons[<?= $h($key) ?>][name]" <?= $dis ?>>
                <option value="">— <?= $label ?> —</option>
                <?php foreach ($names as $n): ?><option <?= $a['name'] === $n ? 'selected' : '' ?>><?= $h($n) ?></option><?php endforeach; ?>
            </select>
        <?php elseif ($text): ?>
            <input type="text" name="addons[<?= $h($key) ?>][name]" maxlength="80" placeholder="<?= $label ?>" title="พิมพ์ชื่อรายการ" value="<?= $h($a['name']) ?>" <?= $dis ?>>
        <?php else: ?><?= $label ?><?php endif; ?>
        <?php if ($extra): ?><?php if (!$ro): ?><button type="button" class="btn btn-sm btn-link text-danger p-0 px-1 d-print-none" data-row-del title="ลบบรรทัด" aria-label="ลบบรรทัด">✕</button><?php endif; ?></div><?php endif; ?></td>
        <?php foreach (['qty', 'price', 'cost'] as $c): ?>
            <td class="sroi-in"><input type="number" name="addons[<?= $h($key) ?>][<?= $c ?>]" min="0" step="<?= $c === 'qty' ? '1' : '0.01' ?>" placeholder="<?= $hint[$c] ?? '' ?>" value="<?= $a[$c] === null ? '' : rtrim(rtrim(number_format($a[$c], 2, '.', ''), '0'), '.') ?>" <?= $dis ?>></td>
        <?php endforeach; ?>
    </tr>
    <?php
}

/** ตารางแพ็กเกจย่อย ($sub) หรือค่าใช้จ่ายเพิ่มเติม พร้อมปุ่มเพิ่มบรรทัด */
function sroiRenderAddonTable(array $m, array $addons, bool $sub, bool $ro): void
{
    $blank = ['qty' => null, 'price' => null, 'cost' => null, 'name' => ''];
    $types = array_filter(SROI_EXTRA_TYPES, fn($t) => str_starts_with($t, 'sub_') === $sub, ARRAY_FILTER_USE_KEY);
    ?>
    <div data-addon-table>
        <table class="sroi-table sroi-grid<?= $sub ? ' mt-2' : '' ?>">
            <thead><tr><th><?= $sub ? 'แพ็กเกจย่อย' : 'รายการ' ?></th><th>จำนวน</th><th>ราคาขาย/หน่วย</th><th>ต้นทุน/หน่วย</th></tr></thead>
            <tbody><?php foreach (sroiAddonKeys($addons) as $key) {
                if (str_starts_with($key, 'sub_') === $sub) sroiRenderAddonRow($m, $key, $addons[$key] ?? $blank, $ro);
            } ?></tbody>
        </table>
        <?php if (!$ro): ?>
            <div class="d-flex flex-wrap gap-1 mt-1 d-print-none">
                <?php foreach ($types as $type => $label): ?>
                    <button type="button" class="btn btn-outline-primary btn-sm py-0" data-row-add="<?= $type ?>">+ <?= $sub ? $label : 'เพิ่มบรรทัด' ?></button>
                    <template data-row-tpl="<?= $type ?>"><?php sroiRenderAddonRow($m, $type . '__N__', $blank, false); ?></template>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
}

/** ฟอร์มช่องสีฟ้า (01 กรอกข้อมูล) — ไม่ถูกวาดใหม่ตอนคำนวณ เพื่อไม่ให้เคอร์เซอร์หลุด */
function sroiRenderForm(array $m, array $in, array $opt = []): void
{
    $ro  = !empty($opt['readonly']);
    $dis = $ro ? 'disabled' : '';
    $has_actual = !empty($opt['actual_gross_vat']);
    $num = fn($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    $opt_num = fn($v) => $v === null ? '' : $num($v);
    $h = fn($v) => htmlspecialchars((string) $v);
    ?>
    <form id="sroiForm" class="sroi-form" autocomplete="off" onsubmit="return false">
        <?php foreach (($opt['hidden'] ?? []) as $k => $v): ?>
            <input type="hidden" name="<?= htmlspecialchars($k) ?>" value="<?= htmlspecialchars((string) $v) ?>">
        <?php endforeach; ?>
        <?php if (!$has_actual): ?><input type="hidden" name="price_basis" value="package"><?php endif; ?>
        <table class="sroi-table">
            <thead><tr><th colspan="2">01&nbsp; กรอกข้อมูลช่องสีฟ้า</th></tr></thead>
            <tbody>
            <?php if ($has_actual): ?>
                <tr><td>ฐานราคาขาย</td><td class="sroi-in">
                    <select name="price_basis" <?= $dis ?>>
                        <option value="actual" <?= $in['price_basis'] === 'actual' ? 'selected' : '' ?>>ราคาจริงในระบบ (<?= number_format($opt['actual_gross_vat'], 2) ?>)</option>
                        <option value="package" <?= $in['price_basis'] === 'package' ? 'selected' : '' ?>>ราคาตามแพ็กเกจ</option>
                    </select></td></tr>
            <?php endif; ?>
                <tr><td>ช่วงเวลา</td><td class="sroi-in">
                    <select name="time_slot" <?= $dis ?>>
                        <?php foreach (SROI_TIME_SLOTS as $d): ?>
                            <option <?= $d === $in['time_slot'] ? 'selected' : '' ?>><?= $d ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                <tr><td>แพ็กเกจหลัก</td><td class="sroi-in">
                    <select name="package_id" id="sroiPackage" <?= $dis ?>>
                        <option value="">— เลือกแพ็กเกจ —</option>
                        <?php foreach ($m['packages'] as $id => $p): if (!$p['is_active'] && $id != $in['package_id']) continue; ?>
                            <option value="<?= $id ?>" <?= $id == $in['package_id'] ? 'selected' : '' ?>><?= $h($p['name']) ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                <?php $per_table = sroiPaxPerTable($m); $by_table = $per_table && $in['guest_tables'] !== null; ?>
                <tr><td>จำนวนแขก <small class="text-muted" id="sroiGuestHint"></small></td><td class="sroi-in"><?php if ($per_table): ?><div class="d-flex"><?php endif; ?>
                    <input type="number" name="guests" min="0" step="1" value="<?= $num($by_table ? $in['guest_tables'] : $in['guests']) ?>" <?= $dis ?>>
                    <?php if ($per_table): ?>
                        <select name="guest_unit" data-per-table="<?= $per_table ?>" aria-label="หน่วยจำนวนแขก" style="width:auto" <?= $dis ?>>
                            <option value="person">คน</option>
                            <option value="table" <?= $by_table ? 'selected' : '' ?>>โต๊ะ</option>
                        </select></div>
                    <?php endif; ?></td></tr>
                <tr><td>ราคา/หน่วย รวม VAT <small class="text-muted">(แก้เอง)</small></td><td class="sroi-in"><input type="number" name="price_unit" min="0" step="0.01" placeholder="ตามแพ็กเกจ" value="<?= $opt_num($in['price_unit']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ต้นทุนอาหาร/หน่วย <small class="text-muted">(แก้เอง)</small></td><td class="sroi-in"><input type="number" name="food_cost_unit" min="0" step="0.01" placeholder="ตามแพ็กเกจ" value="<?= $opt_num($in['food_cost_unit']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ค่าห้อง รวม VAT <small class="text-muted">(แก้เอง)</small></td><td class="sroi-in"><input type="number" name="room_fee" min="0" step="0.01" placeholder="ตามแพ็กเกจ" value="<?= $opt_num($in['room_fee']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ส่วนลด %</td><td class="sroi-in"><input type="number" name="discount_percent" min="0" max="100" step="0.01" value="<?= $num($in['discount_pct'] * 100) ?>" <?= $dis ?>></td></tr>
                <tr><td>ส่วนลดเป็นเงิน รวม VAT</td><td class="sroi-in"><input type="number" name="cash_discount_vat" min="0" step="0.01" value="<?= $num($in['cash_discount_vat']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ประเภทห้องแถม</td><td class="sroi-in">
                    <select name="room_id" <?= $dis ?>>
                        <option value="">— ไม่แถม —</option>
                        <?php foreach ($m['rooms'] as $id => $r): ?>
                            <option value="<?= $id ?>" <?= $id == $in['room_id'] ? 'selected' : '' ?>><?= htmlspecialchars($r['name']) ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                <tr><td>จำนวนห้อง-คืนแถม</td><td class="sroi-in"><input type="number" name="room_nights" min="0" step="1" value="<?= $num($in['room_nights']) ?>" <?= $dis ?>></td></tr>
                <tr><td>อาหารเช้าแถม (คน-มื้อ)</td><td class="sroi-in"><input type="number" name="breakfasts" min="0" step="1" value="<?= $num($in['breakfasts']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ต้นทุนเพิ่มพิเศษ (บาท)</td><td class="sroi-in"><input type="number" name="extra_cost" min="0" step="0.01" value="<?= $num($in['extra_cost']) ?>" <?= $dis ?>></td></tr>
                <tr><td>รายได้เพิ่มอื่น รวม VAT</td><td class="sroi-in"><input type="number" name="extra_income_vat" min="0" step="0.01" value="<?= $num($in['extra_income_vat']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ยืนยันห้องว่าง/ไม่มีงานชน</td><td class="sroi-in">
                    <select name="venue_confirmed" <?= $dis ?>>
                        <option value="0">ยังไม่ยืนยัน</option>
                        <option value="1" <?= $in['venue_confirmed'] ? 'selected' : '' ?>>ยืนยันแล้ว</option>
                    </select></td></tr>
                <tr><td>ราคาขั้นต่ำเดิมที่อนุมัติ (ก่อน VAT)</td><td class="sroi-in"><input type="number" name="prior_min_price" min="0" step="0.01" value="<?= $num($in['prior_min_price']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ยืนยันเรตเดิมและรูปแบบห้อง</td><td class="sroi-in">
                    <select name="rate_confirmed" <?= $dis ?>>
                        <option value="0">ยังไม่ยืนยัน</option>
                        <option value="1" <?= $in['rate_confirmed'] ? 'selected' : '' ?>>ยืนยันแล้ว</option>
                    </select></td></tr>
            </tbody>
        </table>

        <?php sroiRenderAddonTable($m, $in['addons'], true, $ro); ?>

        <details class="mt-2" <?= array_filter(array_keys($in['addons']), fn($k) => !str_starts_with($k, 'sub_')) ? 'open' : '' ?>>
            <summary class="fw-bold">ค่าใช้จ่ายเพิ่มเติม (คาราโอเกะ / เครื่องดื่ม / ดนตรี)</summary>
            <div class="table-responsive"><?php sroiRenderAddonTable($m, $in['addons'], false, $ro); ?></div>
        </details>

        <details class="mt-2" <?= array_filter($in['labor'], fn($l) => $l['qty'] !== null) ? 'open' : '' ?>>
            <summary class="fw-bold">แรงงาน (ใส่เฉพาะงานที่มี)</summary>
            <table class="sroi-table sroi-grid">
                <thead><tr><th>รายการ</th><th>จำนวนคน</th><th>ค่าแรง/คน</th></tr></thead>
                <tbody>
                <?php foreach (SROI_LABOR_ROWS as $i => $label): ?>
                    <tr><td><?= $label ?></td>
                        <td class="sroi-in"><input type="number" name="labor[<?= $i ?>][qty]" min="0" step="1" value="<?= $opt_num($in['labor'][$i]['qty'] ?? null) ?>" <?= $dis ?>></td>
                        <td class="sroi-in"><input type="number" name="labor[<?= $i ?>][rate]" min="0" step="0.01" value="<?= $opt_num($in['labor'][$i]['rate'] ?? null) ?>" <?= $dis ?>></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>

        <div class="sroi-foot" id="sroiSaveState">
            <?php if ($ro): ?>
                <i class="bi bi-lock"></i> อ่านอย่างเดียว
            <?php elseif (!empty($opt['autosave'])): ?>
                <?php if (!empty($in['borrowed'])): ?>
                    ใช้ค่าจากใบเสนอราคา — แก้ช่องใดก็ได้เพื่อบันทึกเป็นของ EO นี้
                <?php elseif ($in['saved']): ?>
                    <i class="bi bi-check2"></i> บันทึกล่าสุด <?= htmlspecialchars((string) $in['updated_by']) ?> · <?= $in['updated_at'] ? date('d/m/Y H:i', strtotime($in['updated_at'])) : '' ?>
                <?php else: ?>
                    ค่าเริ่มต้นจากข้อมูลงาน — ยังไม่บันทึก (แก้ช่องใดก็ได้จะบันทึกอัตโนมัติ)
                <?php endif; ?>
            <?php else: ?>
                ไม่บันทึก — ใช้คำนวณก่อนเสนอราคา
            <?php endif; ?>
        </div>
    </form>
    <?php sroiRenderCriteria($m); ?>
    <?php
}

/** เกณฑ์การวัด: ค่าตั้งต้น (ตามตารางใน Excel) ทับด้วยค่าที่แก้บนเว็บ */
function sroiCriteria(mysqli $conn): array
{
    $events = [
        ['เช่าห้องประชุมอย่างเดียว', .60, .50], ['ประชุมครึ่งวัน + Coffee Break', .50, .40], ['ประชุมเต็มวัน + อาหาร', .45, .40],
        ['งานสัมมนาพร้อมห้องพัก', .40, .35], ['งานเลี้ยงบุฟเฟต์', .40, .35], ['งานเลี้ยงโต๊ะจีน', .40, .35], ['งานแต่งงาน', .45, .40],
        ['งานเลี้ยงบริษัท / Staff Party', .40, .35], ['งานราชการ / หน่วยงานรัฐ', .35, .35], ['งานเลี้ยงรุ่น / งานสังสรรค์', .40, .35],
    ];
    $c = [
        'approvers'     => ['ฝ่ายขาย', 'ฝ่ายขาย', 'ฝ่ายขาย', 'ผู้จัดการโรงแรม', 'กรรมการ', 'ห้ามขายตามนโยบายปกติ'],
        'approval_note' => 'ฝ่ายขายสามารถปิดงานระดับ A+, A และ B ได้ทันที หากผ่านเงื่อนไขยอดขายขั้นต่ำและเพดานส่วนลดด้วย',
        'events'        => $events,
        'events_note'   => 'งานแต่ละประเภทมีโครงสร้างต้นทุนไม่เหมือนกัน จึงมีเป้าหมายกำไรแตกต่างกัน',
        'target_margin' => .40,
        'min_margin'    => .35,
        'target_note'   => 'คำนวณหลังหักส่วนลด ของแถม และต้นทุนจัดสรรแล้ว ก่อนภาษีเงินได้นิติบุคคล',
        'formula'       => "ROI ต่องาน = กำไรจากงาน ÷ ต้นทุนรวม × 100\nProfit Margin = กำไรจากงาน ÷ รายได้สุทธิ × 100\nเช่น ขายงานได้ 100,000 บาท ต้นทุน 60,000 บาท กำไร 40,000 บาท จะมี ROI 66.67% แต่ Profit Margin 40%",
    ];
    try {
        $res = $conn->query("SELECT data FROM sroi_criteria WHERE skey = 'criteria'");
        $row = $res ? $res->fetch_assoc() : null;
        $saved = $row ? json_decode($row['data'], true) : null;
        if (is_array($saved)) $c = array_merge($c, array_intersect_key($saved, $c));
    } catch (mysqli_sql_exception $e) {
        // ยังไม่ได้อัพเดทฐานข้อมูล ใช้ค่าตั้งต้น
    }
    return $c;
}

/** ROI ที่เท่ากับ Margin นี้ */
function sroiRoiOfMargin(float $margin): ?float
{
    return $margin < 1 ? $margin / (1 - $margin) : null;
}

/** ระดับ → คีย์ใน sroi_settings (ใช้ทั้งคำนวณจริงและตารางเกณฑ์) */
const SROI_GRADE_KEYS = ['A+' => 'grade_aplus', 'A' => 'grade_a', 'B' => 'grade_b', 'C' => 'grade_c', 'D' => 'board_min_margin'];

function sroiRenderCriteria(array $m): void
{
    if (empty($m['criteria'])) return;
    $c = $m['criteria'];
    $s = $m['s'];
    $h = fn($v) => htmlspecialchars((string) $v);
    $p = fn($v) => rtrim(rtrim(number_format($v * 100, 2), '0'), '.') . '%';
    $roi = fn($v) => ($r = sroiRoiOfMargin((float) $v)) === null ? '-' : $p($r);
    $range = function (array $limits, int $i, callable $fmt) {
        if ($i === 0) return $fmt($limits[0]) . ' ขึ้นไป';
        if ($i === count($limits)) return 'ต่ำกว่า ' . $fmt($limits[$i - 1]);
        return $fmt($limits[$i]) . ' – ต่ำกว่า ' . $fmt($limits[$i - 1]);
    };
    $limits = array_map(fn($k) => (float) $s[$k], array_values(SROI_GRADE_KEYS));
    $grades = [...array_keys(SROI_GRADE_KEYS), 'F'];
    ?>
    <details class="sroi-criteria" style="margin-top:12px">
        <summary style="cursor:pointer;font-weight:600">เกณฑ์การวัด (กดเพื่อดู)</summary>
        <div class="table-responsive mt-2"><table class="sroi-table sroi-grid">
            <thead><tr><th colspan="4">ตารางเกณฑ์อนุมัติการขาย</th></tr></thead>
            <tbody>
                <tr><td><b>ระดับ</b></td><td><b>Margin หลังส่วนลด</b></td><td><b>ROI หลังส่วนลด</b></td><td><b>อำนาจอนุมัติ</b></td></tr>
                <?php foreach ($grades as $i => $g): ?>
                    <tr><td><?= $g ?></td><td><?= $range($limits, $i, $p) ?></td><td><?= $range($limits, $i, $roi) ?></td><td><?= $h($c['approvers'][$i] ?? '') ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <div class="small text-muted"><?= $h($c['approval_note']) ?></div>
        <div class="table-responsive mt-2"><table class="sroi-table sroi-grid">
            <thead><tr><th colspan="4">ROI เป้าหมายแยกตามประเภทงาน</th></tr></thead>
            <tbody>
                <tr><td><b>ประเภทงาน</b></td><td><b>Margin เป้าหมาย</b></td><td><b>ROI เป้าหมาย</b></td><td><b>Margin ขั้นต่ำฝ่ายขาย</b></td></tr>
                <?php foreach ($c['events'] as [$name, $target, $min]): ?>
                    <tr><td><?= $h($name) ?></td><td><?= $p($target) ?></td><td><?= $roi($target) ?></td><td><?= $p($min) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <div class="small text-muted"><?= $h($c['events_note']) ?></div>
        <div class="table-responsive mt-2"><table class="sroi-table sroi-grid">
            <thead><tr><th colspan="3">เป้าหมายมาตรฐานของโรงแรม</th></tr></thead>
            <tbody>
                <tr><td></td><td><b>Profit Margin</b></td><td><b>ROI</b></td></tr>
                <tr><td>เป้าหมาย</td><td><?= $p($c['target_margin']) ?></td><td><?= $roi($c['target_margin']) ?></td></tr>
                <tr><td>ขั้นต่ำที่ฝ่ายขายปิดงานเองได้</td><td><?= $p($c['min_margin']) ?></td><td><?= $roi($c['min_margin']) ?></td></tr>
            </tbody>
        </table></div>
        <div class="small text-muted"><?= $h($c['target_note']) ?></div>
        <div class="small mt-2"><?= nl2br($h($c['formula'])) ?></div>
    </details>
    <?php
}

/** ข้อความอธิบายสูตรและตัวเลขที่ใช้ของแต่ละช่องใน "02 สรุปผลอัตโนมัติ" */
function sroiSummaryTips(array $r): array
{
    $c  = $r['calc'];
    $in = $r['inputs'];
    $m  = fn($n) => number_format((float) $n, 2);
    $p  = fn($n) => sroiPct((float) $n);
    $v  = $m(1 + $c['vat']);
    $guests = number_format($in['guests']);
    $units  = number_format($r['E4']);
    $actual = $in['price_basis'] === 'actual';
    $pct_cost = $p($c['pct_sum']);

    $t = [];
    $t['E4'] = $c['by_table'] ? "จำนวนโต๊ะที่กรอก\n= $units หน่วย" : "จำนวนแขก ÷ คนต่อหน่วย (ปัดขึ้น)\n$guests ÷ {$c['per_unit']} = $units หน่วย";
    if ($in['guest_tables'] !== null) $t['E4'] .= "\nจำนวนแขก = " . number_format($in['guest_tables']) . " โต๊ะ × {$c['per_table']} = $guests คน";
    $t['pkg'] = "หน่วย × ราคา/หน่วย + ค่าห้อง (รวม VAT)\n$units × {$m($c['food_price'])} + {$m($c['room_fee'])} = {$m($r['package_price_vat'])}";
    $t['E5'] = ($actual ? 'ราคาจริงในระบบ' : 'ราคาตามแพ็กเกจ') . " + แพ็กเกจย่อย/ค่าใช้จ่ายเพิ่มเติม + รายรับอื่น + รายรับในบัญชีงาน\n"
        . ($actual ? '' : "ราคาตามแพ็กเกจ = $units × {$m($c['food_price'])} + ค่าห้อง {$m($c['room_fee'])}\n")
        . "{$m($c['base_vat'])} + {$m($r['addon_rev'])} + {$m($c['extra_income'])} + {$m($r['ledger_income'])} = {$m($r['E5'])}";
    $t['E6'] = "ราคาขายรวม VAT ÷ (1 + VAT)\n{$m($r['E5'])} ÷ $v = {$m($r['E6'])}";
    $t['addon'] = "ผลรวม จำนวน × ราคาขาย/หน่วย ของแพ็กเกจย่อยและค่าใช้จ่ายเพิ่มเติม\n= {$m($r['addon_rev'])} (รวม VAT)";
    $t['E7'] = "(ราคาฐาน × ส่วนลด % + ส่วนลดเงินสด) ÷ (1 + VAT)\n({$m($c['base_vat'])} × {$p($in['discount_pct'])} + {$m($in['cash_discount_vat'])}) ÷ $v = {$m($r['E7'])}";
    $t['E8'] = "รายได้ก่อน VAT ก่อนลด − ส่วนลดก่อน VAT\n{$m($r['E6'])} − {$m($r['E7'])} = {$m($r['E8'])}";
    $lines = [];
    foreach (SROI_COSTS as $k => $label) if ($r['H'][$k] != 0) $lines[] = "$label {$m($r['H'][$k])}" . (isset($in['overrides'][$k]) ? ' (แก้เอง)' : '');
    if ($r['H']['extra'] != 0) $lines[] = "ต้นทุนพิเศษ {$m($r['H']['extra'])}";
    $t['E9'] = "ผลรวมตาราง 03\n" . implode("\n", $lines) . "\nรวม = {$m($r['E9'])}";
    $t['E10'] = "รายได้สุทธิ − ต้นทุนรวม\n{$m($r['E8'])} − {$m($r['E9'])} = {$m($r['E10'])}";
    $t['E11'] = "กำไรหลังต้นทุน ÷ รายได้สุทธิ\n{$m($r['E10'])} ÷ {$m($r['E8'])} = {$p($r['E11'])}";
    $t['E12'] = "กำไรหลังต้นทุน ÷ ต้นทุนรวม\n{$m($r['E10'])} ÷ {$m($r['E9'])} = {$p($r['E12'])}";
    if (!empty($r['actual']['done'])) {
        $a = $r['actual'];
        $t['actual'] = "กำไรจริง ÷ ต้นทุนจริง (ตัวเลขที่บัญชีกรอก)\nรายได้สุทธิจริง {$m($a['profit'] + $a['cost'])} − ต้นทุนจริง {$m($a['cost'])} = กำไร {$m($a['profit'])}\n"
            . "{$m($a['profit'])} ÷ {$m($a['cost'])} = " . sroiPct($a['roi']);
    } else {
        $t['actual'] = 'กำไรจริง ÷ ต้นทุนจริง — จะคำนวณเมื่อบัญชีกรอกตัวเลขจริง';
    }
    $t['E13'] = "ค่าจากข้อมูลหลักของแพ็กเกจ \"{$r['package']['name']}\"\nMargin เป้าหมาย = " . $p($r['E13']);
    $t['E14'] = "ค่าจากข้อมูลหลักของแพ็กเกจ \"{$r['package']['name']}\"\nMargin ขั้นต่ำ = " . $p($r['E14']);
    $need = 1 - $r['E14'] - $c['pct_sum'];
    $t['E15'] = "ค่าที่มากที่สุดของ 3 ค่า\n1) ยอดขั้นต่ำช่วง{$in['time_slot']} {$m($c['slot_min'])}\n2) ราคาขั้นต่ำเดิม {$m($c['prior_min'])}\n"
        . "3) ต้นทุนคงที่ ÷ (1 − Margin ขั้นต่ำ − ต้นทุนแบบ %)\n    {$m($c['fixed_costs'])} ÷ (1 − {$p($r['E14'])} − $pct_cost) = " . ($need > 0 ? $m($c['fixed_costs'] / $need) : '-')
        . "\nผลลัพธ์ = {$m($r['E15'])}";
    $t['E16'] = "ค่าที่น้อยกว่าระหว่าง (งบคงเหลือ) กับ (รายได้เกินยอดขั้นต่ำ) × (1 + VAT) ไม่ต่ำกว่า 0\n"
        . "งบคงเหลือ: {$m($r['E18'])} − {$m($r['E7'])} − ของแถม {$m($r['gifts'])} = {$m($r['E18'] - $r['E7'] - $r['gifts'])}\n"
        . "เกินขั้นต่ำ: {$m($r['E8'])} − {$m($r['E15'])} = {$m($r['E8'] - $r['E15'])}\nผลลัพธ์ = {$m($r['E16'])}";
    $t['E18'] = "รายได้ก่อน VAT ก่อนลด × เพดาน %\nเพดาน = ค่าที่น้อยกว่าของ ช่วงเวลา {$p($r['day_cap'])} กับ ขั้นตาม Margin ก่อนลด {$p($r['tier_cap'])}\n"
        . "{$m($r['E6'])} × {$p(min($r['day_cap'], $r['tier_cap']))} = {$m($r['E18'])}";
    $t['E19'] = "รายได้ก่อนลด × (1 − ต้นทุนแบบ %) − ต้นทุนฐานไม่รวมของแถม\n{$m($r['E6'])} × (1 − $pct_cost) − {$m($r['H21'])} = {$m($r['E19'])}";
    $t['E20'] = "กำไรก่อนส่วนลด/ของแถม ÷ รายได้ก่อน VAT ก่อนลด\n{$m($r['E19'])} ÷ {$m($r['E6'])} = {$p($r['E20'])}";
    return $t;
}

/**
 * ช่องที่แต่ละสูตรใน 02 ใช้คำนวณ (ไฮไลต์ตอนชี้เมาส์) — ให้ตรงกับ sroiSummaryTips()
 * "E6" = ช่องผลลัพธ์ที่มี data-k, "f:guests" = ช่องกรอกตาม name
 */
function sroiSummaryUses(array $r): array
{
    $in = $r['inputs'];
    // ช่อง "แก้เอง" ที่เว้นว่าง = ค่ามาจากแพ็กเกจ
    $own = fn($k) => $in[$k] === null ? 'f:package_id' : "f:$k";
    $package = ['E4', $own('price_unit'), $own('room_fee')];
    $base = $in['price_basis'] === 'actual' ? ['f:price_basis'] : $package;

    $addons = [];
    foreach ($in['addons'] as $k => $a) {
        if ($a['qty'] > 0) array_push($addons, "f:addons[$k][qty]", "f:addons[$k][price]");
    }
    $costs = $r['H']['extra'] != 0 ? ['extra'] : [];
    foreach (SROI_COSTS as $k => $label) if ($r['H'][$k] != 0) $costs[] = "f:overrides[$k]";
    $gifts = ['f:overrides[comp_room]', 'f:overrides[breakfast]'];
    $actual = [];
    foreach (($r['actual']['values'] ?? []) as $k => $v) if ($v !== null) $actual[] = "f:$k";

    return [
        'E4'  => ['f:guests', 'f:package_id'],
        'pkg' => $package,
        'E5'  => [...$base, ...$addons, 'f:extra_income_vat', 'ledger_income'],
        'E6'  => ['E5'],
        'addon' => $addons,
        'E7'  => [...$base, 'f:discount_percent', 'f:cash_discount_vat'],
        'E8'  => ['E6', 'E7'],
        'E9'  => $costs,
        'E10' => ['E8', 'E9'],
        'E11' => ['E10', 'E8'],
        'E12' => ['E10', 'E9'],
        'actual' => $actual,
        'E13' => ['f:package_id'],
        'E14' => ['f:package_id'],
        'E15' => ['f:time_slot', 'f:prior_min_price', 'E14', 'H21', ...$gifts],   // ต้นทุนคงที่ = H21 + ของแถม
        'E16' => ['E18', 'E7', 'E8', 'E15', ...$gifts],
        'E18' => ['E6', 'f:time_slot', 'E20'],
        'E19' => ['E6', 'H21'],
        'E20' => ['E19', 'E6'],
    ];
}

/**
 * คำอธิบาย + ช่องที่ใช้คำนวณ ของแต่ละช่องใน "03 รายละเอียดต้นทุน" — ให้ตรงกับ $auto ใน sroiCalculate()
 * @return array [คีย์ => [ข้อความ, [ช่องที่ใช้]]] ; ต้นทุนแต่ละแถวใช้คีย์ "c_<ชื่อ>"
 */
function sroiCostTips(array $r): array
{
    $in = $r['inputs'];
    $c  = $r['calc'];
    $k  = $c['rates'];
    $m  = fn($n) => number_format((float) $n, 2);
    $n  = fn($v) => number_format((float) $v);
    $master = 'ค่าคงที่ต่องาน จากตั้งค่า "ต้นทุนกลาง"';

    $labor = $addons = [];
    foreach ($in['labor'] as $i => $l) if ($l['qty'] > 0) array_push($labor, "f:labor[$i][qty]", "f:labor[$i][rate]");
    foreach ($in['addons'] as $key => $a) {
        // ห้องพักที่ไม่กรอกต้นทุน = ต้นทุนเพิ่มของห้องที่เลือก
        if ($a['qty'] > 0) array_push($addons, "f:addons[$key][qty]", $a['cost'] === null && str_starts_with($key, 'sub_guest') ? "f:addons[$key][name]" : "f:addons[$key][cost]");
    }
    $auto = [
        'food'        => ["จำนวนหน่วยอาหาร × ต้นทุนอาหาร/หน่วย\n{$n($r['E4'])} × {$m($c['food_cost'])}", ['E4', $in['food_cost_unit'] === null ? 'f:package_id' : 'f:food_cost_unit']],
        'utilities'   => ["ค่าพลังงานของช่วง \"{$in['time_slot']}\" จากตั้งค่า \"ต้นทุนกลาง\"", ['f:time_slot']],
        'cleaning'    => [$master, []],
        'consumables' => ["จำนวนแขก × วัสดุสิ้นเปลือง/แขก\n{$n($in['guests'])} × {$m($k['consumables'])}", ['f:guests']],
        'av'          => [$master, []],
        'decor'       => ['คิดเฉพาะแพ็กเกจประเภท "งานแต่ง" ตามค่าในตั้งค่า "ต้นทุนกลาง"', ['f:package_id']],
        'fixed'       => [$master, []],
        'payment_fee' => ["รายได้สุทธิ × ค่ารับชำระ\n{$m($r['E8'])} × " . sroiPct($k['payment_fee_pct']), ['E8']],
        'risk'        => ["รายได้สุทธิ × สำรองความเสี่ยง\n{$m($r['E8'])} × " . sroiPct($k['risk_pct']), ['E8']],
        'comp_room'   => ["จำนวนห้อง-คืนแถม × ต้นทุนเพิ่มของห้อง\n{$n($in['room_nights'])} × {$m($c['room_inc'])}", ['f:room_nights', 'f:room_id']],
        'breakfast'   => ["อาหารเช้าแถม × ต้นทุนอาหารเช้า/คน\n{$n($in['breakfasts'])} × {$m($k['breakfast_cost'])}", ['f:breakfasts']],
        'labor'       => ['ผลรวม จำนวนคน × ค่าแรง/คน', $labor],
        'addons'      => ['ผลรวม จำนวน × ต้นทุน/หน่วย ของแพ็กเกจย่อยและค่าใช้จ่ายเพิ่มเติม', $addons],
    ];

    $out = $all = $base = [];
    foreach ($auto as $key => [$text, $uses]) {
        $own = isset($in['overrides'][$key]);
        $text .= "\n= {$m($r['auto'][$key])}";
        // แก้เองแล้ว ตัวเลขไม่ได้มาจากช่องอื่น จึงไม่ไฮไลต์
        $out["c_$key"] = $own ? ["แก้เอง = {$m($r['H'][$key])}\nลบตัวเลขออกเพื่อกลับไปคำนวณอัตโนมัติ:\n$text", []] : ["$text\nพิมพ์ทับได้ ถ้าเว้นว่างจะคำนวณอัตโนมัติ", $uses];
        if ($r['H'][$key] == 0) continue;
        $all[] = "f:overrides[$key]";
        $pct = in_array($key, ['payment_fee', 'risk'], true) && !$own;
        if (!$pct && !in_array($key, ['comp_room', 'breakfast'], true)) $base[] = "f:overrides[$key]";
    }
    if ($r['H']['extra'] != 0) { $all[] = 'extra'; $base[] = 'extra'; }
    $out['extra'] = ["ต้นทุนเพิ่มพิเศษ + รายจ่ายที่บันทึกในบัญชีงาน\n{$m($in['extra_cost'])} + {$m($r['ledger_cost'])} = {$m($r['H']['extra'])}", ['f:extra_cost', 'ledger_cost']];
    $out['H20'] = ["ผลรวมต้นทุนทุกแถวด้านบน\n= {$m($r['H20'])}", $all];
    $out['H21'] = ["รวมต้นทุน − ต้นทุนที่คิดเป็น % ของรายได้ − ของแถม (ห้องแถม + อาหารเช้า)\n{$m($r['H20'])} − {$m($r['H20'] - $r['H21'] - $r['gifts'])} − {$m($r['gifts'])} = {$m($r['H21'])}", $base];
    return $out;
}

/** 02 สรุปผลอัตโนมัติ + 03 รายละเอียดต้นทุน */
function sroiRenderResult(array $r): void
{
    $money = fn($n) => number_format((float) $n, 2);
    $cls = ['success' => 'sroi-st-ok', 'info' => 'sroi-st-gm', 'orange' => 'sroi-st-board', 'warning' => 'sroi-st-wait', 'danger' => 'sroi-st-no', 'secondary' => 'sroi-st-none'][$r['status_class']] ?? 'sroi-st-none';
    ?>
    <div id="sroiResult" class="sroi-result">
        <div class="sroi-card">
        <?php if ($r['ok']): $vc = ['success' => 'sroi-st-ok', 'warning' => 'sroi-st-wait', 'danger' => 'sroi-st-no'][$r['verdict_class']] ?? 'sroi-st-none'; ?>
            <div class="sroi-status <?= $vc ?>">
                <div class="sroi-status-label">ค่าพลัง : งานนี้ควรขายไหม</div>
                <div class="sroi-power"><div class="sroi-power-bar"><span style="width:<?= (int) $r['score'] ?>%"></span></div><strong><?= (int) $r['score'] ?>/100</strong></div>
                <div class="sroi-status-text"><?= htmlspecialchars($r['verdict']) ?> <small>· ระดับ <?= htmlspecialchars($r['grade']) ?></small></div>
                <?php if ($r['gap'] > 0.005): ?><div class="small">ต้องเพิ่มยอดอีก <?= $money($r['gap']) ?> บาท (ก่อน VAT) ถึงขั้นต่ำ</div><?php endif; ?>
                <?php $g = $r['guide']; ?>
                <div class="sroi-guide">
                    <div><b>ผู้อนุมัติระดับ <?= htmlspecialchars($r['grade']) ?>:</b> <?= htmlspecialchars($g['approver']) ?></div>
                    <?php if ($g['extra'] !== ''): ?><div><b>ติดเงื่อนไขเพิ่ม:</b> <?= htmlspecialchars($g['extra']) ?></div><?php endif; ?>
                    <?php if ($g['passed']): ?>
                        <div><b>ผ่านแล้ว</b> ไม่ต้องปรับอะไรเพิ่ม</div>
                    <?php else: ?>
                        <div><b>ทำอย่างไรให้ผ่าน</b></div>
                        <ul class="sroi-reasons"><?php foreach ($g['steps'] as $step): ?><li><?= htmlspecialchars($step) ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="sroi-status <?= $cls ?>">
            <div class="sroi-status-label">สถานะอนุมัติ</div>
            <div class="sroi-status-text"><?= htmlspecialchars($r['status']) ?></div>
            <?php if (!empty($r['reasons'])): ?>
                <ul class="sroi-reasons"><?php foreach ($r['reasons'] as $why): ?><li><?= htmlspecialchars($why) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
        </div>
        </div>
        <?php if (!$r['ok']): ?>
            <div class="text-muted small p-3">เลือกแพ็กเกจและกรอกจำนวนแขกในช่องสีฟ้า ระบบจะคำนวณต้นทุน กำไร และสถานะอนุมัติให้อัตโนมัติ</div>
            <?php foreach (($r['inputs']['overrides'] ?? []) as $k => $v): ?>
                <input type="hidden" form="sroiForm" name="overrides[<?= htmlspecialchars($k) ?>]" value="<?= (float) $v ?>">
            <?php endforeach; ?>
        </div>
        <?php return; endif; ?>
        <?php
        $tips = sroiSummaryTips($r);
        $uses = sroiSummaryUses($r);
        foreach (sroiCostTips($r) as $k => [$text, $from]) { $tips[$k] = $text; $uses[$k] = $from; }
        $tip = fn($k, $focus = true) => 'data-k="' . $k . '" data-uses="' . htmlspecialchars(implode(' ', array_unique($uses[$k]))) . '" data-tip="' . htmlspecialchars($tips[$k]) . '"' . ($focus ? ' tabindex="0"' : '');
        ?>
        <div class="row g-3">
            <div class="col-lg-6">
                <table class="sroi-table">
                    <thead><tr><th colspan="2">02&nbsp; สรุปผลอัตโนมัติ</th></tr></thead>
                    <tbody>
                        <tr><td>จำนวนหน่วยอาหาร</td><td class="sroi-calc num" <?= $tip('E4') ?>><?= number_format($r['E4']) ?><?= (int) $r['package']['pax_per_unit'] > 1 ? ' <small class="text-muted">(' . (int) $r['package']['pax_per_unit'] . ' คน/หน่วย)</small>' : '' ?></td></tr>
                        <tr><td>ราคาขายรวม VAT<?= $r['inputs']['price_basis'] === 'actual' ? ' <small class="text-muted">(ราคาจริง)</small>' : '' ?></td><td class="sroi-calc num" <?= $tip('E5') ?>><?= $money($r['E5']) ?></td></tr>
                        <?php if ($r['inputs']['price_basis'] === 'actual'): ?>
                            <tr class="sroi-sub"><td>ราคาตามแพ็กเกจ (อ้างอิง)</td><td class="num" <?= $tip('pkg') ?>><?= $money($r['package_price_vat']) ?></td></tr>
                        <?php endif; ?>
                        <tr><td>รายได้ก่อน VAT ก่อนลด</td><td class="sroi-calc num" <?= $tip('E6') ?>><?= $money($r['E6']) ?></td></tr>
                        <?php if ($r['addon_rev'] > 0): ?><tr class="sroi-sub"><td>&nbsp;&nbsp;↳ รวมแพ็กเกจย่อย/ค่าใช้จ่ายเพิ่มเติม (รวม VAT)</td><td class="num" <?= $tip('addon') ?>><?= $money($r['addon_rev']) ?></td></tr><?php endif; ?>
                        <tr><td>ส่วนลดก่อน VAT</td><td class="sroi-calc num" <?= $tip('E7') ?>><?= $money($r['E7']) ?></td></tr>
                        <tr><td class="fw-bold">รายได้สุทธิ</td><td class="sroi-calc num fw-bold" <?= $tip('E8') ?>><?= $money($r['E8']) ?></td></tr>
                        <tr><td>ต้นทุนรวม</td><td class="sroi-calc num" <?= $tip('E9') ?>><?= $money($r['E9']) ?></td></tr>
                        <tr><td class="fw-bold">กำไรหลังต้นทุน</td><td class="sroi-calc num fw-bold <?= $r['E10'] >= 0 ? 'text-success' : 'text-danger' ?>" <?= $tip('E10') ?>><?= $money($r['E10']) ?></td></tr>
                        <tr><td class="fw-bold">Margin</td><td class="sroi-calc num fw-bold" <?= $tip('E11') ?>><?= sroiPct($r['E11']) ?></td></tr>
                        <tr><td class="fw-bold">ROI (ประมาณการ)</td><td class="sroi-calc num fw-bold" <?= $tip('E12') ?>><?= sroiPct($r['E12']) ?></td></tr>
                        <tr><td class="fw-bold">ROI ตามจริง (บัญชี)</td><td class="sroi-calc num fw-bold" <?= $tip('actual') ?>><?= !empty($r['actual']['done']) ? sroiPct($r['actual']['roi']) : '<span class="text-muted fw-normal">รอบัญชีกรอก</span>' ?></td></tr>
                        <tr><td>Margin เป้าหมาย</td><td class="sroi-calc num" <?= $tip('E13') ?>><?= sroiPct($r['E13'], 0) ?></td></tr>
                        <tr><td>Margin ขั้นต่ำ</td><td class="sroi-calc num" <?= $tip('E14') ?>><?= sroiPct($r['E14'], 0) ?></td></tr>
                        <tr><td>ยอดขั้นต่ำก่อน VAT</td><td class="sroi-calc num" <?= $tip('E15') ?>><?= $money($r['E15']) ?></td></tr>
                        <tr><td>ส่วนลดสูงสุดเพิ่มได้ (รวม VAT)</td><td class="sroi-calc num" <?= $tip('E16') ?>><?= $money($r['E16']) ?></td></tr>
                        <tr><td>งบส่วนลด+ของแถม</td><td class="sroi-calc num" <?= $tip('E18') ?>><?= $money($r['E18']) ?> <small class="text-muted">(<?= sroiPct(min($r['day_cap'], $r['tier_cap']), 0) ?>)</small></td></tr>
                        <tr><td>กำไรก่อนส่วนลด/ของแถม</td><td class="sroi-calc num" <?= $tip('E19') ?>><?= $money($r['E19']) ?></td></tr>
                        <tr><td>Margin ก่อนส่วนลด/ของแถม</td><td class="sroi-calc num" <?= $tip('E20') ?>><?= sroiPct($r['E20']) ?></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="col-lg-6">
                <table class="sroi-table">
                    <thead><tr><th colspan="2">03&nbsp; รายละเอียดต้นทุน (บาท)</th></tr></thead>
                    <tbody>
                        <?php // ช่องในตารางนี้ส่งไปพร้อมฟอร์ม (form="sroiForm") : ว่าง = คำนวณอัตโนมัติ
                        $H = $r['H'];
                        foreach (SROI_COSTS as $k => $label): $ov = $r['inputs']['overrides'][$k] ?? null; ?>
                            <tr>
                                <td><?= $label ?><?= $ov !== null ? ' <small class="text-primary">(แก้เอง)</small>' : ($k === 'utilities' ? ' <small class="text-muted">– ' . htmlspecialchars($r['inputs']['time_slot']) . '</small>' : '') ?></td>
                                <td class="sroi-in sroi-cost" <?= $tip("c_$k", false) ?>><input type="number" min="0" step="0.01" form="sroiForm" name="overrides[<?= $k ?>]" value="<?= $ov === null ? '' : rtrim(rtrim(number_format($ov, 2, '.', ''), '0'), '.') ?>" placeholder="<?= $money($H[$k]) ?>"></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr><td>ต้นทุนพิเศษ</td><td class="sroi-calc num" <?= $tip('extra') ?>><?= $money($H['extra']) ?></td></tr>
                        <?php if ($r['ledger_cost'] > 0): ?>
                            <tr class="sroi-sub"><td>&nbsp;&nbsp;↳ รายจ่ายที่บันทึกในบัญชีงาน</td><td class="num" data-k="ledger_cost"><?= $money($r['ledger_cost']) ?></td></tr>
                        <?php endif; ?>
                        <tr class="sroi-total"><td>รวมต้นทุน</td><td class="num" <?= $tip('H20') ?>><?= $money($r['H20']) ?></td></tr>
                        <tr><td>ต้นทุนฐานไม่รวม % รายได้/ของแถม</td><td class="sroi-calc num" <?= $tip('H21') ?>><?= $money($r['H21']) ?></td></tr>
                        <?php if ($r['ledger_income'] > 0): ?>
                            <tr class="sroi-sub"><td>รายรับเพิ่มในบัญชีงาน (รวมในราคาขาย)</td><td class="num" data-k="ledger_income"><?= $money($r['ledger_income']) ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}

/** CSS ของชีท (ใช้ทั้งใน finance.php และ roi_calculator.php) */
function sroiStyles(): void
{
    ?>
    <style>
        .sroi-sheet { font-family: Carlito, Calibri, 'Sarabun', 'Segoe UI', sans-serif; }
        .sroi-title { background: #17354A; color: #fff; font-weight: 700; letter-spacing: .5px; padding: 8px 14px; border-radius: 6px 6px 0 0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
        .sroi-title small { font-weight: 400; opacity: .8; }
        .sroi-body { background: #fff; border: 1px solid #d0d7de; border-top: 0; border-radius: 0 0 6px 6px; padding: 14px; }
        .sroi-table { width: 100%; border-collapse: collapse; font-size: 14px; background: #fff; }
        .sroi-table th, .sroi-table td { border: 1px solid #9aa5b1; padding: 3px 8px; vertical-align: middle; }
        .sroi-table thead th { background: #FFC000; color: #000; font-weight: 700; }
        .sroi-table td.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .sroi-in { background: #DCEFFC !important; padding: 0 !important; width: 48%; }
        .sroi-in input, .sroi-in select { width: 100%; border: 0; background: transparent; padding: 3px 8px; font: inherit; text-align: right; }
        .sroi-in select, .sroi-in input[type=text] { text-align: left; }
        .sroi-in input:focus, .sroi-in select:focus { outline: 2px solid #0d6efd; background: #fff; }
        .sroi-in input:disabled, .sroi-in select:disabled { color: #333; opacity: 1; }
        .sroi-cost input::placeholder { color: #222; opacity: 1; }
        .sroi-cost input:not(:placeholder-shown) { color: #0a58ca; font-weight: 700; }
        td[data-tip] { position: relative; cursor: help; }
        td[data-tip]:hover::after, td[data-tip]:focus::after {
            content: attr(data-tip); position: absolute; right: 0; top: 100%; z-index: 30; width: max-content; max-width: min(440px, 85vw);
            white-space: pre-wrap; text-align: left; font-weight: 400; font-size: 13px; line-height: 1.5; color: #fff; background: #17354A;
            border-radius: 6px; padding: 8px 12px; box-shadow: 0 4px 14px rgba(0,0,0,.25); pointer-events: none; }
        /* สูตรที่ใช้ช่องด้านล่างตัวเอง: วางคำอธิบายไว้ด้านขวา ไม่ให้บังช่องที่ไฮไลต์ */
        @media (min-width: 992px) {
            td[data-k="E16"]:hover::after, td[data-k="E16"]:focus::after, td[data-k="E18"]:hover::after, td[data-k="E18"]:focus::after {
                right: auto; left: calc(100% + 8px); top: 0; max-width: min(360px, 26vw); }
        }
        .sroi-table td.sroi-hl { background: #FFE066 !important; box-shadow: inset 0 0 0 2px #E8590C; }
        summary.sroi-hl { background: #FFE066; box-shadow: inset 0 0 0 2px #E8590C; }
        @media print {
            td[data-tip]::after { display: none; }
            .sroi-table td.sroi-hl, summary.sroi-hl { box-shadow: none; }
        }
        .sroi-calc { background: #E6F0E8 !important; }
        .sroi-sub td { font-size: 12px; color: #555; background: #fafafa; }
        .sroi-total td { background: #17354A !important; color: #fff; font-weight: 700; }
        .sroi-foot { font-size: 12px; color: #666; margin-top: 4px; min-height: 18px; }
        .sroi-status { border-radius: 6px; padding: 10px 14px; margin-bottom: 12px; border: 1px solid transparent; }
        .sroi-card { display: flex; flex-wrap: wrap; align-items: stretch; margin-bottom: 12px; border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden; }
        .sroi-card > .sroi-status { flex: 1 1 240px; margin: 0; border: 0; border-radius: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .sroi-status-label { font-size: 12px; opacity: .8; }
        .sroi-status-text { font-size: 22px; font-weight: 700; line-height: 1.3; }
        .sroi-guide { margin-top: 8px; padding-top: 6px; border-top: 1px solid rgba(0,0,0,.15); font-size: 13px; }
        .sroi-reasons { margin: 4px 0 0; padding-left: 18px; font-size: 13px; }
        .sroi-st-ok    { background: #d1e7dd; color: #0f5132; border-color: #a3cfbb; }
        .sroi-st-gm    { background: #cff4fc; color: #055160; border-color: #9eeaf9; }
        .sroi-st-board { background: #ffe5d0; color: #8a3b00; border-color: #fecba1; }
        .sroi-st-wait  { background: #fff3cd; color: #664d03; border-color: #ffe69c; }
        .sroi-st-no    { background: #f8d7da; color: #842029; border-color: #f1aeb5; }
        .sroi-st-none  { background: #f1f3f5; color: #495057; border-color: #dee2e6; }
        .sroi-grid { font-size: 12px; }
        .sroi-grid td.sroi-in { width: auto; }
        .sroi-grid td.sroi-in input { min-width: 60px; }
        .sroi-power { display: flex; align-items: center; gap: 10px; margin: 4px 0; font-size: 22px; }
        .sroi-power-bar { flex: 1; height: 18px; background: rgba(0,0,0,.12); border-radius: 9px; overflow: hidden; }
        .sroi-power-bar span { display: block; height: 100%; background: currentColor; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .sroi-result.loading { opacity: .55; transition: opacity .15s; }
        @media print { .sroi-in input, .sroi-in select { appearance: none; } }
    </style>
    <?php
}

/** JS: เปลี่ยนค่าแล้วคำนวณ (และบันทึก ถ้า autosave) ผ่าน api/sales_roi.php */
function sroiScript(bool $autosave): void
{
    ?>
    <script>
    (function () {
        const form = document.getElementById('sroiForm');
        if (!form) return;
        const action = <?= $autosave ? "'save'" : "'calc'" ?>;
        let timer = null, seq = 0;

        const isCost = el => el && el.form === form && el.name && el.name.startsWith('overrides[');
        const readonly = !!form.querySelector('[name=time_slot]')?.disabled;
        function lockCosts() { if (readonly) document.querySelectorAll('#sroiResult input').forEach(i => i.disabled = true); }
        // วาดผลใหม่โดยไม่ให้หลุดจากช่องต้นทุนที่กำลังพิมพ์
        function paint(html) {
            const cur = document.getElementById('sroiResult');
            if (!cur) return;
            const a = document.activeElement;
            const keep = isCost(a) ? { name: a.name, value: a.value, dirty: a.value !== a.defaultValue } : null;
            cur.outerHTML = html;
            lockCosts();
            markUses(document.querySelector('#sroiResult td[data-uses]:hover'));
            if (!keep) return;
            const el = [...form.elements].find(e => e.name === keep.name);
            if (!el) return;
            el.focus();
            if (keep.dirty && el.value !== keep.value) {
                el.value = keep.value;
                el.addEventListener('blur', () => send(), { once: true });
            }
        }
        lockCosts();

        // ชี้ (หรือโฟกัส) ช่องใน 02 แล้วไฮไลต์ช่องที่ใช้คำนวณ
        let marked = null;
        function markUses(td) {
            const act = document.activeElement;
            td = td || (act && act.matches('td[data-uses]') ? act : null);
            if (td === marked) return;
            marked = td;
            document.querySelectorAll('.sroi-hl').forEach(el => el.classList.remove('sroi-hl'));
            if (!td) return;
            td.dataset.uses.split(' ').filter(Boolean).forEach(key => {
                const sel = key.startsWith('f:') ? '[name="' + key.slice(2) + '"]' : '#sroiResult [data-k="' + key + '"]';
                document.querySelectorAll(sel).forEach(el => {
                    const shut = el.closest('details:not([open])');   // อยู่ในส่วนที่พับไว้ ไฮไลต์หัวข้อแทน
                    const box = shut ? shut.querySelector('summary') : el.closest('.sroi-table td');
                    if (box) box.classList.add('sroi-hl');
                });
            });
        }
        const usesCell = e => e.target.closest ? e.target.closest('td[data-uses]') : null;
        document.addEventListener('mouseover', e => markUses(usesCell(e)));
        document.addEventListener('focusin', e => markUses(usesCell(e)));
        document.addEventListener('focusout', () => setTimeout(() => markUses(document.querySelector('td[data-uses]:hover'))));
        document.documentElement.addEventListener('mouseleave', () => markUses(null));

        document.addEventListener('change', e => {
            if (isCost(e.target) && !form.contains(e.target)) { clearTimeout(timer); timer = setTimeout(send, 150); }
        });

        // จำนวนแขก: เลือกหน่วยคน/โต๊ะ (เปลี่ยนหน่วยแล้วแปลงตัวเลขให้)
        const unit = form.querySelector('[name=guest_unit]');
        if (unit) {
            const guests = form.querySelector('[name=guests]'), per = +unit.dataset.perTable;
            const hint = () => { document.getElementById('sroiGuestHint').textContent =
                unit.value === 'table' ? '(1 โต๊ะ = ' + per + ' คน → ' + (guests.value * per).toLocaleString() + ' คน)' : ''; };
            unit.addEventListener('change', () => {
                if (guests.value !== '') guests.value = unit.value === 'table' ? Math.ceil(guests.value / per) : guests.value * per;
                hint();
            });
            guests.addEventListener('input', hint);
            hint();
        }

        function send() {
            const fd = new FormData(form);
            const my = ++seq;
            const box = document.getElementById('sroiResult');
            if (box) box.classList.add('loading');
            const state = document.getElementById('sroiSaveState');
            if (action === 'save' && state) state.innerHTML = '<span class="spinner-border spinner-border-sm"></span> กำลังบันทึก…';
            fetch('api/sales_roi.php?action=' + action, { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    if (my !== seq) return; // มีคำขอใหม่กว่าแล้ว
                    if (!d.ok) {
                        if (state) state.innerHTML = '<span class="text-danger">' + (d.message || 'บันทึกไม่สำเร็จ') + '</span>';
                        if (box) box.classList.remove('loading');
                        return;
                    }
                    paint(d.html);
                    if (state && d.saved_text) state.innerHTML = d.saved_text;
                })
                .catch(() => { if (state) state.innerHTML = '<span class="text-danger">เชื่อมต่อไม่ได้</span>'; });
        }
        form.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(send, 500); });
        form.addEventListener('change', () => { clearTimeout(timer); timer = setTimeout(send, 150); });
        // แพ็กเกจย่อย/ค่าใช้จ่ายเพิ่มเติม: เพิ่ม/ลบบรรทัด (บันทึกเมื่อกรอกข้อมูลในบรรทัด)
        form.addEventListener('click', e => {
            const add = e.target.closest('[data-row-add]'), del = e.target.closest('[data-row-del]');
            if (add) {
                if (form.querySelectorAll('tr[data-extra]').length >= <?= SROI_EXTRA_MAX ?>) return;
                const type = add.dataset.rowAdd, box = add.closest('[data-addon-table]');
                const used = [...form.elements].map(i => (i.name || '').match('^addons\\[' + type + '(\\d*)\\]')).filter(Boolean).map(x => +x[1] || 1);
                const body = box.querySelector('tbody');
                body.insertAdjacentHTML('beforeend', box.querySelector('[data-row-tpl="' + type + '"]').innerHTML.replaceAll('__N__', Math.max(0, ...used) + 1));
                body.lastElementChild.querySelector('[name$="[name]"]').focus();
            } else if (del) {
                del.closest('tr').remove();
                form.dispatchEvent(new Event('change'));   // คำนวณ/บันทึกใหม่
            }
        });
        // ให้หน้าอื่นสั่งคำนวณใหม่ได้ (เช่น หลังเพิ่ม/ลบรายการบัญชี)
        window.sroiRecalc = function () { fetch('api/sales_roi.php?action=calc', { method: 'POST', body: new FormData(form) })
            .then(r => r.json()).then(d => { if (d.ok) paint(d.html); }); };
    })();
    </script>
    <?php
}

/** ฟอร์ม "ROI ตามจริง" สำหรับฝ่ายบัญชี */
function sroiRenderActualForm(array $actual, int $function_id, bool $can_edit): void
{
    $dis = $can_edit ? '' : 'disabled';
    ?>
    <form id="sroiActualForm" class="mt-3" autocomplete="off">
        <input type="hidden" name="function_id" value="<?= $function_id ?>">
        <table class="sroi-table" style="max-width:560px">
            <thead><tr><th colspan="2">ROI ตามจริง — บัญชีกรอกตัวเลขจริงหลังจบงาน</th></tr></thead>
            <tbody>
            <?php foreach (SROI_ACTUAL_FIELDS as $k => $label): $v = $actual['values'][$k] ?? null; ?>
                <tr><td><?= $label ?></td><td class="sroi-in"><input type="number" name="<?= $k ?>" min="0" step="0.01" value="<?= $v === null ? '' : htmlspecialchars(number_format($v, 2, '.', '')) ?>" <?= $dis ?>></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div id="sroiActualSummary" class="mt-2">
            <?php if ($actual['done']): ?>
                ต้นทุนจริง <strong><?= number_format($actual['cost'], 2) ?></strong> · กำไรจริง <strong><?= number_format($actual['profit'], 2) ?></strong>
                · Margin <strong><?= sroiPct($actual['margin']) ?></strong> · ROI ตามจริง <strong><?= sroiPct($actual['roi']) ?></strong>
                · ค่าพลังจริง <strong><?= (int) $actual['score'] ?>/100</strong>
            <?php else: ?>
                <span class="text-muted">รอกรอกรายได้สุทธิจริงและต้นทุนอย่างน้อย 1 รายการ</span>
            <?php endif; ?>
        </div>
        <?php if ($can_edit): ?><button type="submit" class="btn btn-primary btn-sm mt-2"><i class="bi bi-save"></i> บันทึกตัวเลขจริง</button> <span id="sroiActualState" class="small text-danger"></span><?php endif; ?>
    </form>
    <script>
    document.getElementById('sroiActualForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        fetch('api/sales_roi.php?action=save_actual', { method: 'POST', body: new FormData(this) })
            .then(r => r.json())
            .then(d => { if (d.ok) location.reload(); else document.getElementById('sroiActualState').textContent = d.message || 'บันทึกไม่สำเร็จ'; })
            .catch(() => { document.getElementById('sroiActualState').textContent = 'เชื่อมต่อไม่ได้'; });
    });
    </script>
    <?php
}
