<?php
/**
 * Queue Buddy - sign out
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

qb_logout();
header('Location: login.php');
exit;
