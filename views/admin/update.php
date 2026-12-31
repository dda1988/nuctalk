<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 后台 → 更新与安装（一页三合一）：
 *   1) 版本检查（Gitee 最新版提醒，只提醒不代劳）
 *   2) 程序升级：上传整包 / 增量包 → 校验预览 → 密码确认 → 自动备份 → 替换 → 迁移
 *   3) 主题与插件：上传 zip 安装（预览 → 密码确认）、查看已安装、删除
 *
 * @var array  $check
 * @var bool   $hasNew
 * @var string $current
 * @var bool   $canUpgrade
 * @var bool   $canExtensions
 * @var array|null $upState
 * @var array|null $extState
 * @var array|null $delTarget
 * @var array  $themes
 * @var array  $plugins
 * @var string $curTheme
 * @var array  $history
 * @var int    $uploadLimit
 */
use Core\Util;
use Core\Markdown;

$check = $check ?? [];
$hasNew = $hasNew ?? false;
$current = (string) ($current ?? '');
$canUpgrade = $canUpgrade ?? false;
$canExtensions = $canExtensions ?? false;
$upState = $upState ?? null;
$extState = $extState ?? null;
$delTarget = $delTarget ?? null;
$themes = is_array($themes ?? null) ? $themes : [];
$plugins = is_array($plugins ?? null) ? $plugins : [];
$curTheme = (string) ($curTheme ?? '');
$history = is_array($history ?? null) ? $history : [];
$uploadLimit = (int) ($uploadLimit ?? 0);
$latest = (string) ($check['version'] ?? '');
$at = (int) ($check['at'] ?? 0);
$h = static fn ($v): string => Util::e((string) $v);
$fmtSize = static fn (int $b): string => \App\Attachment::formatSize($b);

$kindLabel = ['theme' => '主题', 'plugin' => '插件'];
$statusLabel = [
    'staged' => '待确认',
    'running' => '执行中',
    'migrating' => '等待数据库迁移',
    'done' => '已完成',
    'failed' => '失败（已中止）',
    'rolled_back' => '失败（已回滚）',
];
?>
<div class="page-head with-action">
  <div>
    <h1>更新与安装</h1>
    <p>检查新版本，并在这里上传升级包、主题包与插件包。程序不会自动下载；升级与安装都以你亲手传上来的包为准，先校验预览，确认后自动备份、失败回滚。</p>
  </div>
  <form method="post" action="index.php?r=admin.update" style="margin:0">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="check">
    <button class="btn btn-ghost btn-sm" type="submit">立即检查</button>
  </form>
</div>

<section class="panel" style="padding:12px 16px;margin-bottom:14px">
  <p style="margin:0;line-height:1.8">
    <b>升级提示：</b>优先用本页「程序升级」上传官方整包 / 增量包，程序会自动备份、校验并替换文件。
    <b>不要用面板文件管理器手动解压升级包</b>——以 root 解压容易留下文件所有者 / 权限错误（root 所有、权限 600 或目录属主 root），PHP 进程读不了会白屏，写不进目录则升级会在替换文件时失败。
    确实需要手动解压时，请按包内 <code>UPGRADE.txt</code> 把所有者改成站点运行用户（宝塔 / 1Panel 通常是 <code>www</code>），目录 755、文件 644。
    如果在预览里看到「目标目录不可写」，说明当前目录属主还不是站点运行用户：按提示里的命令改完权限，刷新本页重新上传升级包即可，不用重装。
  </p>
</section>

<!-- ============ 版本检查 ============ -->
<?php if ($hasNew): ?>
  <section class="panel upd-card is-new">
    <div class="upd-main">
      <div class="upd-kicker"><span class="upd-flag">有新版本</span></div>
      <div class="upd-ver"><?= $h($latest) ?></div>
      <?php if (($check['name'] ?? '') !== '' && $check['name'] !== $latest): ?>
        <p class="upd-name"><?= $h($check['name']) ?></p>
      <?php endif ?>
      <p class="upd-note">在 Gitee 下载新版整包或增量包，回到本页「程序升级」上传即可自动完成替换。</p>
      <a class="btn btn-sm upd-btn" href="<?= $h($check['url']) ?>" target="_blank" rel="noopener noreferrer">前往 Gitee 下载</a>
    </div>
    <div class="upd-side">
      <h2>升级步骤</h2>
      <ol class="upd-steps">
        <li>系统会先自动生成一份<b>升级前备份</b>（备份列表标「升级前自动」）。</li>
        <li>在本页「程序升级」上传整包或增量包，核对变更预览。</li>
        <li>输入密码与确认词，确认后自动替换、迁移；失败自动回滚。</li>
      </ol>
    </div>
  </section>
<?php elseif ($check['ok'] ?? false): ?>
  <section class="panel upd-card">
    <div class="upd-main">
      <div class="upd-kicker"><span class="upd-flag is-ok">已是最新</span></div>
      <div class="upd-ver"><?= $h($current) ?></div>
      <p class="upd-note">Gitee 上最新发行版也是这一版，暂时不用做什么。需要同版本重装时，仍可在下方上传整包。</p>
    </div>
  </section>
<?php else: ?>
  <section class="panel upd-card">
    <div class="upd-main">
      <div class="upd-kicker"><span class="upd-flag is-warn">检查失败</span></div>
      <div class="upd-ver"><?= $h($current) ?></div>
      <p class="upd-note">
        <?= $h((string) ($check['error'] ?? '未知原因')) ?>。
        很多虚拟主机默认禁止对外发起 HTTPS 请求，这种情况不影响论坛运行，直接去 Gitee 看一眼即可。
      </p>
      <a class="btn btn-ghost btn-sm" href="<?= $h(\App\Update::PAGE) ?>" target="_blank" rel="noopener noreferrer">打开 Gitee 发行版页</a>
    </div>
    <?php if ($at > 0 && $latest !== ''): ?>
      <div class="upd-side">
        <h2>上次看到</h2>
        <p class="upd-last"><?= $h($latest) ?> · <?= $h(date('Y-m-d H:i', $at)) ?></p>
        <p class="upd-note">这是上一次成功检查的结果，可能已经过期。</p>
      </div>
    <?php endif ?>
  </section>
<?php endif ?>

<?php if ($hasNew && ($check['body'] ?? '') !== ''): ?>
  <section class="panel form-panel">
    <h3>这一版改了什么</h3>
    <div class="markdown-body upd-notes"><?= Markdown::render((string) $check['body']) ?></div>
  </section>
<?php endif ?>

<?php if ($canUpgrade): ?>
<!-- ============ 程序升级 ============ -->
<section class="panel pad inst-panel" id="upgrade">
  <div class="inst-head">
    <h3>程序升级</h3>
    <span class="muted small">当前版本 v<?= $h($current) ?></span>
  </div>
  <p class="inst-tip muted small">
    支持<b>整包</b>（nuctalk-vX.Y.Z.zip，直接覆盖式升级）与<b>增量包</b>（nuctalk-upgrade-to-vX.Y.Z.zip，只含变更文件，需带 from_md5 校验的新格式）。
    只接收 zip，最大 64 MB<?= $uploadLimit > 0 ? '（服务器上传上限约 ' . $h($fmtSize($uploadLimit)) . '）' : '' ?>。升级只动程序文件，<b>不碰 data/</b> 与 config.php。
  </p>
  <form method="post" action="index.php?r=admin.update" enctype="multipart/form-data" class="inst-upload">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="up_upload">
    <input type="file" name="pkg" accept=".zip" required>
    <button class="btn btn-sm" type="submit">上传并预览</button>
  </form>

  <?php if ($upState): ?>
    <?php
    $uStatus = (string) ($upState['status'] ?? 'staged');
    $uMode = ($upState['mode'] ?? '') === 'incremental' ? '增量包' : '整包';
    $uConf = (array) ($upState['conflicts'] ?? []);
    $uWarn = (array) ($upState['warnings'] ?? []);
    ?>
    <?php if ($uStatus === 'staged'): ?>
      <div class="inst-preview<?= $uConf !== [] ? ' is-bad' : '' ?>">
        <h4>升级预览 · <?= $h($uMode) ?> <?= $h($upState['from_version'] ?? '') ?> → <?= $h($upState['to_version'] ?? '') ?></h4>
        <div class="inst-kv">
          <div><dt>目标版本</dt><dd><?= $h($upState['to_version'] ?? '') ?></dd></div>
          <div><dt>变更文件</dt><dd><?= (int) ($upState['file_count'] ?? 0) ?> 个（新增 <?= (int) ($upState['add_count'] ?? 0) ?> / 覆盖 <?= (int) ($upState['modify_count'] ?? 0) ?>）</dd></div>
          <div><dt>删除文件</dt><dd><?= count((array) ($upState['deletes'] ?? [])) ?> 个</dd></div>
          <div><dt>包大小</dt><dd><?= $h($fmtSize((int) ($upState['pkg_bytes'] ?? 0))) ?>（解压后约 <?= $h($fmtSize((int) ($upState['bytes_total'] ?? 0))) ?>）</dd></div>
          <?php if (! empty($upState['schema_to']) && ($upState['schema_to'] ?? '') !== ($upState['schema_from'] ?? '')): ?>
            <div><dt>数据库结构</dt><dd><?= $h($upState['schema_from'] ?? '') ?> → <?= $h($upState['schema_to'] ?? '') ?></dd></div>
          <?php endif ?>
        </div>

        <?php if ($uConf !== []): ?>
          <div class="inst-ul is-err"><b>无法执行（先处理这些冲突）：</b></div>
          <ul class="inst-ul is-err">
            <?php foreach ($uConf as $c): ?><li><?= $h($c) ?></li><?php endforeach ?>
          </ul>
        <?php endif ?>
        <?php if ($uWarn !== []): ?>
          <ul class="inst-ul is-warn">
            <?php foreach ($uWarn as $w): ?><li><?= $h($w) ?></li><?php endforeach ?>
          </ul>
        <?php endif ?>

        <details>
          <summary class="muted small" style="cursor:pointer">查看文件清单（<?= count((array) ($upState['files'] ?? [])) ?> 个文件<?= ! empty($upState['deletes']) ? ' + ' . count((array) $upState['deletes']) . ' 个删除' : '' ?>）</summary>
          <div class="inst-files">
            <?php foreach ((array) ($upState['files'] ?? []) as $f): ?>
              <div class="<?= ($f['action'] ?? '') === 'add' ? 'a' : 'm' ?>"><?= ($f['action'] ?? '') === 'add' ? '+' : '~' ?> <?= $h($f['path'] ?? '') ?></div>
            <?php endforeach ?>
            <?php foreach ((array) ($upState['deletes'] ?? []) as $d): ?>
              <div class="d">- <?= $h($d) ?></div>
            <?php endforeach ?>
          </div>
        </details>

        <?php if ($uConf === []): ?>
          <form method="post" action="index.php?r=admin.update" class="inst-confirm">
            <?= Util::csrfField() ?>
            <input type="hidden" name="act" value="up_execute">
            <input type="hidden" name="sid" value="<?= $h($upState['sid'] ?? '') ?>">
            <label class="inst-agree">
              <input type="checkbox" name="agree" value="1" required>
              <span>我已了解风险：升级会替换站点程序文件，并自动生成一份「升级前自动」备份（数据库结构有变更时会自动迁移，失败自动回滚程序文件）。</span>
            </label>
            <div class="inst-fields">
              <div class="inst-field">
                <label for="up-word">确认词</label>
                <input type="text" id="up-word" name="confirm_word" required autocomplete="off" placeholder="请输入「<?= $h(\Core\Upgrader::CONFIRM_WORD) ?>」两个字">
              </div>
              <div class="inst-field">
                <label for="up-pwd">当前登录账号（<?= $h($upState['user_name'] ?? '创始人') ?>）的密码</label>
                <input type="password" id="up-pwd" name="password" required autocomplete="current-password" placeholder="再次输入登录密码">
              </div>
            </div>
            <div class="inst-actions">
              <button class="btn btn-sm" type="submit">确认开始升级</button>
              <span class="muted small">过程：备份 → 快照 → 替换文件 → 迁移数据库</span>
            </div>
          </form>
          <form method="post" action="index.php?r=admin.update" style="margin-top:8px">
            <?= Util::csrfField() ?>
            <input type="hidden" name="act" value="up_cancel">
            <input type="hidden" name="sid" value="<?= $h($upState['sid'] ?? '') ?>">
            <button class="btn btn-ghost btn-sm" type="submit">取消这次升级</button>
          </form>
        <?php else: ?>
          <form method="post" action="index.php?r=admin.update" style="margin-top:10px">
            <?= Util::csrfField() ?>
            <input type="hidden" name="act" value="up_cancel">
            <input type="hidden" name="sid" value="<?= $h($upState['sid'] ?? '') ?>">
            <button class="btn btn-ghost btn-sm" type="submit">放弃这次升级</button>
          </form>
        <?php endif ?>
      </div>
    <?php else: ?>
      <div class="inst-status<?= $uStatus === 'done' ? ' is-ok' : ($uStatus === 'migrating' || $uStatus === 'running' ? '' : ' is-err') ?>">
        <b>升级任务 · <?= $h($statusLabel[$uStatus] ?? $uStatus) ?>（<?= $h($upState['from_version'] ?? '') ?> → <?= $h($upState['to_version'] ?? '') ?>，<?= $h($uMode) ?>）</b><br>
        <?php if (($upState['error'] ?? '') !== ''): ?>
          <?= $h($upState['error']) ?><br>
        <?php endif ?>
        <?php if (! empty($upState['backup_id'])): ?>
          升级前自动备份：<code><?= $h($upState['backup_id']) ?></code>（在 <a href="index.php?r=admin.maintenance">维护工具 → 备份与恢复</a> 里可下载或恢复）<br>
        <?php endif ?>
        <?php if ($uStatus === 'migrating' || $uStatus === 'running'): ?>
          <a class="btn btn-sm" href="index.php?r=admin.update&amp;up_step=migrate&amp;sid=<?= $h($upState['sid'] ?? '') ?>">继续完成数据库迁移</a>
        <?php else: ?>
          <a class="btn btn-ghost btn-sm" href="index.php?r=admin.update">返回更新与安装</a>
        <?php endif ?>
      </div>
    <?php endif ?>
  <?php endif ?>
</section>
<?php endif ?>

<?php if ($canExtensions): ?>
<!-- ============ 主题与插件安装 ============ -->
<section class="panel pad inst-panel" id="extensions">
  <div class="inst-head">
    <h3>主题与插件安装</h3>
    <span class="muted small">上传 zip 安装 · 删除需先停用 / 非当前主题</span>
  </div>
  <p class="inst-tip muted small">
    主题包内含 <code>theme.json</code>，插件包内含 <code>plugin.json</code>；支持根目录直放、套一层目录、<code>themes/&lt;slug&gt;/</code> 或 <code>plugins/&lt;slug&gt;/</code> 几种打包方式（README 等目录外文件会被忽略）。
    安装会写入会被执行的 PHP 文件，需再次输入当前密码确认；同名目录会先备份旧版，失败自动还原。
  </p>

  <div class="inst-grid">
    <form method="post" action="index.php?r=admin.update" enctype="multipart/form-data" class="inst-upload">
      <?= Util::csrfField() ?>
      <input type="hidden" name="act" value="ext_upload">
      <input type="hidden" name="kind" value="theme">
      <span class="inst-box-t">安装主题包</span>
      <p class="inst-box-d">如 nuctalk-theme-blue3.zip：解压到 themes/&lt;目录名&gt;/，装好后到「站点设置 → 站点外观」选择启用。</p>
      <input type="file" name="pkg" accept=".zip" required>
      <button class="btn btn-sm" type="submit">上传主题包并预览</button>
    </form>
    <form method="post" action="index.php?r=admin.update" enctype="multipart/form-data" class="inst-upload">
      <?= Util::csrfField() ?>
      <input type="hidden" name="act" value="ext_upload">
      <input type="hidden" name="kind" value="plugin">
      <span class="inst-box-t">安装插件包</span>
      <p class="inst-box-d">解压到 plugins/&lt;目录名&gt;/，装好后默认未启用，到「插件管理」启用后生效。</p>
      <input type="file" name="pkg" accept=".zip" required>
      <button class="btn btn-sm" type="submit">上传插件包并预览</button>
    </form>
  </div>

  <?php if ($extState): ?>
    <div class="inst-preview">
      <h4>安装预览 · <?= $h($kindLabel[$extState['kind'] ?? ''] ?? '扩展') ?>「<?= $h($extState['name'] ?? '') ?>」</h4>
      <div class="inst-kv">
        <div><dt>类型</dt><dd><?= $h($kindLabel[$extState['kind'] ?? ''] ?? '') ?></dd></div>
        <div><dt>目录名</dt><dd><?= $h($extState['slug'] ?? '') ?></dd></div>
        <div><dt>版本</dt><dd><?= $h($extState['version'] ?? '') ?></dd></div>
        <div><dt>作者</dt><dd><?= $h(($extState['author'] ?? '') !== '' ? $extState['author'] : '—') ?></dd></div>
        <div><dt>文件</dt><dd><?= (int) ($extState['file_count'] ?? 0) ?> 个 · <?= $h($fmtSize((int) ($extState['bytes_total'] ?? 0))) ?></dd></div>
        <div><dt>程序要求</dt><dd><?= $h(($extState['requires'] ?? '') !== '' ? $extState['requires'] : '未声明') ?></dd></div>
      </div>
      <?php if (($extState['description'] ?? '') !== ''): ?>
        <p class="muted small" style="margin:0 0 8px;line-height:1.7"><?= $h($extState['description']) ?></p>
      <?php endif ?>
      <?php if (! empty($extState['warnings'])): ?>
        <ul class="inst-ul is-warn">
          <?php foreach ((array) $extState['warnings'] as $w): ?><li><?= $h($w) ?></li><?php endforeach ?>
        </ul>
      <?php endif ?>
      <details>
        <summary class="muted small" style="cursor:pointer">查看将要写入的文件（<?= count((array) ($extState['files'] ?? [])) ?> 个）</summary>
        <div class="inst-files">
          <?php foreach ((array) ($extState['files'] ?? []) as $f): ?>
            <div>+ <?= $h($extState['kind'] === 'theme' ? 'themes/' : 'plugins/') ?><?= $h($extState['slug'] ?? '') ?>/<?= $h($f['inner'] ?? '') ?></div>
          <?php endforeach ?>
        </div>
      </details>

      <form method="post" action="index.php?r=admin.update" class="inst-confirm">
        <?= Util::csrfField() ?>
        <input type="hidden" name="act" value="ext_execute">
        <input type="hidden" name="xsid" value="<?= $h($extState['sid'] ?? '') ?>">
        <div class="inst-fields">
          <div class="inst-field">
            <label for="ext-pwd">当前登录账号（<?= $h($extState['user_name'] ?? '创始人') ?>）的密码</label>
            <input type="password" id="ext-pwd" name="password" required autocomplete="current-password" placeholder="再次输入登录密码">
          </div>
        </div>
        <div class="inst-actions">
          <button class="btn btn-sm" type="submit">确认安装<?= ! empty($extState['overwrite']) ? '（覆盖已装版本）' : '' ?></button>
          <span class="muted small">写入目录：<?= $h($extState['kind'] === 'theme' ? 'themes/' : 'plugins/') ?><?= $h($extState['slug'] ?? '') ?>/</span>
        </div>
      </form>
      <form method="post" action="index.php?r=admin.update" style="margin-top:8px">
        <?= Util::csrfField() ?>
        <input type="hidden" name="act" value="ext_cancel">
        <input type="hidden" name="xsid" value="<?= $h($extState['sid'] ?? '') ?>">
        <button class="btn btn-ghost btn-sm" type="submit">取消安装</button>
      </form>
    </div>
  <?php endif ?>

  <?php if ($delTarget): ?>
    <?php $dtKind = (string) $delTarget['kind']; $dtBlocked = ! empty($delTarget['is_current']) || ! empty($delTarget['enabled']); ?>
    <div class="inst-preview is-bad">
      <h4>删除<?= $h($kindLabel[$dtKind] ?? '扩展') ?>「<?= $h($delTarget['name'] ?? '') ?>」</h4>
      <?php if ($dtBlocked): ?>
        <p class="inst-ul is-err" style="margin:0 0 8px">
          <?= $dtKind === 'theme' ? '这是当前正在使用的主题，请先到「站点设置 → 站点外观」切到其它主题后再删除。' : '这个插件正在启用中，请先到「插件管理」停用它后再删除。' ?>
        </p>
        <a class="btn btn-ghost btn-sm" href="index.php?r=admin.update">返回</a>
      <?php else: ?>
        <p class="muted small" style="margin:0 0 10px;line-height:1.7">
          将删除目录 <?= $h(($dtKind === 'theme' ? 'themes/' : 'plugins/') . $delTarget['slug']) ?> 及其中所有文件，不可撤销。
        </p>
        <form method="post" action="index.php?r=admin.update" class="inst-confirm">
          <?= Util::csrfField() ?>
          <input type="hidden" name="act" value="ext_delete">
          <input type="hidden" name="kind" value="<?= $h($dtKind) ?>">
          <input type="hidden" name="slug" value="<?= $h($delTarget['slug'] ?? '') ?>">
          <div class="inst-fields">
            <div class="inst-field">
              <label for="del-pwd">当前登录账号的密码</label>
              <input type="password" id="del-pwd" name="password" required autocomplete="current-password" placeholder="再次输入登录密码">
            </div>
          </div>
          <div class="inst-actions">
            <button class="btn rst-btn-danger btn-sm" type="submit">确认删除</button>
            <a class="btn btn-ghost btn-sm" href="index.php?r=admin.update">取消</a>
          </div>
        </form>
      <?php endif ?>
    </div>
  <?php endif ?>

  <div class="inst-lists">
    <div class="inst-list">
      <h4>已安装主题（<?= count($themes) ?>）</h4>
      <table class="data-table">
        <thead><tr><th>主题</th><th>目录</th><th>版本</th><th>操作</th></tr></thead>
        <tbody>
        <?php foreach ($themes as $key => $t): ?>
          <?php $isUser = ! empty($t['user']); $isCur = $curTheme === $key; ?>
          <tr>
            <td>
              <strong><?= $h($t['name'] ?? $key) ?></strong>
              <?php if ($isCur): ?><span class="inst-tag is-cur">当前</span><?php endif ?>
              <?php if (! $isUser): ?><span class="inst-tag">内置配色</span><?php endif ?>
            </td>
            <td class="muted small mono"><?= $h($isUser ? $key : '—') ?></td>
            <td class="muted small"><?= $h(($t['version'] ?? '') !== '' ? $t['version'] : '—') ?></td>
            <td>
              <?php if ($isUser): ?>
                <?php if ($isCur): ?>
                  <span class="inst-del is-off" title="当前主题不能删除">删除</span>
                <?php else: ?>
                  <a class="inst-del" href="index.php?r=admin.update&amp;ext_del=theme&amp;slug=<?= $h($key) ?>">删除</a>
                <?php endif ?>
              <?php else: ?>
                <span class="muted small">随程序升级</span>
              <?php endif ?>
            </td>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
    </div>
    <div class="inst-list">
      <h4>已安装插件（<?= count($plugins) ?>）</h4>
      <?php if ($plugins === []): ?>
        <p class="muted small" style="margin:0;padding:12px">还没有插件，上传一个插件包试试。</p>
      <?php else: ?>
        <table class="data-table">
          <thead><tr><th>插件</th><th>目录</th><th>版本</th><th>操作</th></tr></thead>
          <tbody>
          <?php foreach ($plugins as $slug => $p): ?>
            <?php $enabled = ! empty($p['enabled']); ?>
            <tr>
              <td>
                <strong><?= $h($p['name'] ?? $slug) ?></strong>
                <?php if ($enabled): ?><span class="inst-tag is-cur">已启用</span><?php else: ?><span class="inst-tag">未启用</span><?php endif ?>
              </td>
              <td class="muted small mono"><?= $h($slug) ?></td>
              <td class="muted small"><?= $h($p['version'] ?? '—') ?></td>
              <td>
                <?php if ($enabled): ?>
                  <span class="inst-del is-off" title="请先在插件管理停用">删除</span>
                <?php else: ?>
                  <a class="inst-del" href="index.php?r=admin.update&amp;ext_del=plugin&amp;slug=<?= $h($slug) ?>">删除</a>
                <?php endif ?>
              </td>
            </tr>
          <?php endforeach ?>
          </tbody>
        </table>
      <?php endif ?>
    </div>
  </div>
</section>
<?php endif ?>

<?php if ($history !== []): ?>
<section class="panel pad inst-panel">
  <h3>最近升级记录</h3>
  <div class="tbl-wrap">
    <table class="data-table">
      <thead><tr><th>时间</th><th>版本</th><th>方式</th><th>结果</th><th>操作人</th><th>升级前备份</th></tr></thead>
      <tbody>
      <?php foreach ($history as $hi): ?>
        <tr>
          <td class="muted small"><?= $h(Util::local((string) ($hi['at'] ?? ''), 'Y-m-d H:i')) ?></td>
          <td><?= $h(($hi['from_version'] ?? '') . ' → ' . ($hi['to_version'] ?? '')) ?></td>
          <td class="muted small"><?= ($hi['mode'] ?? '') === 'incremental' ? '增量包' : '整包' ?></td>
          <td>
            <?php if (! empty($hi['ok'])): ?>
              <span class="tag ok">成功</span>
            <?php else: ?>
              <span class="tag tag-warn">失败</span>
              <?php if (($hi['error'] ?? '') !== ''): ?><br><span class="muted small"><?= $h(mb_strimwidth((string) $hi['error'], 0, 90, '…')) ?></span><?php endif ?>
            <?php endif ?>
          </td>
          <td class="muted small"><?= $h($hi['by'] ?? '—') ?></td>
          <td class="mono small"><?= $h(($hi['backup_id'] ?? '') !== '' ? $hi['backup_id'] : '—') ?></td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif ?>

<p class="muted small upd-foot">
  <?php if ($at > 0): ?>
    上次检查：<?= $h(date('Y-m-d H:i', $at)) ?> ·
  <?php endif ?>
  当前程序版本 <b><?= $h($current) ?></b> ·
  数据库结构版本 <b><?= $h(\Core\Upgrader::schemaNow() ?: '未知') ?></b> ·
  <a href="<?= $h(\App\Update::PAGE) ?>" target="_blank" rel="noopener noreferrer">全部发行版</a>
</p>
