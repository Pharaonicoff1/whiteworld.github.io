<?php
/** Тонкая обёртка над curl — единые таймауты и User-Agent для всех внешних вызовов. */

if (!defined('SKIN_APP')) { http_response_code(403); exit; }

final class Http
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:?string,error:?string}
     */
    public static function request(string $method, string $url, ?string $body, array $headers, int $timeoutMs): array
    {
        $ch = curl_init($url);

        $headerLines = [];
        foreach ($headers as $k => $v) $headerLines[] = "$k: $v";

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT_MS => max(1, $timeoutMs),
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, max(1, $timeoutMs)),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);

        $result = curl_exec($ch);
        if ($result === false) {
            $err = curl_error($ch);
            curl_close($ch);
            return ['status' => 0, 'body' => null, 'error' => $err];
        }

        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => $result, 'error' => null];
    }
}
