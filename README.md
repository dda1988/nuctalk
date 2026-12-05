<p align="center"><img src="docs/brand/nuctalk-logo-580.png" alt="叙核 NucTalk" width="360"></p>

# 叙核 NucTalk

**零依赖的 PHP 论坛程序。结构承自经典论坛，代码全部重写。**

PHP 8.0+ · MySQL / SQLite · MIT · 零第三方依赖 · 184 个文件 / 748 KB · v1.0.4-beta

官方网站与演示站：**<https://www.nuctalk.com/>**（本站就是用它搭的，可直接注册体验）

<p align="center"><img src="docs/brand/nuctalk-devices.png" alt="PC / 平板 / 手机 三端界面" width="100%"></p>

---

## 它解决什么问题

论坛程序断代了。老牌的那批停在几年前，装上要几十个扩展、几十张表、一堆后台开关；轻量的那些，界面又像 2010 年的博客。

NucTalk 的目标只有一句：**把论坛重新做成一个人能读懂、能改、能自己拿着走的东西。**

- 不解压第三方库，`core/` 里每个文件都能从头读到尾
- 一个 CSS 文件管全部样式，改配色覆盖 `:root` 变量即可
- 主题包、插件各有约定俗成的目录结构，不用学框架
- 184 个文件、748 KB，上传到虚拟主机就能跑

## 它不是什么

| 不做 | 原因 |
|---|---|
| 签到、积分商城、VIP 用户组 | 论坛的核心是讨论，不是打卡 |
| 回复可见、付费才能看 | 用门槛换流量，换来的都是水帖 |
| 暗黑模式皮肤包、怀旧版式 | 一套视觉做到底，不维护多套 |
| 云服务、强制绑定账号 | 装在自己的服务器上，数据就是自己的 |

## 功能

**内容**
- Markdown 编辑器（工具栏 / 实时预览 / 快捷键 / 字数统计 / 表情面板 / 粘贴拖拽上传）
- 标签、投票（2–10 项）、附件（≤8MB，真实 MIME 校验，鉴权下载）
- 编辑痕迹（「本帖最后由 X 于 Y 修改」）、历史版本快照、楼层引用、点赞幂等
- 关注主题、收藏、@提及、私信、分类通知

**发现**
- 首页版块 + 最新主题 + 站点统计，最新 / 热门 / 精华
- 全文搜索（中文 2-gram、多条件筛选、结果高亮）
- 标签页、RSS、sitemap（含 lastmod / changefreq / priority）

**治理**
- 审核队列、举报工单（6 种状态）、敏感词三档（拦截 / 待审 / 替换）
- 版主操作（置顶 / 精华 / 锁定 / 加亮 / 移动），**权限只在本版生效**
- 七档用户组（游客 / 等待验证 / 实习 / 正式 / 版主 / 管理员 / 创始人）+ 可勾选的权限矩阵
- 版块级「可发帖用户组」白名单：只勾几个组就是半开放版，一个都不勾就是只读公告版
- 审计日志、屏蔽用户、登录失败限流

**发布**
- 版本发布页：当前版本单独成卡，下面是全部版本归档；整包 / 增量包直链、体积、MD5 一键复制
- 后台「系统 → 版本发布」一版一块维护，更新说明支持 Markdown，可关联讨论帖
- 页脚入口按需出现（没有发布记录就不显示）；下载走 Gitee 发行版附件，不占站点空间

**身份与安全**
- 注册 / 登录 / 找回密码 / 两步验证（TOTP + 10 个恢复码）/ 会话管理 / 远程登出
- 数据导出 JSON、账号注销（软删 30 天）
- 全站 SQL 参数绑定、CSRF、输出转义、上传类型校验、越权一律 404
- `data/` 直读自检：后台概览实时探测，服务器漏配 deny 时立刻亮红

**扩展**
- 事件钩子 + 插件机制（`plugin.json` + `bootstrap.php`）
- 主题包（`themes/` 下每个目录一套，只放要改的模板，其余自动回退核心）
- 内置插件：广告位、友情链接、论坛货币（付费内容 + 悬赏，可选）

## 快速开始

```bash
# 1. 下载后解压，把全部文件传到站点根目录（或 /bbs 这类子目录，同样支持）
# 2. 确认 data/ 可写（755 或 777）
# 3. 浏览器打开安装向导
http://你的域名/install.php
# 4. 环境检查 → 填数据库与管理员 → 完成，install.php 自动失效
```

本地不装 Apache / Nginx 也能跑，**必须带上路由脚本**：

```bash
php -S 127.0.0.1:8080 router.php
```

### ⚠ Nginx / Caddy 用户必看

`data/` 里有 SQLite 数据库、`config.php`（含数据库密码）和上传附件，它们就在网站根目录下。Apache / IIS 靠包内 `.htaccess` / `web.config` 拦截，**Nginx 和 Caddy 默认把 `data/` 当普通静态目录，不配规则等于把数据库公开**。

```nginx
location ^~ /data/ { deny all; }
location ~ ^/(core|app|views)/ { deny all; return 404; }
location ~ /\. { deny all; return 404; }
```

配完登录后台 → 概览 →「部署安全自检」，显示「已禁止直接访问」才算过关。细节见 [INSTALL.txt](INSTALL.txt)。

## 环境要求

| 项 | 要求 |
|---|---|
| PHP | 8.0 及以上（已在 8.4 上跑通） |
| 扩展 | `pdo`、`pdo_mysql` 或 `pdo_sqlite`、`mbstring` |
| 数据库 | MySQL 5.7+ / MariaDB 10.3+（已在 10.11 实测），或 SQLite（零配置） |
| Web 服务器 | Apache / Nginx / Caddy / IIS 均可，无需伪静态 |
| 磁盘 | 程序约 500 KB，数据另计 |

## 目录结构

```
index.php      单一入口，所有前台/后台请求（?r=模块.动作）
install.php    Web 安装向导（装完自动关闭，并生成 robots.txt）
core/          自研内核：DB / Router / View / Auth / Perm / Markdown / Hook / Plugin / Theme
app/           业务逻辑：User / Forum / Search / Feature / Attachment / Message / Favorites
views/         前台与后台模板
assets/        原生 CSS / JS + 内置配色 + 版块图标
themes/        主题包目录（每个子目录一套主题）
plugins/       插件目录（ad_slots / friend_links / coin + 示例）
data/          运行时生成：config.php、数据库、上传、备份（**勿删，勿对公网开放**）
```

## 升级

**方式一：整包覆盖（通用）**——下载新版 zip，覆盖全部文件，**不要动 `data/`**，然后强制刷新。数据库结构有变化时首次访问自动迁移。

**方式二：增量包（仅限官方标注的版本跨度）**——Release 里会附一个 `nuctalk-upgrade-to-vX.Y.Z.zip`，只含本次改动的文件 + `UPGRADE.txt`（逐文件 MD5、回滚方法、升级后自检项）。解压覆盖到站点根目录即可，不用改数据库。例如从 v1.0.1 / v1.0.2 升到 v1.0.3 只需覆盖 11 个文件。

> 增量包只对 `UPGRADE.txt` 里写明的来源版本有效。跨的版本多了、或你改过源码，请走方式一整包覆盖——少传一个文件就会出现「改了没反应」。分步说明与各版本注意事项都在 [INSTALL.txt](INSTALL.txt) 里。

## 许可

[MIT](LICENSE)。可自由使用、修改、分发，包括商业用途，保留版权声明即可。

允许闭源商用、也允许改名分发——这条是有意选的：公测期要的是装机量，不是控权。

## 反馈

- 站内：<https://www.nuctalk.com/> 的「问题反馈」版块（推荐，问题沉淀成帖子对后来人有用）
- Gitee：<https://gitee.com/nuctalk/nuctalk/issues>
- 安全问题请私下联系 <683361@163.com>，不要公开 issue

---

叙核 NucTalk — 神似经典，形自现代。Conversation, at its core.
