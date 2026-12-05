<?php

declare(strict_types=1);

namespace TypechoPlugin\UCenterIntegration;

use RuntimeException;
use Throwable;
use Typecho\Db;
use Typecho\Db\Exception as DbException;

final class Accounts
{
    private const BINDINGS = 'ucenter_identity';
    private const RECEIPTS = 'ucenter_receipt';

    public function __construct(private Db $db)
    {
    }

    public function install(): void
    {
        $prefix = $this->db->getPrefix();
        if (!preg_match('/^[A-Za-z0-9_]*$/D', $prefix)) {
            throw new RuntimeException('Typecho 数据表前缀格式不受支持。');
        }
        $engine = $this->isMysql() ? ' ENGINE=InnoDB' : '';
        $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . self::BINDINGS . ' (
            instance CHAR(64) NOT NULL, remote_uid BIGINT NOT NULL, local_uid BIGINT NOT NULL UNIQUE,
            email_hash CHAR(32) NOT NULL, PRIMARY KEY (instance, remote_uid)
        )' . $engine, Db::WRITE);
        $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . self::RECEIPTS . ' (
            fingerprint CHAR(64) PRIMARY KEY, expires_at BIGINT NOT NULL
        )' . $engine, Db::WRITE);
    }

    public function resolve(string $instance, array $profile, string $group): int
    {
        $uid = $this->localUid($instance, $profile['uid']);
        if ($uid !== null) {
            return $uid;
        }
        $existing = $this->db->fetchRow($this->db->select('uid')->from('table.users')
            ->where('LOWER(name) = ? OR LOWER(mail) = ?', mb_strtolower($profile['name']), strtolower($profile['mail']))
            ->limit(1));
        if ($existing) {
            throw new RuntimeException('本站已有同名或同邮箱账号，请先登录原有账号并绑定 UCenter。');
        }
        $this->db->query($this->isMysql() ? 'START TRANSACTION' : 'BEGIN', Db::WRITE);
        try {
            $created = (int) $this->db->query($this->db->insert('table.users')->rows([
                'name' => $profile['name'], 'screenName' => $profile['name'], 'mail' => $profile['mail'],
                'password' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'group' => $group, 'created' => time(),
            ]));
            $this->bind($instance, $profile, $created);
            $this->db->query('COMMIT', Db::WRITE);
            return $created;
        } catch (Throwable $error) {
            $this->db->query('ROLLBACK', Db::WRITE);
            $existing = $error instanceof DbException ? $this->localUid($instance, $profile['uid']) : null;
            if ($existing !== null) {
                return $existing;
            }
            throw $error;
        }
    }

    public function bind(string $instance, array $profile, int $localUid): void
    {
        $local = $this->db->fetchRow($this->db->select('mail')->from('table.users')->where('uid = ?', $localUid));
        $email = $local['mail'] ?? $profile['mail'];
        $this->db->query($this->db->insert('table.' . self::BINDINGS)->rows([
            'instance' => $instance, 'remote_uid' => $profile['uid'], 'local_uid' => $localUid,
            'email_hash' => md5(strtolower(trim($email))),
        ]));
    }

    public function localUid(string $instance, int $uid): ?int
    {
        $row = $this->db->fetchRow($this->db->select('local_uid')->from('table.' . self::BINDINGS)
            ->where('instance = ? AND remote_uid = ?', $instance, $uid)->limit(1));
        return Protocol::positive($row['local_uid'] ?? null);
    }

    public function remoteUid(string $instance, int $uid): ?int
    {
        $row = $this->db->fetchRow($this->db->select('remote_uid')->from('table.' . self::BINDINGS)
            ->where('instance = ? AND local_uid = ?', $instance, $uid)->limit(1));
        return Protocol::positive($row['remote_uid'] ?? null);
    }

    public function remoteAvatar(string $instance, string $hash): ?int
    {
        $row = $this->db->fetchRow($this->db->select('remote_uid')->from('table.' . self::BINDINGS)
            ->where('instance = ? AND email_hash = ?', $instance, $hash)->limit(1));
        return Protocol::positive($row['remote_uid'] ?? null);
    }

    public function claim(string $code): bool
    {
        $fingerprint = hash('sha256', $code);
        $now = time();
        $this->db->query($this->db->delete('table.' . self::RECEIPTS)->where('expires_at < ?', $now));
        try {
            $this->db->query($this->db->insert('table.' . self::RECEIPTS)->rows([
                'fingerprint' => $fingerprint, 'expires_at' => $now + 120,
            ]));
        } catch (DbException $error) {
            if (in_array((string) $error->getCode(), ['19', '1062', '23000', '23505'], true)) {
                return false;
            }
            throw $error;
        }
        return true;
    }

    private function isMysql(): bool
    {
        return str_contains(strtolower($this->db->getAdapterName()), 'mysql');
    }
}
