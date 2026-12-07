<p align="center"><img src="docs/brand/nuctalk-logo-580.png" alt="叙核 NucTalk" width="360"></p>

# 叙核 NucTalk

**A dependency-free lightweight forum in plain PHP 8. 零依赖的 PHP 论坛程序。**

PHP 8.0+ · MySQL / SQLite · MIT · 183 files / 743 KB · v1.0.4-beta

> **这是镜像仓库。** 源码托管、发行包、Issue 与主文档都在 Gitee：
> **[gitee.com/nuctalk/nuctalk](https://gitee.com/nuctalk/nuctalk)**
>
> 官网与在线演示：**[www.nuctalk.com](https://www.nuctalk.com/)**（本站就是用它搭的，可直接注册体验）
>
> 下载安装包：[Gitee Releases](https://gitee.com/nuctalk/nuctalk/releases/download/v1.0.4-beta/nuctalk-v1.0.4-beta.zip) ·
> 增量升级包：[Gitee Releases](https://gitee.com/nuctalk/nuctalk/releases/download/v1.0.4-beta/nuctalk-upgrade-to-v1.0.4-beta.zip)

<p align="center"><img src="docs/brand/nuctalk-devices.png" alt="PC / tablet / mobile" width="100%"></p>

## What it is

A small forum written from scratch in native PHP 8 — no framework, no Composer, no front-end build step.
Upload 183 files (743 KB) to a virtual host, run the installer, and you have a working community.
MySQL / MariaDB and SQLite are both supported; switch by editing one config file.

继承经典论坛的分区 → 版块 → 主题 → 楼层结构，Markdown 编辑器支持 GFM 表格，
配套投票、附件、标签、私信、举报、两级审核、七档用户组与主题包换肤。

## Why it is different

- **Zero dependencies** — no vendor directory. Every file under `core/` is readable end to end.
- **One CSS file** — change `:root` variables to re-skin; theme packs override views without touching core.
- **Two databases** — PDO with parameter binding; MySQL and SQLite drivers, no ORM.
- **Plugins** — `plugin.json` + `bootstrap.php` + event hooks; upgrades never overwrite `plugins/` or `themes/`.
- **Small by design** — 183 files, 743 KB, runs on shared hosting; MIT licensed, take it anywhere.

标准版只装大多数站用得上的部分。定制改造（合并业务流程、对接企业账号、迁移旧站数据、私有化部署等）为有偿服务，
详见 [Gitee README 的「定制与改造」](https://gitee.com/nuctalk/nuctalk#readme)。

## Screenshots

| 首页 | 主题页 |
|---|---|
| ![首页](screenshots/01-首页.jpg) | ![主题页](screenshots/02-主题页.jpg) |

| 后台版块管理 | 手机端首页 |
|---|---|
| ![后台](screenshots/03-后台版块.jpg) | ![手机端](screenshots/04-手机首页.jpg) |

## Quick start

```bash
# 1. 从 Gitee Releases 下载整包，解压上传到站点根目录（或 /bbs 子目录）
# 2. 确认 data/ 可写（755 或 777）
# 3. 浏览器访问 install.php，填数据库信息和管理员账号，完成安装
```

环境要求：PHP 8.0+（`pdo`、`pdo_mysql` 或 `pdo_sqlite`、`mbstring`），MySQL 5.7+ / MariaDB 10.3+ 或 SQLite 3，
Apache / Nginx / Caddy / IIS 均可，无需伪静态。

## Links

- 源码主仓库：<https://gitee.com/nuctalk/nuctalk>
- 发行版与下载：<https://gitee.com/nuctalk/nuctalk/releases>
- 官网 / 演示：<https://www.nuctalk.com/>
- 变更记录：<https://gitee.com/nuctalk/nuctalk/blob/master/CHANGELOG.md>

## License

MIT License. 可自由使用、修改、分发，包括商业用途，保留版权声明即可。
