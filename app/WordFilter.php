<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;

/**
 * 敏感词库：默认词表 + 导入。
 *
 * 安装时自动导入一份「常见垃圾信息」词表，站长不用从零开始填。
 * 全部按「包含即命中」处理，动作用 review（转审核）为主——
 * 宁可多审一遍，也不要误拦正常发言；只有明确违法的几类才 block（直接拒收）。
 */
final class WordFilter
{
    /** 默认词表：[词, 动作, 替换词] */
    public const DEFAULTS = [
        // —— 广告与引流（转审核，避免误伤普通讨论）
        ['代开发票', 'review', null],
        ['发票代开', 'review', null],
        ['办证', 'review', null],
        ['办假证', 'block', null],
        ['学历办理', 'review', null],
        ['代写论文', 'review', null],
        ['刷单', 'review', null],
        ['兼职日结', 'review', null],
        ['网赚', 'review', null],
        ['返利', 'review', null],
        ['加微信', 'review', null],
        ['加我微信', 'review', null],
        ['微信号', 'review', null],
        ['扫二维码', 'review', null],
        ['私聊我', 'review', null],
        ['贷款秒批', 'review', null],
        ['小额贷款', 'review', null],
        ['信用卡套现', 'review', null],
        ['博彩', 'block', null],
        ['赌场', 'block', null],
        ['百家乐', 'block', null],
        ['时时彩', 'block', null],
        ['六合彩', 'block', null],
        ['私彩', 'review', null],
        ['外围女', 'block', null],
        ['招嫖', 'block', null],
        ['裸聊', 'block', null],
        ['色情', 'block', null],
        ['成人片', 'block', null],
        ['约炮', 'block', null],
        ['迷药', 'block', null],
        ['枪支', 'block', null],
        ['假币', 'block', null],
        ['冰毒', 'block', null],
        ['黑客接单', 'review', null],
        ['外挂', 'review', null],
        ['私服', 'review', null],
        ['游戏代练', 'review', null],

        // —— 人身攻击（转审核：可能出现在举报/引用里，不能直接拒收）
        ['傻逼', 'review', '**'],
        ['煞笔', 'review', '**'],
        ['草泥马', 'review', '**'],
        ['狗日的', 'review', '**'],
        ['杂种', 'review', '**'],
        ['贱人', 'review', '**'],
    ];

    /**
     * 导入默认词表；已存在的词会跳过，所以可以放心重复调用。
     * @return int 本次新增条数
     */
    public static function seedDefaults(): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $added = 0;
        foreach (self::DEFAULTS as [$word, $action, $replacement]) {
            $exists = DB::scalar('SELECT id FROM word_filters WHERE word = ?', [$word]);
            if ($exists) {
                continue;
            }
            DB::insert('word_filters', [
                'word' => $word,
                'match_type' => 'contains',
                'action' => $action,
                'replacement' => $replacement,
                'is_active' => 1,
                'created_at' => $now,
            ]);
            $added++;
        }
        return $added;
    }

    /** 库里现有词条数（安装时判断是否需要导入） */
    public static function count(): int
    {
        return (int) DB::scalar('SELECT COUNT(*) FROM word_filters');
    }
}
