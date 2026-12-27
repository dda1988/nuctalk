<?php

declare(strict_types=1);

namespace App\Traits;

use App\Attachment;
use App\Hide;
use App\Search;
use Core\Env;
use Core\FileType;
use Core\Icon;
use Core\Migrator;
use Core\Storage;
use Core\Watermark;
use App\Backup;
use App\Favorites;
use App\Feature;
use App\Forum;
use App\Group;
use App\Message;
use App\MoveRequest;
use App\Penalty;
use App\User;
use Core\Auth;
use Core\DB;
use Core\Hook;
use Core\Mailer;
use Core\Markdown;
use Core\Perm;
use Core\Schema;
use Core\Throttle;
use Core\Util;
use Core\View;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

trait ForumWriteTrait
{


    /** 创建主题 + 首帖，同一事务。楼层并发用唯一索引 + 重试。 */
    public static function createThread(array $in, array $user): int
    {
        $forumId = (int) ($in['forum_id'] ?? 0);
        $title = self::cleanTitle((string) ($in['title'] ?? ''));
        $contentMd = self::cleanContent((string) ($in['content'] ?? ''));
        // 插件扩展点：正文落库前的最后一次加工（如货币插件把「付费内容」区块拼成 [pay=N]…[/pay]）。
        // 放在 cleanContent 之后：先过长度/敏感词，再让插件包标记，避免插件拼进来的内容跳过校验。
        $contentMd = (string) \Core\Hook::apply('content.before_save', $contentMd, ['user' => $user, 'forum_id' => $forumId, 'post_id' => 0, 'input' => $in], true);

        $forum = self::forum($forumId);
        if (! $forum || $forum['type'] !== 'forum') {
            throw new \InvalidArgumentException('版块不存在');
        }
        Perm::require($user, 'thread.create', $forumId);
        // 关版检查放在权限之后：先确认「你有发帖权」，再说「这个版关了」，
        // 否则游客会看到「版块已关闭」而不是「请先登录」。
        // 管理员/创始人豁免：关版是为了停会员，站长自己还得能进去收拾。
        if ($forum['status'] !== 'open' && ! self::bypassClosed($user)) {
            throw new \InvalidArgumentException('该版块已关闭，暂时不能发新主题');
        }

        // 词库过滤：block 抛异常、review 转待审、replace 把正文里的词换掉（必须接回正文）
        [$guard, $contentMd] = self::guard($contentMd);
        $pending = $guard === 'review' || self::needsReview($user, $forumId);
        $status = $pending ? 'pending' : 'published';
        $now = gmdate('Y-m-d H:i:s');

        $threadId = DB::tx(function () use ($forumId, $user, $title, $contentMd, $pending, $status, $now, $in) {
            $threadId = DB::insert('threads', [
                'forum_id' => $forumId,
                'user_id' => $user['id'],
                'title' => $title,
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $postId = self::insertPostWithFloor($threadId, (int) $user['id'], $contentMd, true, $pending);

            DB::run('UPDATE threads SET last_post_id = ?, last_post_at = ? WHERE id = ?', [$postId, $now, $threadId]);
            // 待审主题先不计入版块计数：它还没公开，列表里的数字不该提前 +1。
            // 审核通过时由 publishPost() 补上。
            if (! $pending) {
                DB::run('UPDATE forums SET thread_count = thread_count + 1, post_count = post_count + 1, last_thread_id = ? WHERE id = ?',
                    [$threadId, $forumId]);
            }
            DB::run('UPDATE users SET thread_count = thread_count + 1, post_count = post_count + 1 WHERE id = ?', [$user['id']]);
            User::audit((int) $user['id'], 'thread.create', 'thread', $threadId);
            // 严格事务钩子：主题与首帖已经插入，但还没有提交。插件可以在这里
            // 创建与主题强绑定的数据（例如发帖时同步冻结悬赏）；返回失败或抛异常
            // 会让整个事务回滚，避免出现“帖子已发布、悬赏却没挂上”的半成品。
            Hook::apply('thread.before_commit', [
                'thread_id' => $threadId, 'post_id' => $postId,
                'user' => $user, 'user_id' => (int) $user['id'],
                'forum_id' => $forumId, 'status' => $status, 'input' => $in,
            ], [], true);
            return [$threadId, $postId];
        });

        [$threadId, $postId] = $threadId;
        // 增强项：标签、投票、附件归属、订阅、草稿清理、@提及
        if (! empty($in['tags'])) {
            \App\Feature::syncTags($threadId, (string) $in['tags']);
        }
        if (! empty($in['poll_question'])) {
            $pollIn = $in;
            if (isset($pollIn['poll_options']) && ! is_array($pollIn['poll_options'])) {
                $pollIn['poll_options'] = preg_split('/\r?\n/', (string) $pollIn['poll_options'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            }
            \App\Feature::createPoll($threadId, $pollIn);
        }
        // 表单里登记的附件 + 正文里出现的站内附件，一起挂到首帖
        self::bindAttachments($in, $contentMd, $postId, (int) $user['id']);
        \App\Feature::setSubscription((int) $user['id'], $threadId, 'mention');
        if (! empty($in['draft_id'])) {
            \App\Feature::deleteDraft((int) $user['id'], (int) $in['draft_id']);
        }
        self::notifyMentions($contentMd, $threadId, $postId, (int) $user['id']);
        // 待审内容进队列时通知所有管理员，免得只有「想起来去看」才发现积压
        if ($pending) {
            self::notifyAdmins('新主题「' . $title . '」进入待审队列（' . (string) $forum['name'] . '）', 'thread', $threadId, (int) $user['id']);
        }
        \Core\Hook::fire('thread.created', ['thread_id' => $threadId, 'post_id' => $postId, 'user_id' => (int) $user['id'], 'forum_id' => $forumId]);
        // 公开主题在这里才算「落地」：附件已归属到楼层，可见性也定了，可以让外部功能接手。
        // 待审主题同样发一次，监听者查到状态不是 published 会自己跳过。
        self::settled($threadId);
        return $threadId;
    }



    /** 回帖：并发楼层重试，更新最后回复时间与计数 */
    public static function reply(array $in, array $user): int
    {
        $threadId = (int) ($in['thread_id'] ?? 0);
        $contentMd = self::cleanContent((string) ($in['content'] ?? ''));
        // 引用：存 post_id，渲染时生成指向原帖的引用块（不存文本，防伪造）
        $quoteId = (int) ($in['quote_post_id'] ?? 0);
        if ($quoteId > 0) {
            $quoted = self::post($quoteId);
            if ($quoted && (int) $quoted['thread_id'] === $threadId) {
                /*
                 * 原来是拼一段纯文本：「> 引用 #4」+ 原文前三行。
                 * 问题：没有作者、没有链接、不按字数截断——原文是一整段长文时，
                 * 「前三行」就是整篇；原文首行是图片或代码块时，引用块只剩一堆符号。
                 *
                 * 现在改成结构化标记，渲染层能画出「作者 + 楼层 + 查看原帖 + 摘要」的卡片：
                 *     [quote id=4 tid=5 a=%E5%BC%A0%E4%B8%89]摘要[/quote]
                 * 摘要走 Search::plain 去掉 Markdown/BBCode 标记，再截 140 字，
                 * 中括号换成全角，防止摘要里恰好出现 [/quote] 把语法提前截断。
                 */
                $plain = trim((string) preg_replace('/\s+/u', ' ', Search::plain((string) $quoted['content_md'])));
                $excerpt = mb_substr($plain, 0, 140);
                if ($excerpt === '') {
                    $excerpt = '（图片或附件内容）';
                } elseif (mb_strlen($plain) > 140) {
                    $excerpt .= '…';
                }
                $excerpt = str_replace(['[', ']'], ['［', '］'], $excerpt);
                $author = (string) (DB::scalar('SELECT username FROM users WHERE id = ?', [(int) $quoted['user_id']]) ?? '');
                $contentMd = '[quote id=' . $quoteId
                    . ' tid=' . $threadId
                    . ' a=' . rawurlencode($author) . ']'
                    . $excerpt . '[/quote]' . "\n\n" . $contentMd;
            }
        }
        // 插件扩展点：同建主题。放在引用拼接之后，引用块不会被插件改写。
        $contentMd = (string) \Core\Hook::apply('content.before_save', $contentMd, ['user' => $user, 'thread_id' => $threadId, 'post_id' => 0], true);

        $thread = self::thread($threadId);
        if (! $thread) {
            throw new \InvalidArgumentException('主题不存在');
        }
        // 已删除、待审/驳回的主题不能回复：否则知道主题 ID 的人可以绕过审核往里面灌内容
        if (! empty($thread['deleted_at'])) {
            throw new \InvalidArgumentException('主题不存在');
        }
        if ((string) ($thread['status'] ?? 'published') !== 'published'
            && (int) $thread['user_id'] !== (int) $user['id']) {
            throw new \InvalidArgumentException('主题不存在');
        }
        // 关版判断必须放在 Perm::require 之前：require 失败统一 404（不泄露资源存在性），
        // 而「版块关了」是个该说清楚的正常状态，落成「页面不存在」就成了 bug 报告。
        if (self::isClosed((int) $thread['forum_id']) && ! self::bypassClosed($user)) {
            throw new \InvalidArgumentException('该版块已关闭，暂时不能回复');
        }
        Perm::require($user, 'thread.reply', (int) $thread['forum_id']);
        if ($thread['is_locked']) {
            throw new \InvalidArgumentException('该主题已锁定，无法回复');
        }

        [$guard, $contentMd] = self::guard($contentMd);
        $pending = $guard === 'review' || self::needsReview($user, (int) $thread['forum_id']);
        $now = gmdate('Y-m-d H:i:s');

        $postId = DB::tx(function () use ($threadId, $thread, $user, $contentMd, $pending, $now) {
            $postId = self::insertPostWithFloor($threadId, (int) $user['id'], $contentMd, false, $pending);
            // 待审回复不改主题的最后回复与可见回复数，审核通过时再补（publishPost）
            if (! $pending) {
                DB::run('UPDATE threads SET reply_count = reply_count + 1, last_post_id = ?, last_post_at = ?, updated_at = ? WHERE id = ?',
                    [$postId, $now, $now, $threadId]);
                DB::run('UPDATE forums SET post_count = post_count + 1, last_thread_id = ? WHERE id = ?',
                    [$threadId, $thread['forum_id']]);
            }
            DB::run('UPDATE users SET post_count = post_count + 1 WHERE id = ?', [$user['id']]);
            User::audit((int) $user['id'], 'post.reply', 'post', $postId);

            // 待审回复在放行前不打扰楼主和订阅者
            if (! $pending) {
                // 通知楼主（不通知自己）
                if ((int) $thread['user_id'] !== (int) $user['id']) {
                    self::notify((int) $thread['user_id'], 'reply', 'thread', $threadId, (int) $user['id'],
                        $user['username'] . ' 回复了「' . $thread['title'] . '」');
                }
                // 通知订阅者 + @提及
                self::notifySubscribers($threadId, $postId, (int) $user['id'], $user['username'], $thread['title']);
                self::notifyMentions($contentMd, $threadId, $postId, (int) $user['id']);
            } else {
                // 待审回复也要让管理员知道，否则队列会静悄悄积压
                self::notifyAdmins($user['username'] . ' 的回复进入待审队列（' . $thread['title'] . '）',
                    'thread', $threadId, (int) $user['id']);
            }
            \Core\Hook::fire('post.created', ['post_id' => $postId, 'thread_id' => $threadId, 'user_id' => (int) $user['id']]);
            return $postId;
        });

        // 回复里的图片/附件也要挂到这条帖子上，否则会被当成孤立附件清掉
        self::bindAttachments($in, $contentMd, $postId, (int) $user['id']);
        // 附件归属完成后再通知：回帖带图时，归档从这一条开始，而不是等下次版务操作
        self::settled($threadId);
        return $postId;
    }



    /**
     * 把本次提交的附件挂到楼层上（发帖 / 回帖 / 编辑三条路径共用）。
     *
     * 收集两处来源，缺一不可：
     *  1. 表单字段 `attachment_ids`（数组或逗号串）；
     *  2. **正文里出现的站内附件地址**。上传时 post_id 是 NULL（临时文件，只有上传者能看），
     *     从草稿恢复、从自己的另一帖复制、或用 API / 脚本发帖时，表单里没有这个字段，
     *     附件就永远挂在 NULL 上——作者自己看得到、别人打开是 404，很容易漏测。
     *     attachToPost() 只接受「本人上传的、还没挂过的、或已挂在本楼的」三条，
     *     所以扫正文不会把别人楼里的附件抢过来。
     *
     * 一帖最多挂 20 个：没有上限时脚本可以靠一次提交把整批上传塞进一帖。
     */
    private static function bindAttachments(array $in, string $md, int $postId, int $uid): void
    {
        $ids = $in['attachment_ids'] ?? [];
        if (! is_array($ids)) {
            $ids = explode(',', is_scalar($ids) ? (string) $ids : '');
        }
        $ids = array_map('intval', $ids);
        if (preg_match_all('/attachment\.download(?:&amp;|&)id=(\d{1,9})/', $md, $am)) {
            foreach ($am[1] as $v) {
                $ids[] = (int) $v;
            }
        }
        foreach (array_slice(array_unique(array_filter($ids, fn ($i) => $i > 0)), 0, 20) as $aid) {
            \App\Attachment::attachToPost((int) $aid, $postId, $uid);
        }
    }



    /** 插入帖子并计算楼层；唯一冲突时重试（最多 5 次） */
    private static function insertPostWithFloor(int $threadId, int $uid, string $md, bool $first, bool $pending): int
    {
        for ($i = 0; $i < 5; $i++) {
            $nextFloor = (int) DB::scalar('SELECT COALESCE(MAX(floor), 0) + 1 FROM posts WHERE thread_id = ?', [$threadId]);
            $floor = $first ? 1 : $nextFloor;
            try {
                return DB::insert('posts', [
                    'thread_id' => $threadId,
                    'user_id' => $uid,
                    'floor' => $floor,
                    'is_first' => $first ? 1 : 0,
                    'content_md' => $md,
                    'content_html' => Markdown::render($md),
                    'render_version' => Markdown::VERSION,
                    'status' => $pending ? 'pending' : 'published',
                    'created_at' => gmdate('Y-m-d H:i:s'),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
            } catch (\PDOException $e) {
                if ($i === 4) throw $e;
                usleep(20000 * ($i + 1)); // 递进退避
            }
        }
        throw new \RuntimeException('楼层分配失败');
    }



    /**
     * 编辑帖子：写修订历史。
     *
     * 首帖额外接受 title / tags：标题与标签是「发帖时能填、发完发现写错也要能改」的东西，
     * 权限跟编辑正文完全一致（作者本人 post.edit.own，或本版版主 post.edit.any）——
     * 不另开权限键，老站的用户组配置不需要迁移。
     */
    public static function editPost(array $in, array $user): void
    {
        $postId = (int) ($in['post_id'] ?? 0);
        $content = self::cleanContent((string) ($in['content'] ?? ''));
        // 插件扩展点：编辑时同样要给插件一次改写机会（付费区块会原地替换，不叠加）
        $content = (string) \Core\Hook::apply('content.before_save', $content, ['user' => $user, 'post_id' => $postId], true);
        $post = self::post($postId);
        if (! $post || $post['deleted_at']) {
            throw new \InvalidArgumentException('帖子不存在');
        }
        if (! self::canEditPost($post, $user)) {
            // 与 Perm::require 一致：不区分「没权限」与「不存在」，避免探知资源
            \Core\Util::abort(404, '帖子不存在');
        }

        /*
         * 词库过滤在编辑时也要过一遍：否则「先发一条干净内容过审，保存后再把违禁词改进去」
         * 就能完全绕过词库，过滤形同虚设。
         *  - block：直接拒收；
         *  - replace：就地改写正文（返回值必须接回来）；
         *  - review：编辑路径没有「转待审」的既有通道（把已公开的楼层突然撤下会让读帖的人
         *    看到空楼层），这里按拒收处理，让作者改掉再存。
         * 放在权限判定之后，没权限的人先拿 404，不因为词库先暴露资源是否存在。
         */
        [$edGuard, $content] = self::guard($content);
        if ($edGuard === 'review') {
            throw new \InvalidArgumentException('内容包含需要审核的词语，请修改后重试');
        }

        $isFirst = (int) $post['is_first'] === 1;
        // 标题先校验再进事务：正文已经写好、标题却因为长度不合规报错，
        // 会留下「正文改了、标题没改」的半截状态。
        $newTitle = null;
        if ($isFirst && array_key_exists('title', $in)) {
            $newTitle = self::cleanTitle((string) $in['title']);
        }
        $newTags = ($isFirst && array_key_exists('tags', $in)) ? (string) $in['tags'] : null;
        $now = gmdate('Y-m-d H:i:s');

        // 编辑时，旧正文里引用过、新正文和表单都不再引用的附件一并移除。
        // 否则在编辑区删掉图片后，附件仍挂在楼层上，保存后会在帖子底部冒出一个
        // 「附件」卡片——这就是用户反馈的「没上传附件却出现了附件」。
        // 只处理「旧正文引用过」的附件；本来就没在正文用过的松散附件不动，
        // 留给编辑页的附件列表手动移除（兼容老帖遗留）。
        $oldRefs = self::attachmentIdsIn((string) $post['content_md']);
        $newRefs = self::attachmentIdsIn($content);
        $inIds = $in['attachment_ids'] ?? [];
        if (! is_array($inIds)) {
            $inIds = explode(',', is_scalar($inIds) ? (string) $inIds : '');
        }
        foreach ($inIds as $v) {
            $newRefs[] = (int) $v;
        }
        $newRefs = array_values(array_unique(array_filter($newRefs, fn ($v) => $v > 0)));
        $staleAttIds = [];
        if ($oldRefs) {
            foreach (DB::all('SELECT id FROM attachments WHERE post_id = ?', [$postId]) as $ar) {
                $aid = (int) $ar['id'];
                if (in_array($aid, $oldRefs, true) && ! in_array($aid, $newRefs, true)) {
                    $staleAttIds[] = $aid;
                }
            }
        }

        DB::tx(function () use ($post, $content, $user, $postId, $in, $isFirst, $newTitle, $newTags, $now) {
            DB::insert('post_revisions', [
                'post_id' => $postId,
                'content_md' => $post['content_md'],
                'editor_id' => $user['id'],
                'reason' => mb_substr((string) ($_POST['reason'] ?? ''), 0, 160),
                'created_at' => $now,
            ]);
            DB::run('UPDATE posts SET content_md = ?, content_html = ?, edit_count = edit_count + 1, updated_at = ? WHERE id = ?',
                [$content, Markdown::render($content), $now, $postId]);
            /*
             * 编辑页也能上传图片/附件（Editor 默认带上传入口）。这些附件上传时
             * post_id 是 NULL（临时文件，只有上传者能看），必须在保存时补绑到本楼，
             * 否则正文里的图片对其他人一律 404 —— 作者自己能看到，很容易漏测。
             */
            self::bindAttachments($in, $content, $postId, (int) $user['id']);
            if ($isFirst && ($newTitle !== null || $newTags !== null)) {
                $threadId = (int) $post['thread_id'];
                if ($newTitle !== null) {
                    DB::run('UPDATE threads SET title = ?, updated_at = ? WHERE id = ?', [$newTitle, $now, $threadId]);
                }
                if ($newTags !== null) {
                    \App\Feature::syncTags($threadId, $newTags);
                }
                // 谁改了标题/标签要能查：审计里单独记一条，跟正文编辑区分开
                User::audit((int) $user['id'], 'thread.edit', 'thread', $threadId);
            }
            User::audit((int) $user['id'], 'post.edit', 'post', $postId);
        });
        // 事务提交后再删附件文件与云端副本（事务里删文件回滚不了）
        foreach ($staleAttIds as $aid) {
            \App\Attachment::remove($aid);
        }
    }



    /**
     * 编辑页「移除附件」：删记录；若正文还在引用这张图/这个文件，一并去掉对应片段并记一次修订。
     */
    public static function removePostAttachment(int $postId, int $attId, array $user, string $reason = ''): void
    {
        $post = self::post($postId);
        if (! $post || $post['deleted_at']) {
            throw new \InvalidArgumentException('帖子不存在');
        }
        if (! self::canEditPost($post, $user)) {
            \Core\Util::abort(404, '帖子不存在');
        }
        $att = DB::one('SELECT id, post_id FROM attachments WHERE id = ?', [$attId]);
        if (! $att || (int) $att['post_id'] !== $postId) {
            throw new \InvalidArgumentException('附件不存在或不属于本帖');
        }
        $old = (string) $post['content_md'];
        $new = self::stripAttachmentRefs($old, $attId);
        if ($new !== $old) {
            $now = gmdate('Y-m-d H:i:s');
            $why = mb_substr($reason !== '' ? $reason : '移除附件', 0, 160);
            DB::tx(function () use ($postId, $old, $new, $user, $why, $now) {
                DB::insert('post_revisions', [
                    'post_id' => $postId,
                    'content_md' => $old,
                    'editor_id' => $user['id'],
                    'reason' => $why,
                    'created_at' => $now,
                ]);
                DB::run('UPDATE posts SET content_md = ?, content_html = ?, edit_count = edit_count + 1, updated_at = ? WHERE id = ?',
                    [$new, Markdown::render($new), $now, $postId]);
                User::audit((int) $user['id'], 'post.edit', 'post', $postId);
            });
        }
        \App\Attachment::remove($attId);
    }



    /** 正文 Markdown 里引用到的站内附件 ID 列表（去重） */
    private static function attachmentIdsIn(string $md): array
    {
        $ids = [];
        if ($md !== '' && preg_match_all('/attachment\.download(?:&amp;|&)id=(\d{1,9})/', $md, $m)) {
            foreach ($m[1] as $v) {
                $ids[] = (int) $v;
            }
        }
        return array_values(array_unique(array_filter($ids, fn ($v) => $v > 0)));
    }



    /** 从 Markdown 正文去掉指向某个附件的图片 / 链接（编辑页移除附件时用） */
    private static function stripAttachmentRefs(string $md, int $attId): string
    {
        if ($md === '') {
            return $md;
        }
        $id = preg_quote((string) $attId, '/');
        $url = '[^\s()]*attachment\.download[^\s()]*?(?:&amp;|&)id=' . $id . '(?!\d)[^\s()]*';
        // 图片：可带末尾的 {align=center width=60}
        $md = preg_replace('/!\[[^\]]*\]\(\s*' . $url . '\s*\)(?:\{[^}\n]*\})?/u', '', $md) ?? $md;
        // 附件卡片链接
        $md = preg_replace('/(?<!!)\[[^\]]*\]\(\s*' . $url . '\s*\)/u', '', $md) ?? $md;
        $md = preg_replace("/[ \t]+\n/", "\n", $md) ?? $md;
        $md = preg_replace("/\n{3,}/", "\n\n", $md) ?? $md;
        return trim($md);
    }



    /** 点赞：唯一索引保证幂等 */
    public static function like(int $postId, array $user): bool
    {
        $post = self::post($postId);
        if (! $post || ! self::canViewPost($post, $user)) {
            throw new \InvalidArgumentException('帖子不存在');
        }
        try {
            DB::insert('reactions', [
                'user_id' => $user['id'], 'target_type' => 'post', 'target_id' => $postId,
                'type' => 'like', 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            DB::run('UPDATE posts SET like_count = like_count + 1 WHERE id = ?', [$postId]);
            // 点赞成功才触发（唯一索引冲突时上面已经跳到 catch，不会重复奖励）
            \Core\Hook::fire('post.liked', [
                'post_id' => $postId,
                'author_id' => (int) $post['user_id'],
                'by_user_id' => (int) $user['id'],
            ]);
            return true;
        } catch (\PDOException $e) {
            return false; // 已点赞
        }
    }



    /**
     * 词库过滤：block 拒收 / review 转审核 / replace 替换。
     *
     * 返回 [判定结果, 替换后的正文]——必须一起回传：
     * 原来只返回判定结果，replace 改的是函数内的局部变量，调用方拿到的还是原文，
     * 于是「替换」型词过滤完全无效（违禁词照原样入库）。
     *
     * @return array{0: string, 1: string} [pass|review, 正文]
     */
    private static function guard(string $content): array
    {
        $words = DB::all('SELECT * FROM word_filters WHERE is_active = 1');
        $result = 'pass';
        foreach ($words as $w) {
            $word = (string) ($w['word'] ?? '');
            // 空词条会让 mb_strpos 永远返回 0、str_replace 把每个字符间都插一遍，
            // 后台误存一条空记录就足以毁掉所有正文，这里直接跳过。
            if ($word === '') {
                continue;
            }
            $hit = ($w['match_type'] ?? '') === 'exact'
                ? trim($content) === $word
                : mb_strpos($content, $word) !== false;
            if (! $hit) {
                continue;
            }
            $action = (string) ($w['action'] ?? 'review');
            if ($action === 'block') {
                throw new \InvalidArgumentException('内容包含禁止的词语，请修改后重试');
            } elseif ($action === 'review') {
                $result = 'review';
            } elseif ($action === 'replace') {
                $replacement = (string) ($w['replacement'] ?? '');
                $content = str_replace($word, $replacement !== '' ? $replacement : '***', $content);
            }
        }
        return [$result, $content];
    }



    /** 清洗标题与正文 */
    private static function cleanTitle(string $s): string
    {
        // 只做长度与空白清洗，不在这里做 HTML 转义：
        // 标题在视图里统一走 Util::e()，若这里再转义一次，用户写「A & B」会看到
        // 「A &amp; B」（双重转义）。老库里的历史标题由 Migrator 一次性解码还原。
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
        if (mb_strlen($s) < 2 || mb_strlen($s) > 120) {
            throw new \InvalidArgumentException('标题长度需在 2-120 字之间');
        }
        return $s;
    }



    private static function cleanContent(string $s): string
    {
        $s = trim($s);
        $min = (int) \Core\Schema::setting('post.min_length', '2');
        $max = (int) \Core\Schema::setting('post.max_length', '10000');
        if (mb_strlen($s) < $min || mb_strlen($s) > $max) {
            throw new \InvalidArgumentException("内容长度需在 {$min}-{$max} 字之间");
        }
        return $s;
    }
}
