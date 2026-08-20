<?php
/**
 * GET /api/billing/status
 * Returns billing status. Demo mode — always returns licensed.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

ok(['licensed' => true, 'remaining' => 99]);
