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

trait RestoreSqlTrait
{


    /**
     * 纯 PHP SQL 语句切分：处理单引号字符串（含 \' \\ 转义、'' 双写）、反引号标识符、
     * -- 行注释、# 行注释、/* *\/ 块注释，按分号切分并去掉空语句。
     *
     * @return array<int,string>
     */
    public static function splitSql(string $sql): array
    {
        $out = [];
        $buf = '';
        $len = strlen($sql);
        $i = 0;
        $inS = false;
        $inB = false;
        $inLine = false;
        $inBlock = false;
        $ws = static fn (string $c): bool => $c === '' || $c === ' ' || $c === "\t" || $c === "\r" || $c === "\n";
        while ($i < $len) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($inLine) {
                if ($ch === "\n") {
                    $inLine = false;
                    $buf .= "\n";
                }
                $i++;
                continue;
            }
            if ($inBlock) {
                if ($ch === '*' && $next === '/') {
                    $inBlock = false;
                    $i += 2;
                    $buf .= ' ';
                    continue;
                }
                $i++;
                continue;
            }
            if ($inS) {
                $buf .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $buf .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === "'") {
                    if ($next === "'") {
                        $buf .= $next;
                        $i += 2;
                        continue;
                    }
                    $inS = false;
                }
                $i++;
                continue;
            }
            if ($inB) {
                $buf .= $ch;
                if ($ch === '`') {
                    if ($next === '`') {
                        $buf .= $next;
                        $i += 2;
                        continue;
                    }
                    $inB = false;
                }
                $i++;
                continue;
            }
            if ($ch === "'") {
                $inS = true;
                $buf .= $ch;
                $i++;
                continue;
            }
            if ($ch === '`') {
                $inB = true;
                $buf .= $ch;
                $i++;
                continue;
            }
            if ($ch === '-' && $next === '-' && $ws($i + 2 < $len ? $sql[$i + 2] : '')) {
                $inLine = true;
                $i += 2;
                continue;
            }
            if ($ch === '#') {
                $inLine = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlock = true;
                $i += 2;
                continue;
            }
            if ($ch === ';') {
                $t = trim($buf);
                if ($t !== '') {
                    $out[] = $t;
                }
                $buf = '';
                $i++;
                continue;
            }
            $buf .= $ch;
            $i++;
        }
        $t = trim($buf);
        if ($t !== '') {
            $out[] = $t;
        }
        return $out;
    }



    /**
     * 恢复导入的 SQL 白名单校验（只认 NucTalk 自己导出的语句形态）：
     *   SET NAMES / SET FOREIGN_KEY_CHECKS / SET sql_mode
     *   DROP TABLE IF EXISTS <当前前缀表>
     *   CREATE TABLE [IF NOT EXISTS] <当前前缀表> ( ... )
     *   INSERT INTO <当前前缀表> (列) VALUES (...)
     * 出现 USE / GRANT / DEFINER / 跨库限定 / 非当前前缀表 / 写文件等一律拒绝。
     *
     * @return array{ok:bool,type:string,reason:string,table?:string}
     */
    public static function validateSql(string $stmt, string $prefix): array
    {
        $s = trim($stmt);
        if ($s === '') {
            return ['ok' => false, 'type' => 'other', 'reason' => '空语句'];
        }
        // 先去字符串与反引号，用于危险关键字扫描（避免正文里的词误伤）
        $plain = preg_replace("/'(?:\\\\.|''|[^'])*'/s", "''", $s);
        $plain = $plain === null ? $s : $plain;
        $plain = preg_replace('/`(?:``|[^`])*`/', '``', $plain);
        $plain = $plain === null ? $s : $plain;
        if (preg_match('/\b(USE|GRANT|REVOKE|DEFINER|OUTFILE|DUMPFILE|LOAD_FILE|LOAD\s+DATA|CREATE\s+DATABASE|DROP\s+DATABASE|ALTER\s+DATABASE|CREATE\s+USER|DROP\s+USER|ALTER\s+USER|RENAME\s+USER|SET\s+GLOBAL|FLUSH\s+PRIVILEGES)\b/i', $plain, $m)) {
            return ['ok' => false, 'type' => 'other', 'reason' => '包含禁止的关键字 ' . strtoupper($m[1])];
        }

        $checkTable = static function (string $table) use ($prefix): string {
            if ($table === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                return '表名不合法';
            }
            if ($prefix !== '') {
                if (! str_starts_with($table, $prefix) || strlen($table) <= strlen($prefix)) {
                    return '表 ' . $table . ' 不属于当前前缀 ' . $prefix;
                }
            }
            return '';
        };

        // SET ...
        if (preg_match('/^SET\s+/i', $s)) {
            if (preg_match('/^SET\s+NAMES\s+[\'"]?utf8mb4[\'"]?\s*$/i', $s)) {
                return ['ok' => true, 'type' => 'set', 'reason' => ''];
            }
            if (preg_match('/^SET\s+(?:SESSION\s+)?FOREIGN_KEY_CHECKS\s*=\s*[01]\s*$/i', $s)) {
                return ['ok' => true, 'type' => 'set', 'reason' => ''];
            }
            if (preg_match('/^SET\s+(?:SESSION\s+)?sql_mode\s*=\s*\'\'\s*$/i', $s)) {
                return ['ok' => true, 'type' => 'set', 'reason' => ''];
            }
            return ['ok' => false, 'type' => 'set', 'reason' => '不允许的 SET 语句'];
        }

        // DROP TABLE IF EXISTS `t`
        if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([A-Za-z0-9_]+)`?\s*$/i', $s, $m)) {
            $err = $checkTable($m[1]);
            if ($err !== '') {
                return ['ok' => false, 'type' => 'drop', 'reason' => $err];
            }
            return ['ok' => true, 'type' => 'drop', 'reason' => '', 'table' => $m[1]];
        }
        if (preg_match('/^DROP\s+/i', $s)) {
            return ['ok' => false, 'type' => 'drop', 'reason' => '只允许 DROP TABLE IF EXISTS <当前前缀表>'];
        }

        // CREATE TABLE
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?\s*\(/is', $s, $m)) {
            $err = $checkTable($m[1]);
            if ($err !== '') {
                return ['ok' => false, 'type' => 'create', 'reason' => $err];
            }
            // 表名后必须紧跟括号；拒绝 db.table 之类的限定写法规避
            return ['ok' => true, 'type' => 'create', 'reason' => '', 'table' => $m[1]];
        }
        if (preg_match('/^CREATE\s+/i', $s)) {
            return ['ok' => false, 'type' => 'create', 'reason' => '只允许 CREATE TABLE <当前前缀表>'];
        }

        // INSERT INTO
        if (preg_match('/^INSERT\s+INTO\s+`?([A-Za-z0-9_]+)`?\s*(?:\(|VALUES\b)/is', $s, $m)) {
            $err = $checkTable($m[1]);
            if ($err !== '') {
                return ['ok' => false, 'type' => 'insert', 'reason' => $err];
            }
            return ['ok' => true, 'type' => 'insert', 'reason' => '', 'table' => $m[1]];
        }
        if (preg_match('/^INSERT\s+/i', $s)) {
            return ['ok' => false, 'type' => 'insert', 'reason' => '只允许普通 INSERT INTO <当前前缀表>'];
        }

        $head = strtoupper(strtok($s, " \t\r\n(") ?: $s);
        return ['ok' => false, 'type' => 'other', 'reason' => '不在白名单内的语句类型（' . mb_substr($head, 0, 20) . '）'];
    }



    /**
     * 针对目标 MySQL 实例改写不支持的排序规则（仅 CREATE TABLE 语句）。
     * 只改写版本专属族（utf8mb4_0900_* / utf8mb4_uca1400_*）为通用 collation；
     * 其它不支持的 collation 返回 $bad 让调用方拦截。
     *
     * @return array{0:string,1:int,2:string} [改写后的语句, 改写处数, 不支持且无法自动改写的 collation]
     */
    public static function rewriteCollationsForServer(\PDO $pdo, string $stmt): array
    {
        static $supported = [];
        if (! preg_match_all('/utf8mb4_[a-z0-9_]+/i', $stmt, $m)) {
            return [$stmt, 0, ''];
        }
        $tokens = array_values(array_unique(array_map('strtolower', $m[0])));
        $map = [];
        foreach ($tokens as $tok) {
            if (! array_key_exists($tok, $supported)) {
                try {
                    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?');
                    $st->execute([$tok]);
                    $supported[$tok] = ((int) $st->fetchColumn()) > 0;
                } catch (\Throwable $e) {
                    $supported[$tok] = true; // 查不到就交给服务器判断
                }
            }
            if ($supported[$tok]) {
                continue;
            }
            if (preg_match('/^utf8mb4_(0900|uca1400)_[a-z0-9_]+$/', $tok)) {
                $map[$tok] = str_ends_with($tok, '_bin') ? 'utf8mb4_bin' : 'utf8mb4_general_ci';
            } else {
                return [$stmt, 0, $tok];
            }
        }
        if (! $map) {
            return [$stmt, 0, ''];
        }
        $count = 0;
        $new = $stmt;
        foreach ($map as $from => $to) {
            $new = preg_replace_callback('/' . preg_quote($from, '/') . '/i', static function () use (&$count, $to): string {
                $count++;
                return $to;
            }, $new) ?? $new;
        }
        return [$new, $count, ''];
    }
}
