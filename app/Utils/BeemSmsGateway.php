<?php

namespace App\Utils;

final class BeemSmsGateway
{
    public const ENDPOINT = 'https://apisms.beem.africa/v1/send';

    public static function send(string $receiver, string $otp, array $config, ?callable $transport = null): array
    {
        $recipient = preg_replace('/\D+/', '', $receiver);
        $failure = ['accepted' => false, 'http_status' => 0, 'provider_code' => null, 'request_id' => null];
        if (!preg_match('/^[1-9][0-9]{7,14}$/', $recipient)) {
            return $failure + ['reason' => 'invalid_recipient'];
        }
        foreach (['api_key', 'secret_key', 'sender'] as $key) {
            if (trim((string) ($config[$key] ?? '')) === '') {
                return $failure + ['reason' => 'missing_configuration'];
            }
        }
        $payload = [
            'source_addr' => $config['sender'],
            'schedule_time' => '',
            'encoding' => 0,
            'message' => str_replace('#OTP#', $otp, $config['otp_template'] ?? 'Your OTP is #OTP#'),
            'recipients' => [['recipient_id' => '1', 'dest_addr' => $recipient]],
        ];
        try {
            $result = ($transport ?? [self::class, 'request'])(self::ENDPOINT, $payload, $config);
            $decoded = json_decode((string) ($result['body'] ?? ''), true);
            $http = (int) ($result['http_status'] ?? 0);
            $accepted = empty($result['error']) && $http >= 200 && $http < 300
                && is_array($decoded) && ($decoded['successful'] ?? false) === true
                && (!isset($decoded['valid']) || (int) $decoded['valid'] > 0)
                && (!isset($decoded['invalid']) || (int) $decoded['invalid'] === 0);
            return [
                'accepted' => $accepted,
                'http_status' => $http,
                'provider_code' => is_scalar($decoded['code'] ?? null) ? $decoded['code'] : null,
                'request_id' => is_scalar($decoded['request_id'] ?? null) ? $decoded['request_id'] : null,
                'reason' => $accepted ? 'accepted' : (empty($result['error']) ? 'provider_rejected' : 'transport_error'),
            ];
        } catch (\Throwable $exception) {
            return $failure + ['reason' => 'transport_error'];
        }
    }

    private static function request(string $url, array $payload, array $config): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Authorization: Basic ' . base64_encode($config['api_key'] . ':' . $config['secret_key']),
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ]);
        try {
            $body = curl_exec($curl);
            return [
                'body' => $body === false ? '' : $body,
                'http_status' => curl_getinfo($curl, CURLINFO_HTTP_CODE),
                'error' => curl_errno($curl),
            ];
        } finally {
            curl_close($curl);
        }
    }
}
