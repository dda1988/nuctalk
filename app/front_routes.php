<?php
/** Front route loader. Each group handles only its registered route names. */
declare(strict_types=1);
if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }
require __DIR__ . '/front/content.php';
require __DIR__ . '/front/account.php';
require __DIR__ . '/front/profile.php';
require __DIR__ . '/front/discovery.php';
require __DIR__ . '/front/social.php';
require __DIR__ . '/front/utilities.php';
require __DIR__ . '/front/admin.php';
