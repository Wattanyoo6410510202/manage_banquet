<?php
include "header.php";
access_control(['admin', 'banquet_staff']);
include "config.php";
include_once "includes/checklist_manager.php";
$msg = checklistHandlePost($conn, ['bk']);
?>
<div class="container-fluid">
    <h4 class="mb-4"><i class="bi bi-ui-checks"></i> จัดการรายการตรวจสอบ (จัดเลี้ยง)</h4>
    <div class="card shadow-sm"><div class="card-body">
        <?php checklistRender($conn, ['bk'], 'checklist_bk.php', $msg); ?>
    </div></div>
</div>
<?php include "footer.php"; ?>
