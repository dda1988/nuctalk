<?php

declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/Secrets.php';
require_once __DIR__ . '/lib/S3.php';
require_once __DIR__ . '/lib/Archive.php';

use Core\Schema;
use Core\Util;
use S3Storage\Archive;
use S3Storage\S3;
use S3Storage\Secrets;

/** 从表单取一份连接配置；SecretKey 留空表示沿用已存的（后台不回显原文） */
function s3storage_config_from_form(): ?S3
{
    $endpoint = trim((string) Util::post('endpoint', ''));
    $bucket = trim((string) Util::post('bucket', ''));
    $ak = trim((string) Util::post('access_key', ''));
    $sk = trim((string) Util::post('secret_key', ''));
    if ($sk === '') {
        $sk = Secrets::open(trim(Schema::setting('storage.s3.secret_key', '')));
    }
    if ($endpoint === '' || $bucket === '' || $ak === '' || $sk === '') {
        return null;
    }
    return new S3(
        $endpoint,
        trim((string) Util::post('region', '')),
        $bucket,
        $ak,
        $sk,
        trim((string) Util::post('addressing', 'path'))
    );
}

return function (array $me, \Core\View $view): void {
    $act = (string) (Util::post('act', '') ?: Util::get('act', ''));
    /** 测试类结果：不跳转、不塞 flash，直接渲染在表单上方 —— 结论里有直链地址，
     *  弹个 3 秒就消失的 toast 等于没法核对 */
    $probe = null;

    if (Util::isPost()) {
        $flash = '';
        $type = 'ok';
        $auto = false;
        try {
            switch ($act) {
                case 'save':
                    $policy = (string) Util::post('policy', 'local');
                    if (! in_array($policy, ['local', 'opt', 'all'], true)) {
                        $policy = 'local';
                    }
                    $endpoint = trim((string) Util::post('endpoint', ''));
                    $bucket = trim((string) Util::post('bucket', ''));
                    $base = rtrim(trim((string) Util::post('public_base', '')), '/');

                    // 开了图床却不填访问域名，公开图就拼不出直链，等于白开
                    if ($policy !== 'local' && ($endpoint === '' || $bucket === '' || $base === '')) {
                        throw new \InvalidArgumentException('选择「展示版上云 / 全部上云」时，Endpoint、Bucket、访问域名都必须填。');
                    }

                    Schema::saveSetting('storage.s3.endpoint', $endpoint);
                    Schema::saveSetting('storage.s3.region', trim((string) Util::post('region', '')));
                    Schema::saveSetting('storage.s3.bucket', $bucket);
                    Schema::saveSetting('storage.s3.access_key', trim((string) Util::post('access_key', '')));
                    Schema::saveSetting('storage.s3.addressing', Util::post('addressing', 'path') === 'vhost' ? 'vhost' : 'path');
                    Schema::saveSetting('storage.s3.public_base', $base);
                    // 密钥：留空 = 保持原值。填了就重新加密存，永远不回显
                    $sk = trim((string) Util::post('secret_key', ''));
                    if ($sk !== '') {
                        Schema::saveSetting('storage.s3.secret_key', Secrets::seal($sk));
                    }
                    Schema::saveSetting('storage.policy', $policy);

                    $flash = '设置已保存';
                    $warn = '';
                    $cfg = S3::fromSettings();
                    if ($cfg !== null && $policy !== 'local') {
                        $warn = $cfg->checkPublicBase($base);
                    }
                    if ($warn !== '') {
                        $flash = '设置已保存，但访问域名可能不对：' . $warn;
                        $type = 'warn';
                    }
                    \App\User::audit((int) $me['id'], 'storage.settings', 'plugin', 0);
                    break;

                case 'test':
                    // 用表单里的值直接测（不必先保存），测完再决定要不要存
                    $cfg = s3storage_config_from_form();
                    if ($cfg === null) {
                        throw new \InvalidArgumentException('先把 Endpoint、Bucket、AccessKey、SecretKey 填全再测试。');
                    }
                    $r = $cfg->probe();
                    $probe = ['kind' => 'conn', 'ok' => $r['ok'], 'msg' => $r['msg'], 'url' => '', 'steps' => []];
                    break;

                case 'link':
                    // 直链测试：验的是「游客能不能用访问域名打开图」，和上面的密钥测试是两件事
                    $cfg = s3storage_config_from_form();
                    if ($cfg === null) {
                        throw new \InvalidArgumentException('先把 Endpoint、Bucket、AccessKey、SecretKey 填全再测试。');
                    }
                    $r = $cfg->probeLink((string) Util::post('public_base', ''));
                    $probe = [
                        'kind' => 'link',
                        'ok' => $r['ok'],
                        'msg' => $r['msg'],
                        'url' => $r['url'],
                        'steps' => $r['steps'],
                    ];
                    break;

                case 'archive':
                    $r = Archive::batch(false, 20);
                    $left = Archive::remaining();
                    $flash = sprintf('本批：成功 %d，跳过 %d，失败 %d%s', $r['done'], $r['skipped'], $r['failed'],
                        $left > 0 ? ('；还剩 ' . $left . ' 张') : '；已全部处理完');
                    $type = $r['failed'] > 0 ? 'warn' : 'ok';
                    $auto = $left > 0 && Util::post('auto', '') === '1';
                    break;

                case 'retry':
                    $r = Archive::batch(true, 20);
                    $flash = sprintf('重试完成：成功 %d，失败 %d', $r['done'], $r['failed']);
                    $type = $r['failed'] > 0 ? 'warn' : 'ok';
                    break;

                case 'rescan':
                    $n = Archive::rescan();
                    $flash = '已把 ' . $n . ' 张「跳过」的图重新排队，下次归档时会重新判断。';
                    break;

                case 'rollback':
                    $r = Archive::rollback(10);
                    $left = Archive::rollbackPending();
                    $flash = sprintf('回迁：成功 %d，失败 %d%s', $r['ok'], $r['fail'],
                        $left > 0 ? ('；还剩 ' . $left . ' 张') : '；已全部回到本地');
                    $type = $r['fail'] > 0 ? 'warn' : 'ok';
                    break;

                default:
                    break;
            }
        } catch (\Throwable $e) {
            $flash = $e->getMessage();
            $type = 'err';
        }

        if ($probe === null) {
            Util::flash($flash, $type);
            Util::redirect('index.php?r=admin.plugin&slug=s3_storage' . ($auto ? '&auto=1' : ''));
        }
    }

    $policy = \Core\Storage::policy();
    $cfg = [
        'endpoint' => Schema::setting('storage.s3.endpoint', ''),
        'region' => Schema::setting('storage.s3.region', ''),
        'bucket' => Schema::setting('storage.s3.bucket', ''),
        'access_key' => Schema::setting('storage.s3.access_key', ''),
        'sealed' => Secrets::isSealed(Schema::setting('storage.s3.secret_key', '')),
        'has_secret' => Schema::setting('storage.s3.secret_key', '') !== '',
        'addressing' => Schema::setting('storage.s3.addressing', 'path'),
        'public_base' => Schema::setting('storage.s3.public_base', ''),
    ];
    $stats = Archive::stats();
    $remaining = Archive::remaining();
    $rollbackLeft = Archive::rollbackPending();
    $auto = Util::get('auto', '') === '1';
    // 配了连接但访问域名拼不出直链时，页面顶部直接提示，不然站长只会看到「图都在本地」
    $baseWarn = '';
    $s3 = S3::fromSettings();
    if ($s3 !== null) {
        $baseWarn = $s3->checkPublicBase($cfg['public_base']);
    }

    ob_start();
    include __DIR__ . '/views/admin.php';
    $html = (string) ob_get_clean();
    $view->adminRaw($html, '对象存储图床');
};
