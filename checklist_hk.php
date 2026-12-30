<?php
include "header.php";
access_control(['admin', 'housekeeping']);
include "config.php";
include_once "includes/checklist_manager.php";
$msg = checklistHandlePost($conn, ['hk']);
?>
<div class="container-fluid">
    <h4 class="mb-4"><i class="bi bi-ui-checks"></i> จัดการรายการตรวจสอบ (แม่บ้านจัดเลี้ยง)</h4>
    <div class="card shadow-sm"><div class="card-body">
        <?php checklistRender($conn, ['hk'], 'checklist_hk.php', $msg); ?>
    </div></div>
</div>
<?php include "footer.php"; ?>
