<?php
namespace App\Services;

use Illuminate\Support\Facades\Log;
use MoeMizrak\LaravelOpenrouter\OpenRouterRequest;
use MoeMizrak\LaravelOpenrouter\DTO\ChatData;
use MoeMizrak\LaravelOpenrouter\DTO\MessageData;
use MoeMizrak\LaravelOpenrouter\Types\RoleType;
use Illuminate\Support\Arr;

class AiChatService
{
    public function __construct(
        protected OpenRouterRequest $openRouter
    ) {}


public function getReply(string $userMessage): string
{
    $message = new MessageData(
        content: $userMessage,
        role: RoleType::USER
    );

    $chatData = new ChatData(
        messages: [$message],
        model: 'openai/gpt-6.1-sol',
        max_tokens: 1000
    );

    $response = $this->openRouter->chatRequest($chatData);

    // Solution 1 : utiliser toArray() puis Arr::get
    return Arr::get($response->toArray(), 'choices.0.message.content', 'Pas de réponse.');

    // Solution 2 : accès par tableau directement
    // return $response->choices[0]['message']['content'] ?? 'Pas de réponse.';
}
}