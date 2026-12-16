<?php

declare(strict_types=1);

namespace App;

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Schema;
use Core\Util;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * 用户处罚：警告 / 禁言 / 封禁 三档。
 *
 * 数据落在 bans 表（早期预留的表名，本版扩列承载处罚记录）。
 * **处罚表是事实来源，users.status 只是 ban 的投影**：
 *  - 下**全站** ban → 同时写 status='banned'（登录拦截沿用 Auth 现有代码）；
 *    **版块级** ban 不碰 status（否则会把用户全站踢下线，又被懒解封立刻撤销）；
 *  - 撤销 / 到期 → 回写 status='active'，前提是没有其它生效中的全站 ban；
 *  - mute / warning **绝不碰 status**，否则 Auth 会把「禁言」当成「封号」直接踢下线。
 *
 * 到期不做定时任务：Auth::user() 命中 banned 时反查一次，已过期就自动回写放行。
 */
final class Penalty
{
    public const TYPES = ['warning' => '警告', 'mute' => '禁言', 'ban' => '封禁'];

    /** 类型 → 需要的权限键 */
    private const PERM = ['warning' => 'user.warn', 'mute' => 'user.mute', 'ban' => 'user.ban'];

    /** 可选时长（天）；null = 永久，只有管理员及以上能选 */
    public const DAYS = [1, 3, 7, 14, 30];


    // ---------------------------------------------------------------- 查询

    /** 生效中的处罚记录（$type 为空 = 全部类型；$forumId 为空 = 只看全站范围） */
    public static function active(int $uid, ?string $type = null, ?int $forumId = null): array
    {
        if ($uid <= 0) {
            return [];
        }
        try {
            $sql = 'SELECT * FROM bans WHERE user_id = ? AND is_active = 1
                      AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)';
            $params = [$uid, gmdate('Y-m-d H:i:s')];
            if ($type !== null) {
                $sql .= ' AND type = ?';
                $params[] = $type;
            }
            if ($forumId !== null && $forumId > 0) {
                $sql .= " AND (scope_type = 'site' OR (scope_type = 'forum' AND scope_id = ?))";
                $params[] = $forumId;
            } else {
                $sql .= " AND scope_type = 'site'";
            }
            return DB::all($sql . ' ORDER BY id DESC', $params);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 某用户的全部生效处罚（不区分类型，不区分范围），后台列表用 */
    public static function allActive(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }
        try {
            return DB::all('SELECT * FROM bans WHERE user_id = ? AND is_active = 1
                              AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)
                            ORDER BY id DESC', [$uid, gmdate('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 批量版：一次查出多个用户的生效处罚，按 user_id 分组。
     * 列表页逐行调用 allActive() 就是 N+1，这里收口。
     *
     * @param  int[] $uids
     * @return array<int, array<int, array>>  [user_id => records]
     */
    public static function activeMap(array $uids): array
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids), fn($i) => $i > 0)));
        if (! $uids) {
            return [];
        }
        $out = [];
        try {
            $in = implode(',', array_fill(0, count($uids), '?'));
            $rows = DB::all("SELECT * FROM bans WHERE user_id IN ($in) AND is_active = 1
                               AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)
                             ORDER BY id DESC",
                array_merge($uids, [gmdate('Y-m-d H:i:s')]));
            foreach ($rows as $r) {
                $out[(int) $r['user_id']][] = $r;
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /** 生效中的封禁（返回记录或 null） */
    public static function banned(int $uid): ?array
    {
        $rows = self::active($uid, 'ban', null);
        return $rows[0] ?? null;
    }

    /**
     * 写操作拦截：全站禁言，或当前版块禁言，或已封禁。
     * 命中返回记录（调用方拿它拼提示文案），未命中返回 null。
     */
    public static function muted(int $uid, ?int $forumId = null): ?array
    {
        foreach (['ban', 'mute'] as $t) {
            $rows = self::active($uid, $t, $forumId);
            if ($rows) {
                return $rows[0];
            }
        }
        return null;
    }

    /**
     * 写操作统一断言：命中禁言/封禁就抛异常，调用方接住当普通表单错误显示。
     * 页面级不各写一遍，避免「新加一个写入口忘了校验」。
     */
    public static function assertCanPost(array $me, ?int $forumId = null): void
    {
        $uid = (int) ($me['id'] ?? 0);
        if ($uid <= 0) {
            return;
        }
        $hit = self::muted($uid, $forumId);
        if ($hit !== null) {
            throw new \InvalidArgumentException(self::blockText($hit));
        }
    }

    /** 用户当前处罚状态（后台列表 / 作者徽标用）：ban > mute > warning > 正常 */    public static function statusOf(int $uid): array
    {
        $rows = self::allActive($uid);
        $byType = [];
        foreach ($rows as $r) {
            $t = (string) ($r['type'] ?? 'ban');
            $byType[$t] = $byType[$t] ?? $r;   // 已按 id DESC，取最新一条
        }
        return [
            'ban' => $byType['ban'] ?? null,
            'mute' => $byType['mute'] ?? null,
            'warning' => $byType['warning'] ?? null,
        ];
    }

    /** 单用户的历史（含已到期、已解除），后台处罚面板用 */
    public static function history(int $uid, int $limit = 50): array
    {
        try {
            return DB::all('SELECT b.*, u.username AS operator_name
                            FROM bans b LEFT JOIN users u ON u.id = b.created_by
                            WHERE b.user_id = ? ORDER BY b.id DESC LIMIT ' . max(1, min(200, $limit)),
                [$uid]);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 记录状态文案：生效中 / 已解除 / 已到期 */
    public static function stateOf(array $r): array
    {
        if (! empty($r['revoked_at'])) {
            return ['revoked', '已解除'];
        }
        $exp = trim((string) ($r['expires_at'] ?? ''));
        if (empty($r['is_active'])) {
            return ['ended', '已到期'];
        }
        if ($exp !== '' && strtotime($exp . ' UTC') <= time()) {
            return ['ended', '已到期'];
        }
        return ['active', '生效中'];
    }

    // ---------------------------------------------------------------- 权限

    /** 是否可对某人执行某类处罚（不校验目标，只校验资格与范围） */
    public static function canIssue(?array $actor, string $type, ?int $forumId = null): bool
    {
        $key = self::PERM[$type] ?? 'user.ban';
        if (! Perm::can($actor, $key, $forumId)) {
            return false;
        }
        // 版主只能在本版动手：没有 forumId 时 Perm 只按档位放行，这里补一刀
        if ((string) ($actor['role'] ?? '') === 'moderator' && ($forumId === null || $forumId <= 0)) {
            return false;
        }
        return true;
    }

    /** 版主可设的最长禁言天数（管理员不受限，返回 null） */
    public static function maxDays(?array $actor): ?int
    {
        if ((string) ($actor['role'] ?? '') === 'member') {
            return 0;
        }
        if (in_array((string) ($actor['role'] ?? ''), ['admin', 'founder'], true)) {
            return null;
        }
        try {
            $d = (int) Schema::setting('penalty.mute.max_days.mod', '7');
        } catch (\Throwable $e) {
            $d = 7;
        }
        return max(1, min(30, $d));
    }

    /** 原因最少字数 */
    public static function minReason(): int
    {
        try {
            return max(2, min(50, (int) Schema::setting('penalty.reason.min', '4')));
        } catch (\Throwable $e) {
            return 4;
        }
    }

    /**
     * 目标用户保护（全部硬约束，统一在这里，页面不各写一遍）。
     *
     * @return array 目标用户行
     * @throws \InvalidArgumentException 带可直接展示的中文文案
     */
    public static function guardTarget(array $actor, int $targetId, string $type, ?int $forumId = null): array
    {
        $row = DB::one('SELECT id, username, role, status FROM users WHERE id = ?', [$targetId]);
        if (! $row) {
            throw new \InvalidArgumentException('用户不存在');
        }
        $tid = (int) $row['id'];

        if ($tid === (int) ($actor['id'] ?? 0)) {
            throw new \InvalidArgumentException('不能处罚自己');
        }
        if ((string) $row['role'] === 'founder') {
            throw new \InvalidArgumentException('创始人账号不可被处罚');
        }
        if ((string) $row['status'] === 'deleted') {
            throw new \InvalidArgumentException('该账号已注销，不能再处罚');
        }

        $targetLv = Perm::level((string) $row['role']);
        $actorLv = Perm::level((string) ($actor['role'] ?? 'guest'));
        if ($targetLv >= $actorLv) {
            throw new \InvalidArgumentException('不能处罚同级或更高权限的用户');
        }

        // 版主：只能对本版发过言的人动手（防止跨版寻仇）
        if ((string) ($actor['role'] ?? '') === 'moderator') {
            if ($forumId === null || $forumId <= 0) {
                throw new \InvalidArgumentException('版主只能在本版执行处罚');
            }
            if (! Forum::isModerator($forumId, (int) $actor['id'])) {
                throw new \InvalidArgumentException('你不是该版块的版主');
            }
            $spoke = (int) DB::scalar(
                'SELECT COUNT(*) FROM posts p JOIN threads t ON t.id = p.thread_id
                  WHERE p.user_id = ? AND t.forum_id = ?',
                [$tid, $forumId]
            );
            if ($spoke <= 0) {
                throw new \InvalidArgumentException('该用户在本版没有发言，版主不能跨版处罚');
            }
        }

        return $row;
    }

    // ---------------------------------------------------------------- 写入

    /**
     * 下达处罚。
     *
     * @param array  $actor     操作人（登录用户行）
     * @param int    $targetId  被处罚人
     * @param string $type      warning|mute|ban
     * @param string $scopeType site|forum
     * @param int|null $scopeId 版块 id（scopeType=forum 时必填）
     * @param int|null $days    null = 永久
     * @param string $reason    4–200 字
     * @param array  $opt       ['source'=>'manual|report|legacy', 'source_id'=>int, 'notify'=>bool]
     *                          legacy = 升级时给「本来就封着、但没留记录」的老账号补的那条
     * @return int 处罚记录 id
     */
    public static function issue(
        array $actor,
        int $targetId,
        string $type,
        string $scopeType,
        ?int $scopeId,
        ?int $days,
        string $reason,
        array $opt = []
    ): int {
        if (! isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('处罚类型不合法');
        }
        $scopeType = $scopeType === 'forum' ? 'forum' : 'site';
        if ($scopeType === 'forum') {
            if ($scopeId === null || $scopeId <= 0) {
                throw new \InvalidArgumentException('请选择处罚范围所在版块');
            }
            $forum = DB::one("SELECT id, name, type FROM forums WHERE id = ? AND type = 'forum'", [$scopeId]);
            if (! $forum) {
                throw new \InvalidArgumentException('目标版块不存在');
            }
        }

        // 资格（版主必须带 forumId，否则 canIssue 直接 false）
        $checkForum = $scopeType === 'forum' ? $scopeId : null;
        if (! self::canIssue($actor, $type, $checkForum)) {
            throw new \InvalidArgumentException('你没有该处罚权限');
        }

        $raw = trim($reason);
        // 非 UTF-8 输入会让 /u 的 preg_replace 返回 null，不能因此把原因吞掉
        $cleaned = preg_replace('/\s+/u', ' ', $raw);
        $reason = trim(is_string($cleaned) ? $cleaned : $raw);
        $len = mb_strlen($reason, 'UTF-8');
        $min = self::minReason();
        if ($len < $min) {
            throw new \InvalidArgumentException('请填写原因（至少 ' . $min . ' 个字）');
        }
        if ($len > 200) {
            throw new \InvalidArgumentException('原因过长（最多 200 字）');
        }

        // 时长：版主有上限，管理员可永久
        $maxDays = self::maxDays($actor);
        // 警告不阻断任何功能，只留一条记录（「先礼后兵」的证据链）：
        //   - 表单里警告不显示时长，提交上来的 days 一定是空，不能当成「永久处罚」；
        //   - 固定 30 天有效期，既能进状态展示，又不会永久挂在「生效中」里；
        //   - 不受「永久处罚限管理员」约束（版主也能警告）。
        if ($type === 'warning') {
            $days = 30;
        } elseif ($days !== null) {
            $days = (int) $days;
            if ($days <= 0) {
                $days = null;
            } elseif ($maxDays !== null && $days > $maxDays) {
                throw new \InvalidArgumentException('超过你可设置的最长时长（' . $maxDays . ' 天）');
            } elseif ($days > 3650) {
                $days = 3650;
            }
        }
        if ($days === null && $maxDays !== null && $type !== 'warning') {
            throw new \InvalidArgumentException('只有管理员可以设置永久处罚');
        }

        self::guardTarget($actor, $targetId, $type, $checkForum);

        // 同类型 + 同范围已有生效记录 → 不重复发。
        // 警告是例外：警告本来就可以叠加（第一次提醒、第二次警告），不做去重。
        if ($type !== 'warning') {
            foreach (self::active($targetId, $type, $checkForum) as $old) {
                if ((string) $old['scope_type'] === $scopeType
                    && (int) ($old['scope_id'] ?? 0) === (int) ($scopeId ?? 0)) {
                    throw new \InvalidArgumentException(
                        '已有生效中的' . self::TYPES[$type] . '（' . self::expiryText($old) . '），请先解除再重发'
                    );
                }
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        $expires = $days !== null ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null;

        $pid = DB::insert('bans', [
            'user_id' => $targetId,
            'ip_hash' => null,
            'reason' => $reason,
            'expires_at' => $expires,
            'is_active' => 1,
            'created_by' => (int) ($actor['id'] ?? 0),
            'created_at' => $now,
            'type' => $type,
            'scope_type' => $scopeType,
            'scope_id' => $scopeType === 'forum' ? (int) $scopeId : null,
            'days' => $days,
            'revoked_at' => null,
            'revoked_by' => null,
            'revoke_reason' => null,
            'source' => (string) ($opt['source'] ?? 'manual'),
            'source_id' => isset($opt['source_id']) ? (int) $opt['source_id'] : null,
        ]);

        /*
         * 只有**全站**封禁才投影到 users.status；禁言 / 警告 / 版块级封禁绝不碰它。
         *
         * users.status='banned' 是「能不能登录」的唯一开关，一旦写上，Auth::user() / User::login()
         * 会把用户全站踢下线。而 releaseIfExpired() 反查的是 banned()，后者只认 scope_type='site'，
         * 版块级封禁查不到 → 下一次请求立刻把 status 改回 active。
         * 结果：版主/管理员下的版块封禁（a）先让用户莫名其妙掉线，（b）随即被静默解除，
         * 封禁从头到尾没生效。版块封禁的拦截走 Penalty::muted()/assertCanPost($me,$fid)。
         */
        if ($type === 'ban' && $scopeType === 'site') {
            DB::run('UPDATE users SET status = ?, updated_at = ? WHERE id = ?', ['banned', $now, $targetId]);
        }

        DB::run('INSERT INTO moderation_actions (moderator_id, action, target_type, target_id, forum_id, reason, created_at)
                 VALUES (?,?,?,?,?,?,?)',
            [(int) ($actor['id'] ?? 0), 'penalty.' . $type, 'user', $targetId, $scopeType === 'forum' ? $scopeId : null, $reason, $now]);

        User::audit((int) ($actor['id'] ?? 0), 'user.' . $type, 'user', $targetId);

        if (($opt['notify'] ?? true) !== false) {
            $text = self::noticeText($type, $reason, $expires, $scopeType === 'forum' ? self::forumName((int) $scopeId) : '');
            Forum::notify($targetId, 'penalty', 'user', $targetId, (int) ($actor['id'] ?? 0), $text);
        }

        return $pid;
    }

    /** 解除处罚（管理员）。返回 true 表示真的解除了 */
    public static function revoke(int $penaltyId, string $reason, array $actor): bool
    {
        $row = DB::one('SELECT * FROM bans WHERE id = ?', [$penaltyId]);
        if (! $row) {
            throw new \InvalidArgumentException('处罚记录不存在');
        }
        if (! empty($row['revoked_at'])) {
            throw new \InvalidArgumentException('该处罚已解除');
        }
        if (! Perm::can($actor, 'user.penalty.revoke')) {
            throw new \InvalidArgumentException('你没有解除处罚的权限');
        }
        $reason = trim($reason);
        if (mb_strlen($reason, 'UTF-8') < 2) {
            throw new \InvalidArgumentException('请填写解除理由（至少 2 个字）');
        }

        $now = gmdate('Y-m-d H:i:s');
        DB::run('UPDATE bans SET is_active = 0, revoked_at = ?, revoked_by = ?, revoke_reason = ? WHERE id = ?',
            [$now, (int) ($actor['id'] ?? 0), $reason, $penaltyId]);

        $uid = (int) $row['user_id'];
        if ((string) $row['type'] === 'ban' && self::banned($uid) === null) {
            DB::run("UPDATE users SET status = 'active', updated_at = ? WHERE id = ? AND status = 'banned'", [$now, $uid]);
        }

        User::audit((int) ($actor['id'] ?? 0), 'user.penalty.revoke', 'user', $uid);
        $label = self::TYPES[(string) ($row['type'] ?? 'ban')] ?? '处罚';
        Forum::notify($uid, 'penalty', 'user', $uid, (int) ($actor['id'] ?? 0),
            '你的' . $label . '已被提前解除，现在可以正常使用。解除理由：' . $reason);

        return true;
    }

    /**
     * 封禁到期懒解封：Auth 命中 status='banned' 时调用一次。
     * 若已没有生效中的 ban，回写 active 并返回 true（可以让本次请求继续放行）。
     */
    public static function releaseIfExpired(int $uid): bool
    {
        if ($uid <= 0) {
            return false;
        }
        if (self::banned($uid) !== null) {
            return false;
        }
        try {
            DB::run("UPDATE users SET status = 'active', updated_at = ? WHERE id = ? AND status = 'banned'",
                [gmdate('Y-m-d H:i:s'), $uid]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ---------------------------------------------------------------- 展示

    /** UTC → 站点时区，'m-d H:i'（跨年带年份） */
    /** 存储一律 UTC，展示按后台可配的站点时区（Util::tz()） */
    public static function fmt(?string $utc): string
    {
        $utc = trim((string) $utc);
        if ($utc === '') {
            return '永久';
        }
        try {
            $dt = new \DateTime($utc, new \DateTimeZone('UTC'));
            $dt->setTimezone(new \DateTimeZone(Util::tz()));
            return $dt->format($dt->format('Y') === date('Y') ? 'm-d H:i' : 'Y-m-d H:i');
        } catch (\Throwable $e) {
            return $utc;
        }
    }

    /** 到期文案：永久 / 至 12-14 12:00 */
    public static function expiryText(array $row): string
    {
        $exp = trim((string) ($row['expires_at'] ?? ''));
        if ($exp === '') {
            return '永久';
        }
        return '至 ' . self::fmt($exp);
    }

    /** 剩余时长：2 天 5 小时 / 3 小时 / 已到期 */
    public static function remainText(array $row): string
    {
        $exp = trim((string) ($row['expires_at'] ?? ''));
        if ($exp === '') {
            return '永久';
        }
        $left = strtotime($exp . ' UTC') - time();
        if ($left <= 0) {
            return '已到期';
        }
        $d = intdiv($left, 86400);
        $h = intdiv($left % 86400, 3600);
        if ($d > 0) {
            return $d . ' 天' . ($h > 0 ? ' ' . $h . ' 小时' : '');
        }
        $m = max(1, intdiv($left % 3600, 60));
        return $h > 0 ? $h . ' 小时' . $m . ' 分' : $m . ' 分钟';
    }

    /** 范围文案：全站 / 版块「技术交流」 */
    public static function scopeText(array $row): string
    {
        if ((string) ($row['scope_type'] ?? 'site') === 'forum') {
            $name = self::forumName((int) ($row['scope_id'] ?? 0));
            return '版块「' . ($name !== '' ? $name : '已删除') . '」';
        }
        return '全站';
    }

    public static function forumName(int $fid): string
    {
        static $cache = [];
        if ($fid <= 0) {
            return '';
        }
        if (array_key_exists($fid, $cache)) {
            return $cache[$fid];
        }
        try {
            return $cache[$fid] = (string) (DB::scalar('SELECT name FROM forums WHERE id = ?', [$fid]) ?? '');
        } catch (\Throwable $e) {
            return $cache[$fid] = '';
        }
    }

    /** 通知文案 */
    public static function noticeText(string $type, string $reason, ?string $expires, string $forumName = ''): string
    {
        $where = $forumName !== '' ? '在「' . $forumName . '」' : '';
        $until = $expires ? '（至 ' . self::fmt($expires) . '）' : '（永久）';
        return match ($type) {
            'warning' => '你' . $where . '收到一次警告：' . $reason . '。请留意社区规则。',
            'mute' => '你' . $where . '被禁言' . $until . '：' . $reason,
            'ban' => $forumName !== ''
                ? '你已被禁止在「' . $forumName . '」发言' . $until . '：' . $reason
                : '你的账号被封禁' . $until . '：' . $reason . '。如有异议请联系管理员。',
            default => $reason,
        };
    }

    /** 顶部提示条 / 表单拦截共用的文案 */
    public static function blockText(array $row): string
    {
        $label = self::TYPES[(string) ($row['type'] ?? 'mute')] ?? '处罚';
        $scope = self::scopeText($row);
        $remain = self::remainText($row);
        $exp = self::expiryText($row);
        $reason = (string) ($row['reason'] ?? '');
        if ((string) ($row['type'] ?? '') === 'ban') {
            // 版块级封禁只限制该版发言，文案必须说清范围，否则用户以为整个账号被封了
            if ((string) ($row['scope_type'] ?? 'site') === 'forum') {
                return '你已被禁止在' . $scope . '发言（' . $exp . '）。原因：' . $reason;
            }
            return '该账号已被封禁（' . $exp . '）。原因：' . $reason;
        }
        return '你正在' . $scope . '被' . $label . '，' . ($remain === '永久' ? '永久生效' : '剩余 ' . $remain)
            . '（' . $exp . '）。原因：' . $reason;
    }

    /** 被处罚人自查页的路由（通知点击落到这里） */
    public static function selfUrl(): string
    {
        return 'index.php?r=user.penalty';
    }
}
