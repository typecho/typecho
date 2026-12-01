<?php

namespace TypechoPlugin\Api;

use Typecho\Common;
use Typecho\Db;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Number;
use Typecho\Widget\Helper\Form\Element\Radio;
use Utils\Helper;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 官方内容管理 API：激活时注册 /action/api 入口并创建应用令牌表。
 * 令牌形如 tpa_{publicId}_{secret}，只存 SHA-256 哈希，可随时吊销，
 * 权限由 scope（read/posts:write/comments:moderate/metas:write/media:write）
 * 与所属用户组共同约束；每个令牌按固定窗口限速（插件设置可调）。
 *
 * @package Api
 */
class Plugin
{
    /** 全部 scope，read 为隐含基础权限 */
    public const SCOPES = ['read', 'posts:write', 'comments:moderate', 'metas:write', 'media:write'];

    /** 限速默认值：每 rateWindow 秒最多 rateMax 次调用 */
    public const RATE_WINDOW = 60;
    public const RATE_MAX = 120;

    public static function activate()
    {
        Helper::addAction('api', '\TypechoPlugin\Api\Api');
        Helper::addPanel(1, 'Api/panel.php', _t('应用令牌'), _t('自动化接入令牌管理'),
            'administrator');
        self::createTable();
    }

    public static function deactivate()
    {
        Helper::removeAction('api');
        Helper::removePanel(1, 'Api/panel.php');
    }

    /**
     * 插件设置：令牌调用限速
     *
     * @param Form $form
     */
    public static function config(Form $form)
    {
        $enabled = new Radio('rateLimitEnabled', ['1' => _t('开启'), '0' => _t('关闭')],
            '1', _t('令牌调用限速'));
        $form->addInput($enabled);

        $window = new Number('rateWindow', null, self::RATE_WINDOW, _t('限速窗口（秒）'));
        $window->setDescription(_t('每个令牌在该时间窗口内的调用次数受下一项限制'));
        $form->addInput($window);

        $max = new Number('rateMax', null, self::RATE_MAX, _t('窗口内最大调用次数'));
        $form->addInput($max);
    }

    /**
     * 读取限速配置，缺失或非法时回落默认值
     *
     * @return array{enabled: bool, window: int, max: int}
     */
    public static function rateConfig(\Widget\Options $options): array
    {
        // 插件从未在后台保存过配置时，plugin('Api') 会抛异常 —— 全部回落默认值
        try {
            $config = $options->plugin('Api');
        } catch (\Typecho\Plugin\Exception $e) {
            $config = null;
        }

        return [
            'enabled' => null === $config || '0' !== (string) ($config->rateLimitEnabled ?? '1'),
            'window' => max(1, (int) ($config->rateWindow ?? self::RATE_WINDOW)),
            'max' => max(1, (int) ($config->rateMax ?? self::RATE_MAX)),
        ];
    }

    /**
     * 为指定用户生成一把应用令牌
     *
     * @param int $uid 用户 uid
     * @param string $name 用途名称，如 'CI' / '内容机器人'
     * @param array $scopes scope 列表，非法项会被丢弃
     * @return array{token: string, publicId: string}
     */
    public static function createToken(int $uid, string $name, array $scopes = ['read']): array
    {
        $scopes = array_values(array_intersect(self::SCOPES, $scopes));

        if (!in_array('read', $scopes)) {
            array_unshift($scopes, 'read');
        }

        $publicId = bin2hex(random_bytes(6));
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        Db::get()->query(Db::get()->insert('table.apptokens')->rows([
            'uid' => $uid,
            'name' => $name,
            'publicId' => $publicId,
            'tokenHash' => hash('sha256', $secret),
            'scope' => implode(',', $scopes),
            'created' => time(),
            'lastUsed' => 0,
        ]), Db::WRITE);

        return ['token' => 'tpa_' . $publicId . '_' . $secret, 'publicId' => $publicId];
    }

    /**
     * 吊销一把令牌
     */
    public static function revokeToken(string $publicId): bool
    {
        $db = Db::get();
        $db->query($db->delete('table.apptokens')->where('publicId = ?', $publicId), Db::WRITE);
        return true;
    }

    /**
     * 按数据库驱动创建令牌表
     */
    public static function createTable()
    {
        $db = Db::get();

        switch ($db->getAdapter()->getDriver()) {
            case 'mysql':
                $ddl = 'CREATE TABLE IF NOT EXISTS `typecho_apptokens` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `uid` INT NOT NULL DEFAULT 0,
  `name` VARCHAR(64) DEFAULT NULL,
  `publicId` VARCHAR(16) NOT NULL,
  `tokenHash` VARCHAR(64) NOT NULL,
  `scope` VARCHAR(255) NOT NULL DEFAULT \'read\',
  `created` INT NOT NULL DEFAULT 0,
  `lastUsed` INT NOT NULL DEFAULT 0,
  `rateCount` INT NOT NULL DEFAULT 0,
  `rateStamp` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `publicId` (`publicId`)
) DEFAULT CHARSET = %charset%';
                $ddl = str_replace('%charset%', 'utf8mb4', $ddl);
                break;
            case 'pgsql':
                $ddl = 'CREATE TABLE IF NOT EXISTS "typecho_apptokens" (
  "id" SERIAL PRIMARY KEY,
  "uid" INT NOT NULL DEFAULT 0,
  "name" VARCHAR(64) DEFAULT NULL,
  "publicId" VARCHAR(16) NOT NULL UNIQUE,
  "tokenHash" VARCHAR(64) NOT NULL,
  "scope" VARCHAR(255) NOT NULL DEFAULT \'read\',
  "created" INT NOT NULL DEFAULT 0,
  "lastUsed" INT NOT NULL DEFAULT 0,
  "rateCount" INT NOT NULL DEFAULT 0,
  "rateStamp" INT NOT NULL DEFAULT 0
)';
                break;
            default:
                $ddl = 'CREATE TABLE IF NOT EXISTS "typecho_apptokens" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "uid" INTEGER NOT NULL DEFAULT 0,
  "name" VARCHAR(64) DEFAULT NULL,
  "publicId" VARCHAR(16) NOT NULL UNIQUE,
  "tokenHash" VARCHAR(64) NOT NULL,
  "scope" VARCHAR(255) NOT NULL DEFAULT \'read\',
  "created" INTEGER NOT NULL DEFAULT 0,
  "lastUsed" INTEGER NOT NULL DEFAULT 0,
  "rateCount" INTEGER NOT NULL DEFAULT 0,
  "rateStamp" INTEGER NOT NULL DEFAULT 0
)';
        }

        $db->query($ddl, Db::WRITE);
    }
}
