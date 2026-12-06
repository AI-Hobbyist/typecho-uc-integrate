<?php

declare(strict_types=1);

namespace TypechoPlugin\UCenterIntegration;

use Typecho\Db;

require_once __DIR__.'/SyncProgress.php';

final class SyncFlow
{
    public const PATH = '/api/ucenter-sync-next';
    private const TABLE = 'ucenter_flow';

    public function __construct(private readonly Db $db)
    {
    }

    public function start(array $targets, string $destination, array $progress): string
    {
        $table = $this->db->getPrefix() . self::TABLE;
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $table)) {
            throw new \RuntimeException('Typecho 数据表前缀格式不受支持。');
        }
        $this->db->query("CREATE TABLE IF NOT EXISTS $table (
            token CHAR(32) PRIMARY KEY, expires_at BIGINT NOT NULL, payload TEXT NOT NULL
        )", Db::WRITE);
        $this->db->query($this->db->delete('table.' . self::TABLE)->where('expires_at < ?', time()));
        return $this->save(['expires' => time() + 55, 'targets' => $targets, 'destination' => $destination, 'progress' => $progress]);
    }

    public function take(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $token)) {
            return null;
        }
        $row = $this->db->fetchRow($this->db->select('payload')->from('table.' . self::TABLE)
            ->where('token = ?', $token));
        if (!$row || !$this->db->query($this->db->delete('table.' . self::TABLE)->where('token = ?', $token))) {
            return null;
        }
        return json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
    }

    public function save(array $flow): string
    {
        $token = bin2hex(random_bytes(16));
        $this->db->query($this->db->insert('table.' . self::TABLE)->rows([
            'token' => $token,
            'expires_at' => $flow['expires'],
            'payload' => json_encode($flow, JSON_THROW_ON_ERROR),
        ]));
        return $token;
    }
}
