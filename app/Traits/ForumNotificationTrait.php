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

trait ForumNotificationTrait
{


    public static function notify(int $uid, string $type, string $subjectType, int $subjectId, int $actorId, string $text, array $extra = []): void
    {
        $now = gmdate('Y-m-d H:i:s');
        // 聚合键带类型：回复与 @提及语义不同，混在一起会让标签和图标对不上
        $groupKey = $subjectType . ':' . $subjectId . ':' . $type;
        // 聚合：同 group_key 的未读通知合并，累加计数（NT-02）
        // $extra 用来带渲染附加信息（如 link=false：目标已删，通知里不要生成「查看」链接）。
        // 合并时以最新一条为准覆盖同名键，避免旧通知的 link=true 留在删除通知上点出 404。
        $existing = DB::one('SELECT id, data FROM notifications
                             WHERE user_id = ? AND group_key = ? AND read_at IS NULL
                             ORDER BY id DESC LIMIT 1', [$uid, $groupKey]);
        if ($existing) {
            $data = json_decode((string) $existing['data'], true) ?: [];
            $data['count'] = (int) ($data['count'] ?? 1) + 1;
            $data['text'] = $text;
            if ($extra) {
                $data = array_merge($data, $extra);
            }
            DB::run('UPDATE notifications SET data = ?, updated_at = ? WHERE id = ?',
                [json_encode($data, JSON_UNESCAPED_UNICODE), $now, $existing['id']]);
            return;
        }
        DB::insert('notifications', [
            'user_id' => $uid, 'type' => $type, 'group_key' => $groupKey,
            'subject_type' => $subjectType, 'subject_id' => $subjectId, 'actor_id' => $actorId,
            'data' => json_encode(array_merge(['text' => $text, 'count' => 1], $extra), JSON_UNESCAPED_UNICODE),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }



    /** 通知所有管理员与创始人（待审内容、移动申请这类「要有人处理」的事件） */
    public static function notifyAdmins(string $text, string $subjectType, int $subjectId, int $actorId): void
    {
        try {
            $admins = DB::all("SELECT id FROM users WHERE role IN ('admin','founder') AND status <> 'deleted'");
        } catch (\Throwable $e) {
            return;
        }
        foreach ($admins as $a) {
            if ((int) $a['id'] === $actorId) {
                continue;
            }
            self::notify((int) $a['id'], 'event', $subjectType, $subjectId, $actorId, $text);
        }
    }



    /** @提及：只通知真实存在的用户名，跳过自己 */
    private static function notifyMentions(string $content, int $threadId, int $postId, int $actorId): void
    {
        // 隐藏段里的 @ 不算：被喊来的人未必有权限看那段内容，通知发出去等于提示「这里有东西」。
        $content = Hide::stripMd($content);
        if (! preg_match_all('/@([\x{4e00}-\x{9fa5}a-zA-Z0-9_]{2,16})/u', $content, $m)) return;
        $names = array_slice(array_unique($m[1]), 0, 10);
        $actor = DB::one('SELECT username FROM users WHERE id = ?', [$actorId]);
        $actorName = $actor['username'] ?? '有人';
        foreach ($names as $name) {
            $user = DB::one('SELECT id FROM users WHERE username = ?', [$name]);
            if (! $user || (int) $user['id'] === $actorId) continue;
            self::notify((int) $user['id'], 'mention', 'thread', $threadId, $actorId,
                $actorName . ' 在主题中提到了你');
        }
    }



    /** 通知订阅者（关注全部回复的用户） */
    private static function notifySubscribers(int $threadId, int $postId, int $actorId, string $actorName, string $title): void
    {
        $subs = DB::all("SELECT s.user_id FROM subscriptions s
                         WHERE s.thread_id = ? AND s.mode = 'all' AND s.user_id != ?", [$threadId, $actorId]);
        foreach ($subs as $s) {
            self::notify((int) $s['user_id'], 'reply', 'thread', $threadId, $actorId,
                $actorName . ' 回复了你关注的「' . $title . '」');
        }
    }



    public static function notifications(int $uid): array
    {
        return DB::all('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$uid]);
    }



    public static function markNotificationsRead(int $uid): void
    {
        DB::run('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL',
            [gmdate('Y-m-d H:i:s'), $uid]);
    }



    public static function unreadCount(int $uid): int
    {
        return (int) DB::scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$uid]);
    }
}
