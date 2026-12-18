<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $filters @var array $results @var string $pg @var int $total @var array $forums @var array|null $notice @var bool $truncated */
use Core\Util;
use App\Search;
$q = $filters['q'];
$notice = $notice ?? null;
$truncated = ! empty($truncated);
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 搜索</div>
<div class="page-head"><h1>搜索</h1></div>

<section class="panel form-panel">
  <form method="get" action="index.php" class="search-form">
    <input type="hidden" name="r" value="search">
    <div class="search-bar">
      <input type="text" name="q" value="<?= Util::e($q) ?>" placeholder="搜索主题标题或正文…" autofocus>
      <button class="btn btn-primary" type="submit">搜索</button>
    </div>
    <details style="margin-top:10px" <?= ($filters['forum_id']||$filters['author']||$filters['days']||$filters['title_only'])?'open':'' ?>>
      <summary class="muted small">高级筛选</summary>
      <div class="form-row" style="margin-top:10px">
        <label>版块
          <select name="forum_id"><option value="0">全部版块</option>
            <?php foreach ($forums as $f): if ($f['type'] !== 'forum') continue; ?>
              <option value="<?= (int)$f['id'] ?>" <?= $filters['forum_id']===$f['id']?'selected':'' ?>><?= Util::e($f['name']) ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <label>作者<input type="text" name="author" value="<?= Util::e($filters['author']) ?>" placeholder="用户名"></label>
        <label>时间
          <select name="days">
            <option value="0">不限</option><option value="1" <?= $filters['days']===1?'selected':'' ?>>最近 24 小时</option>
            <option value="7" <?= $filters['days']===7?'selected':'' ?>>最近 7 天</option>
            <option value="30" <?= $filters['days']===30?'selected':'' ?>>最近 30 天</option>
          </select>
        </label>
      </div>
      <label class="checkbox-line"><input type="checkbox" name="title_only" value="1" <?= $filters['title_only']?'checked':'' ?>> 仅搜索标题</label>
    </details>
  </form>
</section>

<?php if ($notice): ?>
<section class="panel" style="margin-top:12px">
  <div class="panel-head"><h2>搜索结果</h2></div>
  <div class="limit-notice">
    <span class="ico">!</span>
    <span><b><?= $notice['guest'] ? '搜索暂时用完了' : '搜索太频繁了' ?></b><br>
      <?= Util::e($notice['hint']) ?>
      <?php if (! empty($notice['register'])): ?><a href="index.php?r=user.register">立即注册 ↗</a><?php endif ?>
      <span class="retry"><?= Util::e($notice['retry']) ?></span>
    </span>
  </div>
</section>
<?php elseif ($q !== '' || $filters['author'] !== '' || $filters['forum_id'] || $filters['days']): ?>
<section class="panel" style="margin-top:12px">
  <div class="panel-head"><h2>搜索结果（<?= (int)$total ?>）</h2></div>
  <?php if ($truncated): ?>
    <p class="hint-block">匹配结果超过上限，仅显示前 <?= (int)$total ?> 条，请细化关键词。</p>
  <?php endif ?>
  <?php if (empty($results)): ?>
    <p class="muted pad">没有找到匹配的主题，换个关键词试试。</p>
  <?php else: ?>
    <?php foreach ($results as $r): ?>
      <div class="search-result">
        <?= \Core\Hook::apply('thread.badges', '', ['thread' => $r]) ?>
        <a class="thread-title" href="index.php?r=thread.view&id=<?= (int)$r['id'] ?>"><?= Search::highlight($r['title'], $q) ?></a>
        <div class="muted small"><?= Util::e($r['forum_name']) ?> · <?= Util::e($r['author']) ?> · <?= Util::timeAgo($r['last_post_at']) ?> · <?= (int)$r['reply_count'] ?> 回复</div>
        <div class="snippet"><?= Search::highlight(Search::plain($r['snippet'] ?? ''), $q) ?></div>
      </div>
    <?php endforeach ?>
    <?= $pg ?>
  <?php endif ?>
</section>
<?php endif ?>
