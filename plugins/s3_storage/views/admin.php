<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
/**
 * 对象存储图床的后台页。
 *
 * @var string $policy @var array $cfg @var array $stats @var int $remaining
 * @var int $rollbackLeft @var bool $auto @var string $baseWarn
 * @var array|null $probe 连接 / 直链测试结果（含 steps）
 */
use Core\Util;

$actUrl = 'index.php?r=admin.plugin&slug=s3_storage';
$isOn = $policy !== 'local';
?>
<div class="page-head">
  <h2>对象存储图床</h2>
  <p class="muted">把图片放到 S3 兼容对象存储（七牛 / Cloudflare R2 / 阿里 OSS / 腾讯 COS / MinIO）。
    主题和楼层<b>已发布</b>就归档，公开版块与私密版块一视同仁；草稿、待审、回收站里的图留在本地。
    私密版块的图同样是 CDN 直链 —— 地址一旦外传就收不回来，别把直链当访问控制用。
    <b>不需要自建 FTP 服务器或独立 VPS</b>：本插件走对象存储 HTTP 接口，一个现成的云桶就能开；
    不开图床时图片默认存在本站，照常发帖传图。</p>
</div>

<?php if ($baseWarn !== ''): ?>
  <div class="form-error" style="margin-bottom:12px">
    <span class="ico">!</span>
    <span><?= Util::e($baseWarn) ?></span>
  </div>
<?php endif ?>

<?php if (! $cfg['has_secret']): ?>
  <div class="form-error" style="margin-bottom:12px">
    <span class="ico">!</span>
    <span>还没有填 SecretKey。填完先点「测试连接」，再点「测试直链」，两项都通过之后再选存储策略。</span>
  </div>
<?php endif ?>

<?php if ($probe !== null): ?>
  <div class="<?= $probe['ok'] ? 'form-ok' : 'form-error' ?>" style="margin-bottom:12px;display:block">
    <div style="display:flex;gap:8px;align-items:flex-start">
      <span class="ico"><?= $probe['ok'] ? '✓' : '!' ?></span>
      <div style="flex:1;min-width:0">
        <b><?= $probe['kind'] === 'link' ? '直链测试结果' : '连接测试结果' ?></b>
        <div style="margin-top:4px"><?= Util::e($probe['msg']) ?></div>
        <?php if ($probe['url'] !== ''): ?>
          <div class="muted small" style="margin-top:6px;word-break:break-all">
            测试地址：<code><?= Util::e($probe['url']) ?></code>
          </div>
        <?php endif ?>
        <?php if ($probe['steps'] !== []): ?>
          <div class="probe-steps">
            <?php foreach ($probe['steps'] as $s): ?>
              <div class="probe-row">
                <span class="pr-k <?= $s['ok'] ? 'ok' : 'bad' ?>"><?= $s['ok'] ? '通过' : '失败' ?></span>
                <b class="pr-l"><?= Util::e($s['label']) ?></b>
                <span class="pr-t"><?= Util::e($s['text']) ?></span>
              </div>
            <?php endforeach ?>
          </div>
        <?php endif ?>
      </div>
    </div>
  </div>
<?php endif ?>

<section class="panel pad">
  <h3>连接配置</h3>
  <p class="muted small">
    Endpoint 是 <b>接口地址</b>，访问域名是 <b>给浏览器看的地址</b>，两者不是一回事 ——
    三家主流论坛（Discourse / XenForo / Flarum）也都是拆成两个字段的，因为 S3 接口通常禁止匿名访问，
    公开图片必须走绑定的 CDN 域名。
  </p>
  <form method="post" action="<?= Util::e($actUrl) ?>" autocomplete="off">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="save">

    <div class="form-row">
      <label>Endpoint
        <input type="text" name="endpoint" value="<?= Util::e($cfg['endpoint']) ?>" placeholder="https://s3.cn-east-1.qiniucs.com">
      </label>
      <label>区域（Region）
        <input type="text" name="region" value="<?= Util::e($cfg['region']) ?>" placeholder="cn-east-1">
      </label>
      <label>Bucket
        <input type="text" name="bucket" value="<?= Util::e($cfg['bucket']) ?>" placeholder="nuctalk-img">
      </label>
    </div>

    <div class="form-row">
      <label>AccessKey
        <input type="text" name="access_key" value="<?= Util::e($cfg['access_key']) ?>" autocomplete="off">
      </label>
      <label>SecretKey
        <input type="password" name="secret_key" value="" autocomplete="new-password"
               placeholder="<?= $cfg['has_secret'] ? '已设置（留空则不修改）' : '还没设置' ?>">
      </label>
      <label>寻址方式
        <select name="addressing">
          <option value="path" <?= $cfg['addressing'] === 'path' ? 'selected' : '' ?>>path（端点/桶名/key）</option>
          <option value="vhost" <?= $cfg['addressing'] === 'vhost' ? 'selected' : '' ?>>vhost（桶名.端点/key）</option>
        </select>
      </label>
    </div>

    <div class="form-row">
      <label>访问域名（CDN，公开图片的直链前缀）
        <input type="text" name="public_base" value="<?= Util::e($cfg['public_base']) ?>" placeholder="https://img.example.com">
      </label>
    </div>
    <p class="muted small">
      path 寻址时这里要填到桶，例如 <code>https://img.example.com/nuctalk-img</code>；
      vhost 寻址时填域名根即可。<b>SecretKey 加密存在数据库里，后台不回显</b>，留空表示不修改。
    </p>

    <hr class="sep">

    <h3>存储策略</h3>
    <label style="display:block;margin:10px 0">
      <input type="radio" name="policy" value="local" <?= $policy === 'local' ? 'checked' : '' ?>>
      <b>仅本地</b> —— 不使用对象存储，附件都在主机上（等于不启用）
    </label>
    <label style="display:block;margin:10px 0">
      <input type="radio" name="policy" value="opt" <?= $policy === 'opt' ? 'checked' : '' ?>>
      <b>展示版上云</b>（推荐起步）—— 正文和列表里的 WebP 走 CDN，点开原图仍从主机读。本地文件永不删除
    </label>
    <label style="display:block;margin:10px 0">
      <input type="radio" name="policy" value="all" <?= $policy === 'all' ? 'checked' : '' ?>>
      <b>全部上云</b> —— 原图和展示版都由 CDN 出，<b>新归档的图会删掉本地副本</b>。
      已有的图不动（只在后台点「立即归档全部」时才处理，且默认不删）
    </label>
    <p class="muted small">
      选「全部上云」要注意：新图的云端对象会成为唯一副本，备份包里不再包含它们；
      桶要单独做备份或开版本控制，切回其它策略时需要跑一次「回迁」。
    </p>

    <div class="form-actions" style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn btn-primary" type="submit">保存设置</button>
      <button class="btn" type="submit" name="act" value="test">测试连接</button>
      <button class="btn" type="submit" name="act" value="link">测试直链</button>
    </div>
    <p class="muted small" style="margin-top:10px">
      <b>测试连接</b>只验密钥和桶权限（上传 / 读取 / 删除都签名）。<br>
      <b>测试直链</b>会真的传一张探针图上去，再用上面的访问域名<b>以游客身份</b>取回来比对字节 ——
      回答的是「别人打开这个链接能不能看到图」。两者都通过才算配好；只过前者、后者 404 或 403，
      是图床最常见的一种「配置看起来对、前台全裂图」。
    </p>
  </form>
</section>

<section class="panel pad" style="margin-top:12px">
  <h3>状态</h3>
  <table class="data-table">
    <tr><th style="width:180px">当前策略</th>
      <td><?= $policy === 'local' ? '未启用（仅本地）' : ($policy === 'opt' ? '展示版上云' : '全部上云') ?></td></tr>
    <tr><th>已归档</th><td><?= (int) $stats['done'] ?> 张，约 <?= Util::e(\App\Attachment::formatSize((int) $stats['bytes'])) ?></td></tr>
    <tr><th>待归档</th><td><?= (int) $remaining ?> 张<?= $remaining > 0 ? '（新图会在帖子公开后自动归档）' : '' ?></td></tr>
    <tr><th>失败待重试</th><td><?= (int) $stats['failed'] ?> 张<?= (int) $stats['failed'] > 0 ? '（一小时内不重复重试）' : '' ?></td></tr>
    <tr><th>跳过</th><td><?= (int) $stats['skipped'] ?> 张（没有展示版 / 超过 20MB / 旧版按版块跳过）</td></tr>
    <tr><th>云端有副本</th><td><?= (int) $stats['cloud_only'] ?> 张</td></tr>
  </table>

  <?php if ($isOn): ?>
    <div class="form-actions" style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap">
      <form method="post" action="<?= Util::e($actUrl) ?>">
        <?= Util::csrfField() ?>
        <input type="hidden" name="act" value="archive">
        <input type="hidden" name="auto" value="1">
        <button class="btn btn-sm btn-primary" type="submit">立即归档全部<?= $remaining > 0 ? '（剩 ' . (int) $remaining . ' 张）' : '' ?></button>
      </form>
      <?php if ((int) $stats['failed'] > 0): ?>
        <form method="post" action="<?= Util::e($actUrl) ?>">
          <?= Util::csrfField() ?>
          <input type="hidden" name="act" value="retry">
          <button class="btn btn-sm" type="submit">重试失败项</button>
        </form>
      <?php endif ?>
      <?php if ((int) $stats['skipped'] > 0): ?>
        <form method="post" action="<?= Util::e($actUrl) ?>">
          <?= Util::csrfField() ?>
          <input type="hidden" name="act" value="rescan">
          <button class="btn btn-sm" type="submit">重扫跳过项</button>
        </form>
      <?php endif ?>
      <?php if ($rollbackLeft > 0): ?>
        <form method="post" action="<?= Util::e($actUrl) ?>">
          <?= Util::csrfField() ?>
          <input type="hidden" name="act" value="rollback">
          <button class="btn btn-sm" type="submit">回迁到本地（剩 <?= (int) $rollbackLeft ?> 张）</button>
        </form>
      <?php endif ?>
    </div>
    <p class="muted small" style="margin-top:8px">
      批量操作每批 20 张，页面会自动接着跑下一批 —— 一次推几百张必然超时（这是 Discuz 系云存储插件最常见的事故）。
      回迁的顺序是「先拉回本地并核对，再删云端」，中途失败不会丢图。
    </p>
  <?php endif ?>
</section>

<?php if ($auto && $remaining > 0): ?>
  <form id="s3-auto" method="post" action="<?= Util::e($actUrl) ?>" style="display:none">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="archive">
    <input type="hidden" name="auto" value="1">
  </form>
  <script>document.getElementById('s3-auto').submit();</script>
<?php endif ?>

<section class="panel pad" style="margin-top:12px">
  <h3>七牛接入速查</h3>
  <table class="data-table">
    <tr><th style="width:150px">Endpoint</th><td><code>https://s3.&lt;region&gt;.qiniucs.com</code>，区域如 <code>cn-east-1</code>、<code>cn-south-1</code></td></tr>
    <tr><th>访问域名</th><td>七牛绑定的 CDN 加速域名。<b>不能</b>直接把 S3 端点当图片地址 —— 它必须带签名，浏览器取不到</td></tr>
    <tr><th>桶权限</th><td>设为公开读并绑定 CDN。私密版块的图同样走这条直链，桶<b>不</b>承担权限判断</td></tr>
    <tr><th>缓存</th><td>图片路径建议缓存 1–3 天。删帖后 CDN 边缘仍可能持有副本，需要即时下架就去控制台刷新</td></tr>
  </table>
  <p class="muted small" style="margin-top:10px">
    本插件只接管 <code>image/*</code>。PDF、压缩包、音视频仍然全部留在本地，备份口径不变。
    停用插件不会让已上云的图失效 —— 直链地址由核心拼，不依赖插件加载，只是新图不再上传。
  </p>
</section>
