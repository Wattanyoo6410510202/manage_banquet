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

const SROI_DAY_TYPES  = ['ธรรมดา', 'วันหยุด', 'Peak'];
const SROI_CERTIFIED  = 'รับรองแล้ว';
const SROI_STATUSES   = ['ตรวจสอบ', 'รับรองแล้ว'];

/** ตาราง sroi_* ถูกสร้างแล้วหรือยัง (ยังไม่รัน migration = ยังไม่มี) */
function sroiReady(mysqli $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        $res = $conn->query("SHOW TABLES LIKE 'sroi_event_inputs'");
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

    return $m = ['s' => $s, 'settings' => $settings, 'packages' => $packages, 'rooms' => $rooms];
}

/** ช่วงวันจากวันจัดงาน: ศุกร์–อาทิตย์ = วันหยุด (ตามเกณฑ์เดิมของโรงแรม) */
function sroiDayTypeFor(?string $date): string
{
    if (empty($date)) return 'ธรรมดา';
    $dow = (int) date('N', strtotime($date));
    return $dow >= 5 ? 'วันหยุด' : 'ธรรมดา';
}

/** ค่าเริ่มต้นของช่องสีฟ้า (ตามค่าเริ่มต้นในไฟล์ Excel) */
function sroiBlankInputs(): array
{
    return [
        'price_basis'       => 'package',
        'package_id'        => null,
        'guests'            => 0,
        'day_type'          => 'ธรรมดา',
        'cash_discount_vat' => 0.0,
        'room_id'           => null,
        'room_nights'       => 0,
        'breakfasts'        => 0,
        'occupancy'         => 0.45,
        'extra_cost'        => 0.0,
        'extra_income_vat'  => 0.0,
        'venue_confirmed'   => 0,
        'rate_confirmed'    => 0,
        'prior_min_price'   => 0.0,
        'updated_by'        => null,
        'updated_at'        => null,
        'saved'             => false,
    ];
}

/** แปลงค่าจากฟอร์ม/DB ให้เป็นชนิดที่ถูกต้อง */
function sroiNormalizeInputs(array $in): array
{
    $b = sroiBlankInputs();
    $out = array_merge($b, array_intersect_key($in, $b));
    $out['price_basis']       = ($out['price_basis'] ?? '') === 'actual' ? 'actual' : 'package';
    $out['package_id']        = (int) ($out['package_id'] ?? 0) ?: null;
    $out['room_id']           = (int) ($out['room_id'] ?? 0) ?: null;
    $out['day_type']          = in_array($out['day_type'], SROI_DAY_TYPES, true) ? $out['day_type'] : 'ธรรมดา';
    foreach (['cash_discount_vat', 'occupancy', 'extra_cost', 'extra_income_vat', 'prior_min_price'] as $k) {
        $out[$k] = (float) $out[$k];
    }
    // จำนวนคน/ห้อง/มื้อ เก็บเป็นทศนิยมไว้ก่อน เพื่อให้สถานะจับ "ข้อมูลผิด" ได้เหมือน Excel
    foreach (['guests', 'room_nights', 'breakfasts'] as $k) {
        $out[$k] = (float) $out[$k];
    }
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

    if ($row) {
        $in = sroiNormalizeInputs($row);
        $in['updated_by'] = $row['updated_by'];
        $in['updated_at'] = $row['updated_at'];
        $in['saved'] = empty($row['borrowed']);
        $in['borrowed'] = !empty($row['borrowed']);
        return $in;
    }

    $vat = (float) (sroiMaster($conn)['s']['vat'] ?? 0.07);
    $in = sroiBlankInputs();
    $in['day_type'] = sroiDayTypeFor($data['start_time'] ?? null);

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
    $in = sroiNormalizeInputs($in);
    $fid = $function_id > 0 ? $function_id : null;
    $qid = $function_id > 0 ? null : ($quotation_id > 0 ? $quotation_id : null);
    if (!$fid && !$qid) return false;

    $guests = (int) round($in['guests']);
    $nights = (int) round($in['room_nights']);
    $bf     = (int) round($in['breakfasts']);

    $sql = "INSERT INTO sroi_event_inputs
              (function_id, quotation_id, price_basis, package_id, guests, day_type, cash_discount_vat, room_id,
               room_nights, breakfasts, occupancy, extra_cost, extra_income_vat, venue_confirmed, rate_confirmed,
               prior_min_price, updated_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
              price_basis = VALUES(price_basis), package_id = VALUES(package_id), guests = VALUES(guests),
              day_type = VALUES(day_type), cash_discount_vat = VALUES(cash_discount_vat), room_id = VALUES(room_id),
              room_nights = VALUES(room_nights), breakfasts = VALUES(breakfasts), occupancy = VALUES(occupancy),
              extra_cost = VALUES(extra_cost), extra_income_vat = VALUES(extra_income_vat),
              venue_confirmed = VALUES(venue_confirmed), rate_confirmed = VALUES(rate_confirmed),
              prior_min_price = VALUES(prior_min_price), updated_by = VALUES(updated_by)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param(
        "iisiisdiiidddiids",
        $fid, $qid, $in['price_basis'], $in['package_id'], $guests, $in['day_type'], $in['cash_discount_vat'],
        $in['room_id'], $nights, $bf, $in['occupancy'], $in['extra_cost'], $in['extra_income_vat'],
        $in['venue_confirmed'], $in['rate_confirmed'], $in['prior_min_price'], $user
    );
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
    $pkg = $in['package_id'] ? ($m['packages'][$in['package_id']] ?? null) : null;
    $room = $in['room_id'] ? ($m['rooms'][$in['room_id']] ?? null) : null;

    $out = ['ok' => false, 'inputs' => $in, 'package' => $pkg, 'room' => $room, 'errors' => []];
    if (!$pkg) {
        $out['status'] = 'เลือกแพ็กเกจก่อน';
        $out['status_class'] = 'secondary';
        return $out;
    }

    $B5  = $in['guests'];
    $B6  = $in['day_type'];
    $B7  = $in['cash_discount_vat'];
    $B9  = $in['room_nights'];
    $B10 = $in['breakfasts'];
    $B11 = $in['occupancy'];
    $ledger_cost   = (float) ($ctx['ledger_cost'] ?? 0);
    $ledger_income = (float) ($ctx['ledger_income'] ?? 0);
    $B12 = $in['extra_cost'];
    $B13 = $in['extra_income_vat'];
    $B15 = $in['prior_min_price'];
    $extra_cost_all   = $B12 + $ledger_cost;
    $extra_income_all = $B13 + $ledger_income;

    $per_unit   = max(1, (int) $pkg['pax_per_unit']);
    $food_price = (float) $pkg['food_price_vat'];
    $food_cost  = (float) $pkg['food_cost_unit'];
    $room_fee   = (float) $pkg['room_fee_vat'];
    $room_inc   = $room ? (float) $room['incremental'] : 0.0;
    $room_rate  = $room ? (float) $room['group_rate_vat'] : 0.0;
    $pct_sum    = $s['commission_pct'] + $s['payment_fee_pct'] + $s['risk_pct'];
    $day_min    = $B6 === 'ธรรมดา' ? $s['min_weekday'] : ($B6 === 'วันหยุด' ? $s['min_holiday'] : $s['min_peak']);
    $day_cap    = $B6 === 'ธรรมดา' ? $s['cap_weekday'] : ($B6 === 'วันหยุด' ? $s['cap_holiday'] : $s['cap_peak']);

    // 02 สรุปผล (ส่วนต้น)
    $E4 = $B5 > 0 ? (int) ceil($B5 / $per_unit) : 0;                         // จำนวนหน่วยอาหาร
    $package_price_vat = $E4 * $food_price + $room_fee;
    $E5 = $in['price_basis'] === 'actual'
        ? (float) ($ctx['actual_gross_vat'] ?? 0) + $extra_income_all          // ราคาจริงในระบบ (ก่อนลด รวม VAT)
        : $package_price_vat + $extra_income_all;                              // ราคาตามแพ็กเกจ
    $E6 = $E5 / (1 + $vat);
    $E7 = $B7 / (1 + $vat);
    $E8 = $E6 - $E7;

    // 03 รายละเอียดต้นทุน
    $H = [];
    $H['food']        = $E4 * $food_cost;
    $H['service']     = max($s['min_staff'], $B5 > 0 ? ceil($B5 / $s['guests_per_staff']) : 0) * $s['service_wage'];
    $H['kitchen']     = $food_cost > 0 ? $B5 * $s['kitchen_wage'] : 0;
    $H['utilities']   = $s['utilities'];
    $H['cleaning']    = $s['cleaning'];
    $H['consumables'] = $B5 * $s['consumables'];
    $H['av']          = $s['av_setup'];
    $H['decor']       = $pkg['event_type'] === 'งานแต่ง' ? $s['wedding_decor'] : 0;
    $H['fixed']       = $s['fixed_alloc'];
    $H['commission']  = max(0, $E8) * $s['commission_pct'];
    $H['payment_fee'] = max(0, $E8) * $s['payment_fee_pct'];
    $H['risk']        = max(0, $E8) * $s['risk_pct'];
    $H['comp_room']   = $B9 * $room_inc;
    $H['breakfast']   = $B10 * $s['breakfast_cost'];
    $H['room_opp']    = $B11 >= 0.7 ? $B9 * max(0, $room_rate / (1 + $vat) - $room_inc) : 0;
    $H['extra']       = $extra_cost_all;
    $H20 = array_sum($H);                                                       // รวมต้นทุน
    $H21 = $H['food'] + $H['service'] + $H['kitchen'] + $H['utilities'] + $H['cleaning']
         + $H['consumables'] + $H['av'] + $H['decor'] + $H['fixed'] + $H['extra']; // ต้นทุนฐาน ไม่รวม % รายได้/ของแถม
    $gifts = $H['comp_room'] + $H['breakfast'] + $H['room_opp'];               // SUM(H16:H18)

    $E9  = $H20;
    $E10 = $E8 - $E9;
    $E11 = $E8 > 0 ? $E10 / $E8 : 0;
    $E12 = $E9 > 0 ? $E10 / $E9 : 0;
    $E13 = (float) $pkg['target_margin'];
    $E14 = (float) $pkg['min_margin'];

    $denom = 1 - $E14 - $pct_sum;
    $E15 = max($day_min, $B15, $denom > 0 ? ($H21 + $gifts) / $denom : 0);   // ยอดขั้นต่ำก่อน VAT

    $E19 = $E6 * (1 - $pct_sum) - $H21;                                        // กำไรก่อนส่วนลด/ของแถม
    $E20 = $E6 > 0 ? $E19 / $E6 : 0;
    $tier = $E20 >= 0.55 ? 0.10 : ($E20 >= 0.50 ? 0.08 : ($E20 >= 0.45 ? 0.05 : ($E20 >= 0.40 ? 0.03 : ($E20 >= 0.35 ? 0.01 : 0))));
    $E18 = $E6 * min($day_cap, $tier);                                         // งบส่วนลด+ของแถม
    $E16 = max(0, min($E18 - $E7 - $gifts, $E8 - $E15) * (1 + $vat));          // ส่วนลดสูงสุดเพิ่มได้ (รวม VAT)

    // สถานะอนุมัติ (E17) — เรียงเงื่อนไขเหมือน Excel
    $errors = [];
    if ($B5 < (int) $pkg['min_pax'])  $errors[] = 'จำนวนแขกต่ำกว่าขั้นต่ำของแพ็กเกจ (' . (int) $pkg['min_pax'] . ' คน)';
    if ($B5 > (int) $pkg['max_pax'])  $errors[] = 'จำนวนแขกเกินสูงสุดของแพ็กเกจ (' . (int) $pkg['max_pax'] . ' คน)';
    if ($B5 != floor($B5))             $errors[] = 'จำนวนแขกต้องเป็นจำนวนเต็ม';
    if (min($B7, $B9, $B10, $B12, $B13, $B15) < 0) $errors[] = 'มีช่องที่ติดลบ';
    if ($B9 != floor($B9) || $B10 != floor($B10)) $errors[] = 'จำนวนห้อง-คืน/อาหารเช้าต้องเป็นจำนวนเต็ม';
    if ($B11 < 0 || $B11 > 1)          $errors[] = 'Occupancy ต้องอยู่ระหว่าง 0–100%';
    if ($E8 <= 0)                      $errors[] = 'รายได้สุทธิต้องมากกว่า 0';

    $reasons = [];
    if ($errors) {
        $status = ['ห้ามขาย / ข้อมูลผิด', 'danger'];
        $reasons = $errors;
    } elseif ($E11 < $s['board_min_margin']) {
        $status = ['ห้ามขาย', 'danger'];
        $reasons[] = 'Margin ต่ำกว่าขั้นต่ำกรรมการ ' . sroiPct($s['board_min_margin'], 0);
    } elseif ($pkg['status'] !== SROI_CERTIFIED || $s['cost_status'] !== SROI_CERTIFIED || !$in['venue_confirmed'] || !$in['rate_confirmed']) {
        $status = ['รอตรวจสอบ / ห้ามยืนยัน', 'warning'];
        if ($pkg['status'] !== SROI_CERTIFIED)    $reasons[] = 'บัญชียังไม่รับรองแพ็กเกจนี้';
        if ($s['cost_status'] !== SROI_CERTIFIED) $reasons[] = 'บัญชียังไม่รับรองต้นทุนกลาง';
        if (!$in['venue_confirmed'])              $reasons[] = 'ยังไม่ยืนยันห้องว่าง/ไม่มีงานชน';
        if (!$in['rate_confirmed'])               $reasons[] = 'ยังไม่ยืนยันเรตเดิมและรูปแบบห้อง';
    } elseif ($E8 < max($day_min, $B15) || $E11 < $E14) {
        $status = ['ขอกรรมการ', 'orange'];
        if ($E8 < max($day_min, $B15)) $reasons[] = 'รายได้สุทธิต่ำกว่ายอดขั้นต่ำ ' . number_format(max($day_min, $B15), 0);
        if ($E11 < $E14)               $reasons[] = 'Margin ต่ำกว่าขั้นต่ำของแพ็กเกจ ' . sroiPct($E14, 0);
    } elseif ($E7 + $gifts > $E18 || ($B9 > 0 && $B11 >= 0.7)) {
        $status = ['ขอ GM', 'info'];
        if ($E7 + $gifts > $E18)       $reasons[] = 'ส่วนลด+ของแถมเกินงบ ' . number_format($E18, 2);
        if ($B9 > 0 && $B11 >= 0.7)    $reasons[] = 'แถมห้องพักช่วง Occupancy ≥ 70%';
    } else {
        $status = ['ฝ่ายขายขายได้', 'success'];
    }

    return array_merge($out, [
        'ok' => true,
        'E4' => $E4, 'E5' => $E5, 'E6' => $E6, 'E7' => $E7, 'E8' => $E8, 'E9' => $E9, 'E10' => $E10,
        'E11' => $E11, 'E12' => $E12, 'E13' => $E13, 'E14' => $E14, 'E15' => $E15, 'E16' => $E16,
        'E18' => $E18, 'E19' => $E19, 'E20' => $E20,
        'H' => $H, 'H20' => $H20, 'H21' => $H21, 'gifts' => $gifts,
        'package_price_vat' => $package_price_vat,
        'ledger_cost' => $ledger_cost, 'ledger_income' => $ledger_income,
        'day_min' => $day_min, 'day_cap' => $day_cap, 'tier_cap' => $tier,
        'status' => $status[0], 'status_class' => $status[1], 'reasons' => $reasons, 'errors' => $errors,
    ]);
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
    return $r;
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
        ['จำนวนแขก / หน่วยอาหาร', number_format($in['guests']) . ' คน / ' . number_format($r['E4']) . ' หน่วย'],
        ['ช่วงวัน', $in['day_type']],
        ['ฐานราคาขาย', $in['price_basis'] === 'actual' ? 'ราคาจริงในระบบ' : 'ราคาตามแพ็กเกจ'],
        ['ห้องแถม', $room],
        ['อาหารเช้าแถม / Occupancy', number_format($in['breakfasts']) . ' คน-มื้อ / ' . sroiPct($in['occupancy'], 0)],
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
        ['ยืนยันห้องว่าง / เรตเดิม', ($in['venue_confirmed'] ? 'ยืนยันแล้ว' : 'ยังไม่ยืนยัน') . ' / ' . ($in['rate_confirmed'] ? 'ยืนยันแล้ว' : 'ยังไม่ยืนยัน')],
    ];
}

/** คู่ [หัวข้อ, ค่า] ของรายละเอียดต้นทุน (03) */
function sroiCostPairs(array $r): array
{
    if (!$r['ok']) return [];
    $H = $r['H'];
    $labels = [
        'food' => 'อาหาร', 'service' => 'แรงงานบริการ', 'kitchen' => 'แรงงานครัว', 'utilities' => 'น้ำไฟ',
        'cleaning' => 'ทำความสะอาด', 'consumables' => 'วัสดุสิ้นเปลือง', 'av' => 'AV/จัดสถานที่', 'decor' => 'ตกแต่งงานแต่ง',
        'fixed' => 'ค่าใช้จ่ายคงที่จัดสรร', 'commission' => 'คอมมิชชั่น', 'payment_fee' => 'ค่ารับชำระ', 'risk' => 'สำรองความเสี่ยง',
        'comp_room' => 'ห้องแถม (ต้นทุนเพิ่ม)', 'breakfast' => 'อาหารเช้าแถม', 'room_opp' => 'ต้นทุนเสียโอกาสห้อง',
        'extra' => 'ต้นทุนพิเศษ (รวมรายจ่ายในบัญชี)',
    ];
    $out = [];
    foreach ($labels as $k => $label) $out[] = [$label, number_format($H[$k], 2)];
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
        'pkg_price' => $r2($sr['package_price_vat']), 'actual_price' => $r2($sr['ctx']['actual_gross_vat'] ?? 0),
        'H' => array_map($r2, $sr['H']), 'H20' => $r2($sr['H20']), 'H21' => $r2($sr['H21']),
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

/** ฟอร์มช่องสีฟ้า (01 กรอกข้อมูล) — ไม่ถูกวาดใหม่ตอนคำนวณ เพื่อไม่ให้เคอร์เซอร์หลุด */
function sroiRenderForm(array $m, array $in, array $opt = []): void
{
    $ro  = !empty($opt['readonly']);
    $dis = $ro ? 'disabled' : '';
    $has_actual = !empty($opt['actual_gross_vat']);
    $num = fn($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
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
                <tr><td>แพ็กเกจ</td><td class="sroi-in">
                    <select name="package_id" <?= $dis ?>>
                        <option value="">— เลือกแพ็กเกจ —</option>
                        <?php foreach ($m['packages'] as $id => $p): if (!$p['is_active'] && $id != $in['package_id']) continue; ?>
                            <option value="<?= $id ?>" <?= $id == $in['package_id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                <tr><td>จำนวนแขก</td><td class="sroi-in"><input type="number" name="guests" min="0" step="1" value="<?= $num($in['guests']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ช่วงวัน</td><td class="sroi-in">
                    <select name="day_type" <?= $dis ?>>
                        <?php foreach (SROI_DAY_TYPES as $d): ?>
                            <option <?= $d === $in['day_type'] ? 'selected' : '' ?>><?= $d ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                <tr><td>ส่วนลดเงินสด รวม VAT</td><td class="sroi-in"><input type="number" name="cash_discount_vat" min="0" step="0.01" value="<?= $num($in['cash_discount_vat']) ?>" <?= $dis ?>></td></tr>
                <tr><td>ประเภทห้องแถม</td><td class="sroi-in">
                    <select name="room_id" <?= $dis ?>>
                        <option value="">— ไม่แถม —</option>
                        <?php foreach ($m['rooms'] as $id => $r): ?>
                            <option value="<?= $id ?>" <?= $id == $in['room_id'] ? 'selected' : '' ?>><?= htmlspecialchars($r['name']) ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                <tr><td>จำนวนห้อง-คืนแถม</td><td class="sroi-in"><input type="number" name="room_nights" min="0" step="1" value="<?= $num($in['room_nights']) ?>" <?= $dis ?>></td></tr>
                <tr><td>อาหารเช้าแถม (คน-มื้อ)</td><td class="sroi-in"><input type="number" name="breakfasts" min="0" step="1" value="<?= $num($in['breakfasts']) ?>" <?= $dis ?>></td></tr>
                <tr><td>Occupancy คาดการณ์ (%)</td><td class="sroi-in"><input type="number" name="occupancy_pct" min="0" max="100" step="1" value="<?= $num($in['occupancy'] * 100) ?>" <?= $dis ?>></td></tr>
                <tr><td>ต้นทุนเพิ่มพิเศษ (บาท)</td><td class="sroi-in"><input type="number" name="extra_cost" min="0" step="0.01" value="<?= $num($in['extra_cost']) ?>" <?= $dis ?>></td></tr>
                <tr><td>รายได้เพิ่มรวม VAT</td><td class="sroi-in"><input type="number" name="extra_income_vat" min="0" step="0.01" value="<?= $num($in['extra_income_vat']) ?>" <?= $dis ?>></td></tr>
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
    <?php
}

/** 02 สรุปผลอัตโนมัติ + 03 รายละเอียดต้นทุน */
function sroiRenderResult(array $r): void
{
    $money = fn($n) => number_format((float) $n, 2);
    $cls = ['success' => 'sroi-st-ok', 'info' => 'sroi-st-gm', 'orange' => 'sroi-st-board', 'warning' => 'sroi-st-wait', 'danger' => 'sroi-st-no', 'secondary' => 'sroi-st-none'][$r['status_class']] ?? 'sroi-st-none';
    ?>
    <div id="sroiResult" class="sroi-result">
        <div class="sroi-status <?= $cls ?>">
            <div class="sroi-status-label">สถานะอนุมัติ</div>
            <div class="sroi-status-text"><?= htmlspecialchars($r['status']) ?></div>
            <?php if (!empty($r['reasons'])): ?>
                <ul class="sroi-reasons"><?php foreach ($r['reasons'] as $why): ?><li><?= htmlspecialchars($why) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
        </div>
        <?php if (!$r['ok']): ?>
            <div class="text-muted small p-3">เลือกแพ็กเกจและกรอกจำนวนแขกในช่องสีฟ้า ระบบจะคำนวณต้นทุน กำไร และสถานะอนุมัติให้อัตโนมัติ</div>
        </div>
        <?php return; endif; ?>
        <div class="row g-3">
            <div class="col-lg-6">
                <table class="sroi-table">
                    <thead><tr><th colspan="2">02&nbsp; สรุปผลอัตโนมัติ</th></tr></thead>
                    <tbody>
                        <tr><td>จำนวนหน่วยอาหาร</td><td class="sroi-calc num"><?= number_format($r['E4']) ?><?= (int) $r['package']['pax_per_unit'] > 1 ? ' <small class="text-muted">(' . (int) $r['package']['pax_per_unit'] . ' คน/หน่วย)</small>' : '' ?></td></tr>
                        <tr><td>ราคาขายรวม VAT<?= $r['inputs']['price_basis'] === 'actual' ? ' <small class="text-muted">(ราคาจริง)</small>' : '' ?></td><td class="sroi-calc num"><?= $money($r['E5']) ?></td></tr>
                        <?php if ($r['inputs']['price_basis'] === 'actual'): ?>
                            <tr class="sroi-sub"><td>ราคาตามแพ็กเกจ (อ้างอิง)</td><td class="num"><?= $money($r['package_price_vat']) ?></td></tr>
                        <?php endif; ?>
                        <tr><td>รายได้ก่อน VAT ก่อนลด</td><td class="sroi-calc num"><?= $money($r['E6']) ?></td></tr>
                        <tr><td>ส่วนลดก่อน VAT</td><td class="sroi-calc num"><?= $money($r['E7']) ?></td></tr>
                        <tr><td class="fw-bold">รายได้สุทธิ</td><td class="sroi-calc num fw-bold"><?= $money($r['E8']) ?></td></tr>
                        <tr><td>ต้นทุนรวม</td><td class="sroi-calc num"><?= $money($r['E9']) ?></td></tr>
                        <tr><td class="fw-bold">กำไรหลังต้นทุน</td><td class="sroi-calc num fw-bold <?= $r['E10'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= $money($r['E10']) ?></td></tr>
                        <tr><td class="fw-bold">Margin</td><td class="sroi-calc num fw-bold"><?= sroiPct($r['E11']) ?></td></tr>
                        <tr><td class="fw-bold">ROI</td><td class="sroi-calc num fw-bold"><?= sroiPct($r['E12']) ?></td></tr>
                        <tr><td>Margin เป้าหมาย</td><td class="sroi-calc num"><?= sroiPct($r['E13'], 0) ?></td></tr>
                        <tr><td>Margin ขั้นต่ำ</td><td class="sroi-calc num"><?= sroiPct($r['E14'], 0) ?></td></tr>
                        <tr><td>ยอดขั้นต่ำก่อน VAT</td><td class="sroi-calc num"><?= $money($r['E15']) ?></td></tr>
                        <tr><td>ส่วนลดสูงสุดเพิ่มได้ (รวม VAT)</td><td class="sroi-calc num"><?= $money($r['E16']) ?></td></tr>
                        <tr><td>งบส่วนลด+ของแถม</td><td class="sroi-calc num"><?= $money($r['E18']) ?> <small class="text-muted">(<?= sroiPct(min($r['day_cap'], $r['tier_cap']), 0) ?>)</small></td></tr>
                        <tr><td>กำไรก่อนส่วนลด/ของแถม</td><td class="sroi-calc num"><?= $money($r['E19']) ?></td></tr>
                        <tr><td>Margin ก่อนส่วนลด/ของแถม</td><td class="sroi-calc num"><?= sroiPct($r['E20']) ?></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="col-lg-6">
                <?php
                $H = $r['H'];
                $rows = [
                    ['อาหาร', $H['food']], ['แรงงานบริการ', $H['service']], ['แรงงานครัว', $H['kitchen']],
                    ['น้ำไฟ', $H['utilities']], ['ทำความสะอาด', $H['cleaning']], ['วัสดุสิ้นเปลือง', $H['consumables']],
                    ['AV/จัดสถานที่', $H['av']], ['ตกแต่งงานแต่ง', $H['decor']], ['ค่าใช้จ่ายคงที่จัดสรร', $H['fixed']],
                    ['คอมมิชชั่น', $H['commission']], ['ค่ารับชำระ', $H['payment_fee']], ['สำรองความเสี่ยง', $H['risk']],
                    ['ห้องแถม (ต้นทุนเพิ่ม)', $H['comp_room']], ['อาหารเช้าแถม', $H['breakfast']], ['ต้นทุนเสียโอกาสห้อง', $H['room_opp']],
                ];
                ?>
                <table class="sroi-table">
                    <thead><tr><th colspan="2">03&nbsp; รายละเอียดต้นทุน (บาท)</th></tr></thead>
                    <tbody>
                        <?php foreach ($rows as [$label, $v]): ?>
                            <tr><td><?= $label ?></td><td class="sroi-calc num"><?= $money($v) ?></td></tr>
                        <?php endforeach; ?>
                        <tr><td>ต้นทุนพิเศษ</td><td class="sroi-calc num"><?= $money($H['extra']) ?></td></tr>
                        <?php if ($r['ledger_cost'] > 0): ?>
                            <tr class="sroi-sub"><td>&nbsp;&nbsp;↳ รายจ่ายที่บันทึกในบัญชีงาน</td><td class="num"><?= $money($r['ledger_cost']) ?></td></tr>
                        <?php endif; ?>
                        <tr class="sroi-total"><td>รวมต้นทุน</td><td class="num"><?= $money($r['H20']) ?></td></tr>
                        <tr><td>ต้นทุนฐานไม่รวม % รายได้/ของแถม</td><td class="sroi-calc num"><?= $money($r['H21']) ?></td></tr>
                        <?php if ($r['ledger_income'] > 0): ?>
                            <tr class="sroi-sub"><td>รายรับเพิ่มในบัญชีงาน (รวมในราคาขาย)</td><td class="num"><?= $money($r['ledger_income']) ?></td></tr>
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
        .sroi-in select { text-align: left; }
        .sroi-in input:focus, .sroi-in select:focus { outline: 2px solid #0d6efd; background: #fff; }
        .sroi-in input:disabled, .sroi-in select:disabled { color: #333; opacity: 1; }
        .sroi-calc { background: #E6F0E8 !important; }
        .sroi-sub td { font-size: 12px; color: #555; background: #fafafa; }
        .sroi-total td { background: #17354A !important; color: #fff; font-weight: 700; }
        .sroi-foot { font-size: 12px; color: #666; margin-top: 4px; min-height: 18px; }
        .sroi-status { border-radius: 6px; padding: 10px 14px; margin-bottom: 12px; border: 1px solid transparent; }
        .sroi-status-label { font-size: 12px; opacity: .8; }
        .sroi-status-text { font-size: 22px; font-weight: 700; line-height: 1.3; }
        .sroi-reasons { margin: 4px 0 0; padding-left: 18px; font-size: 13px; }
        .sroi-st-ok    { background: #d1e7dd; color: #0f5132; border-color: #a3cfbb; }
        .sroi-st-gm    { background: #cff4fc; color: #055160; border-color: #9eeaf9; }
        .sroi-st-board { background: #ffe5d0; color: #8a3b00; border-color: #fecba1; }
        .sroi-st-wait  { background: #fff3cd; color: #664d03; border-color: #ffe69c; }
        .sroi-st-no    { background: #f8d7da; color: #842029; border-color: #f1aeb5; }
        .sroi-st-none  { background: #f1f3f5; color: #495057; border-color: #dee2e6; }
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

        function send() {
            const fd = new FormData(form);
            fd.set('occupancy', (parseFloat(fd.get('occupancy_pct')) || 0) / 100);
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
                    const cur = document.getElementById('sroiResult');
                    if (cur) cur.outerHTML = d.html;
                    if (state && d.saved_text) state.innerHTML = d.saved_text;
                })
                .catch(() => { if (state) state.innerHTML = '<span class="text-danger">เชื่อมต่อไม่ได้</span>'; });
        }
        form.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(send, 500); });
        form.addEventListener('change', () => { clearTimeout(timer); timer = setTimeout(send, 150); });
        // ให้หน้าอื่นสั่งคำนวณใหม่ได้ (เช่น หลังเพิ่ม/ลบรายการบัญชี)
        window.sroiRecalc = function () { fetch('api/sales_roi.php?action=calc', { method: 'POST', body: (function(){ const fd = new FormData(form); fd.set('occupancy', (parseFloat(fd.get('occupancy_pct')) || 0) / 100); return fd; })() })
            .then(r => r.json()).then(d => { if (d.ok) { const cur = document.getElementById('sroiResult'); if (cur) cur.outerHTML = d.html; } }); };
    })();
    </script>
    <?php
}
