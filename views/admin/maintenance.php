<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var string|null $result @var array $env @var array $counts @var array $att @var array $backups
 *  @var array $checks @var array $missing @var array $recentErrors */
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
      <span class="muted small">7 天前草稿、过期令牌、30 天前会话</span>
    </form>
  </div>
</section>

<section class="panel pad" style="margin-top:12px">
  <h3>附件与数据库</h3>
  <div class="mt-actions">
    <form method="post" action="index.php?r=admin.maintenance" onsubmit="return confirm('将删除未被帖子引用的附件记录与文件，确认执行？')">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="orphans">
      <button class="btn btn-sm" type="submit">清理孤立附件</button>
      <span class="muted small">当前 <?= (int) $att['orphans'] ?> 个待清理</span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="backup">
      <button class="btn btn-sm" type="submit">生成数据库备份</button>
      <span class="muted small">SQLite 快照，存至 data/backups/</span>
    </form>
    <form method="post" action="index.php?r=admin.maintenance">
      <?= Util::csrfField() ?><input type="hidden" name="task" value="vacuum">
      <button class="btn btn-sm" type="submit">整理数据库</button>
      <span class="muted small">VACUUM 回收碎片空间</span>
    </form>
  </div>

  <?php if ($backups): ?>
    <table class="data-table" style="margin-top:14px">
      <tr><th>最近备份</th><th>大小</th><th>时间</th></tr>
      <?php foreach ($backups as $b): ?>
        <tr>
          <td class="mono"><?= Util::e($b['name']) ?></td>
          <td><?= Util::e(\App\Attachment::formatSize($b['size'])) ?></td>
          <td class="muted"><?= Util::e(gmdate('Y-m-d H:i', $b['time'])) ?> UTC</td>
        </tr>
      <?php endforeach ?>
    </table>
  <?php endif ?>
</section>
