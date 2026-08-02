<?php
/**
 * Проверка антибот-токена Cloudflare Turnstile.
 *
 * Схема подтверждена по исходникам документации Cloudflare
 * (cloudflare-docs, turnstile/get-started/server-side-validation):
 *   POST https://challenges.cloudflare.com/turnstile/v0/siteverify
 *   принимает application/json или x-www-form-urlencoded, отвечает JSON
 *   обязательные поля: secret, response; опционально remoteip
 *   ответ: { success: boolean, "error-codes": string[], hostname, ... }
 *   токен живёт 300 с, одноразовый (повтор → timeout-or-duplicate),
 *   максимальная длина — 2048 символов.
 */

if (!defined('SKIN_APP')) { http_response_code(403); exit; }

final class Turnstile
{
    private const SITEVERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    private const MAX_TOKEN_LEN = 2048;

    /**
     * @param callable|null $httpFn (method,url,body,headers,timeoutMs) -> ['status'=>int,'body'=>?string,'error'=>?string]
     * @return array{ok:bool,reason?:string}
     */
    public static function verify(string $token, ?string $ip, ?string $secret, ?string $expectedHostname, int $timeoutMs = 8000, ?callable $httpFn = null): array
    {
        // Секрет не настроен — закрываемся, а не пропускаем. Открытый эндпоинт
        // без антибота хуже, чем временно неработающий.
        if (!$secret) return ['ok' => false, 'reason' => 'not_configured'];

        if ($token === '' || strlen($token) > self::MAX_TOKEN_LEN) {
            return ['ok' => false, 'reason' => 'bad_token'];
        }

        $http = $httpFn ?? [Http::class, 'request'];

        $payload = ['secret' => $secret, 'response' => $token];
        if ($ip) $payload['remoteip'] = $ip;

        $res = $http('POST', self::SITEVERIFY, json_encode($payload), ['Content-Type' => 'application/json'], $timeoutMs);

        if ($res['error'] !== null || $res['status'] < 200 || $res['status'] >= 300) {
            return ['ok' => false, 'reason' => 'verify_unavailable'];
        }

        $body = json_decode($res['body'] ?? '', true);
        if (!is_array($body) || ($body['success'] ?? false) !== true) {
            return ['ok' => false, 'reason' => 'rejected'];
        }

        // токен выдан для нашего домена, а не подобран с чужого сайта
        if ($expectedHostname && !empty($body['hostname']) && $body['hostname'] !== $expectedHostname) {
            return ['ok' => false, 'reason' => 'bad_hostname'];
        }

        return ['ok' => true];
    }
}
