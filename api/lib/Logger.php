<?php
/**
 * Логи в формате JSON-строк.
 *
 * Пишем: время, соленый хеш IP, SHA-256 загруженного PNG, итоговый хеш
 * текстуры, результат. Не пишем: содержимое файла, ключи, заголовки целиком.
 *
 * Хеш скина нужен для модерации: по жалобе на непристойный скин можно найти,
 * когда и с какого (хешированного) адреса он был сгенерирован — см. README.
 */

if (!defined('SKIN_APP')) { http_response_code(403); exit; }

final class Logger
{
    private string $path;
    private string $salt;

    public function __construct(string $path, string $salt)
    {
        $this->path = $path;
        $this->salt = $salt;
    }

    public function hashIp(string $ip): string
    {
        return substr(hash('sha256', $this->salt . ':' . $ip), 0, 32);
    }

    public static function hashPng(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    public function write(array $event): void
    {
        $line = json_encode(['ts' => gmdate('c')] + $event) . "\n";
        // логи не должны ронять сервис — молча глотаем ошибку записи
        @file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
    }
}
