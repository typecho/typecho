<?php

namespace TypechoPlugin\Api;

use Typecho\Common;
use Typecho\Db;
use Utils\Helper;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 官方内容管理 API：激活时注册 /action/api 入口并创建应用令牌表。
 * 令牌形如 tpa_{publicId}_{secret}，只存 SHA-256 哈希，可随时吊销，
 * 权限由 scope（read/posts:write/comments:moderate/metas:write/media:write）
 * 与所属用户组共同约束。
 *
 * @package Api
 */
class Plugin
{
    /** 全部 scope，read 为隐含基础权限 */
    public const SCOPES = ['read', 'posts:write', 'comments:moderate', 'metas:write', 'media:write'];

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
  "lastUsed" INT NOT NULL DEFAULT 0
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
  "lastUsed" INTEGER NOT NULL DEFAULT 0
)';
        }

        $db->query($ddl, Db::WRITE);
    }
}
