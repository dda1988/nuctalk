<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 顶部导航菜单。
 *
 * 三类入口混排：站内功能（只记代号）、帖子链接（只记主题 ID）、站外链接（记完整地址）。
 * 「帖子链接」不存完整 URL 是刻意的：论坛换域名、挂多个域名、挪到子目录时，
 * 存下来的地址会全部失效，存 ID 每次按当前访问路径现拼则不会坏。
 *
 * @var array $rows @var bool $isDefault @var array $builtins
 */
use Core\Util;

$typeLabel = ['builtin' => '站内功能', 'thread' => '帖子链接', 'external' => '站外链接'];
$rows = $rows ?? [];
$blank = [];
for ($i = 0; $i < 3; $i++) {
    $blank[] = ['type' => 'builtin', 'key' => '', 'label' => '', 'position' => count($rows) + $i + 1];
}
?>
<div class="page-head"><h1>导航菜单</h1>
  <p class="muted">页头那一排链接，按下面的顺序显示；「管理」入口固定排在最后，且只有管理员能看到。</p>
</div>

<?php if ($isDefault): ?>
  <div class="form-ok" style="margin-bottom:12px">
    <span class="ico">i</span>
    <span>当前使用内置默认菜单。直接改下面的表格并保存，就会切到自定义菜单；想回到默认随时点页面底部的「恢复默认」。</span>
  </div>
<?php endif ?>

<section class="panel form-panel">
  <h3>菜单项</h3>
  <p class="hint-block">
    <b>站内功能</b>：从下拉框里选，链接由程序生成，换域名不受影响。<br>
    <b>帖子链接</b>：只填主题 ID（打开主题后地址栏里 <code>id=</code> 后面那串数字），程序会拼成
    <code>index.php?r=thread.view&amp;id=数字</code>——这样换域名、多域名解析、子目录部署都不会失效。<br>
    <b>站外链接</b>：填完整地址（<code>https://</code> 开头），可勾选「新窗口打开」（默认勾上）。
  </p>

  <form method="post" action="index.php?r=admin.nav">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="save">
    <table class="data-table nav-table">
      <thead>
        <tr>
          <th style="width:34px">#</th>
          <th style="width:118px">类型</th>
          <th style="width:132px">名称</th>
          <th>目标</th>
          <th style="width:74px">新窗口</th>
          <th style="width:70px">排序</th>
          <th style="width:56px">删除</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $i => $r): ?>
          <?php
          $i = (int) $i;
          $type = (string) ($r['type'] ?? 'builtin');
          $key = (string) ($r['key'] ?? '');
          $label = (string) ($r['label'] ?? '');
          $newWin = ! empty($r['new']);
          $pos = (int) ($r['position'] ?? ($i + 1));
          $target = '';
          if ($type === 'thread') {
              $target = (string) (int) ($r['id'] ?? 0);
          } elseif ($type === 'external') {
              $target = (string) ($r['url'] ?? '');
          }
          ?>
          <tr data-nav-row data-type="<?= Util::e($type) ?>">
            <td class="faint"><?= $i + 1 ?></td>
            <td>
              <select name="type[<?= $i ?>]" data-nav-type aria-label="类型">
                <?php foreach ($typeLabel as $k => $v): ?>
                  <option value="<?= $k ?>" <?= $type === $k ? 'selected' : '' ?>><?= $v ?></option>
                <?php endforeach ?>
              </select>
            </td>
            <td class="nav-label"><input type="text" name="label[<?= $i ?>]" value="<?= Util::e($label) ?>" maxlength="12"
                       placeholder="显示名称" aria-label="名称"></td>
            <td class="nav-target">
              <div class="nt-cell">
                <select name="key[<?= $i ?>]" data-nav-for="builtin" aria-label="站内功能">
                  <option value="">选择功能…</option>
                  <?php foreach ($builtins as $bk => [$bname, $bhref, $blogin]): ?>
                    <option value="<?= Util::e($bk) ?>" <?= $key === $bk ? 'selected' : '' ?>>
                      <?= Util::e($bname) ?><?= $blogin ? '（需登录）' : '' ?>
                    </option>
                  <?php endforeach ?>
                </select>
                <input type="text" name="target[<?= $i ?>]" data-nav-for="thread external"
                       value="<?= Util::e($target) ?>" aria-label="目标"
                       placeholder="<?= $type === 'external' ? 'https://example.com' : '主题 ID，例如 128' ?>">
              </div>
            </td>
            <td style="text-align:center">
              <input type="checkbox" name="new[<?= $i ?>]" value="1" <?= $newWin ? 'checked' : '' ?> aria-label="新窗口打开">
            </td>
            <td><input type="number" name="position[<?= $i ?>]" value="<?= $pos ?>" min="0" max="999"
                       style="width:60px" aria-label="排序"></td>
            <td style="text-align:center">
              <input type="checkbox" name="drop[<?= $i ?>]" value="1" aria-label="删除这一项">
            </td>
          </tr>
        <?php endforeach ?>

        <?php foreach ($blank as $j => $r): ?>
          <?php $i = count($rows) + $j; ?>
          <tr data-nav-row data-type="builtin" class="nav-new">
            <td class="faint">+</td>
            <td>
              <select name="type[<?= $i ?>]" data-nav-type aria-label="类型">
                <?php foreach ($typeLabel as $k => $v): ?>
                  <option value="<?= $k ?>"><?= $v ?></option>
                <?php endforeach ?>
              </select>
            </td>
            <td class="nav-label"><input type="text" name="label[<?= $i ?>]" value="" maxlength="12" placeholder="新菜单项" aria-label="名称"></td>
            <td class="nav-target">
              <div class="nt-cell">
                <select name="key[<?= $i ?>]" data-nav-for="builtin" aria-label="站内功能">
                  <option value="">选择功能…</option>
                  <?php foreach ($builtins as $bk => [$bname, $bhref, $blogin]): ?>
                    <option value="<?= Util::e($bk) ?>"><?= Util::e($bname) ?><?= $blogin ? '（需登录）' : '' ?></option>
                  <?php endforeach ?>
                </select>
                <input type="text" name="target[<?= $i ?>]" data-nav-for="thread external" value=""
                       placeholder="主题 ID / https://…" aria-label="目标">
              </div>
            </td>
            <td style="text-align:center"><input type="checkbox" name="new[<?= $i ?>]" value="1" aria-label="新窗口打开"></td>
            <td><input type="number" name="position[<?= $i ?>]" value="<?= (int) $r['position'] ?>" min="0" max="999"
                       style="width:60px" aria-label="排序"></td>
            <td></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>

    <div class="form-actions">
      <button class="btn btn-primary">保存菜单</button>
      <span class="tail">最多 20 项；空行会被忽略。排序数字小的在前，相同的按上下顺序。</span>
    </div>
  </form>

  <form method="post" action="index.php?r=admin.nav" style="margin-top:8px"
        onsubmit="return confirm('恢复为默认菜单（论坛 / 最新 / 热门 / 精华 / 标签）？当前配置会被覆盖。')">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="reset">
    <button class="btn btn-sm">恢复默认</button>
  </form>
</section>

<section class="panel form-panel">
  <h3>几个说明</h3>
  <ul style="padding-left:18px;line-height:2;font-size:12.5px">
    <li>手机端底部导航（首页 / 发现 / 发帖 / 消息 / 我的）是固定结构，不随这里改动——它是按移动端使用习惯定死的，少一项都会影响可用性。</li>
    <li>「需登录」的功能对游客自动隐藏，不会把访客引到登录页。</li>
    <li>「管理」入口不参与这里的配置：它由程序追加在最后，只对管理员 / 创始人显示。</li>
    <li>站外链接建议同时勾上「新窗口打开」，避免访客一去不回。</li>
  </ul>
</section>

<script>
(function () {
  /* 类型切换时只显示对应的目标输入：站内功能用下拉，其余用文本框。
     没有 JS 也能用——服务端只读当前类型对应的那个字段。 */
  function sync(row) {
    var type = row.getAttribute('data-type') || 'builtin';
    var sel = row.querySelector('[data-nav-type]');
    if (sel) type = sel.value;
    row.setAttribute('data-type', type);
    Array.prototype.forEach.call(row.querySelectorAll('[data-nav-for]'), function (el) {
      var forTypes = (el.getAttribute('data-nav-for') || '').split(' ');
      var show = forTypes.indexOf(type) !== -1;
      el.style.display = show ? '' : 'none';
      el.disabled = !show;
    });
    var t = row.querySelector('[data-nav-for="thread external"]');
    if (t) t.placeholder = type === 'external' ? 'https://example.com' : '主题 ID，例如 128';
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-nav-row]'), function (row) {
    var sel = row.querySelector('[data-nav-type]');
    if (sel) sel.addEventListener('change', function () { sync(row); });
    sync(row);
  });
})();
</script>
