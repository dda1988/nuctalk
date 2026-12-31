<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 站点设置。
 *
 * 分组原则：站长日常会动的放前面（基本信息、备案、发帖规则），
 * 需要主机配合的放后面（上传、邮件、水印、验证码），每组都写清楚「留空会怎样」。
 *
 * @var array $settings @var array|null $mailResult @var bool $uploadOk @var int $realLimit @var array $missing
 */
use Core\Util;
use Core\Theme;
use Core\Watermark;
use Core\Env;
$s = static fn (string $k, string $d = ''): string => (string) ($settings[$k] ?? $d);
$on = static fn (string $k, string $d = '0'): bool => ($settings[$k] ?? $d) === '1';
$missing = $missing ?? [];
?>
<div class="page-head"><h1>站点设置</h1><p class="muted">基本信息、备案、发帖规则、上传、邮件、水印与验证码</p></div>

<?php if ($missing): ?>
  <div class="form-error" style="margin-bottom:12px">
    <span class="ico">!</span>
    <span>
      检测到有文件没上传成功，本页部分功能可能报错：<b><?= Util::e(implode('、', $missing)) ?></b>。
      请把发布包里的这些文件重新上传（保留目录结构）。
    </span>
  </div>
<?php endif ?>

<!-- 站点标识单独成块：上传图片必须是独立表单，不能和下面的设置表单嵌套 -->
<section class="panel form-panel" style="margin-bottom:12px">
  <h3>站点标识</h3>
  <p class="muted small">Logo 显示在页面顶部和后台侧栏，favicon 是浏览器标签页上的小图标。留空则用内置的字标「叙」和默认图标。</p>
  <div class="brand-row">
    <div class="brand-item">
      <span class="brand-prev">
        <?php if (\Core\Branding::url('logo') !== ''): ?>
          <img src="<?= Util::e(\Core\Branding::url('logo')) ?>" alt="站点 Logo">
        <?php else: ?>
          <span class="brand-fallback">叙</span>
        <?php endif ?>
      </span>
      <div class="brand-ops">
        <b>站点 Logo</b>
        <form method="post" action="" enctype="multipart/form-data" class="brand-form">
          <?= Util::csrfField() ?>
          <input type="hidden" name="act" value="brand">
          <input type="hidden" name="kind" value="logo">
          <label class="file-btn"><span>选择图片</span>
            <input type="file" name="brand_file" accept="image/png,image/jpeg,image/gif,image/webp"
                   onchange="this.form.submit()"></label>
        </form>
        <?php if (\Core\Branding::url('logo') !== ''): ?>
          <form method="post" action="" class="brand-form">
            <?= Util::csrfField() ?>
            <input type="hidden" name="act" value="brand">
            <input type="hidden" name="kind" value="logo">
            <input type="hidden" name="op" value="clear">
            <button class="link-btn danger">恢复默认</button>
          </form>
        <?php endif ?>
        <span class="faint small">PNG / JPG / GIF / WebP，≤ 3MB，宽图自动缩到 640px</span>
      </div>
    </div>
    <div class="brand-item">
      <span class="brand-prev brand-prev-ico">
        <img src="<?= Util::e(\Core\Branding::url('favicon')) ?>" alt="favicon">
      </span>
      <div class="brand-ops">
        <b>浏览器图标（favicon）</b>
        <form method="post" action="" enctype="multipart/form-data" class="brand-form">
          <?= Util::csrfField() ?>
          <input type="hidden" name="act" value="brand">
          <input type="hidden" name="kind" value="favicon">
          <label class="file-btn"><span>选择图片</span>
            <input type="file" name="brand_file" accept="image/png,image/jpeg,image/gif,image/webp"
                   onchange="this.form.submit()"></label>
        </form>
        <?php if (\Core\Schema::setting('site.favicon', '') !== ''): ?>
          <form method="post" action="" class="brand-form">
            <?= Util::csrfField() ?>
            <input type="hidden" name="act" value="brand">
            <input type="hidden" name="kind" value="favicon">
            <input type="hidden" name="op" value="clear">
            <button class="link-btn danger">恢复默认</button>
          </form>
        <?php endif ?>
        <span class="faint small">建议正方形，会自动缩成 64×64 并转 PNG</span>
      </div>
    </div>
  </div>
</section>

<form method="post" action="">
  <?= Util::csrfField() ?>
  <input type="hidden" name="act" value="save">

  <section class="panel form-panel">
    <h3>基本信息</h3>
    <label>站点名称<input type="text" name="site_name" value="<?= Util::e($s('site.name')) ?>"></label>
    <label>站点描述 <span class="muted small">用作默认 meta description、RSS 简介与页脚副文案（建议 30 字以内）</span>
      <input type="text" name="site_description" value="<?= Util::e($s('site.description')) ?>">
    </label>
    <label>站内公告 <span class="muted small">留空则不显示；点「×」关掉后，本次登录期间不再出现</span>
      <input type="text" name="site_announcement" value="<?= Util::e($s('site.announcement')) ?>" placeholder="例如：本站将于周日维护">
    </label>
    <label>公告版式
      <select name="site_announcement_style">
        <?php
        $annStyle = $s('site.announcement_style', 'slim');
        $annStyles = [
            'slim' => '细条 · 贴在页头之上，浅底细字（推荐，最不打扰）',
            'card' => '卡片 · 放在内容区顶部，浅黄卡片 + 「公告」标签',
            'banner' => '横幅 · 品牌色通栏，白字，最醒目',
        ];
        foreach ($annStyles as $k => $label): ?>
          <option value="<?= $k ?>" <?= $annStyle === $k ? 'selected' : '' ?>><?= Util::e($label) ?></option>
        <?php endforeach ?>
      </select>
    </label>
    <label>外观主题
      <select name="site_theme">
        <?php foreach (\Core\Theme::all() as $key => $t): ?>
          <option value="<?= Util::e($key) ?>" <?= $s('site.theme', 'default') === $key ? 'selected' : '' ?>>
            <?= Util::e($t['name']) ?><?= $t['user'] ? ($t['beta'] ? '（测试版）' : ($t['sample'] ? '（示例主题）' : '（主题包）')) : '' ?><?= $t['version'] !== '' ? ' v' . Util::e($t['version']) : '' ?>
          </option>
        <?php endforeach ?>
      </select>
      <small>前三个是内置配色，随程序升级覆盖。主题包可在 <a href="index.php?r=admin.update">更新与安装</a> 页上传 zip 在线安装（也可手动放进 <code>themes/</code> 目录），
        里面有 <code>views/</code> 就会覆盖对应模板，升级不会覆盖它。带「示例主题」字样的是随包附带的样板，
        复制它的整个目录、改个名字就能开始做自己的；标「测试版」的主题还在打磨，版式与细节可能随版本调整。</small>
    </label>
    <label>站点时区 <span class="muted small">数据库统一存 UTC，页面上的时间按这里换算显示</span>
      <?php
      $curTz  = \Core\Util::tz();
      $tzList = [
          'Asia/Shanghai'    => '中国标准时间（UTC+8）',
          'Asia/Hong_Kong'   => '中国香港（UTC+8）',
          'Asia/Macau'       => '中国澳门（UTC+8）',
          'Asia/Taipei'      => '中国台湾（UTC+8）',
          'Asia/Tokyo'       => '日本（UTC+9）',
          'Asia/Singapore'   => '新加坡（UTC+8）',
          'Europe/London'    => '伦敦',
          'Europe/Paris'     => '巴黎',
          'America/New_York' => '纽约',
          'UTC'              => 'UTC',
      ];
      // 后台填过别的合法时区时也要能显示出来，别被下拉框悄悄改回去
      if (! isset($tzList[$curTz])) {
          $tzList[$curTz] = $curTz;
      }
      ?>
      <select name="site_timezone">
        <?php foreach ($tzList as $tzKey => $tzLabel): ?>
          <option value="<?= Util::e($tzKey) ?>" <?= $curTz === $tzKey ? 'selected' : '' ?>><?= Util::e($tzLabel) ?></option>
        <?php endforeach ?>
      </select>
    </label>
    <div class="kv-list">
      <div class="kv-row"><span>顶部导航菜单</span><a class="link" href="index.php?r=admin.nav">前往「导航菜单」设置（站内功能 / 帖子链接 / 站外链接）</a></div>
    </div>
  </section>

  <section class="panel form-panel">
    <h3>备案与页脚</h3>
    <div class="form-row">
      <label>ICP 备案号 <span class="muted small">留空则页脚不显示</span>
        <input type="text" name="site_icp" value="<?= Util::e($s('site.icp')) ?>" placeholder="例如：京ICP备12345678号-1">
      </label>
      <label>公安网备 <span class="muted small">可选，留空不显示</span>
        <input type="text" name="site_police" value="<?= Util::e($s('site.police')) ?>" placeholder="例如：京公网安备 11010502000000号">
      </label>
    </div>
    <p class="hint-block">两项都会显示在页脚版权后面，并自动链接到工信部 / 公安部备案查询页。留空则整段不输出。</p>
  </section>

  <section class="panel form-panel">
    <h3>发帖规则与维护</h3>
    <div class="form-row">
      <label>正文最小字数<input type="number" name="post_min_length" min="1" value="<?= Util::e($s('post.min_length', '2')) ?>"></label>
      <label>正文最大字数<input type="number" name="post_max_length" min="100" value="<?= Util::e($s('post.max_length', '10000')) ?>"></label>
    </div>
    <div class="form-row">
      <label>热门帖：回复数达到 <span class="muted small">列表里显示「热门」图标</span>
        <input type="number" name="thread_hot_replies" min="1" max="9999" value="<?= Util::e($s('thread.hot_replies', '20')) ?>">
      </label>
      <label>热门帖：浏览量达到 <span class="muted small">与上一条满足任一即可</span>
        <input type="number" name="thread_hot_views" min="1" max="999999" value="<?= Util::e($s('thread.hot_views', '500')) ?>">
      </label>
    </div>
    <p class="hint-block">帖子标题前的图标按「精华 → 热门 → 普通」判定；精华由版主或管理员在主题页手动设置。小站可以把门槛调低，否则列表里永远只有「普通」。</p>
    <div class="form-row">
      <label>版块内每页主题数 <span class="muted small">5–50，默认 20</span>
        <input type="number" name="threads_per_page" min="5" max="50" value="<?= (int) $s('threads_per_page', '20') ?>">
      </label>
      <label>主题内每页回复数 <span class="muted small">5–50，默认 10</span>
        <input type="number" name="posts_per_page" min="5" max="50" value="<?= (int) $s('posts_per_page', '10') ?>">
      </label>
    </div>
    <p class="hint-block">全站生效：前者是版块内主题列表每页条数，后者是主题内楼层（回复）每页条数。调得太大在手机上反而难翻，建议保持默认。</p>
    <label>维护页说明 <span class="muted small">开启维护模式后展示给访客</span>
      <input type="text" name="site_maintenance_note" value="<?= Util::e($s('site.maintenance_note')) ?>" placeholder="例如：数据库升级中，预计 20:00 恢复">
    </label>
    <div class="kv-list">
      <div class="kv-row"><span>维护模式开关</span><a class="link" href="index.php?r=admin.maintenance">前往维护工具</a></div>
    </div>
  </section>

  <section class="panel form-panel">
    <h3>搜索限制</h3>
    <p class="muted small">限制频率可防止脚本刷库拖慢网站。会员额度高于游客，版主不受限制。</p>
    <div class="form-row">
      <label>游客搜索额度（次）<input type="number" name="search_guest_max" min="1" max="60" value="<?= (int) $s('search.guest_max', '5') ?>"></label>
      <label>游客窗口（分钟）<input type="number" name="search_guest_window" min="1" max="60" value="<?= (int) max(1, (int) $s('search.guest_window', '600') / 60) ?>"></label>
      <label>会员搜索额度（次）<input type="number" name="search_member_max" min="1" max="300" value="<?= (int) $s('search.member_max', '30') ?>"></label>
      <label>会员窗口（分钟）<input type="number" name="search_member_window" min="1" max="60" value="<?= (int) max(1, (int) $s('search.member_window', '60') / 60) ?>"></label>
    </div>
    <div class="form-row">
      <label>结果上限（条）<span class="muted small">超出提示细化关键词，同时挡住深翻页</span>
        <input type="number" name="search_max_results" min="50" max="2000" value="<?= (int) $s('search.max_results', '500') ?>">
      </label>
      <label>关键词上限（字）<span class="muted small">超长自动截断</span>
        <input type="number" name="search_max_q_len" min="10" max="200" value="<?= (int) $s('search.max_q_len', '80') ?>">
      </label>
    </div>
    <label class="check-line">
      <input type="checkbox" name="search_mod_exempt" value="1" <?= $on('search.mod_exempt', '1') ? 'checked' : '' ?>>
      版主及以上豁免搜索限制
    </label>
    <label>游客超限提示语 <span class="muted small">末尾自动附「立即注册」链接，无需手写 HTML</span>
      <input type="text" name="search_guest_hint" value="<?= Util::e($s('search.guest_hint', '游客搜索次数已用完，注册会员可享更高搜索额度')) ?>">
    </label>
    <p class="hint-block">游客另有一道全站兜底池（60 次 / 10 分钟，固定值）防止换 IP 刷量；空搜索或只打开搜索页不计数。超限提示直接返回，不执行任何数据库查询。</p>
  </section>

  <section class="panel form-panel">
    <h3>附件上传</h3>
    <?php if (! $uploadOk): ?>
      <div class="form-error"><span class="ico">!</span><span>data/ 目录（含 uploads、avatars 子目录）不可写，上传会失败。请把 data/ 及其子目录权限设为 755（或 777），并确认它们真的存在。</span></div>
    <?php endif ?>
    <label class="check-line">
      <input type="checkbox" name="upload_enabled" value="1" <?= $on('upload.enabled', '1') ? 'checked' : '' ?>>
      允许上传图片与附件
    </label>
    <div class="form-row">
      <label>单文件上限（MB）<input type="number" name="upload_max_mb" min="1" max="512" value="<?= Util::e($s('upload.max_mb', '8')) ?>"></label>
      <label>每人每天上限（MB）<span class="muted small">0 = 不限</span>
        <input type="number" name="upload_daily_mb" min="0" max="10240" value="<?= Util::e($s('upload.daily_mb', '200')) ?>">
      </label>
      <label>允许的扩展名 <span class="muted small">英文逗号分隔</span>
        <input type="text" name="upload_types" value="<?= Util::e($s('upload.types', \App\Attachment::DEFAULT_TYPES)) ?>">
      </label>
    </div>
    <p class="hint-block">
      实际生效上限是 <b><?= Util::e(Env::size((int) $realLimit)) ?></b>：由这里的设置与 PHP 的
      <code>upload_max_filesize</code>（<?= Util::e(Env::ini('upload_max_filesize', '未知')) ?>）、
      <code>post_max_size</code>（<?= Util::e(Env::ini('post_max_size', '未知')) ?>）三者取小。
      想让上限更高，需要先在 php.ini 里放大这两个值，再来这里调整。
      支持：jpg / png / gif / webp / pdf / zip / rar / 7z / txt / md / csv / doc / docx / xls / xlsx / ppt / pptx。
    </p>
    <div class="kv-list">
      <div class="kv-row"><span>上传链路自检</span><a class="link" href="index.php?r=admin.maintenance">前往维护工具</a></div>
    </div>
  </section>

  <section class="panel form-panel">
    <h3>图片展示版（省流量）</h3>
    <label class="check-line">
      <input type="checkbox" name="upload_optimize" value="1" <?= $on('upload.optimize', '1') ? 'checked' : '' ?>>
      上传图片时另存一份「展示版」，前台默认显示小图（推荐开启）
    </label>
    <div class="form-row">
      <label>展示版长边上限（像素）<span class="muted small">800–4000</span>
        <input type="number" name="upload_optimize_edge" min="800" max="4000" step="80" value="<?= Util::e($s('upload.optimize_edge', '1920')) ?>">
      </label>
      <label>画质 <span class="muted small">60–95，越大越清晰也越大</span>
        <input type="number" name="upload_optimize_quality" min="60" max="95" value="<?= Util::e($s('upload.optimize_quality', '82')) ?>">
      </label>
    </div>
    <p class="hint-block">
      <b>原图一律保留</b>。展示版只是「缩到长边上限 + 重编码」的小图，帖子页默认用它，
      点开或地址后加 <code>&amp;orig=1</code> 可看原图。典型手机照片可从 4MB 降到 300–500KB。
      <br>小图、GIF 动图、PDF/压缩包等非图片会自动跳过；服务器没装 GD 或压缩失败时静默改用原图，
      <b>不会导致上传失败</b>。
      <br>关掉这个开关后<b>新图</b>不再生成展示版，已经生成的仍会继续使用——
      要完全回到原图，请到「维护工具 → 清除全部展示版」。
    </p>
    <?php if (($attOptPending ?? 0) > 0): ?>
      <p class="hint-block">
        还有 <b><?= (int) $attOptPending ?></b> 张历史图片没有生成展示版，
        去<a class="link" href="index.php?r=admin.maintenance">维护工具</a>点「优化下一批」即可分批补上。
      </p>
    <?php endif ?>
  </section>

  <section class="panel form-panel">
    <h3>发件邮箱（找回密码等）</h3>
    <label class="check-line">
      <input type="checkbox" name="mail_enabled" value="1" <?= $on('mail.enabled') ? 'checked' : '' ?>>
      启用邮件发送
    </label>
    <div class="form-row">
      <label>SMTP 主机 <span class="muted small">留空则用服务器 mail()</span>
        <input type="text" name="mail_host" value="<?= Util::e($s('mail.host')) ?>" placeholder="smtp.exmail.qq.com">
      </label>
      <label>端口<input type="number" name="mail_port" value="<?= Util::e($s('mail.port', '465')) ?>" placeholder="465"></label>
      <label>加密方式
        <select name="mail_secure">
          <?php foreach (['ssl' => 'SSL（465）', 'tls' => 'STARTTLS（587）', 'none' => '不加密（25）'] as $k => $v): ?>
            <option value="<?= $k ?>" <?= $s('mail.secure', 'ssl') === $k ? 'selected' : '' ?>><?= $v ?></option>
          <?php endforeach ?>
        </select>
      </label>
    </div>
    <div class="form-row">
      <label>SMTP 账号<input type="text" name="mail_user" value="<?= Util::e($s('mail.user')) ?>" autocomplete="off" placeholder="noreply@example.com"></label>
      <label>SMTP 密码 / 授权码<input type="password" name="mail_pass" value="<?= Util::e($s('mail.pass')) ?>" autocomplete="new-password"></label>
    </div>
    <div class="form-row">
      <label>发件人邮箱 <span class="muted small">必须与账号匹配，否则会被拒</span>
        <input type="text" name="mail_from" value="<?= Util::e($s('mail.from')) ?>" placeholder="noreply@example.com">
      </label>
      <label>发件人名称<input type="text" name="mail_from_name" value="<?= Util::e($s('mail.from_name')) ?>" placeholder="<?= Util::e($s('site.name')) ?>"></label>
    </div>
    <p class="hint-block">未配置时「找回密码」仍会生成重置链接，但不会发邮件（只记审计日志）。配置好以后建议先发一封测试邮件。</p>
  </section>

  <section class="panel form-panel">
    <h3>图片水印</h3>
    <label class="check-line">
      <input type="checkbox" name="watermark_enabled" value="1" <?= $on('watermark.enabled') ? 'checked' : '' ?>>
      上传图片时自动加水印
    </label>
    <div class="form-row">
      <label>水印文字<input type="text" name="watermark_text" value="<?= Util::e($s('watermark.text')) ?>" placeholder="例如：<?= Util::e($s('site.name', 'NucTalk')) ?>"></label>
      <label>位置
        <select name="watermark_pos">
          <?php foreach (['br' => '右下角', 'bl' => '左下角', 'tr' => '右上角', 'tl' => '左上角', 'center' => '居中'] as $k => $v): ?>
            <option value="<?= $k ?>" <?= $s('watermark.pos', 'br') === $k ? 'selected' : '' ?>><?= $v ?></option>
          <?php endforeach ?>
        </select>
      </label>
      <label>不透明度 %<input type="number" name="watermark_opacity" min="10" max="100" value="<?= Util::e($s('watermark.opacity', '45')) ?>"></label>
      <label>字号 px<input type="number" name="watermark_size" min="10" max="96" value="<?= Util::e($s('watermark.size', '16')) ?>"></label>
    </div>
    <label>中文字体路径 <span class="muted small">留空自动探测；找不到中文字体时只画半透明角标</span>
      <input type="text" name="watermark_font" value="<?= Util::e($s('watermark.font')) ?>" placeholder="<?= Util::e((string) (Watermark::font() ?? 'C:/Windows/Fonts/msyh.ttf')) ?>">
    </label>
    <p class="hint-block">
      当前可用字体：<?= Watermark::font() !== null ? Util::e(Watermark::font()) : '<b>未找到</b>（中文水印会降级为半透明角标）' ?>。
      水印只对之后上传的图片生效，已上传的不会重做。
    </p>
  </section>

  <section class="panel form-panel">
    <h3>登录保持</h3>
    <div class="form-row">
      <label>登录后保持
        <select name="login_days">
          <?php
          $keepNow = $s('site.login_days', '30');
          foreach ([0 => '关闭浏览器即失效', 1 => '1 天', 7 => '7 天', 30 => '30 天', 90 => '90 天', 365 => '365 天'] as $k => $v):
          ?>
            <option value="<?= $k ?>" <?= (string) $k === $keepNow ? 'selected' : '' ?>><?= $v ?></option>
          <?php endforeach ?>
        </select>
      </label>
    </div>
    <p class="hint-block">
      登录页勾了「记住我」时，浏览器会按这个时长保留登录状态；不勾则关掉浏览器就失效。
      天数越多越方便，公共电脑上让人勾掉那个勾就行。
      到期时间由服务端判定（记在「登录设备」里），改短之后<b>已发出的凭证仍按原来的时间到期</b>，
      想立刻全部作废，可在「用户管理」里重置密码，或在「登录设备」页登出其他设备。
    </p>
  </section>

  <section class="panel form-panel">
    <h3>注册与审核</h3>
    <label class="check-line">
      <input type="checkbox" name="register_open" value="1" <?= $on('register.enabled', '1') ? 'checked' : '' ?>>
      开放新用户注册（取消勾选即关闭注册）
    </label>
    <label class="check-line">
      <input type="checkbox" name="register_verify" value="1" <?= $on('register.verify') ? 'checked' : '' ?>>
      注册后需要验证邮箱（未开启时注册完直接成为「实习会员」）
    </label>
    <label class="check-line">
      <input type="checkbox" name="guest_block" value="1" <?= ! $on('site.guest_browse', '1') ? 'checked' : '' ?>>
      禁止游客浏览（未登录访问任何内容页都跳转到登录页）
    </label>
    <label class="check-line">
      <input type="checkbox" name="moderate_all" value="1" <?= $on('site.moderate_all') ? 'checked' : '' ?>>
      全站内容需要审核（除管理组外，所有新主题与回复先进入待审队列）
    </label>
    <p class="hint-block">
      关闭注册后，注册页直接返回 403「本站暂未开放注册」，页头与登录页的「注册」入口一并隐藏；
      已注册的成员照常登录、发帖、改密码，不受影响。适合内测、只读站点或人满封站的阶段。
      想重新开放，回来把勾打上即可，不需要改任何文件。
    </p>
    <p class="hint-block">
      审核有三层开关，任一层打开都会生效：<b>这里</b>（全站）、
      <a class="link" href="index.php?r=admin.groups">用户组 → 发帖需审核</a>（按组）、
      <a class="link" href="index.php?r=admin.forums">版块管理 → 本版内容审核</a>（按版块）。
      版主、管理员、创始人始终免审；待审内容在
      <a class="link" href="index.php?r=admin.events">待办中心</a> 里放行或驳回，作者会收到通知。
    </p>
    <p class="hint-block">
      勾上后，未登录访客只能打开登录、注册、找回密码这几个页面；版块、主题、RSS、站点地图、附件下载都会先要求登录。
      只对「游客」这一层生效，管理员和已登录成员不受影响。想更细地控制游客能看哪几个版块，仍可到
      <a class="link" href="index.php?r=admin.groups">用户组 → 游客</a> 里取消「查看版块」。
    </p>
    <p class="hint-block">
      开启后新用户先进入「等待验证」组：配置了发件邮箱就自动发验证链接（24 小时有效），
      没配置则由管理员在「用户管理」里点「通过验证」。通过后进入<b>实习会员</b>组；
      把成员转为「正式会员」、以及各组能看什么/能发什么，都在
      <a class="link" href="index.php?r=admin.groups">用户组</a> 里设置。
    </p>
  </section>

  <section class="panel form-panel">
    <div class="panel-head"><h2>处罚</h2></div>
    <input type="hidden" name="penalty_form" value="1">
    <div class="form-row">
      <label>版主最长禁言天数 <span class="muted small">1–30；管理员不受此限制</span>
        <input type="number" name="penalty_mute_max_days" min="1" max="30"
               value="<?= (int) \Core\Schema::setting('penalty.mute.max_days.mod', '7') ?>">
      </label>
      <label>原因最少字数 <span class="muted small">2–50</span>
        <input type="number" name="penalty_reason_min" min="2" max="50"
               value="<?= (int) \Core\Schema::setting('penalty.reason.min', '4') ?>">
      </label>
    </div>
    <label class="check-line">
      <input type="checkbox" name="penalty_badge_show" value="1" <?= $on('penalty.badge.show', '1') ? 'checked' : '' ?>>
      在帖子作者处显示「已封禁」徽标（所有访客可见；「禁言中」始终只有管理层可见）
    </label>
    <p class="hint-block">
      三档处罚：警告不影响权限、禁言能看不能说、封禁连登录都不行。处罚记录在
      <a class="link" href="index.php?r=admin.users&filter=punished">用户管理 → 处罚中</a> 里可查可解；
      版主的警告与禁言只能落在自己管理的版块内。
    </p>
  </section>

  <section class="panel form-panel">
    <h3>验证码</h3>
    <label class="check-line">
      <input type="checkbox" name="captcha_login" value="1" <?= $on('captcha.login') ? 'checked' : '' ?>>
      登录时需要验证码
    </label>
    <label class="check-line">
      <input type="checkbox" name="captcha_register" value="1" <?= $on('captcha.register') ? 'checked' : '' ?>>
      注册时需要验证码
    </label>
    <p class="hint-block">
      发帖 / 回帖是否需要验证码已改为<b>按用户组分别设置</b>：只有会员档（实习会员、正式会员）能勾，
      游客与等待验证不能发帖，版主及以上始终免验证码。请到
      <a class="link" href="index.php?r=admin.groups">用户组</a> 页对应组设置。
      服务器有 GD 扩展时显示图形验证码；没有 GD 会自动降级为算术题，保证任何主机都能用。
    </p>
  </section>

  <section class="panel form-panel">
    <h3>搜索可见性（SEO）</h3>
    <label>关键词 <span class="muted small">英文逗号分隔，写 5–8 个即可</span>
      <input type="text" name="site_keywords" value="<?= Util::e($s('site.keywords')) ?>" placeholder="论坛,社区,中文社区">
    </label>
    <div class="kv-list">
      <div class="kv-row"><span>站点地图</span><a class="link" href="index.php?r=sitemap" target="_blank">index.php?r=sitemap</a></div>
      <div class="kv-row"><span>robots.txt</span><a class="link" href="robots.txt" target="_blank">/robots.txt</a></div>
      <div class="kv-row"><span>RSS</span><a class="link" href="index.php?r=rss" target="_blank">index.php?r=rss</a></div>
    </div>
  </section>

  <div class="form-actions"><button class="btn btn-primary">保存设置</button></div>
</form>

<!-- 测试邮件单独一个表单：HTML 不允许 form 嵌套 -->
<form method="post" action="" class="panel form-panel">
  <?= Util::csrfField() ?>
  <input type="hidden" name="act" value="mailtest">
  <h3>发送测试邮件</h3>
  <?php if (! empty($mailResult)): ?>
    <div class="<?= $mailResult['ok'] ? 'form-ok' : 'form-error' ?>">
      <span class="ico"><?= $mailResult['ok'] ? '✓' : '!' ?></span><span><?= Util::e($mailResult['msg']) ?></span>
    </div>
  <?php endif ?>
  <div class="form-row">
    <label>收件地址<input type="email" name="test_to" value="<?= Util::e(\Core\Auth::user()['email'] ?? '') ?>" placeholder="you@example.com" required></label>
    <label>&nbsp;<button class="btn">发送测试邮件</button></label>
  </div>
  <p class="hint-block">测试会使用上面已保存的 SMTP 配置。如果提示认证失败，多数邮箱需要先开启 SMTP 并使用「授权码」而不是登录密码。</p>
</form>
