<?php declare(strict_types=1);

namespace TgApp;

/**
 * Resolve channel names for the web target picker.
 *
 * The worker passes the chats it finds in the bot dialog list. The registry
 * also adds the configured channel list, job history and default target.
 * Titles are resolved with the Bot API getChat method, and only chats where
 * the bot is an admin stay in the list. Results are cached in SQLite.
 */
final class TargetRegistry
{
    public function __construct(
        private readonly Config $config,
        private readonly Queue $queue,
        private readonly ?BotApi $botApi = null,
    ) {
    }

    /**
     * @param list<string> $extra
     * @return list<array{peer_id:string,title:string,username:?string}>
     */
    public function refresh(array $extra = []): array
    {
        $candidates = [];
        foreach ($this->config->targetChannels as $channel) {
            $this->addCandidates($candidates, $channel);
        }
        $this->addCandidates($candidates, $this->config->defaultTarget);
        foreach ($extra as $channel) {
            $this->addCandidates($candidates, $channel);
        }
        foreach ($this->queue->knownTargetPeers() as $channel) {
            $this->addCandidates($candidates, $channel);
        }
        foreach ($this->queue->listTargets() as $target) {
            $this->addCandidates($candidates, $target['peer_id']);
            if ($target['username'] !== null) {
                $this->addCandidates($candidates, $target['username']);
            }
        }

        $previous = $this->queue->listTargets();
        $previousByPeer = [];
        foreach ($previous as $target) {
            $previousByPeer[$target['peer_id']] = $target;
        }

        $targets = [];
        foreach (array_values($candidates) as $candidate) {
            $chat = $this->getChat($candidate);
            if ($chat === null) {
                if (isset($previousByPeer[$candidate])) {
                    $targets[$candidate] = $previousByPeer[$candidate];
                }
                continue;
            }
            $type = (string) ($chat['type'] ?? '');
            if (!in_array($type, ['channel', 'supergroup', 'group'], true)) {
                continue;
            }
            $id = $chat['id'] ?? null;
            if (!is_int($id) && !is_string($id)) {
                continue;
            }
            $peerId = (string) $id;
            $targets[$peerId] = [
                'peer_id' => $peerId,
                'title' => (string) ($chat['title'] ?? $chat['username'] ?? $peerId),
                'username' => !empty($chat['username']) ? '@' . $chat['username'] : null,
            ];
        }

        if ($targets === [] && $candidates !== [] && $previous !== []) {
            // A temporary Bot API/network failure must not hide the picker.
            return $previous;
        }

        $targets = array_values($targets);
        if ($targets !== []) {
            $verified = $this->keepBotAdmin($targets);
            if ($verified === null) {
                // The Bot API did not answer: keep the last known list.
                return $previous !== [] ? $previous : $targets;
            }
            $targets = $verified;
        }
        usort($targets, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));
        $this->queue->replaceTargets($targets);
        return $targets;
    }

    /**
     * Keep only the chats where the bot is an admin and can post.
     *
     * @param list<array{peer_id:string,title:string,username:?string}> $targets
     * @return list<array{peer_id:string,title:string,username:?string}>|null null when the Bot API is unreachable
     */
    private function keepBotAdmin(array $targets): ?array
    {
        if ($this->botApi === null) {
            return $targets;
        }
        $botId = $this->botApi->botId();
        if ($botId === null) {
            return null;
        }
        $kept = [];
        foreach ($targets as $target) {
            if ($this->botApi->isBotAdmin((string) $target['peer_id'], $botId)) {
                $kept[] = $target;
            }
        }
        if ($kept === [] && $this->botApi->lastError() !== null) {
            return null;
        }
        return $kept;
    }

    /** @param array<string,string> $candidates */
    private function addCandidates(array &$candidates, string $raw): void
    {
        foreach (preg_split('/[\s,;]+/', trim($raw)) ?: [] as $item) {
            $item = trim($item);
            if ($item !== '') {
                $candidates[strtolower($item)] ??= $item;
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function getChat(string $chat): ?array
    {
        if ($this->config->botToken === '') {
            return null;
        }
        $url = 'https://api.telegram.org/bot' . $this->config->botToken
            . '/getChat?chat_id=' . rawurlencode($chat);
        $handle = curl_init($url);
        if ($handle === false) {
            return null;
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'tg-uploader/1.0',
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (!is_string($body) || $status !== 200) {
            return null;
        }
        $data = json_decode($body, true);
        if (!is_array($data) || ($data['ok'] ?? false) !== true || !is_array($data['result'] ?? null)) {
            return null;
        }
        return $data['result'];
    }
}
