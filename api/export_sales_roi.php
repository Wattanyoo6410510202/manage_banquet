<?php
// api/export_sales_roi.php
// ผล Sales ROI ที่คำนวณแล้วของทุกงาน EO (สูตรเดียวกับหน้าบัญชีงาน finance.php) ให้ manage_dashboard ดึงไปแสดง
// ยืนยันตัวตนด้วยกุญแจเดียวกับ export_all.php (header X-API-Key)
// ส่งเฉพาะงานที่เลือกแพ็กเกจแล้ว (คำนวณได้) — งานที่ไม่อยู่ในผลลัพธ์ = ยังไม่ได้กรอก Sales ROI
error_reporting(E_ALL);
ini_set('display_errors', 0);
set_time_limit(120);

include "../config.php";
include_once __DIR__ . '/../includes/export_auth.php';
include_once __DIR__ . '/../includes/roi_policy.php';
include_once __DIR__ . '/../includes/sales_roi.php';
header('Content-Type: application/json; charset=utf-8');

export_require_key();

if (!sroiReady($conn)) {
    echo json_encode(['status' => 'success', 'ready' => false, 'events' => (object) []]);
    exit;
}

// ยอดบัญชีต่องาน (รายรับเพิ่ม ไม่นับมัดจำ / รายจ่าย) ดึงทีเดียว
$ledger = [];
$res = $conn->query("SELECT function_id, type, SUM(amount) AS s FROM function_finance WHERE function_id IS NOT NULL GROUP BY function_id, type");
while ($r = $res->fetch_assoc()) {
    $ledger[(int) $r['function_id']][$r['type']] = (float) $r['s'];
}

$r2 = fn($n) => round((float) $n, 2);
$r4 = fn($n) => round((float) $n, 4);
$events = [];
$res = $conn->query("SELECT id, quotation_id, pax, start_time, total_amount FROM functions");
while ($f = $res->fetch_assoc()) {
    $fid = (int) $f['id'];
    $sr = sroiEvaluateEvent($conn, $f, false, $ledger[$fid]['income'] ?? 0.0, $ledger[$fid]['cost'] ?? 0.0);
    if (!$sr || !$sr['ok']) continue;
    $in = $sr['inputs'];
    $events[$fid] = [
        'status' => $sr['status'], 'cls' => $sr['status_class'], 'reasons' => $sr['reasons'],
        'saved' => !empty($in['saved']), 'updated_by' => $in['updated_by'], 'updated_at' => $in['updated_at'],
        'in' => [
            'basis' => $in['price_basis'], 'package' => $sr['package']['name'], 'pkg_status' => $sr['package']['status'],
            'guests' => $in['guests'], 'day' => $in['day_type'], 'discount' => $r2($in['cash_discount_vat']),
            'room' => $sr['room']['name'] ?? null, 'nights' => $in['room_nights'], 'breakfasts' => $in['breakfasts'],
            'occupancy' => $r4($in['occupancy']), 'extra_cost' => $r2($in['extra_cost']), 'extra_income' => $r2($in['extra_income_vat']),
            'venue' => (bool) $in['venue_confirmed'], 'rate' => (bool) $in['rate_confirmed'], 'prior_min' => $r2($in['prior_min_price']),
        ],
        'E4' => $sr['E4'], 'E5' => $r2($sr['E5']), 'E6' => $r2($sr['E6']), 'E7' => $r2($sr['E7']), 'E8' => $r2($sr['E8']),
        'E9' => $r2($sr['E9']), 'E10' => $r2($sr['E10']), 'E11' => $r4($sr['E11']), 'E12' => $r4($sr['E12']),
        'E13' => $r4($sr['E13']), 'E14' => $r4($sr['E14']), 'E15' => $r2($sr['E15']), 'E16' => $r2($sr['E16']),
        'E18' => $r2($sr['E18']), 'E19' => $r2($sr['E19']), 'E20' => $r4($sr['E20']),
        'cap' => $r4(min($sr['day_cap'], $sr['tier_cap'])), 'pax_per_unit' => (int) $sr['package']['pax_per_unit'],
        'pkg_price' => $r2($sr['package_price_vat']), 'actual_price' => $r2($sr['ctx']['actual_gross_vat']),
        'H' => array_map($r2, $sr['H']), 'H20' => $r2($sr['H20']), 'H21' => $r2($sr['H21']),
        'ledger_cost' => $r2($sr['ledger_cost']), 'ledger_income' => $r2($sr['ledger_income']),
    ];
}

echo json_encode([
    'status' => 'success', 'ready' => true, 'exported_at' => date('c'),
    'cost_status' => sroiMaster($conn)['s']['cost_status'],
    'events' => (object) $events,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
