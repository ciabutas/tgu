<?php declare(strict_types=1);

namespace TgApp;

/**
 * Resolve channel names for the web target picker.
 *
 * Bots cannot call messages.getDialogs, so the registry is built from the
 * configured channel list, job history and the configured default target.
 * Titles are resolved with the Bot API getChat method and cached in SQLite.
 */
final class TargetRegistry
{
    public function __construct(
        private readonly Config $config,
        private readonly Queue $queue,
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
        usort($targets, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));
        $this->queue->replaceTargets($targets);
        return $targets;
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
