<?php
// install.php writes config/config.php in this shape. Copy and edit by hand only if you cannot run the installer.
return [
    'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'vec_plan', 'user' => 'root', 'pass' => ''],
    'app' => ['org_name' => 'วิทยาลัยการอาชีพตัวอย่าง', 'key' => 'change-me'],
    'installed_at' => null,
    // false hides the "update the system" button (git fetch + reset --hard) under ผู้ดูแลระบบ › อัปเดตระบบ.
    'self_update' => true,
];
