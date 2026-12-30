<?php
/**
 * ส่งออกเฉพาะ Sales ROI ของงาน: export_roi.php?id=|quote_id=&format=xlsx|pdf
 */
include "config.php";
include_once __DIR__ . '/includes/roi_policy.php';
include_once __DIR__ . '/includes/sales_roi_export.php';

$role = strtolower($_SESSION['role'] ?? '');
$id = intval($_GET['id'] ?? 0);
$quote_id = $id > 0 ? 0 : intval($_GET['quote_id'] ?? 0);
$is_quote = $quote_id > 0;

// สิทธิ์เดียวกับ finance.php: ต้องล็อกอิน และโหมดใบเสนอราคาเฉพาะ admin / staff / บัญชี
if ($role === '' || ($is_quote && !in_array($role, ['admin', 'staff', 'account', 'accounting'], true))) {
    http_response_code(403);
    exit('ไม่มีสิทธิ์เข้าถึง');
}

if ($is_quote) {
    $data = db_query($conn, "SELECT q.*, cust.cust_name FROM quotations q LEFT JOIN customers cust ON q.customer_id = cust.id WHERE q.id = ?", "i", $quote_id)->fetch_assoc();
    if ($data) {
        // ชื่อฟิลด์ให้ตรงกับฝั่ง EO เหมือน finance.php
        $data['function_name'] = $data['event_name'] ?? '';
        $data['function_code'] = $data['quote_no'] ?? '';
        $data['pax']           = 0;
        $data['total_amount']  = $data['grand_total'] ?? 0;
        $data['start_time']    = !empty($data['event_date']) ? $data['event_date'] . ' 00:00:00' : null;
    }
} else {
    $data = db_query($conn, "SELECT f.*, cust.cust_name, r.room_name FROM functions f LEFT JOIN customers cust ON f.customer_id = cust.id
                             LEFT JOIN meeting_rooms r ON f.room_id = r.id WHERE f.id = ?", "i", $id)->fetch_assoc();
}
if (!$data) {
    http_response_code(404);
    exit('ไม่พบข้อมูลงานนี้');
}

$ledger = sroiLedgerTotals($conn, $id, $quote_id);
$sroi = sroiEvaluateEvent($conn, $data, $is_quote, $ledger['income'], $ledger['cost']);
if (!$sroi) exit('ยังไม่ได้สร้างตาราง Sales ROI (ให้ Admin กดอัพเดทฐานข้อมูล)');

if (($_GET['format'] ?? '') === 'xlsx') {
    sroiExportXlsx($sroi, $data, $is_quote)->download(sroiExportFilename($data, 'xlsx'));
} else {
    sroiExportPdfPage($sroi, $data, $is_quote);
}
