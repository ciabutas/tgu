<?php declare(strict_types=1);

namespace TgApp;

/**
 * Minimal Telegram Bot API client used by the web panel to verify that the
 * shared bot can post to a user's channel.
 */
final class BotApi
{
    private ?array $me = null;
    private ?string $lastError = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /** @return array<string,mixed>|null */
    public function getMe(): ?array
    {
        if ($this->me === null) {
            $this->me = $this->call('getMe');
        }
        return $this->me;
    }

    public function botId(): ?int
    {
        $me = $this->getMe();
        return isset($me['id']) ? (int) $me['id'] : null;
    }

    /** @return array<string,mixed>|null */
    public function getChatMember(string $chatId, int $userId): ?array
    {
        return $this->call('getChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    /** @return array<string,mixed>|null */
    public function getChat(string $chatId): ?array
    {
        return $this->call('getChat', ['chat_id' => $chatId]);
    }

    public function isBotAdmin(string $chatId, int $botId): bool
    {
        $member = $this->getChatMember($chatId, $botId);
        if ($member === null) {
            return false;
        }
        $status = (string) ($member['status'] ?? '');
        if ($status === 'creator') {
            return true;
        }
        if ($status !== 'administrator') {
            return false;
        }
        // Broadcast channels require the explicit "post messages" right.
        if (array_key_exists('can_post_messages', $member)) {
            return (bool) $member['can_post_messages'];
        }
        return true;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    public function call(string $method, array $params = []): ?array
    {
        if ($this->config->botToken === '') {
            $this->lastError = 'BOT_TOKEN is not configured';
            return null;
        }
        $url = 'https://api.telegram.org/bot' . $this->config->botToken . '/' . $method;
        $handle = curl_init($url);
        if ($handle === false) {
            $this->lastError = 'Could not initialize HTTP client';
            return null;
        }
        $body = $params === [] ? '' : http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'tg-uploader/1.0',
            CURLOPT_POST => $params !== [],
            CURLOPT_POSTFIELDS => $body,
        ]);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);
        if (!is_string($response) || $status === 0) {
            $this->lastError = $curlError !== '' ? $curlError : 'Telegram Bot API request failed';
            return null;
        }
        $data = json_decode($response, true);
        if (!is_array($data) || ($data['ok'] ?? false) !== true || !is_array($data['result'] ?? null)) {
            $description = is_array($data) ? (string) ($data['description'] ?? '') : '';
            $this->lastError = $description !== '' ? $description : 'Telegram Bot API returned an error';
            return null;
        }
        $this->lastError = null;
        return $data['result'];
    }
}
