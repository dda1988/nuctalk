<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 一键恢复页（views/admin/restore.php）
 *
 * 由 App\Restore 渲染，支持五种模式：
 *   report  —— 预检报告 + 确认（风险提示写足）
 *   run     —— 进度页（JS 串行 POST task=restore_step）
 *   result  —— 结果（成功 / 已自动回滚 / 回滚失败 / 未开始失败）
 *   message —— 简单消息
 *   locked_orphan —— 有锁但状态文件丢失
 *
 * 注意：这里不能直接查数据库（恢复途中库可能是半导入状态），所有数据由控制器传入。
 */

use Core\Util;

/** @var string $mode @var array|null $state @var array|null $me */
$mode = (string) ($mode ?? 'message');
$st = is_array($state ?? null) ? $state : [];
$h = static fn ($v): string => Util::e((string) $v);
$rid = (string) ($st['rid'] ?? '');
$base = 'index.php?r=admin.maintenance';
$operator = (string) ($st['operator_name'] ?? ($me['username'] ?? ''));
$fmt = static function ($iso): string {
    $iso = (string) $iso;
    if ($iso === '') {
        return '—';
    }
    try {
        return Util::local($iso) . '（UTC ' . $iso . '）';
    } catch (\Throwable $e) {
        return $iso;
    }
};
$sizeFmt = static fn ($b): string => \App\Restore::size((int) $b);
?>
<div class="rst-page">

<?php if ($mode !== 'locked_orphan' && $mode !== 'run'): ?>
  <p class="rst-back"><a href="<?= $h($base) ?>">← 返回维护工具 · 备份管理</a></p>
<?php endif ?>

<?php if ($mode === 'message'): ?>
  <?php $type = (string) ($type ?? 'err'); ?>
  <div class="panel pad">
    <div class="rst-msg rst-msg-<?= $h(in_array($type, ['ok', 'warn'], true) ? $type : 'err') ?>">
      <h3><?= $h($title ?? '提示') ?></h3>
      <p><?= $h($message ?? '') ?></p>
    </div>
    <div class="rst-acts">
      <a class="btn" href="<?= $h($base) ?>">返回维护工具</a>
      <?php if (! empty($st['rid']) && ! in_array((string) ($st['status'] ?? ''), ['inspect', 'inspect_blocked'], true)): ?>
        <a class="btn" href="<?= $h($base . '&restore=run&rid=' . $st['rid']) ?>">查看这次恢复任务</a>
      <?php endif ?>
    </div>
  </div>

<?php elseif ($mode === 'locked_orphan'): ?>
  <div class="panel pad">
    <h3>恢复任务中断</h3>
    <div class="rst-bad">
      <b>检测到恢复锁（data/restore.lock），但找不到对应的恢复任务状态文件。</b>
      <p><?= $h($message ?? '') ?></p>
    </div>
    <div class="rst-acts">
      <a class="btn" href="<?= $h($base) ?>">返回维护工具（需登录）</a>
    </div>
  </div>

<?php elseif ($mode === 'report'): ?>
  <?php
  $sum = $report['summary'] ?? [];
  $blocks = (array) ($report['blocks'] ?? []);
  $warns = (array) ($report['warnings'] ?? []);
  $canStart = ! empty($report['can_start']) && ! $blocks;
  $cNow = (array) ($sum['counts_now'] ?? []);
  $cBak = (array) ($sum['counts_backup'] ?? []);
  $countLabels = ['users' => '用户', 'threads' => '主题', 'posts' => '帖子', 'attachments' => '附件', 'forums' => '版块'];
  $isPre = ($sum['purpose'] ?? 'manual') === 'pre_restore';
  $incAtt = ! empty($sum['include_attachments']);
  ?>

  <div class="page-head">
    <h2>恢复备份 · 检查报告</h2>
    <p class="muted">这是只读预检，还没有改动任何数据。请先看完下面的风险提示与拦截项。</p>
  </div>

  <section class="rst-risk">
    <div class="rst-risk-hd"><span class="rst-flag">高风险</span><b>一键恢复 = 整站数据回退，不是普通的「导入一下」</b></div>
    <ul>
      <li>恢复会把 <b>数据库 + data/uploads/ 附件</b> 整体替换为备份生成时的状态。备份之后新增或修改的<b>主题、回复、用户、附件、站点设置、密码</b>都会消失 / 回退。</li>
      <li>点击确认后的第一件写数据的事，是<b>自动为当前站点生成一份回滚点</b>（完整备份，列表里标「恢复前自动」）。回滚点生成失败就中止，当前数据一个字节不动；执行中任一步失败会自动用回滚点回滚。</li>
      <li>恢复完成后<b>全站会话清空</b>：所有人（包括你）需要用<b>备份时点的账号密码</b>重新登录。</li>
      <li>不恢复 <code>data/config.php</code>、头像（data/avatars/）、Logo（data/branding/）与插件文件，这些保持当前状态。</li>
      <li>恢复期间站点进入维护模式（普通用户看到 503 维护页）；表前缀不同、数据库类型不同、备份比程序新都会被拦截。</li>
      <li>恢复前请先把<b>需要保留的新内容</b>另存（下载备份、导出帖子），一旦回退只能靠回滚点退回恢复前。</li>
    </ul>
  </section>

  <?php if ($blocks): ?>
    <section class="rst-bad">
      <b>此备份无法直接恢复，站点数据没有被改动：</b>
      <ul>
        <?php foreach ($blocks as $b): ?><li><?= $h($b) ?></li><?php endforeach ?>
      </ul>
      <p class="small">请换用符合要求的备份包，或按包内 <code>RESTORE.txt</code> 的说明手工恢复 / 联系主机商。</p>
    </section>
  <?php endif ?>

  <section class="panel pad">
    <h3>备份包信息</h3>
    <table class="data-table rst-kv">
      <tr><th>来源</th><td><?= $h($sum['source_type'] ?? '') ?> · <span class="mono"><?= $h($sum['source_name'] ?? '') ?></span></td></tr>
      <tr><th>备份生成时间</th><td><?= $h($fmt($sum['created_at'] ?? '')) ?></td></tr>
      <tr><th>程序版本 / 结构版本</th><td><?= $h($sum['app_version'] !== '' ? $sum['app_version'] : '—') ?> / <?= $h($sum['schema_version'] !== '' ? $sum['schema_version'] : '—') ?>（当前程序结构 <?= $h($sum['schema_now'] ?? '') ?>）</td></tr>
      <tr><th>数据库类型 / 表前缀</th><td><?= $h(strtoupper((string) ($sum['driver'] ?? ''))) ?> / <?= $h(($sum['prefix'] ?? '') === '' ? '无前缀' : $sum['prefix']) ?></td></tr>
      <tr><th>用途</th><td><?= $isPre ? '<span class="tag tag-warn">恢复前自动生成的回滚点</span>' : '<span class="tag tag-plain">手工备份</span>' ?></td></tr>
      <tr><th>包含附件</th><td>
        <?php if ($incAtt): ?>
          是：<?= (int) ($sum['att_count'] ?? 0) ?> 个文件 · <?= $h($sizeFmt($sum['att_bytes'] ?? 0)) ?>
        <?php else: ?>
          <span class="tag tag-warn">否</span>（只恢复数据库，附件目录保持现状）
        <?php endif ?>
      </td></tr>
      <tr><th>数据库分卷</th><td><?= (int) ($sum['db_files'] ?? 0) ?> 个 · <?= $h($sizeFmt($sum['db_bytes'] ?? 0)) ?><?= ! empty($sum['gzip']) ? '（gzip 压缩）' : '' ?></td></tr>
      <tr><th>备份包大小</th><td><?= $h($sizeFmt($sum['bytes'] ?? 0)) ?></td></tr>
      <tr><th>备份包 SHA-256</th><td class="mono rst-sha"><?= $h(($sum['zip_sha256'] ?? '') !== '' ? $sum['zip_sha256'] : '—') ?></td></tr>
    </table>
  </section>

  <section class="panel pad">
    <h3>恢复后会回退多少内容</h3>
    <?php if ($cBak): ?>
      <table class="data-table rst-kv">
        <tr><th>项目</th><th>当前站点</th><th>备份内</th><th>恢复后</th></tr>
        <?php foreach ($countLabels as $k => $label): ?>
          <?php
          $now = isset($cNow[$k]) ? (int) $cNow[$k] : null;
          $bak = isset($cBak[$k]) ? (int) $cBak[$k] : null;
          $diff = ($now !== null && $bak !== null) ? $now - $bak : null;
          ?>
          <tr>
            <td><?= $h($label) ?></td>
            <td><?= $now === null ? '—' : $now ?></td>
            <td><?= $bak === null ? '—' : $bak ?></td>
            <td>
              <?php if ($diff === null): ?>—
              <?php elseif ($diff > 0): ?><span class="rst-diff-bad">少 <?= $diff ?> 条（会消失）</span>
              <?php elseif ($diff < 0): ?><span class="rst-diff-ok">多 <?= abs($diff) ?> 条（会补回）</span>
              <?php else: ?><span class="muted">不变</span><?php endif ?>
            </td>
          </tr>
        <?php endforeach ?>
      </table>
    <?php else: ?>
      <p class="muted">这份备份包没有内容概览（旧版包），无法提前算出具体会少多少帖子与用户；恢复后数据会回到备份生成时点。</p>
    <?php endif ?>
    <p class="small muted" style="margin-top:8px">
      附件目录对比：当前 <b><?= (int) ($sum['uploads_now_count'] ?? 0) ?></b> 个文件 / <?= $h($sizeFmt($sum['uploads_now_bytes'] ?? 0)) ?>；
      备份内 <b><?= $incAtt ? (int) ($sum['att_count'] ?? 0) : 0 ?></b> 个文件 / <?= $h($sizeFmt($incAtt ? ($sum['att_bytes'] ?? 0) : 0)) ?>。
      <?= $incAtt ? '恢复时 data/uploads/ 会被整体替换（多出的会被移走，已含在回滚点里）。' : '本备份不含附件，data/uploads/ 不会改动。' ?>
    </p>
  </section>

  <?php if ($warns): ?>
    <section class="rst-warn">
      <b>可以恢复，但请先读完这些提醒：</b>
      <ul>
        <?php foreach ($warns as $w): ?><li><?= $h($w) ?></li><?php endforeach ?>
      </ul>
    </section>
  <?php endif ?>

  <?php if ($canStart): ?>
    <section class="panel pad rst-confirm" id="rst-confirm">
      <h3>第二步：确认开始恢复</h3>
      <div class="rst-danger">
        <b>确认后站点会立刻回退到 <?= $h($fmt($sum['created_at'] ?? '')) ?> 的状态：</b>
        <ul>
          <li>备份时间之后新增或变化的用户、主题、回复、附件、设置与密码都会<b>消失 / 回退</b>（详见上方对比表）。</li>
          <?php if ($incAtt): ?>
            <li><code>data/uploads/</code> 附件目录会被<b>整体替换</b>为包内的 <?= (int) ($sum['att_count'] ?? 0) ?> 个文件（当前 <?= (int) ($sum['uploads_now_count'] ?? 0) ?> 个）。</li>
          <?php else: ?>
            <li>附件目录保持当前状态（本备份不含附件，可能出现数据库引用不到图片）。</li>
          <?php endif ?>
          <li>恢复完成后<b>全站会话清空</b>，你需要用<b>备份时点的账号密码</b>重新登录。</li>
          <li>系统会先自动生成一份当前站点的完整备份作为<b>回滚点</b>，执行失败会自动回滚；回滚点保留在备份列表里（标「恢复前自动」），不会自动删除。</li>
        </ul>
      </div>

      <?php if (! empty($confirmError)): ?>
        <div class="rst-msg rst-msg-err" role="alert"><b>还不能开始：</b><?= $h($confirmError) ?></div>
      <?php endif ?>

      <form method="post" action="<?= $h($base) ?>" class="rst-form" autocomplete="off">
        <?= $csrfHtml ?? '' ?>
        <input type="hidden" name="task" value="restore_start">
        <input type="hidden" name="rid" value="<?= $h($rid) ?>">

        <label class="rst-check">
          <input type="checkbox" name="agree" value="1" required>
          <span>我已了解以上后果，并已为需要保留的数据另做了备份</span>
        </label>

        <div class="rst-field">
          <label for="rst-password">当前登录账号（<?= $h($operator !== '' ? $operator : '创始人') ?>）的密码</label>
          <input type="password" id="rst-password" name="password" required autocomplete="current-password" placeholder="再次输入登录密码">
        </div>

        <div class="rst-field">
          <label for="rst-word">确认词</label>
          <input type="text" id="rst-word" name="confirm_word" required autocomplete="off" placeholder="请输入「<?= $h(\App\Restore::CONFIRM_WORD) ?>」两个字">
          <span class="muted small">在框里手动输入「<?= $h(\App\Restore::CONFIRM_WORD) ?>」两个字，防止误点。</span>
        </div>

        <div class="rst-acts">
          <button type="submit" class="btn rst-btn-danger">确认开始恢复（先自动备份当前状态）</button>
          <a class="btn btn-plain" href="<?= $h($base) ?>">取消，不恢复</a>
        </div>
        <p class="muted small" style="margin:8px 0 0">
          确认后的流程：检查数据库账号权限 → 生成回滚点（当前站点完整备份）→ 进入维护模式 → 恢复数据库 → 恢复附件 → 清会话 / 清缓存 / 解除维护。
          全程在后台分步执行，页面会自动显示进度。
        </p>
      </form>
    </section>
  <?php elseif (! $blocks): ?>
    <section class="rst-bad">
      <b>这个备份包暂时不能恢复：</b>预检信息不完整或工作目录不可用，请回到维护工具重新检查。
    </section>
  <?php endif ?>

<?php elseif ($mode === 'run'): ?>
  <?php
  $view = is_array($view ?? null) ? $view : ['progress' => 0, 'total' => 6, 'label' => '准备中', 'status' => (string) ($st['status'] ?? '')];
  $progress = (int) ($view['progress'] ?? 0);
  $total = max(1, (int) ($view['total'] ?? 6));
  $pct = (int) round($progress / $total * 100);
  $status = (string) ($st['status'] ?? '');
  $stepLabels = ['检查数据库账号权限', '生成回滚点（备份当前站点）', '进入维护模式', '恢复数据库', '恢复附件', '收尾（清会话 / 清缓存 / 解除维护）'];
  $isRollback = $status === 'rolling_back';
  $incAtt = ! empty($st['manifest']['include_attachments']);
  ?>
  <div class="page-head">
    <h2><?= $isRollback ? '正在自动回滚' : '正在恢复站点' ?></h2>
    <p class="muted">恢复任务 <span class="mono"><?= $h($rid) ?></span> · 操作人 <?= $h($operator !== '' ? $operator : '—') ?> · 来源 <span class="mono"><?= $h($st['source']['name'] ?? '') ?></span></p>
  </div>

  <section class="rst-risk rst-risk-compact">
    <div class="rst-risk-hd"><span class="rst-flag">请勿关闭</span><b>恢复进行中，请不要关闭或刷新本页面</b></div>
    <p>每一步结果都会落盘。若页面意外中断，用同一浏览器重新打开本页会自动从断点继续；也可以重新登录创始人账号，在「维护工具」里选择继续或回滚到恢复前。恢复期间站点对普通用户显示维护页。</p>
  </section>

  <?php if (! empty($error)): ?>
    <section class="rst-bad">
      <b>上一步出现错误：</b>
      <p><?= $h(is_array($error) ? ($error['error'] ?? json_encode($error, JSON_UNESCAPED_UNICODE)) : $error) ?></p>
    </section>
  <?php endif ?>

  <section class="panel pad">
    <h3 id="rst-run-title"><?= $h($progress > 0 ? '处理中…' : '准备开始…') ?></h3>
    <div class="rst-progress">
      <div class="rst-bar"><i id="rst-fill" style="width:<?= $pct ?>%"></i></div>
      <div class="rst-run-label" id="rst-label"><?= $h($view['label'] ?? '') ?></div>
    </div>
    <ol class="rst-steps" id="rst-steps">
      <?php foreach ($stepLabels as $i => $lab): ?>
        <li data-step="<?= $i ?>" class="<?= $i < $progress ? 'done' : ($i === $progress ? 'active' : '') ?>"><?= $h($lab) ?></li>
      <?php endforeach ?>
    </ol>
    <div id="rst-js-err" class="rst-msg rst-msg-err" hidden></div>
    <div class="rst-acts" id="rst-retry-wrap" hidden>
      <button type="button" class="btn btn-primary" id="rst-retry">重新检查进度 / 继续</button>
    </div>
  </section>

  <section class="panel pad rst-rescue">
    <h3>遇到问题 / 想中止？</h3>
    <p class="muted small">
      如果恢复长时间停在某一步，或你想放弃这次恢复：可以<b>回滚到恢复前状态</b>。回滚会用已经生成的「回滚点」把数据库与附件退回恢复前，
      不会影响恢复前的内容；若回滚也失败，页面会给出人工处理步骤。
    </p>
    <form method="post" action="<?= $h($base) ?>" class="rst-rescue-form">
      <?= $csrfHtml ?? '' ?>
      <input type="hidden" name="task" value="restore_rescue">
      <input type="hidden" name="action" value="rollback">
      <input type="hidden" name="rid" value="<?= $h($rid) ?>">
      <button type="submit" class="btn btn-sm btn-danger" onclick="return confirm('确定放弃这次恢复，回滚到恢复前状态？')">放弃并回滚到恢复前</button>
    </form>
  </section>

  <script>
  (function () {
    var cfg = { rid: <?= json_encode($rid, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, url: <?= json_encode($base, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> };
    var fill = document.getElementById('rst-fill');
    var label = document.getElementById('rst-label');
    var title = document.getElementById('rst-run-title');
    var errBox = document.getElementById('rst-js-err');
    var retryWrap = document.getElementById('rst-retry-wrap');
    var list = document.getElementById('rst-steps');
    var items = list ? Array.prototype.slice.call(list.querySelectorAll('li')) : [];
    var busyTries = 0;
    var netTries = 0;
    var running = false;

    function paint(res) {
      if (res.label) label.textContent = res.label;
      var total = Math.max(1, res.total || 1);
      var pct = Math.max(0, Math.min(100, Math.round((res.progress || 0) / total * 100)));
      fill.style.width = pct + '%';
      var cur = res.progress || 0;
      items.forEach(function (li) {
        var i = parseInt(li.getAttribute('data-step'), 10);
        li.className = i < cur ? 'done' : (i === cur ? 'active' : '');
      });
    }
    function showErr(msg) {
      errBox.textContent = msg;
      errBox.hidden = false;
      retryWrap.hidden = false;
    }
    function step() {
      if (running) return;
      running = true;
      fetch(cfg.url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ task: 'restore_step', rid: cfg.rid }).toString()
      }).then(function (r) {
        return r.json().then(function (j) { return { status: r.status, j: j }; });
      }).then(function (x) {
        running = false;
        var j = x.j || {};
        if (!j.ok) {
          showErr(j.error || ('请求失败（HTTP ' + x.status + '）'));
          return;
        }
        netTries = 0;
        paint(j);
        if (j.busy) {
          busyTries++;
          if (busyTries > 40) { showErr('服务器一直在执行上一步，请稍候点「重新检查进度 / 继续」。'); return; }
          setTimeout(step, 350);
          return;
        }
        busyTries = 0;
        if (j.done) {
          title.textContent = '正在载入结果…';
          label.textContent = j.label || '完成';
          fill.style.width = '100%';
          setTimeout(function () { location.reload(); }, 350);
          return;
        }
        title.textContent = '处理中…';
        setTimeout(step, 60);
      }).catch(function (e) {
        running = false;
        netTries++;
        if (netTries <= 2) {
          setTimeout(step, 800);
          return;
        }
        showErr('网络中断或服务器超时（' + (e && e.message ? e.message : '未知错误') + '）。恢复进度已保存，点下方按钮继续；若持续失败，可刷新本页重新进入。');
      });
    }
    var retry = document.getElementById('rst-retry');
    if (retry) retry.addEventListener('click', function () {
      errBox.hidden = true; retryWrap.hidden = true; netTries = 0; busyTries = 0; step();
    });
    step();
  })();
  </script>

<?php elseif ($mode === 'result'): ?>
  <?php
  $status = (string) ($st['status'] ?? '');
  $rbId = (string) ($st['rollback_id'] ?? '');
  $err = (string) ($st['error'] ?? '');
  $rbErr = (string) ($st['rollback_error'] ?? '');
  $sum = $st['report']['summary'] ?? [];
  $srcName = (string) ($st['source']['name'] ?? ($sum['source_name'] ?? ''));
  $finished = (string) ($st['finished_at'] ?? '');
  ?>

  <?php if ($status === 'done'): ?>
    <div class="page-head"><h2>恢复完成</h2><p class="muted">站点数据已回到备份生成时点。</p></div>
    <section class="rst-ok">
      <b>恢复成功。</b>数据库与 <code>data/uploads/</code> 附件已替换为备份 <span class="mono"><?= $h($srcName) ?></span> 的状态，站点已退出维护模式。
    </section>
    <section class="panel pad">
      <h3>接下来必须做的事</h3>
      <div class="rst-risk">
        <div class="rst-risk-hd"><span class="rst-flag">重要</span><b>所有登录会话已清空，请用备份时点的账号密码重新登录</b></div>
        <ul>
          <li>备份时间之后修改过的密码已经回退：请用<b>备份生成时</b>的创始人账号与密码登录；如果忘了，只能通过服务器上的找回方式或备份恢复。</li>
          <li>备份时间之后新增的账号、主题、回复、附件已回退消失——需要的话，用下面的<b>回滚点</b>撤销这次恢复。</li>
          <li>本页地址可在 24 小时内凭当前浏览器的恢复令牌重新打开查看结果；令牌过期后请重新登录。</li>
        </ul>
      </div>
    </section>
    <section class="panel pad">
      <h3>本次恢复记录</h3>
      <table class="data-table rst-kv">
        <tr><th>任务编号</th><td class="mono"><?= $h($rid) ?></td></tr>
        <tr><th>来源备份</th><td class="mono"><?= $h($srcName) ?></td></tr>
        <tr><th>完成时间</th><td><?= $h($fmt($finished)) ?></td></tr>
        <tr><th>操作人</th><td><?= $h($operator !== '' ? $operator : '—') ?></td></tr>
        <tr><th>恢复前自动生成的回滚点</th><td class="mono"><?= $h($rbId !== '' ? $rbId : '—') ?></td></tr>
        <?php if ((int) ($st['collation_rewrites'] ?? 0) > 0): ?>
          <tr><th>排序规则兼容改写</th><td><?= (int) $st['collation_rewrites'] ?> 处（版本专属 collation 已改写为通用 collation）</td></tr>
        <?php endif ?>
      </table>
      <?php if ($rbId !== ''): ?>
        <p class="small muted" style="margin-top:8px">
          回滚点是一份普通备份（<code><?= $h($rbId) ?>.zip</code>），已保留在备份列表，标签「恢复前自动」，不会自动清理。它保存的是<b>本次恢复前</b>的站点状态。
        </p>
      <?php endif ?>
      <div class="rst-acts">
        <a class="btn btn-primary" href="index.php?r=user.login">去登录（用备份时点的密码）</a>
        <?php if ($rbId !== ''): ?>
          <a class="btn" href="<?= $h($base . '&restore=inspect&id=' . rawurlencode($rbId)) ?>">撤销这次恢复（先检查回滚点）</a>
        <?php endif ?>
        <a class="btn btn-plain" href="<?= $h($base) ?>">返回维护工具（需重新登录）</a>
      </div>
      <?php if ($rbId !== ''): ?>
        <p class="small muted" style="margin-top:8px">
          「撤销这次恢复」= 对回滚点再走一次恢复：需要先重新登录创始人账号、再次输入密码确认，并且同样会先为当前状态生成新的回滚点。请确认你真的需要退回恢复前再点。
        </p>
      <?php endif ?>
    </section>

  <?php elseif ($status === 'rolled_back'): ?>
    <div class="page-head"><h2>恢复失败，已自动回滚</h2><p class="muted">站点数据已退回恢复前状态。</p></div>
    <section class="rst-bad">
      <b>这次恢复没有完成，系统已自动用回滚点把数据库与附件还原到恢复前状态，站点已退出维护模式。</b>
      <p>失败原因：<?= $h($err !== '' ? $err : '未知错误') ?></p>
    </section>
    <section class="panel pad">
      <table class="data-table rst-kv">
        <tr><th>任务编号</th><td class="mono"><?= $h($rid) ?></td></tr>
        <tr><th>来源备份</th><td class="mono"><?= $h($srcName) ?></td></tr>
        <tr><th>回滚点</th><td class="mono"><?= $h($rbId !== '' ? $rbId : '—') ?></td></tr>
        <tr><th>结束时间</th><td><?= $h($fmt($finished)) ?></td></tr>
        <tr><th>日志</th><td class="mono">data/logs/restore-*.log</td></tr>
      </table>
      <div class="rst-acts">
        <a class="btn" href="<?= $h($base) ?>">返回维护工具（需重新登录）</a>
        <a class="btn btn-plain" href="index.php?r=user.login">重新登录</a>
      </div>
      <p class="small muted" style="margin-top:8px">回滚点仍保留在备份列表里（<code><?= $h($rbId !== '' ? $rbId : '无') ?></code>），你可以排查失败原因后再次尝试恢复，或下载它离线保存。</p>
    </section>

  <?php elseif ($status === 'rollback_failed'): ?>
    <div class="page-head"><h2>恢复失败，且自动回滚也失败</h2><p class="muted">需要人工介入，请按下面步骤处理。</p></div>
    <section class="rst-bad rst-bad-severe">
      <b>严重：这一次恢复没有完成，自动回滚也失败了。站点可能处于部分替换的状态，并且仍处于维护模式（data/restore.lock 保留未删）。</b>
      <p>恢复失败原因：<?= $h($err !== '' ? $err : '未知错误') ?></p>
      <p>回滚失败原因：<?= $h($rbErr !== '' ? $rbErr : '未知错误') ?></p>
    </section>
    <section class="panel pad">
      <h3>请按顺序处理</h3>
      <ol class="rst-steps-plain">
        <li><b>不要删除 <code>data/restore.lock</code></b>，也不要继续在前台写入内容；站点现在保持维护状态是为了保护数据。</li>
        <li>用备份列表里的回滚点 <b class="mono"><?= $h($rbId !== '' ? $rbId : '（未知）') ?></b> 再走一次恢复流程（它会先为当前状态生成新的回滚点），或在 phpMyAdmin / 主机面板按包内 <code>RESTORE.txt</code> 手工恢复。</li>
        <li>如果数据库/附件已被部分替换，优先以回滚点为准：回滚点 <code>data/backups/<?= $h($rbId !== '' ? $rbId : 'bk_...') ?>.zip</code> 保存的是本次恢复前的完整站点。</li>
        <li>查看日志定位原因：<code>data/logs/restore-*.log</code>、<code>data/logs/app-*.log</code>，以及状态文件 <code>data/restore/<?= $h($rid) ?>.json</code>。</li>
        <li>确认数据完好、站点能正常打开之后，再手动删除 <code>data/restore.lock</code> 解除维护，然后重新登录。</li>
      </ol>
      <div class="rst-acts">
        <a class="btn" href="<?= $h($base) ?>">返回维护工具（需登录）</a>
        <a class="btn btn-plain" href="index.php?r=user.login">重新登录</a>
      </div>
    </section>

  <?php elseif ($status === 'probe_failed'): ?>
    <div class="page-head"><h2>数据库账号权限不足</h2><p class="muted">尚未修改任何数据。</p></div>
    <section class="rst-bad">
      <b>预检未通过，恢复没有开始：没有生成回滚点，也没有改动数据库或附件。</b>
      <p><?= $h($err !== '' ? $err : '数据库账号缺少建表权限') ?></p>
    </section>
    <section class="panel pad">
      <div class="rst-acts">
        <a class="btn" href="<?= $h($base) ?>">返回维护工具</a>
      </div>
    </section>

  <?php else: /* failed 及其他 */ ?>
    <div class="page-head"><h2>恢复未开始或已中止</h2><p class="muted">站点数据没有被修改。</p></div>
    <section class="rst-bad">
      <b>这次恢复没有改动数据：</b>
      <p><?= $h($err !== '' ? $err : '任务在开始修改数据之前就停止了') ?></p>
    </section>
    <section class="panel pad">
      <table class="data-table rst-kv">
        <tr><th>任务编号</th><td class="mono"><?= $h($rid) ?></td></tr>
        <tr><th>来源备份</th><td class="mono"><?= $h($srcName) ?></td></tr>
      </table>
      <div class="rst-acts">
        <a class="btn" href="<?= $h($base) ?>">返回维护工具（需重新登录）</a>
        <a class="btn btn-plain" href="index.php?r=user.login">重新登录</a>
      </div>
    </section>
  <?php endif ?>

<?php endif ?>

</div>
