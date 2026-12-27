<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
/**
 * AI 发帖接口的后台页：演员与白名单、令牌管理、给 AI 的说明书。
 *
 * @var string $newToken @var array $tokens @var array $forums
 * @var array $actors @var array $identities
 * @var string $endpointBase @var string $actUrl
 */
use Core\Util;

$siteName = \Core\Schema::setting('site.name', '叙核 NucTalk');
$forumName = [];
foreach ($forums as $f) {
    $forumName[(int) $f['id']] = (string) $f['name'];
}
$nowUtc = gmdate('Y-m-d H:i:s');

// 演员状态文案：removed_reason 存的是原因代码，展示成中文
$actorReason = [
    'manual' => '已手动移出',
    'username_changed' => '用户名已变更，自动移出',
    'role_changed' => '账号角色已变更，自动移出',
    'status_changed' => '账号状态异常，自动移出',
    'user_deleted' => '账号已不存在',
];

// 给 AI 看的说明书。写成自包含的一段：客户把令牌填进 <你的令牌> 之后
// 整段粘给 ChatGPT / Claude / Coze，对方就能自己调，不需要再解释。
$doc = <<<TXT
你现在可以往下面这个论坛（{$siteName}）发帖。请严格按下面的规则调用它的接口。

【基本信息】
接口地址：{$endpointBase}<接口名>
鉴权：每个请求都要带请求头  Authorization: Bearer <你的令牌>
  如果服务器把 Authorization 头吃掉了（返回 401 但令牌没错），改用请求头  X-Api-Token: <你的令牌>
请求方法：一律用 PUT。用 POST 会被论坛的 CSRF 校验挡住并返回 419。
请求体：JSON（Content-Type: application/json，UTF-8）。头写错会直接返回 415，
  不要试图用表单编码或纯文本发 JSON。
返回：统一为 {"ok":true,"data":{...}} 或 {"ok":false,"error":{"code":"...","message":"..."}}

【第一步：先确认令牌和可用版块，不要跳过】
PUT {$endpointBase}api.me
PUT {$endpointBase}api.forums

api.me 会返回你的身份、能发帖的版块 id、各种上限，以及 popular_tags（站内已有的热门标签）。
发帖时的 forum_id 必须取自这里的返回，不要自己猜数字。

【发一篇主题】
PUT {$endpointBase}api.thread.create
{"forum_id": 7, "title": "标题", "content": "Markdown 正文", "tags": ["经验分享", "安装"]}

【标签怎么写（可选，但强烈建议带上）】
发主题时用 tags 字段带 1 到 5 个标签，帖子才会出现在标签页和对应筛选里：
- 推荐写成字符串数组： "tags": ["经验分享", "安装"]
- 也接受逗号分隔的字符串： "tags": "经验分享, 安装"（和网页发帖框一致，中文逗号也认）
- 每个标签最多 32 个字；不要带 #、不要写成一整句话；超过 5 个会返回 422 too_many_tags。
- 先看 api.me 返回的 popular_tags（每项有 name 和 use_count），优先复用里面已有的标签名；
  没有合适的再自己起，简短、具体、一个词最好（如「安装」「教程」「BUG」）。
- 不传 tags 也能发，但帖子不会挂在任何标签下。

【回一条帖】
PUT {$endpointBase}api.post.reply
{"thread_id": 18, "content": "Markdown 正文"}

【网络超时重试时，务必带同一个幂等键】
在 api.thread.create / api.post.reply 的请求头加：
  Idempotency-Key: <一次性随机串，8 到 128 个字符，例如 UUID>
同一个 key 再发一次只会返回第一次的结果（带 replayed: true），不会重复发帖。
换了新 key 才会真的再发一条。

【带图（三步）】
1) 先传图：PUT {$endpointBase}api.upload
   {"name": "a.png", "data": "<图片内容的 base64>"}
   返回里有 id、url、markdown 三个字段，url 与 markdown 都是完整地址。
2) 想让图出现在正文某处，就把返回的 markdown 原样粘进 content；
   只想把图附在帖子末尾，就把 id 放进 attachment_ids。
3) 发帖时带上附件：
   {"forum_id": 7, "title": "标题", "content": "正文", "attachment_ids": [123]}

【必须知道的几条】
- content 用 Markdown 写。标题 2 到 120 个字，正文不能为空。
- 返回里 visible_to_public 为 false 表示这篇进了待审队列，只有作者和管理员能看到，
  这不是失败，等管理员放行即可。不要因此重复发送。
- 一篇帖子最多挂 20 个附件。超了直接 422，不会自动截断。
- attachment_ids 里的 id 必须是**你自己刚上传的**、而且还没挂到别的楼层。
  有一个不能用就整体 422 attachment_invalid，error_details 里会点名是哪几个，
  按提示重新上传后再发，别把失败的 id 留在数组里反复重试。
- forum_id / thread_id 必须是整数（"7" 这种纯数字字符串也收）；
  2.5、true、[7] 这类会被 400 拒绝，不要指望接口帮你转换。
- 同一个令牌每小时最多 120 次调用，超了返回 429，请退避后再试。
- 错误码对照：401 = 令牌问题；403 = 这个账号没权限；404 = forum_not_found / not_found；
  409 = forum_closed / thread_locked / thread_unavailable；415 = Content-Type 不对；
  422 = content_rejected（内容不合规）或 attachment_invalid / too_many_attachments
  / too_many_tags / tag_too_long；
  429 = 限流。按 error.message 里的说明改，不要原样重试。
TXT;
?>
<div class="page-head">
  <h2>AI 发帖接口</h2>
  <p class="muted">给站长自己的 AI 助手（ChatGPT / Claude / Coze / Dify / 脚本）开一个发文口。
    本页只允许站点创始人操作；令牌只能授权给「创始人本人」或「白名单内的演员」。
    令牌绑定到具体账号，权限完全跟着那个账号走；接口发出的帖子和网页发帖走同一条链路，
    敏感词、长度、待审、计数、图床上传全部照常生效。</p>
  <p class="hint" style="margin-top:6px">
    <b>请注意：</b>不同 AI 工具的智能化程度和联网/工具调用能力差别很大——有的能照着说明书一次调通，
    有的会编造接口、把 PUT 写成 POST，或者只能给出脚本而无法自己发请求。
    本插件只提供接口和这份说明书，<b>不能保证对所有 AI 都有效</b>；若对方多次失败，
    请按实际请求和返回人工核对，或换用支持自定义 HTTP 调用的工具。
  </p>
</div>

<?php if ($newToken !== ''): ?>
<section class="panel pad" style="border-color:#c9d8b8;background:#f6faf1">
  <h3>新令牌（只显示这一次）</h3>
  <p class="muted small">关掉这个页面就再也看不到了。请现在复制，粘到 AI 的配置里。</p>
  <p>
    <input type="text" id="aiApiNewToken" value="<?= Util::e($newToken) ?>" readonly
           style="width:100%;font-family:ui-monospace,Consolas,monospace;font-size:13px"
           onclick="this.select()">
  </p>
  <p class="small muted">库里只存了它的 SHA-256 摘要，丢了只能重新生成一个。</p>
</section>
<?php endif ?>

<section class="panel pad">
  <h3>演员与白名单（<?= count($actors) ?> 人）</h3>
  <p class="muted small">
    演员是插件里新增的真实注册账号，默认「正式会员」，只能在这里新增并自动进入白名单（普通用户不能手工加入白名单）。
    令牌只能授权给创始人本人或白名单内的演员。演员的头像、简介、邮箱等资料变更不影响令牌；
    <b>一旦在核心后台「编辑用户」里改了演员用户名</b>，下次打开本页或调用接口时会自动移出白名单并吊销其全部令牌。
  </p>
  <form method="post" action="<?= Util::e($actUrl) ?>" autocomplete="off">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="actor_create">
    <div class="form-row">
      <label>演员用户名
        <input type="text" name="username" required maxlength="16" placeholder="2-16 位中英文、数字或下划线">
      </label>
      <label>邮箱（可留空）
        <input type="email" name="email" maxlength="128" placeholder="留空自动生成占位邮箱，不会发信">
      </label>
    </div>
    <p class="small muted">
      新增后立刻加入白名单；登录密码由系统随机生成且不显示，演员只能通过令牌发言。
      演员账号和普通会员一样受版块权限、审核与敏感词约束。
    </p>
    <p><button class="btn btn-primary" type="submit">新增演员</button></p>
  </form>

  <?php if ($actors === []): ?>
    <p class="muted">还没有演员。上面新增一个，再到下方为它生成令牌。</p>
  <?php else: ?>
  <table class="data-table">
    <thead>
      <tr>
        <th>演员</th><th>账号 ID</th><th>用户组</th><th>白名单</th><th>未吊销令牌</th><th>加入时间</th><th>操作</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($actors as $a):
          $uid = (int) $a['user_id'];
          $exists = ! empty($a['cur_uid']);
          $whitelisted = (int) $a['whitelisted'] === 1;
          $uname = $exists ? (string) $a['cur_username'] : (string) $a['username_snapshot'];
          $reason = (string) ($a['removed_reason'] ?? '');
          $canAdd = $exists && (string) ($a['cur_role'] ?? '') === 'member';
      ?>
      <tr>
        <td>
          <?= Util::e($uname) ?>
          <?php if (! $exists): ?><span class="small" style="color:#8C2B22">（账号已删除）</span><?php endif ?>
          <?php if ($exists && (string) $a['username_snapshot'] !== (string) $a['cur_username']): ?>
            <div class="small muted">原用户名：<?= Util::e((string) $a['username_snapshot']) ?></div>
          <?php endif ?>
          <?php if ($exists && (string) ($a['cur_email'] ?? '') !== ''): ?>
            <div class="small muted"><?= Util::e((string) $a['cur_email']) ?></div>
          <?php endif ?>
        </td>
        <td><?= $uid ?></td>
        <td><?= Util::e((string) ($a['group_name'] ?? '—')) ?></td>
        <td style="color:<?= $whitelisted ? '#2f7d32' : '#8C2B22' ?>">
          <?= $whitelisted ? '白名单中' : Util::e($actorReason[$reason] ?? '已移出') ?>
        </td>
        <td><?= (int) ($a['active_tokens'] ?? 0) ?></td>
        <td class="small"><?= Util::e(Util::local($a['created_at'], 'Y-m-d H:i')) ?></td>
        <td>
          <?php if ($whitelisted): ?>
            <form method="post" action="<?= Util::e($actUrl) ?>" style="display:inline"
                  onsubmit="return confirm('移出后该演员全部令牌立刻失效，恢复白名单也不会恢复旧令牌。确定？')">
              <?= Util::csrfField() ?>
              <input type="hidden" name="act" value="actor_remove">
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <button class="btn btn-sm" type="submit">移出白名单</button>
            </form>
          <?php elseif ($canAdd): ?>
            <form method="post" action="<?= Util::e($actUrl) ?>" style="display:inline"
                  onsubmit="return confirm('重新加入白名单后旧令牌仍保持吊销，需要重新生成令牌。确定？')">
              <?= Util::csrfField() ?>
              <input type="hidden" name="act" value="actor_add">
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <button class="btn btn-sm" type="submit">重新加入白名单</button>
            </form>
          <?php else: ?>
            <span class="muted small">无法重新加入</span>
          <?php endif ?>
        </td>
      </tr>
      <?php endforeach ?>
    </tbody>
  </table>
  <?php endif ?>
</section>

<section class="panel pad">
  <h3>生成新令牌</h3>
  <form method="post" action="<?= Util::e($actUrl) ?>" autocomplete="off">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="create">
    <div class="form-row">
      <label>授权演员（令牌以谁的身份发言）
        <select name="actor_id" required>
          <?php foreach ($identities as $id): ?>
            <option value="<?= (int) $id['user_id'] ?>">
              <?= Util::e(($id['kind'] === 'founder' ? '创始人 · ' : '演员 · ') . $id['username'] . ($id['kind'] === 'founder' ? '（最高权限，慎用）' : '')) ?>
            </option>
          <?php endforeach ?>
        </select>
      </label>
      <label>名称
        <input type="text" name="name" value="" placeholder="例如：我的写作助手" maxlength="64">
      </label>
    </div>
    <div class="form-row">
      <label>限定版块
        <select name="forum_id">
          <option value="0">不限制（跟随账号权限）</option>
          <?php foreach ($forums as $f): ?>
            <option value="<?= (int) $f['id'] ?>"><?= Util::e((string) $f['name']) ?></option>
          <?php endforeach ?>
        </select>
      </label>
      <label>有效期
        <select name="days">
          <option value="7">7 天</option>
          <option value="30" selected>30 天</option>
          <option value="90">90 天</option>
          <option value="365">1 年</option>
        </select>
      </label>
    </div>
    <p class="small muted">
      令牌发出的帖子记在所选演员名下，权限、版块、审核全部跟随该账号。
      选「创始人」等于把最高权限交出去，只建议在确有需要时使用。
      「限定版块」是一道保险：令牌万一泄露，对方也只能往那一个版块发，不会波及全站。
      拿不准就选一个版块，而不是「不限制」。
    </p>
    <p><button class="btn btn-primary" type="submit">生成令牌</button></p>
  </form>
</section>

<section class="panel pad">
  <h3>已有令牌（<?= count($tokens) ?> 个）</h3>
  <?php if ($tokens === []): ?>
    <p class="muted">还没有令牌。上面生成一个，再把下面的说明书连同令牌一起给 AI。</p>
  <?php else: ?>
  <table class="data-table">
    <thead>
      <tr>
        <th>名称</th><th>令牌</th><th>绑定账号</th><th>版块范围</th>
        <th>有效期</th><th>最后使用</th><th>状态</th><th>操作</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($tokens as $t):
          $revoked = ! empty($t['revoked_at']);
          $expired = ! empty($t['expires_at']) && (string) $t['expires_at'] < $nowUtc;
          $isFounderTok = (string) ($t['user_role'] ?? '') === 'founder';
          $actorId = (int) ($t['actor_id'] ?? 0);
          $actorOk = $actorId > 0
              && (int) ($t['actor_whitelisted'] ?? 0) === 1
              && (string) ($t['username'] ?? '') === (string) ($t['actor_username_snapshot'] ?? '');
          $state = $revoked ? '已吊销' : ($expired ? '已过期' : (($isFounderTok || $actorOk) ? '有效' : '不可用'));
          $stateColor = $state === '有效' ? '#2f7d32' : '#8C2B22';
          $fid = (int) $t['forum_id'];
          $idLabel = $isFounderTok ? '创始人' : ($actorId > 0 ? ($actorOk ? '演员' : '演员（已移出/失效）') : '非演员（不可用）');
      ?>
      <tr>
        <td><?= Util::e((string) ($t['name'] ?? '')) ?></td>
        <td><code><?= Util::e((string) ($t['token_hint'] ?? '')) ?>…</code></td>
        <td>
          <?= Util::e((string) ($t['username'] ?? '（已删除）')) ?>
          <div class="small muted"><?= Util::e($idLabel) ?></div>
        </td>
        <td><?= $fid > 0 ? Util::e($forumName[$fid] ?? ('版块 ' . $fid)) : '<span class="muted">不限</span>' ?></td>
        <td class="small"><?= Util::e(Util::local($t['expires_at'], 'Y-m-d')) ?: '—' ?></td>
        <td class="small"><?= Util::e(Util::local($t['last_used_at'], 'm-d H:i')) ?: '从未' ?></td>
        <td style="color:<?= $stateColor ?>"><?= Util::e($state) ?></td>
        <td>
          <?php if (! $revoked): ?>
          <form method="post" action="<?= Util::e($actUrl) ?>" style="display:inline"
                onsubmit="return confirm('吊销后这个令牌立刻失效，AI 那边会开始报 401。确定？')">
            <?= Util::csrfField() ?>
            <input type="hidden" name="act" value="revoke">
            <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
            <button class="btn btn-sm" type="submit">吊销</button>
          </form>
          <?php else: ?>
            <span class="muted small">—</span>
          <?php endif ?>
        </td>
      </tr>
      <?php endforeach ?>
    </tbody>
  </table>
  <form method="post" action="<?= Util::e($actUrl) ?>" style="margin-top:10px">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="purge">
    <button class="btn btn-sm" type="submit">清理吊销超过 30 天的令牌</button>
  </form>
  <?php endif ?>
</section>

<section class="panel pad">
  <h3>给 AI 的说明书</h3>
  <p class="muted small">
    把下面这段整体复制，把 <code>&lt;你的令牌&gt;</code> 换成刚生成的令牌，然后贴给 AI。
    它读完就知道地址、方法、字段和注意事项，不需要再解释。
    要导入 GPTs / Coze / Dify 的「自定义工具」，同样的内容按它们的格式填即可。
    注意：不同 AI 工具的智能程度有差别，不能保证每个 AI 都能读懂并正确调用（见页首提示）。
  </p>
  <p>
    <textarea id="aiApiDoc" rows="26" readonly
              style="width:100%;font-family:ui-monospace,Consolas,monospace;font-size:12px;line-height:1.6"><?= Util::e($doc) ?></textarea>
  </p>
  <p>
    <button class="btn btn-sm" type="button"
            onclick="var e=document.getElementById('aiApiDoc');e.select();document.execCommand('copy');this.textContent='已复制'">复制说明书</button>
    <span class="small muted" style="margin-left:8px">
      说明书里的地址是按当前访问域名生成的，换域名后要重新复制一次。
    </span>
  </p>
</section>

<section class="panel pad">
  <h3>两个容易踩的点</h3>
  <p class="small muted" style="margin:0 0 8px">
    <b>1. 必须用 PUT。</b>论坛的 CSRF 校验对所有 POST 强制检查表单令牌，而 AI 拿不到那个令牌。
    PUT 不会被拦 —— 浏览器表单本来就发不出 PUT，所以这不是绕过安全，是本来就该这么设计。
    用 POST 调会返回 419 和一句中文提示。
  </p>
  <p class="small muted" style="margin:0 0 8px">
    <b>2. 令牌等于账号密码。</b>别贴进公开的地方，别写进前端代码。
    怀疑泄露就直接吊销，重新生成一个；吊销是立刻生效的。
  </p>
  <p class="small muted" style="margin:0">
    接口发出的内容默认和网页发帖一样走待审判断：站点开了「本版审核」，或者内容命中敏感词，
    就会进待审队列。所以这个插件没有另开一条「绕过审核」的后门。
  </p>
</section>
