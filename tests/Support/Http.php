<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

final class Http
{
    /**
     * @param array<string, string>|string|null $body form fields, or a raw body
     * @param array<string, string> $headers
     */
    public static function request(string $method, string $path, ?string $user = null, $body = null, array $headers = []): Response
    {
        $ch = curl_init(TestServer::baseUrl() . $path);

        $sendHeaders = [];
        foreach ($headers as $k => $v) {
            $sendHeaders[] = $k . ': ' . $v;
        }
        if ($user !== null) {
            $sendHeaders[] = 'X-Lanlist-Test-User: ' . $user;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $sendHeaders,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
        }

        $raw = curl_exec($ch);

        if ($raw === false) {
            throw new \RuntimeException('HTTP request failed: ' . curl_error($ch) . ' (' . $method . ' ' . $path . ')');
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        return new Response($status, substr($raw, 0, $headerSize), substr($raw, $headerSize));
    }
}
