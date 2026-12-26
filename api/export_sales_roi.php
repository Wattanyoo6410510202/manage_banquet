<?php
// api/export_sales_roi.php — Sales ROI ให้ manage_dashboard (สูตรเดียวกับหน้าบัญชีงาน finance.php)
// ยืนยันตัวตนด้วยกุญแจเดียวกับ export_all.php (header X-API-Key)
//   (ไม่ระบุ action)  ผล ROI ของทุกงาน EO ที่เลือกแพ็กเกจแล้ว — งานที่ไม่อยู่ในผลลัพธ์ = ยังไม่ได้กรอก Sales ROI
//   ?action=master    ข้อมูลหลัก (แพ็กเกจ / ห้องแถม / ช่วงเวลา) สำหรับฟอร์มเครื่องคำนวณ
//   ?action=calc&...  คำนวณจากค่าที่ส่งมา (ชื่อพารามิเตอร์เดียวกับฟอร์มใน finance.php) ไม่บันทึก
error_reporting(E_ALL);
ini_set('display_errors', 0);
set_time_limit(120);

include "../config.php";
include_once __DIR__ . '/../includes/export_auth.php';
include_once __DIR__ . '/../includes/roi_policy.php';
include_once __DIR__ . '/../includes/sales_roi.php';
header('Content-Type: application/json; charset=utf-8');

export_require_key();

function sroiOut(array $d): void
{
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!sroiReady($conn)) {
    sroiOut(['status' => 'success', 'ready' => false, 'events' => (object) []]);
}

$action = $_GET['action'] ?? '';
$m = sroiMaster($conn);

if ($action === 'master') {
    $pk = [];
    foreach ($m['packages'] as $p) {
        if (!$p['is_active']) continue;
        $pk[] = ['id' => (int) $p['id'], 'name' => $p['name'], 'type' => $p['event_type'], 'category' => $p['category'], 'pax_per_unit' => (int) $p['pax_per_unit'],
            'min_pax' => (int) $p['min_pax'], 'max_pax' => (int) $p['max_pax'], 'status' => $p['status']];
    }
    $rooms = array_values(array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'incremental' => round($r['incremental'], 2)], $m['rooms']));
    sroiOut(['status' => 'success', 'ready' => true, 'packages' => $pk, 'rooms' => $rooms, 'day_types' => SROI_TIME_SLOTS, 'time_slots' => SROI_TIME_SLOTS,
        'cost_status' => $m['s']['cost_status']]);
}

if ($action === 'calc') {
    $in = sroiNormalizeInputs($_GET);
    $in['price_basis'] = 'package';   // เครื่องคำนวณไม่ผูกกับงานจริง จึงใช้ราคาตามแพ็กเกจเสมอ
    $sr = sroiCalculate($m, $in);
    if (!$sr['ok']) sroiOut(['status' => 'success', 'ready' => true, 'ok' => false, 'message' => $sr['status']]);
    sroiOut(['status' => 'success', 'ready' => true, 'ok' => true, 'result' => sroiExportShape($sr)]);
}

// ผล ROI ของทุกงาน EO
$ledger = [];
$res = $conn->query("SELECT function_id, type, SUM(amount) AS s FROM function_finance WHERE function_id IS NOT NULL GROUP BY function_id, type");
while ($r = $res->fetch_assoc()) {
    $ledger[(int) $r['function_id']][$r['type']] = (float) $r['s'];
}
$events = [];
$res = $conn->query("SELECT id, quotation_id, pax, start_time, end_time, total_amount FROM functions");
while ($f = $res->fetch_assoc()) {
    $fid = (int) $f['id'];
    $sr = sroiEvaluateEvent($conn, $f, false, $ledger[$fid]['income'] ?? 0.0, $ledger[$fid]['cost'] ?? 0.0);
    if ($sr && $sr['ok']) $events[$fid] = sroiExportShape($sr);
}
sroiOut(['status' => 'success', 'ready' => true, 'exported_at' => date('c'), 'cost_status' => $m['s']['cost_status'], 'events' => (object) $events]);
