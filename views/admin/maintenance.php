<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var string|null $result @var array $env @var array $counts @var array $att @var array $backups
 *  @var int $backupTotal @var array $checks @var array $missing @var array $recentErrors
 *  @var bool $canRestore @var array $restoreHistory @var array $restoreInbox */
use Core\Util;
$modeOn = ($env['维护模式'] ?? '关闭') === '开启中';
?>
<div class="page-head"><h2>维护工具</h2><p class="muted">出事时的救命按钮。所有操作都会写入审计日志。</p></div>

<?php if ($result): ?><div class="flash"><?= Util::e($result) ?></div><?php endif ?>

<?php if (! empty($missing)): ?>
  <div class="form-error" style="margin-bottom:12px">
    <span class="ico">!</span>
    <span>有文件没上传完整：<b><?= Util::e(implode('、', $missing)) ?></b>。请重新上传发布包内的这些文件。</span>
  </div>
<?php endif ?>

<section class="panel pad <?= $modeOn ? 'panel-warn' : '' ?>">
  <div class="mt-head">
    <div>
      <h3>维护模式<?= $modeOn ? ' <span class="tag tag-warn">正在开启</span>' : '' ?></h3>
      <p class="muted small">
        <?php if ($modeOn): ?>
          普通用户当前看到维护页，管理员账号仍可正常浏览与操作。改完记得关掉。
        <?php else: ?>
          开启后前台对普通用户显示维护页（HTTP 503），管理员不受影响。适合升级、改库、换主题前临时挂起。
        <?php endif ?>
      </p>
    </div>
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?>
      <input type="hidden" name="task" value="<?= $modeOn ? 'mode_off' : 'mode_on' ?>">
      <button class="btn btn-sm <?= $modeOn ? 'btn-primary' : '' ?>" type="submit"><?= $modeOn ? '关闭维护模式' : '开启维护模式' ?></button>
    </form>
  </div>
</section>

<div class="admin-grid" style="margin-top:12px">
  <section class="panel pad">
    <h3>运行环境</h3>
    <table class="data-table">
      <?php foreach ($env as $k => $v): ?><tr><th><?= Util::e($k) ?></th><td><?= Util::e($v) ?></td></tr><?php endforeach ?>
    </table>
  </section>
  <section class="panel pad">
    <h3>数据概览</h3>
    <table class="data-table">
      <?php foreach ($counts as $k => $v): ?><tr><th><?= Util::e($k) ?></th><td><?= (int) $v ?></td></tr><?php endforeach ?>
      <tr><th>附件</th><td><?= (int) $att['count'] ?> 个 · <?= Util::e(\App\Attachment::formatSize((int) $att['size'])) ?></td></tr>
      <tr><th>图片展示版</th><td>
        <?= (int) ($att['opt_count'] ?? 0) ?> 个 · <?= Util::e(\App\Attachment::formatSize((int) ($att['opt_size'] ?? 0))) ?>
        <?php if ((int) ($att['opt_pending'] ?? 0) > 0): ?>
          <span class="muted small">（另有 <?= (int) $att['opt_pending'] ?> 张待生成）</span>
        <?php endif ?>
      </td></tr>
      <tr><th>孤立附件</th><td><?= (int) $att['orphans'] ?> 个</td></tr>
    </table>
  </section>
</div>

<section class="panel pad" style="margin-top:12px">
  <h3>上传链路自检</h3>
  <p class="muted small">上传失败时先看这里：哪一行是红叉，问题就在那一步。自检会真的往目录写一个临时文件再删掉。</p>
  <table class="data-table">
    <tr><th style="width:260px">检查项</th><th style="width:60px">结果</th><th>说明</th></tr>
    <?php foreach ($checks as $c): ?>
      <tr>
        <td><?= Util::e($c[0]) ?></td>
        <td>
          <?php if ($c[1] === true): ?><span class="tag ok">通过</span>
          <?php elseif ($c[1] === false): ?><span class="tag tag-warn">失败</span>
          <?php else: ?><span class="muted">—</span><?php endif ?>
        </td>
        <td class="muted small"><?= Util::e($c[2]) ?></td>
      </tr>
    <?php endforeach ?>
  </table>
</section>

<?php if (! empty($recentErrors)): ?>
<section class="panel pad" style="margin-top:12px">
  <h3>最近的错误日志</h3>
  <p class="muted small">来自 data/logs/，只保留最近的记录。升级后如果某页还是打不开，把这里的内容发我就能定位。</p>
  <pre class="log-box"><?= Util::e(implode("\n", $recentErrors)) ?></pre>
</section>
<?php endif ?>

<section class="panel pad" style="margin-top:12px">
  <h3>常规维护</h3>
  <div class="mt-actions">
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="recount">
      <button class="btn btn-sm" type="submit">重算计数</button>
      <span class="muted small">修正版块主题数、用户发帖数等冗余字段</span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="reindex">
      <button class="btn btn-sm" type="submit">重建搜索索引</button>
      <span class="muted small">帖子量大时较慢，建议低峰执行</span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="cache">
      <button class="btn btn-sm" type="submit">清空缓存</button>
      <span class="muted small">删除 data/cache 并重置 OPcache</span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="cleanup">
      <button class="btn btn-sm" type="submit">清理过期数据</button>
      <span class="muted small">7 天前草稿、过期令牌、30 天前会话，并清理 data/sessions 残留锁文件</span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="optimize_batch">
      <button class="btn btn-sm" type="submit">优化下一批图片</button>
      <span class="muted small">
        <?php if ((int) ($att['opt_pending'] ?? 0) > 0): ?>
          还剩 <?= (int) $att['opt_pending'] ?> 张待生成，每次约 30 张，可连续点
        <?php else: ?>
          历史图片都已生成展示版
        <?php endif ?>
      </span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance" onsubmit="return confirm('将删除所有图片展示版（原图不受影响），前台改回使用原图。确认执行？')">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="optimize_clear">
      <button class="btn btn-sm" type="submit">清除全部展示版</button>
      <span class="muted small">回退开关：原图不动，当前占用 <?= Util::e(\App\Attachment::formatSize((int) ($att['opt_size'] ?? 0))) ?></span>
    </form>
  </div>
</section>

<section class="panel pad" style="margin-top:12px">
  <div class="mt-head">
    <div>
      <h3>备份管理 <span class="tag tag-plain">数据库 + 附件</span></h3>
      <p class="muted small">
        生成一份包含数据库与全部附件的完整备份包，下载后即可带走。不含 <code>data/config.php</code>、日志和旧备份。
        后台支持<b>一键恢复</b>（高危，见下方风险提示）；也可以下载备份包后按包内 <code>RESTORE.txt</code> 手工恢复。
        备份等于整站数据，下载后请及时删除服务器副本。
      </p>
      <?php $storageNote = \Core\Storage::backupNote(); ?>
      <?php if ($storageNote !== ''): ?>
        <p class="small" style="margin-top:6px;padding:8px 10px;border-radius:8px;background:var(--warn-bg,#fff8e6);color:var(--warn-fg,#7a5200)">
          <b>对象存储：</b><?= Util::e($storageNote) ?>
        </p>
      <?php endif ?>
    </div>
  </div>

  <?php /* ================= 风险提示：一键恢复（写清楚，避免误点） ================= */ ?>
  <div class="rst-risk" style="margin-top:10px">
    <div class="rst-risk-hd"><span class="rst-flag">高风险</span><b>一键恢复会把整个站点回退到备份的时间点，操作前请先读完</b></div>
    <ul>
      <li><b>替换范围：</b>数据库 + <code>data/uploads/</code> 附件会一起被替换为备份生成时的状态；备份之后新增或修改的<b>主题、回复、用户、附件、站点设置、密码</b>都会消失 / 回退。</li>
      <li><b>先存回滚点：</b>每次恢复开始前，系统会自动为当前站点生成一份完整备份（回滚点，列表里标「恢复前自动」）。回滚点生成失败不会动手；执行中任一步失败会自动用回滚点回滚。</li>
      <li><b>会全员重新登录：</b>恢复完成后全站会话清空，所有人（包括你）都要用<b>备份时点的账号密码</b>重新登录。备份之后改过的密码会回退成旧密码。</li>
      <li><b>不恢复：</b><code>data/config.php</code>、头像（data/avatars/）、Logo（data/branding/）、插件文件；这些保持当前状态。</li>
      <li><b>会被拦截：</b>表前缀不同、数据库类型不同（SQLite ↔ MySQL）、备份结构比程序新、备份包损坏 / 校验不一致、磁盘空间不足，以及（MySQL）当前数据库账号缺少建表权限。跨库名 / 跨账号可以恢复（SQL 不含库名与账号）。</li>
      <li><b>执行期间：</b>站点进入维护模式（普通用户 503），直到恢复结束或回滚完成。恢复仅<b>创始人</b>（或被授予「恢复备份」权限的账号）可用，确认时还要再次输入当前登录密码与确认词。</li>
      <li><b>回滚点不会自动清理：</b>它和普通备份一样留在列表里，确认不再需要撤销后请手动删除；撤销前不要删它。</li>
    </ul>
  </div>

  <?php if (empty($canRestore)): ?>
    <p class="small" style="margin:8px 0 0;padding:8px 10px;border-radius:8px;background:var(--subtle);border:1px solid var(--soft);color:var(--muted)">
      当前账号没有「恢复备份」权限：可以生成、下载、校验、删除备份，但看不到「恢复」入口。需要恢复请联系创始人授予 <code>system.restore</code> 权限。
    </p>
  <?php endif ?>

  <div class="mt-actions" style="margin-top:10px">
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="backup_create">
      <button class="btn btn-sm btn-primary" type="submit">生成完整备份</button>
      <span class="muted small">
        <?= \Core\DB::driver() === 'mysql' ? 'MySQL 分卷 SQL' : 'SQLite 快照' ?> + 附件，存至 data/backups/
      </span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance" onsubmit="return confirm('将删除未被帖子引用的附件记录与文件，确认执行？')">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="orphans">
      <button class="btn btn-sm" type="submit">清理孤立附件</button>
      <span class="muted small">当前 <?= (int) $att['orphans'] ?> 个待清理</span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="vacuum">
      <button class="btn btn-sm" type="submit">整理数据库</button>
      <span class="muted small">VACUUM 回收碎片空间（仅 SQLite）</span>
    </form>
  </div>

  <?php if ($backups): ?>
    <div class="bk-bar">
      <span>共 <b><?= count($backups) ?></b> 份备份，占用 <b><?= Util::e(\App\Attachment::formatSize((int) $backupTotal)) ?></b></span>
      <span class="muted small">建议只留最近 1–2 份；旧包下载到本地后删除</span>
    </div>
    <div class="tbl-wrap">
      <table class="data-table">
        <tr>
          <th>备份</th><th>时间</th><th>驱动</th><th>数据库</th><th>附件</th><th>总大小</th><th>状态</th><th style="width:172px">操作</th>
        </tr>
        <?php foreach ($backups as $b): ?>
          <?php $purpose = (string) ($b['purpose'] ?? 'manual'); $isPre = $purpose === 'pre_restore'; $isUp = $purpose === 'pre_upgrade'; ?>
          <tr>
            <td class="mono">
              <?= Util::e($b['name']) ?>
              <?php if (! empty($b['legacy'])): ?><span class="tag tag-plain">旧版快照</span><?php endif ?>
              <?php if ($isPre): ?><span class="tag tag-warn" title="恢复前系统自动生成的当前站点备份，用于失败回滚或撤销这次恢复；不会自动清理">恢复前自动</span><?php endif ?>
              <?php if ($isUp): ?><span class="tag tag-warn" title="升级前系统自动生成的站点备份，用于升级失败时恢复；不会自动清理">升级前自动</span><?php endif ?>
            </td>
            <td class="muted"><?= Util::e(Util::local((string) $b['created_at'])) ?></td>
            <td><?= $b['driver'] === 'mysql' ? 'MySQL' : 'SQLite' ?></td>
            <td><?= Util::e(\App\Attachment::formatSize((int) $b['db_size'])) ?></td>
            <td>
              <?php if (! empty($b['include_attachments'])): ?>
                <?= (int) $b['att_count'] ?> 个 · <?= Util::e(\App\Attachment::formatSize((int) $b['att_bytes'])) ?>
              <?php else: ?>
                <span class="muted">—</span>
              <?php endif ?>
            </td>
            <td><b><?= Util::e(\App\Attachment::formatSize((int) $b['size'])) ?></b></td>
            <td>
              <?php if ($b['status'] === 'ok'): ?>
                <span class="tag ok">完好</span>
              <?php elseif ($b['status'] === 'broken'): ?>
                <span class="tag tag-warn">异常</span>
              <?php else: ?>
                <span class="tag tag-plain">未校验</span>
              <?php endif ?>
            </td>
            <td>
              <div class="bk-acts">
                <?php if (! empty($canRestore) && empty($b['legacy']) && $b['status'] === 'ok'): ?>
                  <a class="btn btn-sm btn-danger" href="index.php?r=admin.maintenance&amp;restore=inspect&amp;id=<?= Util::e(rawurlencode((string) $b['id'])) ?>"
                     title="先进入检查报告页，看清风险与影响范围后再确认；不会直接开始">检查并恢复</a>
                <?php endif ?>
                <form method="post" action="index.php?r=admin.maintenance">
                  <?= Util::csrfField() ?><input type="hidden" name="task" value="backup_download">
                  <input type="hidden" name="id" value="<?= Util::e($b['id']) ?>">
                  <button class="btn btn-sm btn-primary" type="submit">下载</button>
                </form>
                <form method="post" action="index.php?r=admin.maintenance">
                  <?= Util::csrfField() ?><input type="hidden" name="task" value="backup_verify">
                  <input type="hidden" name="id" value="<?= Util::e($b['id']) ?>">
                  <button class="btn btn-sm" type="submit">校验</button>
                </form>
                <form method="post" action="index.php?r=admin.maintenance" onsubmit="return confirm('删除这份备份？ZIP 与清单会一起删除，不可恢复。<?= $isPre ? '这是恢复前自动生成的回滚点，删除后无法用它撤销恢复！' : '' ?>')">
                  <?= Util::csrfField() ?><input type="hidden" name="task" value="backup_delete">
                  <input type="hidden" name="id" value="<?= Util::e($b['id']) ?>">
                  <button class="btn btn-sm btn-danger" type="submit">删除</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach ?>
      </table>
    </div>
  <?php else: ?>
    <p class="muted small" style="margin-top:14px">还没有备份。点上面的「生成完整备份」生成第一份。</p>
  <?php endif ?>

  <?php /* ================= 最近一次恢复 ================= */ ?>
  <?php if (! empty($restoreHistory)): ?>
    <?php
    $latestR = $restoreHistory[0];
    $stMap = [
      'done' => ['恢复完成', 'ok'],
      'rolled_back' => ['失败，已自动回滚', 'tag-warn'],
      'rollback_failed' => ['恢复与回滚均失败（需人工处理）', 'tag-warn'],
      'failed' => ['未开始 / 已中止，数据未改动', 'tag-warn'],
      'probe_failed' => ['数据库账号权限不足，未开始', 'tag-warn'],
    ];
    $lst = $stMap[(string) ($latestR['status'] ?? '')] ?? [(string) ($latestR['status'] ?? ''), 'tag-plain'];
    ?>
    <div class="bk-bar" style="margin-top:16px">
      <span><b>最近一次恢复</b> <span class="tag <?= Util::e($lst[1]) ?>"><?= Util::e($lst[0]) ?></span></span>
      <span class="muted small">记录保留最近 10 次；恢复日志在 data/logs/restore-*.log</span>
    </div>
    <table class="data-table">
      <tr>
        <th style="width:120px">时间</th><th>来源</th><th>操作人</th><th>回滚点（恢复前自动备份）</th><th style="width:190px">操作</th>
      </tr>
      <tr>
        <td class="muted"><?= Util::e(Util::local((string) ($latestR['at'] ?? ''))) ?></td>
        <td class="mono"><?= Util::e((string) ($latestR['source_name'] ?? '')) ?></td>
        <td><?= Util::e((string) ($latestR['operator_name'] ?? '—')) ?></td>
        <td class="mono">
          <?= Util::e((string) (($latestR['rollback_id'] ?? '') !== '' ? $latestR['rollback_id'] : '—')) ?>
          <?php if (! empty($latestR['rollback_id'])): ?><span class="tag tag-warn">恢复前自动</span><?php endif ?>
        </td>
        <td>
          <div class="bk-acts">
            <?php if (! empty($canRestore) && ($latestR['status'] ?? '') === 'done' && ! empty($latestR['rollback_id'])): ?>
              <a class="btn btn-sm btn-danger" href="index.php?r=admin.maintenance&amp;restore=inspect&amp;id=<?= Util::e(rawurlencode((string) $latestR['rollback_id'])) ?>"
                 title="对回滚点再发起一次恢复：会先检查、再要求重新登录并输入密码确认">撤销这次恢复</a>
            <?php endif ?>
            <a class="btn btn-sm" href="index.php?r=admin.maintenance&amp;restore=run&amp;rid=<?= Util::e(rawurlencode((string) ($latestR['rid'] ?? ''))) ?>">查看结果</a>
          </div>
        </td>
      </tr>
    </table>
    <?php if (($latestR['status'] ?? '') === 'done' && ! empty($latestR['rollback_id'])): ?>
      <p class="small muted" style="margin:6px 0 0">
        回滚点 <code><?= Util::e((string) $latestR['rollback_id']) ?></code> 保存的是那次恢复<b>之前</b>的站点状态，用来「撤销这次恢复」。
        它不会自动清理；确认不再需要撤销后可在备份列表中手动删除。
      </p>
    <?php endif ?>
    <?php if (! empty($latestR['error'])): ?>
      <p class="small" style="margin:6px 0 0;color:#8E2A22">结束原因：<?= Util::e((string) $latestR['error']) ?></p>
    <?php endif ?>
  <?php endif ?>

  <?php /* ================= 从外部备份包恢复 ================= */ ?>
  <?php if (! empty($canRestore)): ?>
    <div class="bk-bar" style="margin-top:16px">
      <span><b>从外部备份包恢复</b> <span class="tag tag-warn">高风险 · 先检查再确认</span></span>
      <span class="muted small">支持同驱动、同表前缀的 NucTalk 完整备份包（站内生成的或换主机后带过来的）</span>
    </div>
    <div class="rst-risk rst-risk-compact" style="margin:8px 0 10px">
      <p>
        <b>提醒：</b>恢复外部包同样会整体替换数据库与附件、清空全员会话，并在开始前自动生成当前站点的回滚点。
        点「检查并恢复」只会先做只读预检并展示拦截项 / 影响范围，不会立刻改动数据；预检通过后还要勾选确认、输入登录密码与确认词「恢复」才会执行。
        数据库类型不同、表前缀不同、备份比程序新、包损坏都会被拦下。
      </p>
    </div>
    <div class="mt-actions">
      <form method="post" action="index.php?r=admin.maintenance&amp;restore=upload" enctype="multipart/form-data">
        <?= Util::csrfField() ?><input type="hidden" name="task" value="restore_upload">
        <input type="file" name="backup_zip" accept=".zip,application/zip" required>
        <button class="btn btn-sm" type="submit">上传并检查</button>
        <span class="muted small">
          小包可直接上传（当前服务器上限约 <?= Util::e(\Core\Env::size(\Core\Env::uploadLimit())) ?>）；
          更大的包请用主机面板或 FTP 把 zip 放进 <code>data/restore_inbox/</code>，刷新本页后会出现在下方列表。
        </span>
      </form>
    </div>
    <?php if (! empty($restoreInbox)): ?>
      <div class="tbl-wrap" style="margin-top:8px">
        <table class="data-table">
          <tr><th>收件目录 data/restore_inbox/ 中的备份包</th><th style="width:110px">大小</th><th style="width:150px">上传时间</th><th style="width:120px">操作</th></tr>
          <?php foreach ($restoreInbox as $ib): ?>
            <tr>
              <td class="mono"><?= Util::e($ib['name']) ?></td>
              <td><?= Util::e(\App\Attachment::formatSize((int) $ib['bytes'])) ?></td>
              <td class="muted"><?= Util::e(Util::local(gmdate('c', (int) $ib['mtime']))) ?></td>
              <td>
                <a class="btn btn-sm btn-danger" href="index.php?r=admin.maintenance&amp;restore=inspect&amp;inbox=<?= Util::e(rawurlencode((string) $ib['name'])) ?>">检查并恢复</a>
              </td>
            </tr>
          <?php endforeach ?>
        </table>
      </div>
      <p class="small muted" style="margin:6px 0 0">预检通过并开始恢复后，收件目录里的原始文件会在恢复成功时自动删除；预检被拦截时不会动它。</p>
    <?php else: ?>
      <p class="small muted" style="margin:6px 0 0">收件目录里目前没有待恢复的备份包。</p>
    <?php endif ?>
  <?php endif ?>
</section>
