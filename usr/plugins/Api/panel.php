<?php

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

use Typecho\Date;
use TypechoPlugin\Api\Plugin;

/** 应用令牌管理面板（admin/extending.php 加载，运行于后台框架内） */

file_put_contents(dirname(__DIR__, 3) . '/tests/Db/panel-debug.log', var_export([
    'prefix' => \Typecho\Cookie::getPrefix(),
    'cookie' => $_COOKIE,
    'hasLogin' => $user->hasLogin(),
    'uid' => $user->uid ?? null,
    'rootUrl' => $options->rootUrl,
], true) . "\n", FILE_APPEND);

$panelUrl = $options->adminUrl . 'extending.php?panel=' . urlencode('Api/panel.php');

/** 处理生成与吊销：在输出任何内容之前完成，便于重定向 */
if ($request->isPost()) {
    $security->protect();

    $do = $request->get('do');

    if ('generate' === $do) {
        $name = trim((string) $request->get('name', ''));
        $scopes = array_values(array_intersect(Plugin::SCOPES,
            (array) $request->getArray('scopes')));

        if (!in_array('read', $scopes)) {
            array_unshift($scopes, 'read');
        }

        if ('' === $name) {
            \Widget\Notice::alloc()->set(_t('令牌名称不能为空'), 'error');
        } else {
            $created = Plugin::createToken($user->uid, $name, $scopes);
            \Widget\Notice::alloc()->set(
                _t('令牌已生成，请立即保存（仅此一次显示）：%s', $created['token']),
                'success'
            );
        }
    } elseif ('revoke' === $do && $request->is('publicId')) {
        Plugin::revokeToken((string) $request->get('publicId'));
        \Widget\Notice::alloc()->set(_t('令牌已吊销'), 'success');
    }

    $response->redirect($panelUrl);
}

$scopeLabels = [
    'read' => _t('只读（状态与各类列表）'),
    'posts:write' => _t('发布与管理文章、页面'),
    'comments:moderate' => _t('审核与管理评论'),
    'metas:write' => _t('管理分类和标签'),
    'media:write' => _t('上传与管理附件'),
];

$tokens = \Typecho\Db::get()->fetchAll(\Typecho\Db::get()->select()
    ->from('table.apptokens')
    ->where('uid = ?', $user->uid)
    ->order('created', \Typecho\Db::SORT_DESC));

$rate = Plugin::rateConfig($options);

include 'header.php';
include 'menu.php';
?>
<main class="main">
    <div class="body container">
        <?php include 'page-title.php'; ?>
        <div class="row typecho-page-main" role="form">
            <div class="col-mb-12 typecho-content-panel">
                <section>
                    <h3><?php _e('生成新令牌'); ?></h3>
                    <form method="post" action="<?php echo $panelUrl; ?>">
                        <input type="hidden" name="_" value="<?php echo $security->getToken($panelUrl); ?>">
                        <input type="hidden" name="do" value="generate">
                        <ul class="typecho-option">
                            <li>
                                <label class="typecho-label"><?php _e('令牌名称（用途标识，如 CI / 手机）'); ?></label>
                                <input type="text" name="name" class="text" required>
                            </li>
                            <li>
                                <label class="typecho-label"><?php _e('权限范围'); ?></label>
                                <?php foreach (Plugin::SCOPES as $scope): ?>
                                <label style="display:block">
                                    <input type="checkbox" name="scopes[]" value="<?php echo $scope; ?>"
                                        <?php echo 'read' === $scope ? 'checked' : ''; ?>>
                                    <?php echo $scopeLabels[$scope]; ?> <code><?php echo $scope; ?></code>
                                </label>
                                <?php endforeach; ?>
                            </li>
                            <li>
                                <button type="submit" class="btn primary"><?php _e('生成令牌'); ?></button>
                            </li>
                        </ul>
                    </form>
                </section>

                <section>
                    <h3><?php _e('我的令牌'); ?></h3>
                    <?php if (empty($tokens)): ?>
                    <p class="description"><?php _e('还没有令牌。'); ?></p>
                    <?php else: ?>
                    <table class="typecho-list-table">
                        <thead>
                        <tr>
                            <th><?php _e('名称'); ?></th>
                            <th><?php _e('令牌 ID'); ?></th>
                            <th><?php _e('权限'); ?></th>
                            <th><?php _e('创建时间'); ?></th>
                            <th><?php _e('最近使用'); ?></th>
                            <th><?php echo $rate['enabled']
                                    ? _t('本窗口调用（上限 %d）', $rate['max'])
                                    : _t('本窗口调用'); ?></th>
                            <th><?php _e('操作'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($tokens as $token): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($token['name']); ?></td>
                            <td><code><?php echo htmlspecialchars($token['publicId']); ?></code></td>
                            <td><?php echo htmlspecialchars($token['scope']); ?></td>
                            <td><?php echo (new Date($token['created']))->format('Y-m-d H:i'); ?></td>
                            <td><?php echo $token['lastUsed'] > 0
                                    ? (new Date($token['lastUsed']))->format('Y-m-d H:i') : _t('从未使用'); ?></td>
                            <td><?php echo (int) $token['rateCount'];
                                echo $rate['enabled'] ? ' / ' . $rate['max'] : ''; ?></td>
                            <td>
                                <form method="post" action="<?php echo $panelUrl; ?>" style="margin:0">
                                    <input type="hidden" name="_"
                                        value="<?php echo $security->getToken($panelUrl); ?>">
                                    <input type="hidden" name="do" value="revoke">
                                    <input type="hidden" name="publicId"
                                        value="<?php echo htmlspecialchars($token['publicId']); ?>">
                                    <button type="submit" class="btn btn-warn"
                                        onclick="return confirm('<?php _e('确认吊销该令牌？'); ?>')">
                                        <?php _e('吊销'); ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="description"><?php _e('令牌的完整内容只在生成时显示一次，服务器仅保存哈希。吊销后使用该令牌的调用会立即收到 401。'); ?></p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
</main>

<?php
include 'copyright.php';
include 'footer.php';
