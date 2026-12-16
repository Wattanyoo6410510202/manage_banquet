<?php
/**
 * ระบบ ROI ใหม่ ตามไฟล์ Hotel_S_Banquet_ROI.xlsx
 *
 *   ROI ต่องาน     = กำไรจากงาน ÷ ต้นทุนรวม × 100
 *   Profit Margin = กำไรจากงาน ÷ รายได้สุทธิ (หลังส่วนลด ไม่รวม VAT) × 100
 *   เช่น ขาย 100,000 ต้นทุน 60,000 กำไร 40,000 → ROI 66.67% / Margin 40%
 *
 * ไม่มีค่าบริหาร 3% และไม่แยก ROI ก่อน/หลังอนุมัติแบบระบบเดิมแล้ว
 * ต้นทุนคงที่จัดสรร/เผื่อ ให้คีย์เป็นรายจ่ายในบัญชีงานแทน
 */

if (defined('ROI_POLICY_LOADED')) return;
define('ROI_POLICY_LOADED', true);

const ROI_VAT_RATE = 0.07;

// ── 01 Policy: เป้าหมาย / ขั้นต่ำทั่วไป ──
const ROI_TARGET_MARGIN  = 0.40; // Margin 40% = ROI 66.67%
const ROI_MINIMUM_MARGIN = 0.35; // Margin 35% = ROI 53.85%

/** แปลง Margin → ROI (ROI = m / (1 - m)) */
function roiFromMargin(float $margin): float
{
    return $margin >= 1 ? 0 : $margin / (1 - $margin);
}

/**
 * ตารางเกณฑ์อนุมัติการขาย (ตาม Profit Margin หลังส่วนลด)
 * [เกรด, margin ขั้นต่ำของเกรด, อำนาจอนุมัติ, สี bootstrap, สี hex]
 */
function roiGradeTable(): array
{
    return [
        ['A+', 0.45, 'ฝ่ายขาย',                'success',   '#198754'],
        ['A',  0.40, 'ฝ่ายขาย',                'success',   '#198754'],
        ['B',  0.35, 'ฝ่ายขาย',                'primary',   '#0d6efd'],
        ['C',  0.30, 'ผู้จัดการโรงแรม',          'warning',   '#b58105'],
        ['D',  0.25, 'กรรมการ',                'danger',    '#fd7e14'],
        ['F',  -INF, 'ห้ามขายตามนโยบายปกติ',     'danger',    '#dc3545'],
    ];
}

/** หาเกรดจาก Margin หลังส่วนลด */
function roiGrade(float $margin): array
{
    foreach (roiGradeTable() as [$grade, $min, $authority, $cls, $hex]) {
        if ($margin >= $min) {
            return ['grade' => $grade, 'authority' => $authority, 'class' => $cls, 'color' => $hex, 'min_margin' => $min];
        }
    }
    return ['grade' => 'F', 'authority' => 'ห้ามขายตามนโยบายปกติ', 'class' => 'danger', 'color' => '#dc3545', 'min_margin' => -INF];
}

/**
 * 02 ROI Standard: เป้าหมาย/ขั้นต่ำแยกตามประเภทงาน
 * key => [ชื่อ, Margin เป้า, Margin ขั้นต่ำฝ่ายขาย, คำค้นที่ใช้จับคู่กับ function_types.type_name]
 */
function roiEventCategories(): array
{
    return [
        'room_only'  => ['เช่าห้องประชุมอย่างเดียว',        0.60, 0.50, ['เช่าห้อง', 'room only']],
        'half_day'   => ['ประชุมครึ่งวัน + Coffee Break',   0.50, 0.40, ['ครึ่งวัน', 'half day']],
        'full_day'   => ['ประชุมเต็มวัน + อาหาร',           0.45, 0.40, ['เต็มวัน', 'full day', 'ประชุม', 'สัมมนา', 'แถลงข่าว', 'meeting']],
        'seminar_rm' => ['งานสัมมนาพร้อมห้องพัก',           0.40, 0.35, ['ห้องพัก']],
        'buffet'     => ['งานเลี้ยงบุฟเฟต์',                0.40, 0.35, ['บุฟเฟต์', 'buffet']],
        'chinese'    => ['งานเลี้ยงโต๊ะจีน',                0.40, 0.35, ['โต๊ะจีน']],
        'wedding'    => ['งานแต่งงาน',                     0.45, 0.40, ['แต่ง', 'สมรส', 'wedding']],
        'staff'      => ['งานเลี้ยงบริษัท / Staff Party',   0.40, 0.35, ['พนักงาน', 'บริษัท', 'staff']],
        'government' => ['งานราชการ / หน่วยงานรัฐ',         0.35, 0.35, ['ราชการ', 'รัฐ']],
        'party'      => ['งานเลี้ยงรุ่น / งานสังสรรค์',       0.40, 0.35, ['สังสรรค์', 'เลี้ยงรุ่น', 'วันเกิด']],
        'thai_set'   => ['ไทยเซ็ต',                        0.40, 0.35, ['ไทยเซ็ต', 'thai-set', 'thai set']],
        'lunch_box'  => ['ข้าวกล่อง',                      0.40, 0.35, ['ข้าวกล่อง']],
    ];
}

/**
 * จับคู่ประเภทงานในระบบ → หมวด ROI
 * ไม่เจอหมวดไหน ใช้เกณฑ์ทั่วไป (เป้า 40% / ขั้นต่ำ 35%)
 */
function roiCategoryFor(?string $type_name): array
{
    $t = mb_strtolower(trim((string) $type_name));
    if ($t !== '') {
        foreach (roiEventCategories() as $key => [$name, $target, $min, $keywords]) {
            foreach ($keywords as $kw) {
                if (mb_strpos($t, mb_strtolower($kw)) !== false) {
                    return ['key' => $key, 'name' => $name, 'target_margin' => $target, 'min_margin' => $min];
                }
            }
        }
    }
    return ['key' => 'general', 'name' => 'เกณฑ์ทั่วไป', 'target_margin' => ROI_TARGET_MARGIN, 'min_margin' => ROI_MINIMUM_MARGIN];
}

/**
 * 08 Approval: เพดานส่วนลด + ของแถม ตาม Margin ก่อนให้ส่วนลด
 * [margin ก่อนลดขั้นต่ำ, เพดาน % ของยอดก่อนลด]
 */
function roiDiscountCapTable(): array
{
    return [[0.55, 0.10], [0.50, 0.08], [0.45, 0.05], [0.40, 0.03], [0.35, 0.01], [-INF, 0.0]];
}

function roiDiscountCap(float $pre_discount_margin): float
{
    foreach (roiDiscountCapTable() as [$min, $cap]) {
        if ($pre_discount_margin >= $min) return $cap;
    }
    return 0.0;
}

/** เพดานส่วนลดตามช่วงวัน (08 Approval) */
function roiDayCaps(): array
{
    return ['weekday' => ['ธรรมดา (จันทร์–พฤหัส)', 0.10], 'weekend' => ['ศุกร์–อาทิตย์', 0.05], 'special' => ['วันพิเศษ', 0.03]];
}

/** 03 Minimum Sales: ยอดขั้นต่ำตามช่วงเวลา [ช่วงเวลา => [จ–พฤ, ศ–อา, วันพิเศษ]] */
function roiMinimumSales(): array
{
    return [
        'ครึ่งวันเช้า' => [15000, 20000, 30000],
        'ครึ่งวันบ่าย' => [15000, 25000, 35000],
        'เต็มวัน'     => [30000, 45000, 60000],
        'เย็น'        => [40000, 60000, 80000],
        'เหมาทั้งวัน'  => [60000, 90000, 120000],
    ];
}

/**
 * หายอดรายได้ฐานของงาน (ไม่รวม VAT) จากใบเสนอราคาที่ผูกไว้
 * คืน [ยอดก่อนลด, ส่วนลด, ยอดสุทธิหลังลด] ทั้งหมดไม่รวม VAT
 *
 * - ใบเสนอราคา: ใช้ grand_total - vat และ discount ของใบนั้นตรงๆ
 * - EO ที่มาจากใบเสนอราคา: ใช้สัดส่วน VAT/ส่วนลดของใบเสนอราคานั้นกับมูลค่างาน
 * - EO ที่ไม่มีใบเสนอราคา: ถือว่ามูลค่างานรวม VAT 7% แล้ว และไม่มีส่วนลด
 */
function roiRevenueBase(mysqli $conn, array $data, bool $is_quote): array
{
    $price = (float) ($data['total_amount'] ?? 0);
    $q = null;
    if ($is_quote) {
        $q = $data;
    } elseif (!empty($data['quotation_id'])) {
        $res = $conn->query("SELECT grand_total, vat, discount FROM quotations WHERE id = " . intval($data['quotation_id']));
        $q = $res ? $res->fetch_assoc() : null;
    }

    if ($q && (float) ($q['grand_total'] ?? 0) > 0) {
        $grand = (float) $q['grand_total'];
        $ratio = $price / $grand; // มูลค่างานอาจถูกแก้ต่างจากใบเสนอราคา
        $net = ($grand - (float) ($q['vat'] ?? 0)) * $ratio;
        $discount = (float) ($q['discount'] ?? 0) * $ratio;
    } else {
        $net = $price / (1 + ROI_VAT_RATE);
        $discount = 0.0;
    }
    return ['gross' => $net + $discount, 'discount' => $discount, 'net' => $net];
}

/**
 * คำนวณ ROI ของงานตามนโยบายใหม่
 *
 * @param float  $gross      ยอดก่อนลด (ไม่รวม VAT)
 * @param float  $discount   ส่วนลดเงินสด
 * @param float  $extra_income รายรับเพิ่มเติมที่คีย์ในบัญชี (ไม่รวมเงินมัดจำ เพราะมัดจำเป็นการชำระค่างานเดิม)
 * @param float  $total_cost ต้นทุนรวม (รายจ่ายที่คีย์ในบัญชี)
 * @param string|null $type_name ประเภทงาน ใช้หาเป้า/ขั้นต่ำ
 */
function roiEvaluate(float $gross, float $discount, float $extra_income, float $total_cost, ?string $type_name = null): array
{
    $net_revenue = $gross - $discount + $extra_income;
    $profit      = $net_revenue - $total_cost;
    $has_cost    = $total_cost > 0;

    $margin = $net_revenue > 0 ? $profit / $net_revenue : 0.0;
    $roi    = $has_cost ? $profit / $total_cost : null;

    $gross_all = $gross + $extra_income;
    $pre_discount_margin = $gross_all > 0 ? ($gross_all - $total_cost) / $gross_all : 0.0;
    $cap_pct    = roiDiscountCap($pre_discount_margin);
    $cap_amount = $gross_all * $cap_pct;

    $cat   = roiCategoryFor($type_name);
    $grade = roiGrade($margin);
    // ราคาขั้นต่ำสุทธิที่ยังได้ Margin ขั้นต่ำตามประเภทงาน = ต้นทุน ÷ (1 - margin ขั้นต่ำ)
    $min_price = $has_cost ? $total_cost / (1 - $cat['min_margin']) : 0.0;

    if (!$has_cost) {
        $status = ['ยังไม่มีข้อมูลต้นทุน', 'secondary'];
    } elseif ($net_revenue <= 0) {
        $status = ['ตรวจข้อมูล', 'secondary'];
    } elseif ($margin < 0.25) {
        $status = ['ห้ามขาย', 'danger'];
    } elseif ($margin < 0.30) {
        $status = ['ขอกรรมการ', 'danger'];
    } elseif ($margin < $cat['min_margin'] || $discount > $cap_amount + 0.005) {
        $status = ['ขอ GM / ตรวจเงื่อนไข', 'warning'];
    } else {
        $status = ['ฝ่ายขายขายได้', 'success'];
    }

    return [
        'gross'               => $gross,
        'discount'            => $discount,
        'extra_income'        => $extra_income,
        'net_revenue'         => $net_revenue,
        'total_cost'          => $total_cost,
        'profit'              => $profit,
        'has_cost'            => $has_cost,
        'margin'              => $margin,               // สัดส่วน 0–1
        'roi'                 => $roi,                  // สัดส่วน หรือ null ถ้ายังไม่มีต้นทุน
        'margin_pct'          => $margin * 100,
        'roi_pct'             => $roi === null ? null : $roi * 100,
        'pre_discount_margin' => $pre_discount_margin,
        'discount_cap_pct'    => $cap_pct,
        'discount_cap_amount' => $cap_amount,
        'discount_ok'         => !$has_cost || $discount <= $cap_amount + 0.005,
        'category'            => $cat,
        'target_roi'          => roiFromMargin($cat['target_margin']),
        'min_roi'             => roiFromMargin($cat['min_margin']),
        'min_price'           => $min_price,
        'grade'               => $has_cost ? $grade : ['grade' => '-', 'authority' => '-', 'class' => 'secondary', 'color' => '#6c757d', 'min_margin' => null],
        'status'              => $status[0],
        'status_class'        => $status[1],
    ];
}

/** แสดง % (ROI null = '-') */
function roiPct(?float $ratio, int $dec = 2): string
{
    return $ratio === null ? '-' : number_format($ratio * 100, $dec) . '%';
}
