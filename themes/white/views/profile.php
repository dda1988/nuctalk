<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 个人主页。
 *
 * 六个 Tab 就是「我的东西」的六个抽屉：
 *   主题 / 回复 —— 所有人可见
 *   收藏 —— 作者在「账号设置 → 帖内展示」里勾了才对外露出，默认只有本人能看
 *   草稿 / 关注 / 私信 —— 只有本人能看（它们本来就是私人的工作区）
 *
 * 头像也在这里改：点自己的头像弹出选择器，12 个内置头像点一下就换，
 * 也可以直接上传自己的图。这样「编辑资料」里就不用摆一墙头像了。
 *
 * @var array $profileUser @var bool $isSelf @var bool $showFav @var array $tabs @var array $tabLabels
 * @var string $tab @var array $counts @var array $items @var string $pg
 */
use Core\Util;
use Core\Perm;
use Core\Avatar;
$u = $profileUser;
$me = \Core\Auth::user();
$canSeeEmail = $me && ($isSelf || Perm::can($me, 'admin.user'));
// 联系方式与个人主页、签名都是用户在「账号设置 → 帖内资料」里默认关闭的隐私项。
// 帖子页一直按开关输出，主页原先查询没带这两个字段、视图也没判断，等于绕过了开关；
// 这里与帖子页对齐，本人始终能看自己的。
$showContact = $isSelf || (int) ($u['show_contact'] ?? 0) === 1;
$showSign = $isSelf || (int) ($u['show_signature'] ?? 0) === 1;
$genderMap = ['m' => '男', 'f' => '女', 'n' => '保密'];
$gender = $genderMap[(string) ($u['gender'] ?? '')] ?? '';
$rows = [];
if ($gender !== '') $rows['性别'] = $gender;
if ($showContact && ! empty($u['website'])) $rows['个人主页'] = '<a href="' . Util::e($u['website']) . '" rel="nofollow noopener" target="_blank">' . Util::e(preg_replace('#^https?://#i', '', $u['website'])) . '</a>';
if ($showContact && ! empty($u['wechat'])) $rows['微信'] = Util::e($u['wechat']);
if ($showContact && ! empty($u['qq'])) $rows['QQ'] = Util::e($u['qq']);
// 邮箱默认隐藏（与建表默认值 hide_email=1 一致）：新用户还没有 user_profiles 行时
// LEFT JOIN 得到 NULL，不能拿 empty() 当「没设置就公开」——只有明确选了公开（0）才对别人显示。
$showEmail = $canSeeEmail || (int) ($u['hide_email'] ?? 1) === 0;
if ($showEmail && trim((string) ($u['email'] ?? '')) !== '') $rows['邮箱'] = Util::e($u['email']);

/** 切换 Tab 的地址，保留用户 id */
$tabUrl = static fn (string $k): string => 'index.php?r=user.profile&id=' . (int) $u['id'] . '&tab=' . $k;
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span><span>用户资料</span>
</div>

<section class="panel profile-card">
  <div class="profile-head">
    <?php if ($isSelf): ?>
      <!-- 点自己的头像 → 打开更换弹层 -->
      <button type="button" class="profile-avatar as-button" data-avatar-open title="点击更换头像">
        <?= Avatar::img($u, 96, 'avatar-img avatar-96') ?>
        <span class="avatar-edit">更换</span>
      </button>
    <?php else: ?>
      <div class="profile-avatar"><?= Avatar::img($u, 96, 'avatar-img avatar-96') ?></div>
    <?php endif ?>
    <div class="profile-id">
      <h1><?= Util::e($u['username']) ?><?= $isSelf || (int) ($u['show_gender'] ?? 1) === 1 ? \Core\Icon::gender($u['gender'] ?? '', 15) : '' ?></h1>
      <p class="profile-sub">
        <?= \App\Group::badge($u, true) ?>
        <span class="dotsep">·</span> 加入于 <?= Util::e(Util::local((string) $u['created_at'], 'Y-m-d')) ?>
      </p>
      <?php if ($showSign && ! empty($u['signature'])): ?>
        <p class="profile-sign"><?= Util::e($u['signature']) ?></p>
      <?php endif ?>
    </div>
    <div class="profile-ops">
      <?php if ($isSelf): ?>
        <a class="btn btn-sm" href="index.php?r=user.settings">编辑资料</a>
        <a class="btn btn-sm btn-ghost" href="index.php?r=user.sessions">登录设备</a>
      <?php elseif ($me): ?>
        <a class="btn btn-sm btn-primary" href="index.php?r=messages&to=<?= (int) $u['id'] ?>">发私信</a>
        <?php
        // 有权限者才看到处罚入口；无权限者连痕迹都没有。
        // 版主必须带上自己管辖的版块，否则 canIssue 会按「无范围」直接拒绝。
        $pUrl = 'index.php?r=user.penalize&id=' . (int) $u['id'] . '&from=profile';
        $pScope = null;
        if ((string) ($me['role'] ?? '') === 'moderator') {
            $pScope = \App\Forum::moderatorForums((int) $me['id'])[0] ?? 0;
            if ($pScope <= 0) {
                $pScope = null;
            }
        }
        $pWarn = \App\Penalty::canIssue($me, 'warning', $pScope);
        $pMute = \App\Penalty::canIssue($me, 'mute', $pScope);
        $pBan = \App\Penalty::canIssue($me, 'ban', $pScope);
        ?>
        <?php if ($pWarn || $pMute || $pBan): ?>
          <details class="pen-menu">
            <summary class="btn btn-sm btn-ghost">处罚 ▾</summary>
            <div class="pen-pop">
              <?php if ($pWarn): ?><a href="<?= $pUrl ?>&type=warning">警告…</a><?php endif ?>
              <?php if ($pMute): ?><a href="<?= $pUrl ?>&type=mute">禁言…</a><?php endif ?>
              <?php if ($pBan): ?><a href="<?= $pUrl ?>&type=ban" class="danger">封禁…</a><?php endif ?>
            </div>
          </details>
        <?php endif ?>
      <?php endif ?>
    </div>
  </div>

  <?php
  // 封禁公开展示（禁言不公开，避免当面冲突）；可在设置里关掉
  $uPen = \App\Penalty::statusOf((int) $u['id']);
  $showBanBadge = \Core\Schema::setting('penalty.badge.show', '1') === '1';
  ?>
  <?php if (! empty($uPen['ban']) && $showBanBadge): ?>
    <div class="prof-pen-note">该账号因违反社区规则已被封禁。</div>
  <?php endif ?>

  <?php if (! empty($u['bio'])): ?>
    <p class="profile-bio"><?= Util::e($u['bio']) ?></p>
  <?php endif ?>

  <div class="profile-stats">
    <a href="<?= Util::e($tabUrl('posts')) ?>"><strong><?= (int) $counts['posts'] ?></strong><span>主题</span></a>
    <a href="<?= Util::e($tabUrl('replies')) ?>"><strong><?= (int) $counts['replies'] ?></strong><span>回复</span></a>
    <?php if ($showFav): ?>
      <a href="<?= Util::e($tabUrl('favorites')) ?>"><strong><?= (int) $counts['favorites'] ?></strong><span>收藏</span></a>
    <?php endif ?>
  </div>
</section>

<?php if ($rows): ?>
<section class="panel">
  <div class="panel-head"><h2>资料</h2></div>
  <dl class="kv-list">
    <?php foreach ($rows as $k => $v): ?>
      <div class="kv"><dt><?= Util::e($k) ?></dt><dd><?= $v ?></dd></div>
    <?php endforeach ?>
  </dl>
</section>
<?php endif ?>

<section class="panel">
  <nav class="tabs" aria-label="个人内容">
    <?php foreach ($tabs as $k): ?>
      <a class="tab<?= $tab === $k ? ' on' : '' ?>" href="<?= Util::e($tabUrl($k)) ?>">
        <?= Util::e($tabLabels[$k]) ?>
        <?php if (isset($counts[$k]) && $counts[$k] > 0): ?><b><?= (int) $counts[$k] ?></b><?php endif ?>
      </a>
    <?php endforeach ?>
  </nav>

  <?php if (empty($items)): ?>
    <div class="empty">
      <?php
      echo match ($tab) {
          'posts' => $isSelf ? '你还没有发过主题，去 <a href="index.php?r=thread.compose">发一篇</a> 吧。' : '还没有发过主题。',
          'replies' => '还没有回复过别人。',
          'favorites' => '还没有收藏。主题页右下角的「收藏」可以存下来。',
          'drafts' => '没有草稿。发帖时点「存草稿」就会留在这里。',
          'following' => '还没有关注任何主题。',
          'messages' => '还没有私信往来。',
          default => '这里还是空的。',
      };
      ?>
    </div>
  <?php elseif ($tab === 'messages'): ?>
    <div class="conv-list">
      <?php foreach ($items as $c): ?>
        <a class="conv-row" href="index.php?r=message.view&id=<?= (int) $c['id'] ?>">
          <?= Avatar::img(['avatar' => $c['peer_avatar'], 'username' => $c['peer_name']], 34) ?>
          <span class="conv-main">
            <b><?= Util::e($c['peer_name']) ?></b>
            <?php if (! empty($c['unread'])): ?><em class="dot"></em><?php endif ?>
            <span class="conv-prev"><?= $c['last_mine'] ? '我：' : '' ?><?= Util::e(mb_substr(trim(strip_tags((string) $c['body_md'])), 0, 46)) ?></span>
          </span>
          <span class="conv-time"><?= Util::timeAgo($c['msg_at']) ?></span>
        </a>
      <?php endforeach ?>
    </div>
  <?php elseif ($tab === 'drafts'): ?>
    <ul class="topic-list">
      <?php foreach ($items as $d): ?>
        <li class="topic-row">
          <div class="topic-main">
            <a class="topic-title" href="index.php?r=thread.create&forum_id=<?= (int) ($d['forum_id'] ?: 2) ?>&draft_id=<?= (int) $d['id'] ?>">
              <?= Util::e($d['title'] !== '' && $d['title'] !== null ? $d['title'] : '（无标题草稿）') ?>
            </a>
            <div class="topic-meta"><?= Util::e(mb_substr(trim(strip_tags((string) ($d['content_md'] ?? ''))), 0, 70)) ?></div>
          </div>
          <div class="topic-nums">
            <span class="faint"><?= Util::e($d['forum_name'] ?? '未选版块') ?></span>
            <span class="faint"><?= Util::timeAgo($d['updated_at']) ?></span>
          </div>
        </li>
      <?php endforeach ?>
    </ul>
  <?php elseif ($tab === 'replies'): ?>
    <ul class="topic-list">
      <?php foreach ($items as $r): ?>
        <li class="topic-row">
          <div class="topic-main">
            <a class="topic-title" href="index.php?r=thread.view&id=<?= (int) $r['thread_id'] ?>&page=<?= max(1, (int) ceil((int) $r['floor'] / \App\Forum::perPage('posts'))) ?>#post-<?= (int) $r['id'] ?>">
              <?= Util::e($r['title']) ?>
            </a>
            <div class="topic-meta"><?= Util::e(mb_substr(trim(strip_tags((string) $r['content_md'])), 0, 80)) ?></div>
          </div>
          <div class="topic-nums">
            <span class="faint">#<?= (int) $r['floor'] ?></span>
            <span class="faint"><?= Util::timeAgo($r['created_at']) ?></span>
          </div>
        </li>
      <?php endforeach ?>
    </ul>
  <?php elseif ($tab === 'following'): ?>
    <ul class="topic-list">
      <?php foreach ($items as $s): ?>
        <li class="topic-row">
          <div class="topic-main">
            <a class="topic-title" href="index.php?r=thread.view&id=<?= (int) $s['thread_id'] ?>"><?= Util::e($s['title']) ?></a>
            <div class="topic-meta"><?= (int) $s['reply_count'] ?> 条回复 · 最后活跃 <?= Util::timeAgo($s['last_post_at']) ?></div>
          </div>
          <div class="topic-nums"><span class="faint">关注于 <?= Util::timeAgo($s['created_at']) ?></span></div>
        </li>
      <?php endforeach ?>
    </ul>
  <?php elseif ($tab === 'favorites'): ?>
    <ul class="topic-list">
      <?php foreach ($items as $f): ?>
        <li class="topic-row">
          <div class="topic-main">
            <a class="topic-title" href="index.php?r=thread.view&id=<?= (int) $f['id'] ?>"><?= Util::e($f['title']) ?></a>
            <div class="topic-meta"><?= Util::e($f['forum_name']) ?> · <?= Util::e($f['author']) ?> · <?= (int) $f['reply_count'] ?> 条回复</div>
          </div>
          <div class="topic-nums"><span class="faint"><?= Util::timeAgo($f['fav_at']) ?></span></div>
        </li>
      <?php endforeach ?>
    </ul>
  <?php else: ?>
    <ul class="topic-list">
      <?php foreach ($items as $t): ?>
        <li class="topic-row">
          <div class="topic-main">
            <a class="topic-title" href="index.php?r=thread.view&id=<?= (int) $t['id'] ?>"><?= Util::e($t['title']) ?></a>
            <div class="topic-meta">
              <?= Util::e($t['forum_name']) ?> · <?= (int) $t['reply_count'] ?> 条回复 · <?= (int) $t['view_count'] ?> 次浏览
            </div>
          </div>
          <div class="topic-nums"><span class="faint"><?= Util::timeAgo($t['last_post_at'] ?: $t['created_at']) ?></span></div>
        </li>
      <?php endforeach ?>
    </ul>
  <?php endif ?>

  <?php if ($pg !== ''): ?><div class="pager-wrap"><?= $pg ?></div><?php endif ?>
</section>

<?php if ($isSelf): ?>
<?php $hasCustom = Avatar::isCustom($u['avatar'] ?? null); ?>
<!-- 头像更换弹层：不再提供内置头像，默认用「名字首字」生成，另可上传自己的图片 -->
<div class="modal-mask" id="avatar-modal" hidden>
  <div class="modal-card modal-avatar">
    <div class="modal-head">
      <h2>更换头像</h2>
      <button type="button" class="modal-x" data-avatar-close aria-label="关闭">×</button>
      <p class="muted small">可以上传一张自己的图片，也可以直接用默认头像。</p>
    </div>

    <div class="av-cur">
      <?= Avatar::img($u, 72, 'avatar-img avatar-72') ?>
      <div class="av-cur-txt">
        <b>当前头像</b>
        <p class="muted small">
          <?= $hasCustom ? '你上传的图片' : '按名字首字自动生成，底色由用户名决定' ?>
        </p>
      </div>
      <?php if ($hasCustom): ?>
        <form method="post" action="index.php?r=user.avatar" class="av-reset">
          <?= Util::csrfField() ?>
          <input type="hidden" name="act" value="reset">
          <button type="submit" class="btn btn-sm">恢复默认</button>
        </form>
      <?php endif ?>
    </div>

    <form method="post" action="index.php?r=user.avatar" enctype="multipart/form-data" class="av-upload"
          id="avatar-upload-form" data-avcrop>
      <?= Util::csrfField() ?>
      <input type="hidden" name="act" value="upload">
      <label class="upload-line file-btn">
        <input type="file" name="avatar_file" accept="image/jpeg,image/png,image/gif,image/webp" data-avcrop-file>
        <span>选择自己的图片</span>
        <em class="faint small">JPG / PNG / GIF / WebP，≤ 8MB；选好后可以拖动、缩放，满意了再上传</em>
      </label>

      <!-- 裁剪区：选图后出现。画布 256×256，拖动平移、滑杆缩放 -->
      <div class="avcrop-box" data-avcrop-box hidden>
        <canvas width="256" height="256" data-avcrop-canvas aria-label="头像裁剪预览"></canvas>
        <div class="avcrop-ctl">
          <label class="avcrop-zoom"><span class="faint small">缩放</span>
            <input type="range" min="100" max="300" value="100" data-avcrop-zoom aria-label="缩放">
          </label>
          <div class="avcrop-acts">
            <button type="submit" class="btn btn-sm btn-primary" data-avcrop-use>用这张</button>
            <button type="button" class="btn btn-sm" data-avcrop-cancel>取消</button>
          </div>
        </div>
        <p class="faint small">拖动图片调整位置，滑块放大或缩小。最终会裁成正方形。</p>
      </div>
    </form>
  </div>
</div>
<script>
(function () {
  var mask = document.getElementById('avatar-modal');
  if (!mask) return;
  function open() { mask.hidden = false; mask.classList.add('open'); }
  function close() { mask.hidden = true; mask.classList.remove('open'); }
  Array.prototype.forEach.call(document.querySelectorAll('[data-avatar-open]'), function (b) {
    b.addEventListener('click', open);
  });
  Array.prototype.forEach.call(document.querySelectorAll('[data-avatar-close]'), function (b) {
    b.addEventListener('click', close);
  });
  mask.addEventListener('click', function (e) { if (e.target === mask) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>
<?php endif ?>
