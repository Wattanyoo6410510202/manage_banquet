<?php
/**
 * Sales ROI Calculator API
 *   ?action=calc  คำนวณอย่างเดียว คืน HTML ส่วนผล (#sroiResult)
 *   ?action=save  บันทึกค่าช่องสีฟ้าของงาน (function_id หรือ quotation_id) แล้วคืน HTML ส่วนผล
 */
include "../config.php";
include_once __DIR__ . '/../includes/roi_policy.php';
include_once __DIR__ . '/../includes/sales_roi.php';

header('Content-Type: application/json; charset=utf-8');

function sroiReply(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$role = strtolower($_SESSION['role'] ?? '');
if ($role === '') {
    http_response_code(401);
    sroiReply(['ok' => false, 'message' => 'กรุณาเข้าสู่ระบบใหม่']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    sroiReply(['ok' => false, 'message' => 'ต้องเรียกด้วย POST']);
}
if (!sroiReady($conn)) {
    sroiReply(['ok' => false, 'message' => 'ยังไม่ได้อัพเดทฐานข้อมูล (ตั้งค่า → อัพเดทฐานข้อมูล)']);
}

$action       = $_GET['action'] ?? 'calc';
$function_id  = intval($_POST['function_id'] ?? 0);

// ตัวเลขจริงหลังจบงาน — เฉพาะบัญชี/Admin
if ($action === 'save_actual') {
    if (!in_array($role, ['admin', 'account', 'accounting'])) {
        http_response_code(403);
        sroiReply(['ok' => false, 'message' => 'บันทึกได้เฉพาะฝ่ายบัญชี / Admin']);
    }
    if ($function_id <= 0 || !db_query($conn, "SELECT id FROM functions WHERE id = ?", "i", $function_id)->fetch_assoc()) {
        sroiReply(['ok' => false, 'message' => 'ไม่พบงานนี้']);
    }
    if (!sroiSaveActual($conn, $function_id, $_POST, $_SESSION['user_name'] ?? $role)) {
        sroiReply(['ok' => false, 'message' => 'บันทึกไม่สำเร็จ: ' . $conn->error]);
    }
    sroiReply(['ok' => true]);
}
$quotation_id = $function_id > 0 ? 0 : intval($_POST['quotation_id'] ?? 0);
$in = sroiNormalizeInputs($_POST);

// ราคาจริงและยอดบัญชีของงาน (ถ้ามี)
$ctx = ['actual_gross_vat' => 0.0, 'ledger_income' => 0.0, 'ledger_cost' => 0.0];
$m = sroiMaster($conn);
$vat = (float) $m['s']['vat'];

if ($function_id > 0 || $quotation_id > 0) {
    if ($function_id > 0) {
        $data = db_query($conn, "SELECT id, quotation_id, total_amount FROM functions WHERE id = ?", "i", $function_id)->fetch_assoc();
        $is_quote = false;
    } else {
        $data = db_query($conn, "SELECT id, status, grand_total, vat, discount FROM quotations WHERE id = ?", "i", $quotation_id)->fetch_assoc();
        if ($data) $data['total_amount'] = $data['grand_total'];
        $is_quote = true;
    }
    if (!$data) sroiReply(['ok' => false, 'message' => 'ไม่พบงานนี้']);

    $rev = roiRevenueBase($conn, $data, $is_quote);
    $ledger = sroiLedgerTotals($conn, $function_id, $quotation_id);
    $ctx = [
        'actual_gross_vat' => $rev['gross'] * (1 + $vat),
        'ledger_income'    => $ledger['income'],
        'ledger_cost'      => $ledger['cost'],
    ];

    if ($action === 'save') {
        if (!in_array($role, ['admin', 'staff', 'gm', 'sale', 'manager', 'account', 'accounting'])) {
            http_response_code(403);
            sroiReply(['ok' => false, 'message' => 'ไม่มีสิทธิ์บันทึก']);
        }
        if ($is_quote) {
            $is_accounting = in_array($role, ['account', 'accounting']);
            $has_eo = db_query($conn, "SELECT id FROM functions WHERE quotation_id = ? AND status != 'Cancelled' LIMIT 1", "i", $quotation_id)->fetch_assoc();
            if ($has_eo || ($data['status'] === 'Approved' && !$is_accounting)) {
                sroiReply(['ok' => false, 'message' => 'ใบเสนอราคานี้ถูกล็อกแล้ว']);
            }
        }
        $user = $_SESSION['user_name'] ?? $role;
        if (!sroiSaveInputs($conn, $function_id, $quotation_id, $in, $user)) {
            sroiReply(['ok' => false, 'message' => 'บันทึกไม่สำเร็จ: ' . $conn->error]);
        }
    }
} elseif ($action === 'save') {
    sroiReply(['ok' => false, 'message' => 'ไม่ระบุงาน']);
}

$r = sroiCalculate($m, $in, $ctx);
$r['actual'] = sroiActual($conn, $function_id, $m['s']);
ob_start();
sroiRenderResult($r);
$html = ob_get_clean();

sroiReply([
    'ok'         => true,
    'html'       => $html,
    'status'     => $r['status'],
    'saved_text' => $action === 'save'
        ? '<i class="bi bi-check2"></i> บันทึกล่าสุด ' . htmlspecialchars($_SESSION['user_name'] ?? $role) . ' · ' . date('d/m/Y H:i')
        : null,
]);
