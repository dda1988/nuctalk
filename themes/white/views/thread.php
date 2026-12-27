<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $thread @var array|null $forum @var array $posts @var string $pg @var array $tags @var array|null $poll @var string|null $subscription @var array $blockedIds @var array $attachments @var bool $isFav @var array $modLogs */
use Core\Util;
use Core\Perm;
use Core\Editor;
use Core\Avatar;
use Core\Icon;
$me = \Core\Auth::user();
$fid = (int) $thread['forum_id'];
$canMod = $me && Perm::can($me, 'thread.pin', $fid);
$canLock = $me && Perm::can($me, 'thread.lock', $fid);
$canFeature = $me && Perm::can($me, 'thread.feature', $fid);
$canHi = $me && Perm::can($me, 'thread.highlight', $fid);
// 能不能点开别人的主页：由「用户组 → 查看用户主页」决定（与核心模板同步）。
// 没这权限的组（典型是游客）看不到主页入口，连带微信/QQ/网站一起隐藏。
$canProfile = Perm::can($me, 'user.view');
$canDel = $me && Perm::can($me, 'thread.delete', $fid);
// 3.5.0：三级置顶只有管理员能设分区/全站；处罚按档位逐项放开；移动分「管理员直移」与「版主申请」
$canPinSite = $me && Perm::can($me, 'admin.content');
$catId = (int) ($forum['parent_id'] ?? 0);
$canWarn = $me && \App\Penalty::canIssue($me, 'warning', $fid);
$canMute = $me && \App\Penalty::canIssue($me, 'mute', $fid);
$canBan = $me && \App\Penalty::canIssue($me, 'ban', null);
$canMove = $me && Perm::can($me, 'thread.move', $fid);
$moveDirect = $me && Perm::can($me, 'admin.content');
$watching = ($subscription ?? 'none') === 'all';
$closed = (bool) $thread['is_locked'];
$hi = (string) ($thread['highlight'] ?? '');
$bold = (int) ($thread['title_bold'] ?? 0) === 1;
$hiName = ['red' => '红色加亮', 'blue' => '蓝色加亮', 'green' => '绿色加亮', 'orange' => '橙色加亮'][$hi] ?? '';
// 当前置顶范围（老库只有 is_pinned，按「本版置顶」解释）
$pinScope = (string) ($thread['pin_scope'] ?? (($thread['is_pinned'] ?? 0) ? 'forum' : 'none'));
$pinName = \App\Forum::pinLabel($pinScope);

// 按楼层归拢附件。正文里已经内嵌引用的那条不再重复列（图片在正文里已经显示过），
// 只把「没出现在正文里」的附件挂成卡片——老版本发布时丢过图片链接，
// 那些帖子的正文已经没有引用了，靠这块列表还能把附件找回来。
$attByPost = [];
foreach (($attachments ?? []) as $a) {
    $attByPost[(int) $a['post_id']][] = $a;
}

// ---- SEO： DiscussionForumPosting + 面包屑，服务端渲染，爬虫无需执行 JS ----
$firstPost = $posts[0] ?? null;
$absBase = rtrim(\Core\Util::url(''), '/');
if ($absBase === '' || $absBase[0] === '/') {
    $h = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $sc = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $absBase = $sc . '://' . $h . $absBase;
}
$selfUrl = $absBase . '/index.php?r=thread.view&id=' . (int) $thread['id'];
$tsOf = static function (?string $utc): int {
    if (! $utc) return time();
    return strtotime($utc . ' UTC') ?: time();
};
$bodyText = '';
if ($firstPost) {
    // 结构化数据里的 articleBody 任何人都能读（搜索引擎、分享卡片），
    // 所以必须从「剥掉付费段」的纯文本生成，不能用 content_html——
    // content_html 是给付费门之前那一层用的，直接塞进来等于白送。
    $mdText = (string) ($firstPost['content_md'] ?? '');
    $bodyText = $mdText !== ''
        ? \App\Search::plain($mdText)
        : trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($firstPost['content_html'] ?? ''))) ?? '');
    $bodyText = mb_substr($bodyText, 0, 800);
}
$ld = [
    '@context' => 'https://schema.org',
    '@type' => 'DiscussionForumPosting',
    'headline' => $thread['title'],
    'url' => $selfUrl,
    'mainEntityOfPage' => $selfUrl,
    'datePublished' => gmdate('c', $tsOf($thread['created_at'] ?? null)),
    'dateModified' => gmdate('c', $tsOf($thread['last_post_at'] ?? $thread['created_at'] ?? null)),
    'author' => ['@type' => 'Person', 'name' => (string) $thread['author']],
    'publisher' => ['@type' => 'Organization', 'name' => \Core\Schema::setting('site.name', 'NucTalk')],
    'interactionStatistic' => [
        ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/CommentAction', 'userInteractionCount' => (int) $thread['reply_count']],
        ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/ViewAction', 'userInteractionCount' => (int) $thread['view_count']],
    ],
    'commentCount' => (int) $thread['reply_count'],
];
if ($bodyText !== '') $ld['articleBody'] = $bodyText;
$ldCrumb = [
    '@context' => 'https://schema.org',
    '@type' => 'BreadcrumbList',
    'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => '首页', 'item' => $absBase . '/index.php'],
        ['@type' => 'ListItem', 'position' => 2, 'name' => (string) ($forum['name'] ?? '版块'), 'item' => $absBase . '/index.php?r=forum.view&id=' . $fid],
        ['@type' => 'ListItem', 'position' => 3, 'name' => (string) $thread['title'], 'item' => $selfUrl],
    ],
];
$logLabel = [
    'lock' => '锁定主题', 'unlock' => '解除锁定', 'pin' => '置顶主题', 'unpin' => '取消置顶',
    'feature' => '设为精华', 'unfeature' => '取消精华', 'highlight' => '加亮主题',
    'unhighlight' => '取消加亮', 'delete' => '删除主题', 'move' => '移动主题',
    'bold' => '标题加粗', 'unbold' => '取消加粗',
    'post_hide' => '隐藏楼层', 'post_unhide' => '恢复楼层', 'post_delete' => '删除楼层',
    'post_restore' => '恢复楼层（回收站）',
];
?>
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script type="application/ld+json"><?= json_encode($ldCrumb, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span>
  <a href="index.php?r=forum.view&id=<?= $fid ?>"><?= Util::e($forum['name'] ?? '版块') ?></a><span class="sp">»</span>
  <span><?= Util::e($thread['title']) ?></span>
</div>

<section class="panel thread-panel">
  <?php if (! empty($pendingThread)): ?>
    <div class="pending-note">
      <?= Icon::svg('eyeoff', 14) ?>
      <span>
        这篇内容正在<b>等待审核</b>，目前只有你和管理人员能看到。
        <?php if (! empty($canReview)): ?>
          可到 <a href="index.php?r=admin.events">待办中心</a> 放行或驳回。
        <?php else: ?>
          审核通过后会自动出现在版块列表里。
        <?php endif ?>
      </span>
    </div>
  <?php endif ?>
  <div class="tbar">
    <div class="ttl">
      <h1 class="<?= $hi !== '' ? 'hi-' . Util::e($hi) : '' ?>"><?= \App\Forum::badgeHtml($thread) ?><?= Util::e($thread['title']) ?></h1>
      <div class="tmeta">
        <span>楼主 <b><?= Util::e($thread['author']) ?></b></span>
        <span>发表于 <?= Util::timeAgo($thread['created_at']) ?></span>
        <span><?= (int) $thread['view_count'] ?> 次浏览</span>
        <span><?= (int) $thread['reply_count'] ?> 条回复</span>
        <?php if ($pinScope !== 'none'): ?>
          <span class="tf tf-pin" title="<?= Util::e($pinName) ?>"><?= Icon::svg('pin', 11) ?><?= Util::e($pinName) ?></span>
        <?php endif ?>
        <?php if ($thread['is_featured']): ?>
          <span class="tf tf-good" title="已被设为精华"><?= Icon::svg('star', 11) ?>精华</span>
        <?php endif ?>
        <?php if ($closed): ?>
          <span class="tf tf-lock"><?= Icon::svg('lock', 11) ?>已锁定</span>
        <?php endif ?>
      </div>
      <?php if ($tags): ?>
        <div class="thread-tags">
          <?php foreach ($tags as $t): ?>
            <a class="tag-label" href="index.php?r=tag.view&id=<?= (int) $t['id'] ?>"><?= Util::e($t['name']) ?></a>
          <?php endforeach ?>
        </div>
      <?php endif ?>
    </div>
    <div class="tacts">
      <?php if ($canMod || $canLock || $canFeature || $canHi || $canDel || $canMove): ?>
        <details class="mod-menu">
          <summary class="btn btn-sm btn-manage" title="锁定 / 置顶 / 精华 / 加粗 / 加亮 / 移动 / 删除本主题">
            <?= Icon::svg('lock', 12) ?>主题管理<?= Icon::svg('chevron', 10, 'caret') ?>
          </summary>
          <div class="mod-panel">
            <div class="grp">主题状态</div>
            <form method="post" action="index.php?r=admin.moderation">
              <?= Util::csrfField() ?>
              <input type="hidden" name="thread_id" value="<?= (int) $thread['id'] ?>">
              <?php if ($canLock): ?>
                <button name="act" value="<?= $closed ? 'unlock' : 'lock' ?>">
                  <?= Icon::svg($closed ? 'unlock' : 'lock', 13, 'mi') ?><?= $closed ? '解除锁定' : '锁定主题' ?>
                </button>
              <?php endif ?>
              <?php if ($canMod): ?>
                <div class="grp">置顶<?= $pinName !== '' ? '（当前：' . Util::e($pinName) . '）' : '' ?></div>
                <select name="scope" class="select-mini" aria-label="置顶范围">
                  <option value="none" <?= $pinScope === 'none' ? 'selected' : '' ?>>不置顶</option>
                  <option value="forum" <?= $pinScope === 'forum' ? 'selected' : '' ?>>本版置顶</option>
                  <?php if ($catId > 0 && $canPinSite): ?>
                    <option value="category" <?= $pinScope === 'category' ? 'selected' : '' ?>>分区置顶</option>
                  <?php endif ?>
                  <?php if ($canPinSite): ?>
                    <option value="site" <?= $pinScope === 'site' ? 'selected' : '' ?>>全站置顶</option>
                  <?php endif ?>
                </select>
                <button name="act" value="pin" type="submit"><?= Icon::svg('pin', 13, 'mi') ?>保存置顶</button>
              <?php endif ?>
              <?php if ($canFeature): ?>
                <button name="act" value="<?= $thread['is_featured'] ? 'unfeature' : 'feature' ?>">
                  <?= Icon::svg('star', 13, 'mi') ?><?= $thread['is_featured'] ? '取消精华' : '设为精华' ?>
                </button>
              <?php endif ?>
            </form>

            <?php if ($canHi): ?>
              <div class="grp">标题加粗<?= $bold ? '（当前已加粗）' : '' ?></div>
              <form method="post" action="index.php?r=admin.moderation">
                <?= Util::csrfField() ?>
                <input type="hidden" name="thread_id" value="<?= (int) $thread['id'] ?>">
                <input type="hidden" name="act" value="<?= $bold ? 'unbold' : 'bold' ?>">
                <button type="submit"><?= Icon::svg('bold', 13, 'mi') ?><?= $bold ? '取消加粗' : '加粗标题' ?></button>
              </form>

              <div class="grp">标题加亮<?= $hiName !== '' ? '（当前：' . Util::e($hiName) . '）' : '' ?></div>
              <?php foreach ([['red', '#B3261E'], ['blue', '#1F4E79'], ['green', '#1E6B3A'], ['orange', '#A35A00']] as [$c, $hex]): ?>
                <form method="post" action="index.php?r=admin.moderation">
                  <?= Util::csrfField() ?>
                  <input type="hidden" name="thread_id" value="<?= (int) $thread['id'] ?>">
                  <input type="hidden" name="act" value="highlight">
                  <input type="hidden" name="color" value="<?= $c ?>">
                  <button type="submit"><span class="dot" style="background:<?= $hex ?>"></span><?= Util::e(['red' => '红色', 'blue' => '蓝色', 'green' => '绿色', 'orange' => '橙色'][$c]) ?></button>
                </form>
              <?php endforeach ?>
              <?php if ($hi !== ''): ?>
                <form method="post" action="index.php?r=admin.moderation">
                  <?= Util::csrfField() ?>
                  <input type="hidden" name="thread_id" value="<?= (int) $thread['id'] ?>">
                  <input type="hidden" name="act" value="unhighlight">
                  <button type="submit"><?= Icon::svg('close', 13, 'mi') ?>取消加亮</button>
                </form>
              <?php endif ?>
            <?php endif ?>

            <?php if ($canMove): ?>
              <div class="grp">移动到其他版块<?= $moveDirect ? '' : '（需管理员审核）' ?></div>
              <?php
              // 目标版块：全部开放中的版块（版块名本来就是公开信息），排除当前版。
              // 管理员提交即生效；版主提交后进待办中心等审核。
              $moveTargets = array_values(array_filter(\App\Forum::forums(), function ($mf) use ($fid) {
                  return ($mf['type'] ?? '') === 'forum' && ($mf['status'] ?? '') === 'open' && (int) $mf['id'] !== $fid;
              }));
              ?>
              <?php if ($moveTargets): ?>
                <form method="post" action="index.php?r=<?= $moveDirect ? 'admin.moderation' : 'user.move.request' ?>">
                  <?= Util::csrfField() ?>
                  <input type="hidden" name="thread_id" value="<?= (int) $thread['id'] ?>">
                  <?php if ($moveDirect): ?><input type="hidden" name="act" value="move"><?php endif ?>
                  <select name="forum_id" class="select-mini" aria-label="目标版块">
                    <?php foreach ($moveTargets as $mf): ?>
                      <option value="<?= (int) $mf['id'] ?>"><?= Util::e($mf['name']) ?></option>
                    <?php endforeach ?>
                  </select>
                  <input type="text" name="reason" maxlength="120" class="input-mini"
                         placeholder="<?= $moveDirect ? '备注（可选）' : '申请理由（可选）' ?>">
                  <button type="submit"><?= Icon::svg('reply', 13, 'mi') ?><?= $moveDirect ? '移动' : '提交申请' ?></button>
                </form>
              <?php endif ?>
            <?php endif ?>

            <?php if ($canDel): ?>
              <div class="grp">危险操作</div>
              <form method="post" action="index.php?r=admin.moderation"
                    onsubmit="return confirm('删除后主题进入回收站，确定继续？')">
                <?= Util::csrfField() ?>
                <input type="hidden" name="thread_id" value="<?= (int) $thread['id'] ?>">
                <input type="hidden" name="act" value="delete">
                <input type="text" name="reason" maxlength="120" class="input-mini" placeholder="删除原因（可选，会通知作者）">
                <button type="submit" class="danger"><?= Icon::svg('trash', 13, 'mi') ?>删除主题</button>
              </form>
            <?php endif ?>
          </div>
        </details>
      <?php endif ?>
    </div>
  </div>

  <?php foreach ($posts as $idx => $p): ?>
    <?php
    $isBlocked = in_array((int) $p['user_id'], $blockedIds, true) && ! $p['is_first'];
    $isOwner = $me && (int) $p['user_id'] === (int) $me['id'];
    $isDeleted = ! empty($p['deleted_at']);
    $canEdit = $me && (Perm::can($me, 'post.edit.any', $fid) || ($isOwner && Perm::can($me, 'post.edit.own')));
    $isHidden = ($p['status'] ?? 'published') === 'hidden';
    $canHide = $me && Perm::can($me, 'post.hide', $fid);
    $canDelPost = $me && Perm::can($me, 'post.delete.any', $fid);
    $canManagePost = ! $p['is_first'] && ($canHide || $canDelPost);
    ?>
    <?php if ($idx === 1): ?>
      <div class="rep-head">
        <span>全部回复</span><b><?= max(0, (int) $thread['reply_count']) ?></b>
        <span class="rt">按楼层排序 · <a href="#reply">跳到回复框</a></span>
      </div>
    <?php endif ?>
    <?php if ($isDeleted): ?>
      <?php /* 回收站占位：只对能恢复的人出现（查询层已限定），正文没有传到模板 */ ?>
      <article class="post post-deleted" id="post-<?= (int) $p['id'] ?>">
        <div class="del-note">
          <span class="tag-label danger">已删除</span>
          <span class="del-meta">#<?= (int) $p['floor'] ?> 楼 · 作者 <?= Util::e((string) $p['author']) ?> · 删除于 <?= Util::timeAgo($p['deleted_at']) ?></span>
          <span class="muted small">正文已隐藏</span>
          <?php if (! empty($canRestorePost)): ?>
            <form method="post" action="index.php?r=admin.moderation" class="inline-form"
                  onsubmit="return confirm('从回收站恢复第 <?= (int) $p['floor'] ?> 楼？')">
              <?= Util::csrfField() ?>
              <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
              <input type="hidden" name="act" value="post-restore">
              <button class="link-btn" type="submit">恢复楼层</button>
            </form>
          <?php endif ?>
        </div>
      </article>
      <?php continue; ?>
    <?php endif ?>
    <article class="post<?= $p['is_first'] ? ' first' : '' ?><?= $isHidden ? ' is-hidden' : '' ?>" id="<?= $p['is_first'] ? 'post-first' : 'post-' . (int) $p['id'] ?>">
      <div class="auth">
        <?php if ($canProfile): ?>
        <a class="auth-avatar" href="index.php?r=user.profile&id=<?= (int) $p['user_id'] ?>">
          <?= Avatar::img(['avatar' => $p['author_avatar'], 'username' => $p['author']], 80, 'avatar-img avatar-80') ?>
        </a>
        <?php else: ?>
        <span class="auth-avatar">
          <?= Avatar::img(['avatar' => $p['author_avatar'], 'username' => $p['author']], 80, 'avatar-img avatar-80') ?>
        </span>
        <?php endif ?>
        <?php
        // 帖内资料展示：作者在「账号设置 → 帖内资料」里勾选后才显示，
        // 性别图标默认公开（只是个图标），签名与联系方式默认不公开。
        $showGender = (int) ($p['author_show_gender'] ?? 1) === 1;
        $showSign = (int) ($p['author_show_signature'] ?? 0) === 1 && trim((string) ($p['author_signature'] ?? '')) !== '';
        $contact = [];
        if ($canProfile && (int) ($p['author_show_contact'] ?? 0) === 1) {
            // [图标, 名称, 链接(没有则 null), 显示值]
            if (! empty($p['author_website'])) {
                $contact[] = ['home', '个人主页', (string) $p['author_website'],
                    preg_replace('#^https?://#i', '', (string) $p['author_website'])];
            }
            if (! empty($p['author_wechat'])) {
                $contact[] = ['wechat', '微信', null, (string) $p['author_wechat']];
            }
            if (! empty($p['author_qq'])) {
                $contact[] = ['qq', 'QQ', null, (string) $p['author_qq']];
            }
        }
        ?>
        <div class="auth-info">
          <div class="auth-name-row">
            <?php if ($canProfile): ?>
            <a class="auth-name" href="index.php?r=user.profile&id=<?= (int) $p['user_id'] ?>"
               title="<?= Util::e($p['author']) ?> 的个人主页"><?= Util::e($p['author']) ?></a>
            <?php else: ?>
            <span class="auth-name"><?= Util::e($p['author']) ?></span>
            <?php endif ?>
            <?= $showGender ? Icon::gender($p['author_gender'] ?? '') : '' ?>
          </div>
          <div class="auth-role"><?= \App\Group::badge(['role' => $p['author_role'] ?? 'member', 'group_id' => $p['author_group'] ?? null]) ?></div>
          <?php
          // 处罚徽标：已封禁所有人可见（可在设置里关掉），禁言中只有管理层可见。
          $pen = $authorPenalties[(int) $p['user_id']] ?? [];
          $penBan = null;
          $penMute = null;
          foreach ($pen as $pr) {
              if (($pr['type'] ?? '') === 'ban' && $penBan === null) { $penBan = $pr; }
              if (($pr['type'] ?? '') === 'mute' && $penMute === null) { $penMute = $pr; }
          }
          $showBanBadge = \Core\Schema::setting('penalty.badge.show', '1') === '1';
          ?>
          <?php if ($penBan && $showBanBadge): ?>
            <div class="auth-pen"><span class="ubadge ubadge-ban" title="该账号已被封禁">已封禁</span></div>
          <?php elseif ($penMute && $canMute): ?>
            <div class="auth-pen"><span class="ubadge ubadge-mute" title="禁言至 <?= Util::e(\App\Penalty::fmt($penMute['expires_at'] ?? null)) ?>">禁言中</span></div>
          <?php endif ?>
          <?php
          // 资料表：左边标签、右边数值，行间点线分隔。
          // 这是论坛老用户最熟的那种「帖子左侧信息栏」，一屏能扫完，比堆圆角卡片紧凑。
          $stats = [
              ['主题', (string) (int) ($p['author_threads'] ?? 0)],
              ['帖子', (string) (int) ($p['author_posts'] ?? 0)],
              ['注册', date('Y-m-d', strtotime((string) ($p['author_joined'] ?? 'now')))],
              ['活跃', Util::timeAgo($p['author_last_seen'] ?? null)],
          ];
          ?>
          <ul class="auth-stats">
            <?php foreach ($stats as [$sk, $sv]): ?>
              <li><span class="k"><?= Util::e($sk) ?></span><span class="v"><?= Util::e($sv) ?></span></li>
            <?php endforeach ?>
          </ul>
          <?php if ($showSign): ?>
            <div class="auth-sign"><?= Util::e((string) $p['author_signature']) ?></div>
          <?php endif ?>
          <?php if ($contact): ?>
            <div class="auth-contact">
              <?php foreach ($contact as [$ci, $clabel, $chref, $cval]): ?>
                <?php
                // 联系方式压成一排小图标：主页有链接直接跳，微信/QQ 没有可跳的地址，
                // 改成点击弹出浮层（显示完整号码 + 一键复制），比 title 原生提示可靠。
                $ctitle = $clabel . '：' . $cval;
                ?>
                <?php if ($chref): ?>
                  <a class="cc" href="<?= Util::e($chref) ?>" rel="nofollow noopener" target="_blank"
                     title="<?= Util::e($ctitle) ?>" aria-label="<?= Util::e($ctitle) ?>"><?= Icon::contact($ci, 14) ?><em class="cv"><?= Util::e($cval) ?></em></a>
                <?php else: ?>
                  <span class="cc" role="button" tabindex="0"
                        data-cc-label="<?= Util::e($clabel) ?>"
                        data-cc-value="<?= Util::e($cval) ?>"
                        title="<?= Util::e($ctitle) ?>" aria-label="<?= Util::e($ctitle) ?>"><?= Icon::contact($ci, 14) ?><em class="cv"><?= Util::e($cval) ?></em></span>
                <?php endif ?>
              <?php endforeach ?>
            </div>
          <?php endif ?>
        </div>
      </div>

      <div class="body">
        <div class="bhead">
          <span><?= Util::timeAgo($p['created_at']) ?><?php if ((int) $p['edit_count'] > 0): ?><?php
            // 编辑痕迹：谁改的、什么时候改的、为什么改。隐藏楼层也照样显示，
            // 这样「先发违规内容、被版主改掉」的路人也能看出这里被动过。
            $editAt   = (string) (($p['edit_at'] ?? '') ?: $p['updated_at']);
            $editBy   = trim((string) ($p['edit_editor'] ?? ''));
            $editWhy  = trim((string) ($p['edit_reason'] ?? ''));
            $editHint = '第 ' . (int) $p['edit_count'] . ' 次编辑 · ' . Util::local($editAt);
            ?> · <span class="edit-note" title="<?= Util::e($editHint) ?>">本帖最后由<?php if ($editBy !== '' && $canProfile): ?> <a href="index.php?r=user.profile&id=<?= (int) $p['edit_editor_id'] ?>"><?= Util::e($editBy) ?></a><?php else: ?> <?= Util::e($editBy) ?><?php endif ?> 于 <?= Util::e(Util::timeAgo($editAt)) ?> 修改<?php if ($editWhy !== ''): ?>（原因：<?= Util::e($editWhy) ?>）<?php endif ?></span><?php endif ?></span>
          <a class="floornum" href="#post-<?= (int) $p['id'] ?>"><?= $p['is_first'] ? '楼主' : (int) $p['floor'] . ' 楼' ?></a>
        </div>

        <?php if ($isHidden): ?>
          <div class="hidden-note">
            <?= Icon::svg('eyeoff', 13) ?>
            <span>该楼层已被版主隐藏<?= $canHide ? '（仅版主可见）' : '' ?></span>
            <?php if ($canHide): ?>
              <form method="post" action="index.php?r=admin.moderation" class="inline-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
                <button name="act" value="post-unhide" class="link-btn" type="submit">恢复显示</button>
              </form>
            <?php endif ?>
          </div>
        <?php endif ?>

        <?php if (! $isHidden || $canHide): ?>
          <?php if ($isBlocked && empty($_GET['unblock_show'])): ?>
            <div class="blocked-note">已屏蔽该用户的回复。
              <a href="<?= Util::e($_SERVER['REQUEST_URI'] ?? '') ?>&unblock_show=1">仍要查看</a>
              <form method="post" action="index.php?r=user.block" class="inline-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="user_id" value="<?= (int) $p['user_id'] ?>">
                <button class="link-btn" type="submit">取消屏蔽</button>
              </form>
            </div>
          <?php else: ?>
            <div class="post-content markdown-body<?= $isHidden ? ' is-muted' : '' ?>"><?= \Core\Hook::apply('post.body', (string) $p['content_html'], ['post' => $p, 'viewer' => $me]) ?></div>
          <?php endif ?>
          <?php
          // 本楼附件：正文里没引用到的才列出来，避免和正文中的图片重复
          $looseAtts = [];
          foreach (($attByPost[(int) $p['id']] ?? []) as $a) {
              // 用处理前的 HTML 判断：隐藏段被换成提示框之后，段内的图会「看起来没被引用」，
              // 于是被当成松散附件列到正文外面 —— 图本身就这么漏出去了。
              if (! str_contains((string) ($p['content_html_raw'] ?? $p['content_html']), 'id=' . (int) $a['id'] . '"')) {
                  $looseAtts[] = $a;
              }
          }
          ?>
          <?php if ($looseAtts && ! $isBlocked): ?>
            <div class="post-atts">
              <span class="pa-label"><?= Icon::svg('attach', 12) ?>附件</span>
              <?php foreach ($looseAtts as $a): ?>
                <?php $isImg = str_starts_with((string) $a['mime'], 'image/'); ?>
                <?php if ($isImg): ?>
                  <a class="attach-chip attach-img" href="index.php?r=attachment.download&id=<?= (int) $a['id'] ?>"
                     data-lb-src="index.php?r=attachment.download&id=<?= (int) $a['id'] ?>&amp;orig=1"
                     data-lb-name="<?= Util::e($a['original_name']) ?>"
                     title="点击查看 <?= Util::e($a['original_name']) ?>">
                    <?= Icon::svg('image', 12) ?>
                    <span class="an"><?= Util::e($a['original_name']) ?></span>
                    <em class="faint"><?= Util::e(\App\Attachment::formatSize((int) $a['size_bytes'])) ?></em>
                  </a>
                <?php else: ?>
                  <a class="attach-chip" href="index.php?r=attachment.download&id=<?= (int) $a['id'] ?>"
                     title="下载 <?= Util::e($a['original_name']) ?>">
                    <?= Icon::svg('download', 12) ?>
                    <span class="an"><?= Util::e($a['original_name']) ?></span>
                    <em class="faint"><?= Util::e(\App\Attachment::formatSize((int) $a['size_bytes'])) ?></em>
                  </a>
                <?php endif ?>
              <?php endforeach ?>
            </div>
          <?php endif ?>
        <?php endif ?>

        <?php if ($p['is_first'] && $poll): ?>
          <?php
          $pollVoted = $me && \App\Feature::hasVoted((int) $poll['id'], (int) $me['id']);
          $pollClosed = \App\Feature::pollClosed($poll);
          $totalVotes = array_sum(array_column($poll['options'], 'vote_count'));
          // 投票后可见；投票结束后对所有人公开。发起人和版主也不能提前看，避免影响投票。
          $showPoll = $pollVoted || $pollClosed;
          $canClosePoll = $me && ! $pollClosed && (
              (int) $thread['user_id'] === (int) $me['id']
              || Perm::can($me, 'post.edit.any', $fid)
              || Perm::can($me, 'admin.content')
          );
          ?>
          <div class="poll">
            <div class="poll-head">
              <b><?= Util::e($poll['question']) ?></b>
              <span class="meta">
                <span><?= $poll['is_multiple'] ? '多选' : '单选' ?></span>
                <span>·</span>
                <span><?= $pollClosed ? '已结束' : '投票中' ?></span>
                <?php if ($showPoll): ?>
                  <span>·</span>
                  <span><?= (int) $totalVotes ?> 人参与</span>
                <?php endif ?>
              </span>
              <?php if ($canClosePoll): ?>
                <form method="post" action="index.php?r=thread.poll_close" class="poll-close"
                      onsubmit="return confirm('结束后不再接受新票，已投的票和结果都会保留。确定结束？')">
                  <?= Util::csrfField() ?>
                  <input type="hidden" name="poll_id" value="<?= (int) $poll['id'] ?>">
                  <button class="btn btn-sm" type="submit">结束投票</button>
                </form>
              <?php endif ?>
            </div>
            <?php if ($showPoll): ?>
              <?php foreach ($poll['options'] as $opt): ?>
                <?php $pct = $totalVotes > 0 ? (int) round($opt['vote_count'] / $totalVotes * 100) : 0; ?>
                <div class="poll-opt">
                  <div class="poll-opt-top">
                    <span class="lb"><?= Util::e($opt['label']) ?></span>
                    <span class="rs"><b><?= $pct ?>%</b> · <?= (int) $opt['vote_count'] ?> 票</span>
                  </div>
                  <div class="poll-track"><span style="width:<?= $pct ?>%"></span></div>
                </div>
              <?php endforeach ?>
              <p class="poll-foot"><?= $pollClosed
                  ? '投票已结束，结果不再变化'
                  : '你已投过票，结果实时更新' ?></p>
            <?php elseif ($me): ?>
              <form method="post" action="index.php?r=thread.vote" class="poll-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="poll_id" value="<?= (int) $poll['id'] ?>">
                <?php foreach ($poll['options'] as $opt): ?>
                  <label class="poll-choice">
                    <input type="<?= $poll['is_multiple'] ? 'checkbox' : 'radio' ?>" name="options[]" value="<?= (int) $opt['id'] ?>">
                    <span><?= Util::e($opt['label']) ?></span>
                  </label>
                <?php endforeach ?>
                <div class="poll-actions">
                  <button class="btn btn-primary btn-sm">投票</button>
                  <span class="faint">投票后不可修改，提交后可查看结果</span>
                </div>
              </form>
            <?php else: ?>
              <div class="poll-form">
                <?php foreach ($poll['options'] as $opt): ?>
                  <label class="poll-choice is-off">
                    <input type="radio" disabled>
                    <span><?= Util::e($opt['label']) ?></span>
                  </label>
                <?php endforeach ?>
                <p class="poll-foot is-inline"><a href="index.php?r=user.login">登录</a>后参与投票，投完即可查看结果。</p>
              </div>
            <?php endif ?>
          </div>
        <?php endif ?>

        <?php if (! $isHidden || $canManagePost): ?>
        <div class="acts">
          <?php if ($p['is_first'] && $me): ?>
            <form method="post" action="index.php?r=thread.subscribe" class="inline-form">
              <?= Util::csrfField() ?>
              <input type="hidden" name="thread_id" value="<?= (int) $thread['id'] ?>">
              <button class="act<?= $watching ? ' on' : '' ?>" type="submit"
                      title="关注后收到该主题的所有新回复与 @ 提醒">
                <?= Icon::svg('eye', 13) ?><?= $watching ? '已关注' : '关注' ?>
              </button>
            </form>

            <form method="post" action="index.php?r=favorite.toggle" class="inline-form">
              <?= Util::csrfField() ?>
              <input type="hidden" name="thread_id" value="<?= (int) $thread['id'] ?>">
              <button class="act fav<?= $isFav ? ' on' : '' ?>" type="submit" title="收藏到「我的收藏」，不发送通知">
                <?= Icon::svg('bookmark', 13) ?><?= $isFav ? '已收藏' : '收藏' ?>
              </button>
            </form>
          <?php endif ?>

          <?php if ($me): ?>
            <form method="post" action="index.php?r=post.like&id=<?= (int) $p['id'] ?>" class="inline-form">
              <?= Util::csrfField() ?>
              <button class="act" type="submit" title="赞这个楼层">
                <?= Icon::svg('like', 13) ?>赞<span class="act-num"><?= (int) $p['like_count'] ?></span>
              </button>
            </form>
            <a class="act" href="index.php?r=post.reply&thread_id=<?= (int) $thread['id'] ?>&quote=<?= (int) $p['id'] ?>">
              <?= Icon::svg('reply', 13) ?>引用
            </a>
            <?= \Core\Hook::apply('post.actions', '', ['post' => $p, 'viewer' => $me, 'thread' => $thread]) ?>
            <?php if ($canEdit): ?>
              <a class="act" href="index.php?r=post.edit&id=<?= (int) $p['id'] ?>">
                <?= Icon::svg('edit', 13) ?>编辑
              </a>
            <?php endif ?>
            <?php if ($isOwner && ! $p['is_first'] && ! $canDelPost && Perm::can($me, 'post.delete.own', $fid)): ?>
              <form method="post" action="index.php?r=post.delete" class="inline-form"
                    onsubmit="return confirm('删除后该回复进入回收站，确定删除？')">
                <?= Util::csrfField() ?>
                <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                <button class="act act-danger" type="submit" title="删除自己的回复"><?= Icon::svg('trash', 13) ?>删除</button>
              </form>
            <?php endif ?>
            <?php if ($canManagePost): ?>
              <details class="mod-menu post-menu">
                <summary class="act act-manage" title="隐藏或删除这个楼层">
                  <?= Icon::svg('shield', 13) ?>管理<?= Icon::svg('chevron', 9, 'caret') ?>
                </summary>
                <div class="mod-panel">
                  <div class="grp">第 <?= (int) $p['floor'] ?> 楼</div>
                  <?php $isSelf = $me && (int) $me['id'] === (int) $p['user_id']; ?>
                  <?php if (! $isSelf && ($canWarn || $canMute || $canBan)): ?>
                    <?php
                    $penUrl = 'index.php?r=user.penalize&id=' . (int) $p['user_id']
                        . '&forum=' . $fid . '&from=thread&tid=' . (int) $thread['id'];
                    ?>
                    <?php if ($canWarn): ?>
                      <a class="pen-link pen-warn" href="<?= $penUrl ?>&type=warning"><?= Icon::svg('bell', 13, 'mi') ?>警告此人</a>
                    <?php endif ?>
                    <?php if ($canMute): ?>
                      <a class="pen-link pen-mute" href="<?= $penUrl ?>&type=mute"><?= Icon::svg('eyeoff', 13, 'mi') ?>禁言此人</a>
                    <?php endif ?>
                    <?php if ($canBan): ?>
                      <a class="pen-link pen-ban" href="<?= $penUrl ?>&type=ban"><?= Icon::svg('shield', 13, 'mi') ?>封禁此人</a>
                    <?php endif ?>
                    <div class="grp sep">楼层操作</div>
                  <?php endif ?>
                  <?php if ($canHide): ?>
                    <form method="post" action="index.php?r=admin.moderation">
                      <?= Util::csrfField() ?>
                      <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
                      <button name="act" value="<?= $isHidden ? 'post-unhide' : 'post-hide' ?>" type="submit">
                        <?= Icon::svg($isHidden ? 'eye' : 'eyeoff', 13, 'mi') ?><?= $isHidden ? '恢复显示' : '隐藏楼层' ?>
                      </button>
                    </form>
                  <?php endif ?>
                  <?php if ($canDelPost): ?>
                    <form method="post" action="index.php?r=admin.moderation"
                          onsubmit="return confirm('删除后该楼层进入回收站，确定继续？')">
                      <?= Util::csrfField() ?>
                      <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
                      <input type="text" name="reason" maxlength="120" class="input-mini" placeholder="删除原因（可选）">
                      <button name="act" value="post-delete" class="danger" type="submit">
                        <?= Icon::svg('trash', 13, 'mi') ?>删除楼层
                      </button>
                    </form>
                  <?php endif ?>
                </div>
              </details>
            <?php endif ?>
            <span class="spacer"></span>
            <a class="act" href="index.php?r=messages&to=<?= (int) $p['user_id'] ?>">
              <?= Icon::svg('mail', 13) ?>私信
            </a>
            <a class="act" href="index.php?r=post.report&type=post&id=<?= (int) $p['id'] ?>">
              <?= Icon::svg('flag', 13) ?>举报
            </a>
          <?php elseif ($p['is_first']): ?>
            <span><a href="index.php?r=user.login">登录</a> 后可回复、关注与收藏</span>
          <?php endif ?>
        </div>
        <?php endif ?>
      </div>
    </article>
    <?php if (! empty($p['is_first'])): ?>
      <?= \Core\Hook::apply('thread.after_first', '', ['thread' => $thread, 'viewer' => $me]) ?>
    <?php endif ?>
  <?php endforeach ?>

  <?php if (empty($posts)): ?>
    <div class="empty"><b>还没有回复</b>说点什么吧。</div>
  <?php endif ?>

  <div class="pager-wrap"><?= $pg ?></div>
</section>

<?php if ($me && Perm::can($me, 'thread.reply', $fid) && ! $closed): ?>
<section class="panel reply-panel" id="reply">
  <div class="panel-head"><h2>发表回复</h2></div>
  <form method="post" action="index.php?r=post.reply&thread_id=<?= (int) $thread['id'] ?>">
    <?= Util::csrfField() ?>
    <?php
    // 引用预览：点「引用」跳过来时，先把"引的是谁、说了什么"摆在回复框上方，
    // 免得发出去才发现引错了楼。内容只做纯文本摘要，不渲染富文本。
    $quoteId = (int) ($quoteId ?? Util::get('quote', 0));
    $quotePost = $quotePost ?? null;
    if ($quoteId):
    ?>
      <input type="hidden" name="quote_post_id" value="<?= $quoteId ?>">
      <div class="quote-preview">
        <div class="qp-head">
          <span class="q-by">引用</span>
          <?php if ($quotePost): ?>
            <span class="qp-who">@<?= Util::e((string) $quotePost['author']) ?></span>
            <span class="q-floor">#<?= (int) $quotePost['floor'] ?> 楼</span>
          <?php else: ?>
            <span class="q-floor">#<?= $quoteId ?> 楼</span>
          <?php endif ?>
          <a class="qp-drop" href="index.php?r=thread.view&amp;id=<?= (int) $thread['id'] ?>#reply">取消引用</a>
        </div>
        <?php if ($quotePost): ?>
          <div class="qp-body"><?= Util::e(mb_substr(\App\Search::plain((string) $quotePost['content_md']), 0, 140)) ?></div>
        <?php endif ?>
      </div>
    <?php endif ?>
    <?= Editor::render([
        'id' => 'content-area',
        'placeholder' => '写下你的回复…可直接粘贴图片',
        'min_height' => 150,
        'forum_id' => $fid,
    ]) ?>
    <?php if (\Core\Captcha::enabled('post', $me)): ?>
      <div class="cap-wrap"><span class="cap-lab">验证码</span><?= \Core\Captcha::render('post') ?></div>
    <?php endif ?>
    <?php if ($me && \App\Forum::needsReview($me, $fid)): ?>
      <p class="hint review-hint"><?= Icon::svg('shield', 12) ?>本版或全站开启了内容审核：回复提交后需要放行才会公开。</p>
    <?php endif ?>
    <div class="form-actions">
      <button class="btn btn-primary" type="submit">发表回复</button>
      <span class="tail">请遵守社区规则，理性讨论</span>
    </div>
  </form>
</section>
<?php elseif ($closed): ?>
<section class="panel"><div class="empty"><b>主题已锁定</b>不能再回复，如需继续讨论请联系版主。</div></section>
<?php elseif ($me && \App\Forum::postGateBlocks($me, (int) $fid)): ?>
  <?php $gateNames = array_values((array) \App\Forum::postGate((int) $fid)); ?>
  <section class="panel"><div class="empty"><b>本版限组发帖</b>只有
    <?= $gateNames ? Util::e(implode('、', $gateNames)) : '管理员与创始人' ?> 可以在本版发帖，你所在的用户组不在名单里。</div></section>
<?php endif ?>

<?php if (! empty($modLogs)): ?>
<section class="panel mlog-panel">
  <div class="panel-head">
    <h2><?= Icon::svg('lock', 12) ?>管理记录</h2>
    <span class="faint">最近 <?= count($modLogs) ?> 条 · 公开可查</span>
  </div>
  <div class="mlog">
    <?php foreach ($modLogs as $lg): ?>
      <div class="mlog-row">
        <span class="who"><?= Util::e($lg['username']) ?></span>
        <span class="what"><?= Util::e($logLabel[$lg['action']] ?? $lg['action']) ?></span>
        <?php if (($lg['target_type'] ?? '') === 'post' && ! empty($lg['floor'])): ?>
          <span class="where">第 <?= (int) $lg['floor'] ?> 楼</span>
        <?php endif ?>
        <?php if (! empty($lg['reason'])): ?><span class="faint">（<?= Util::e($lg['reason']) ?>）</span><?php endif ?>
        <span class="tm"><?= Util::timeAgo($lg['created_at']) ?></span>
      </div>
    <?php endforeach ?>
  </div>
</section>
<?php endif ?>
