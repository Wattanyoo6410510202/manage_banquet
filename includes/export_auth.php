<?php
// กุญแจของ API ส่งออกข้อมูล (export_all.php, export_sales_roi.php) — เรียกจากฝั่งเซิร์ฟเวอร์ของเว็บปลายทางเท่านั้น
if (!defined('EXPORT_ALL_KEY')) {
    define('EXPORT_ALL_KEY', '63b15a505dcd53139466cd99dcd57b7812a5e473b6987ef7');
}

/** ตรวจกุญแจจาก header X-API-Key (หรือ ?key=) ไม่ผ่าน = ตอบ 401 แล้วจบ */
function export_require_key(): void
{
    $provided = $_SERVER['HTTP_X_API_KEY'] ?? ($_REQUEST['key'] ?? '');
    if (!is_string($provided) || $provided === '' || !hash_equals(EXPORT_ALL_KEY, $provided)) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'unauthorized']);
        exit;
    }
}
