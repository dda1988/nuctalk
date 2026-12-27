<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;



function adminGuard(?array $me, string $perm = 'admin.access'): array
{
    if (! $me) {
        Util::flash('请先登录');
        Util::redirect('index.php?r=user.login');
    }
    Perm::require($me, $perm);
    return $me;
}
