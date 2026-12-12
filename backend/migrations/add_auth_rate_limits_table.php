<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../rate_limit.php';

tc_ensure_rate_limit_table($conn);
echo "Migration add_auth_rate_limits_table complete.\n";
