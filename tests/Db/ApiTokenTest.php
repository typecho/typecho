<?php
use PHPUnit\Framework\TestCase;
use Typecho\Common;
use Typecho\Db;
use TypechoPlugin\Api\Plugin;

/**
 * CLI-level coverage of the token factory in usr/plugins/Api/Plugin.php: scope
 * normalisation, format, hashing and revocation — no HTTP involved.
 */
final class ApiTokenTest extends TestCase
{
    private Db $db;

    protected function setUp(): void
    {
        $this->db = new Db(getenv('TYPECHO_TEST_SQLITE_ADAPTER') ?: 'Pdo_SQLite', 'typecho_');
        $base = tempnam(sys_get_temp_dir(), 'typecho-token-');
        $this->db->addServer(['file' => $base . '.db'], Db::READ | Db::WRITE);
        Db::set($this->db);

        foreach (explode(';', (string) file_get_contents(dirname(__DIR__, 2) . '/install/SQLite.sql')) as $statement) {
            $statement = trim($statement);

            if ('' !== $statement) {
                $this->db->query($statement, Db::WRITE);
            }
        }

        Plugin::createTable();
    }

    protected function tearDown(): void
    {
        $this->db->flushPool();
    }

    public function testCreateTokenReturnsSelfContainedFormat(): void
    {
        $token = Plugin::createToken(1, 'ci', ['posts:write']);

        $this->assertMatchesRegularExpression(
            '/^tpa_[0-9a-f]{12}_[A-Za-z0-9_-]{43}$/',
            $token['token']
        );

        $row = $this->db->fetchRow($this->db->select()
            ->from('table.apptokens')
            ->where('publicId = ?', $token['publicId']));

        $this->assertNotEmpty($row);
        $this->assertSame(1, (int) $row['uid']);
        $this->assertSame('ci', $row['name']);
        // secret is only stored as a SHA-256 hash, never in plaintext
        $this->assertSame(hash('sha256', explode('_', $token['token'], 3)[2]), $row['tokenHash']);
        // read is always present, invalid scopes dropped
        $this->assertSame('read,posts:write', $row['scope']);
    }

    public function testInvalidScopesAreDroppedAndReadIsAlwaysKept(): void
    {
        $token = Plugin::createToken(1, 'limited', ['read', 'god:mode', 'nonsense']);

        $row = $this->db->fetchRow($this->db->select('scope')
            ->from('table.apptokens')
            ->where('publicId = ?', $token['publicId']));

        $this->assertSame('read', $row['scope']);
    }

    public function testDefaultScopeIsRead(): void
    {
        $token = Plugin::createToken(1, 'plain');

        $row = $this->db->fetchRow($this->db->select('scope')
            ->from('table.apptokens')
            ->where('publicId = ?', $token['publicId']));

        $this->assertSame('read', $row['scope']);
    }

    public function testRevokeTokenRemovesTheRow(): void
    {
        $token = Plugin::createToken(1, 'doomed');
        Plugin::revokeToken($token['publicId']);

        $row = $this->db->fetchRow($this->db->select()
            ->from('table.apptokens')
            ->where('publicId = ?', $token['publicId']));

        $this->assertNull($row);
    }

    public function testTwoTokensNeverShareASecret(): void
    {
        $first = Plugin::createToken(1, 'a');
        $second = Plugin::createToken(1, 'b');

        $this->assertNotSame($first['token'], $second['token']);
        $this->assertNotSame($first['publicId'], $second['publicId']);
    }

    public function testAdminPasswordHashStillValidatesIndependently(): void
    {
        // the token subsystem must not touch the user password chain
        $hash = Common::hashPassword('real-password');

        $this->assertTrue(Common::hashValidate('real-password', $hash));
        $this->assertFalse(Common::hashValidate('tpa_000000000000_secret', $hash));
    }
}
