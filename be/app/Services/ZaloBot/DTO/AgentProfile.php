<?php

declare(strict_types=1);

namespace App\Services\ZaloBot\DTO;

readonly class AgentProfile
{
    /**
     * @param  array<int, string>|null  $allowedTools  Null means all user-authorized tools are allowed.
     * @param  array<int, string>  $skillTags
     */
    public function __construct(
        public string $name,
        public string $model,
        public int $maxRounds,
        public int $maxTokens,
        public bool $sendFastAck = false,
        public ?string $fastAckMessage = null,
        public ?array $allowedTools = null,
        public array $skillTags = [],
        public string $extraSystemHint = '',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'model' => $this->model,
            'max_rounds' => $this->maxRounds,
            'max_tokens' => $this->maxTokens,
            'send_fast_ack' => $this->sendFastAck,
            'fast_ack_message' => $this->fastAckMessage,
            'allowed_tools' => $this->allowedTools,
            'skill_tags' => $this->skillTags,
            'extra_system_hint' => $this->extraSystemHint,
        ];
    }
}
