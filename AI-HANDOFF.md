# NucTalk v1.2.5-beta（当前修订版）· AI / 维护者接手说明

本文件面向后续修改程序的 AI、开发者和发布维护者。修改前先读本文件和
`CHANGELOG.md` 的 v1.2.5-beta 修订版和原 v1.2.5-beta 两节。

## 当前基线与兼容承诺

- 程序版本：`1.2.5-beta`（修订版不升号）；数据库结构：`3.8.0`。
- 修订本身不新增数据库迁移；原 v1.2.5-beta 可直接覆盖。v1.2.4-beta 升到本修订版
  会包含结构 3.8.0 自动迁移，升级前必须备份 `data/`。
- PHP 8.0+，无 Composer / npm / 第三方运行库。不要为普通拆分引入构建链。
- `index.php` 仍是唯一前台/后台入口。路由格式仍为 `index.php?r=模块.动作`。
- 既有公开静态方法、全局插件函数、后台 URL、主题覆盖目录均保持兼容。

## 目录与模块映射

### 核心业务类

以下类的文件现在是稳定门面，原有公开静态方法名不变，内部由 `app/Traits/` 实现：

| 公开类 | 内部拆分 |
|---|---|
| `App\Restore` | State / Entry / Runner / Attachments / Rollback / Sql |
| `App\Forum` | Access / Read / Moderation / Write / Notification |
| `App\Attachment` | Image / Remote / Serve |
| `App\User` | Account / Admin |
| `App\Backup` | Create / Read |

调用方继续使用原类，不要直接依赖 trait。trait 只是物理拆分，不改变事务边界。

### 路由

- `index.php`：启动总闸、恢复早分流、维护/游客/强制改密闸门，然后加载路由。
- `app/front_routes.php`：加载 `app/front/` 下业务组，组内按 route 白名单执行。
- `app/admin_routes.php`：加载 `app/admin/` 下各后台处理器。
- `app/ExtraRoutes.php`：加载 `app/routes/`，保留旧函数名供前台路由调用。
- 路由组未命中时直接返回，不输出、不退出；命中后设置 `$routeHandled=true`。

### 插件

- 货币：`plugins/coin/lib.php` 是加载入口；schema/config/wallet/paywall/bounty/UI
  分别在 `plugins/coin/lib/`。全局 `coin_*` 函数名不变。
- AI：`plugins/ai_api/lib.php` 是加载入口；schema/auth/input/endpoints 分别在
  `plugins/ai_api/lib/`。全局 `ai_api_*` 函数名不变。
- 插件路由要使用 `Plugin::boot()` 末尾的 `route.intercept`。不要在 bootstrap 中
  直接 exit；否则排在后面的插件钩子尚未加载，会破坏共用保存/审核链路。

### 前端

- `assets/app.js` 是经典脚本加载器，顺序加载 `assets/js/` 下 8 个模块。
- 保持经典入口是为了兼容只覆盖 `layout.php`、仍写 `assets/app.js` 的旧主题。
- 模块顺序：runtime → editor-serializer → editor → paybox → site-ui →
  avatar-crop → contact-popover → lightbox。
- `assets/app.css` 仍为单文件；无构建链时不要随意改成大量 `@import`。
- `themes/white/views/` 是**有意保留**的完整前台模板副本，方便用户阅读理解。
  改变核心前台模板时，除确有差异外必须同步 `themes/white/views/` 同名文件。
  后台模板不参与主题覆盖。

## 不可破坏的业务不变量

### 付费内容

1. 网页创建、回复、编辑和 AI 接口都必须经过 `content.before_save`。
2. `coin_pay_parse()` 是付费段唯一解析器；保存、渲染、附件鉴权不得再写另一套正则。
3. 只允许一个完整闭合、非空、合法价格的付费段；畸形输入在写库前拒绝。
4. `coin.pay_on=0` 只阻止发布新付费内容；已有付费正文和附件继续保护。
5. 有 `coin_paywall` 记录时，`plugin.before_disable` 阻止普通停用。
6. 只有创始人输入「公开」执行的 `expose_and_disable` 才能显式解除旧内容保护。
7. 未购买用户看不到付费正文；附件直链必须在服务端返回 404，不能靠 CSS 隐藏。

### 一键恢复

1. 恢复请求在 `DB::init()` 前进入 `Restore::earlyHandle()`，这是刻意的。
2. 任何分派 `DB::driver()` 的恢复方法必须先 `ensureDb()`；`DB` 的静态默认是 sqlite。
3. MySQL 权限探针、SQLite/MySQL 分卷必须走各自分支。
4. 恢复前必须有回滚点；中途失败必须自动回滚；恢复后清空会话。
5. 修改恢复流程后至少测试 SQLite 与 MariaDB 的成功、失败、回滚、重登。

### 插件和权限

- 创始人永远放行，且不能被降级、封禁或删除。
- 版主权限必须带版块作用域；跨版操作返回 404。
- 低档组权限来自 `group_permissions`；后台与版务权限按角色档位。
- 所有 POST 在插件启动前统一校验 CSRF；AI 写接口因此使用 PUT + Bearer。

## 修改约定

- 改表结构时同步 `Migrator::VERSION`、`Schema*`、安装器与备份恢复测试。
- 改插件结构时递增该插件自己的 schema 常量，不改无关插件。
- 改核心模板时同步 `themes/white/views/`，并在 `CHANGELOG.md` 记录。
- 新内部文件仍需入口保护：`if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }`。
- 保持表前缀兼容：业务 SQL 使用框架裸表名规则或 `DB::table()`，不要硬写 `nt_`。
- 不要恢复 `install.php`、`data/` 自动外迁等本次明确未做的设计，除非重新评审。

## 发布与升级检查

1. 全量 PHP `php -l`。
2. SQLite 与 MariaDB 全新安装。
3. 发帖/回复/审核/版主跨版/CSRF/私有版块/上传 SSRF。
4. AI 令牌、演员吊销、幂等、限流、敏感词。
5. 付费畸形拒绝、正常购买、暂停新增、普通停用拦截、显式公开。
6. SQLite 与 MariaDB 备份、校验、恢复、回滚。
7. 对比上一官方版本，生成增量包和逐文件 MD5 清单。
