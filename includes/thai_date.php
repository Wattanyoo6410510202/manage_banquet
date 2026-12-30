<?php
/** วันที่แบบไทย เช่น 03 พ.ย. 2569 ; ว่างหรืออ่านไม่ออก = '-' */
function thaiDate($date): string
{
    $months = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    $t = $date ? strtotime((string) $date) : false;
    if (!$t || $t < 0) return '-';
    return date('d', $t) . ' ' . $months[date('n', $t) - 1] . ' ' . (date('Y', $t) + 543);
}
