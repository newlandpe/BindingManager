<?php

/*
 *
 *  ____  _           _ _             __  __
 * | __ )(_)_ __   __| (_)_ __   __ _|  \/  | __ _ _ __   __ _  __ _  ___ _ __
 * |  _ \| | '_ \ / _` | | '_ \ / _` | |\/| |/ _` | '_ \ / _` |/ _` |/ _ \ '__|
 * | |_) | | | | | (_| | | | | | (_| | |  | | (_| | | | | (_| | (_| |  __/ |
 * |____/|_|_| |_|\__,_|_|_| |_|\__, |_|  |_|\__,_|_| |_|\__,_|\__, |\___|_|
 *                              |___/                          |___/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the CSSM Unlimited License v2.0.
 *
 * This license permits unlimited use, modification, and distribution
 * for any purpose while maintaining authorship attribution.
 *
 * The software is provided "as is" without warranty of any kind.
 *
 * @author Sergiy Chernega
 * @link https://chernega.eu.org/
 *
 *
 */

declare(strict_types=1);

namespace newlandpe\BindingManager\Telegram;

use newlandpe\BindingManager\Command\CommandContext;
use newlandpe\BindingManager\Factory\KeyboardFactory;
use newlandpe\BindingManager\Handler\CallbackQueryHandler;
use newlandpe\BindingManager\Handler\CommandHandler;
use newlandpe\BindingManager\LanguageManager;
use newlandpe\BindingManager\Provider\DataProviderInterface;
use newlandpe\BindingManager\Service\OffsetManager;
use newlandpe\BindingManager\Service\UserStateManager;
use pocketmine\Server;
use pocketmine\utils\Config;

class TelegramBot {

    private string $token;
    private string $username = '';
    private int $id = 0;
    private ?CommandHandler $commandHandler = null;
    private ?CallbackQueryHandler $callbackQueryHandler = null;
    private Config $config;
    private OffsetManager $offsetManager;
    private UserStateManager $userStateManager;
    private bool $polling = false;

    public function __construct(
        string $token,
        Config $config,
        KeyboardFactory $keyboardFactory,
        OffsetManager $offsetManager,
        UserStateManager $userStateManager
    ) {
        unset($keyboardFactory);
        $this->token = $token;
        $this->config = $config;
        $this->offsetManager = $offsetManager;
        $this->userStateManager = $userStateManager;
    }

    public function setCommandHandler(CommandHandler $commandHandler): void {
        $this->commandHandler = $commandHandler;
    }

    public function setCallbackQueryHandler(CallbackQueryHandler $callbackQueryHandler): void {
        $this->callbackQueryHandler = $callbackQueryHandler;
    }

    public function initialize(): bool {
        $url = 'https://api.telegram.org/bot' . $this->token . '/getMe';
        $ch = curl_init();
        if ($ch === false) {
            return false;
        }

        $curlOptions = $this->buildBaseCurlOptions($url, 10);
        curl_setopt_array($ch, $curlOptions);
        $response = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false || !is_string($response)) {
            if ($error !== '') {
                Server::getInstance()->getLogger()->error("[BindingManager] Failed to reach Telegram API: " . $error);
            }
            return false;
        }

        $data = json_decode($response, true);
        if (
            is_array($data)
            && ($data['ok'] ?? false) === true
            && is_array($data['result'] ?? null)
            && isset($data['result']['username'], $data['result']['id'])
            && is_string($data['result']['username'])
        ) {
            $this->username = $data['result']['username'];
            $this->id = (int)$data['result']['id'];
            return true;
        }

        return false;
    }

    public function getUsername(): string {
        return $this->username;
    }

    public function getId(): int {
        return $this->id;
    }

    public function getCommandHandler(): ?CommandHandler {
        return $this->commandHandler;
    }

    /**
     * @param array<string, mixed> $update
     */
    public function processUpdate(array $update, LanguageManager $lang, DataProviderInterface $dataProvider): void {
        if (isset($update['message']) && is_array($update['message'])) {
            /** @var array<string, mixed> $message */
            $message = $update['message'];
            $chatId = (int)(is_array($message['chat'] ?? null) ? ($message['chat']['id'] ?? 0) : 0);
            $fromId = (int)(is_array($message['from'] ?? null) ? ($message['from']['id'] ?? 0) : 0);
            $text = $message['text'] ?? null;

            if ($fromId !== 0 && is_string($text)) {
                $this->userStateManager->getUserState($fromId, function (?string $state) use ($fromId, $chatId, $text, $message, $lang, $dataProvider): void {
                    if ($state === 'awaiting_nickname') {
                        if (strtolower($text) === '/cancel') {
                            $this->userStateManager->setUserState($fromId, null);
                            if ($chatId !== 0) {
                                $this->sendMessage($chatId, $lang->get("telegram-binding-cancelled"));
                            }
                            return;
                        }
                        $this->userStateManager->setUserState($fromId, null);
                        $command = $this->commandHandler?->findCommand('binding');
                        if ($command !== null) {
                            $command->execute(new CommandContext($message, [$text]));
                        }
                        return;
                    }

                    if ($state === 'awaiting_unbind_confirm' && strtolower($text) === '/cancel') {
                        $this->userStateManager->setUserState($fromId, null);
                        if ($chatId !== 0) {
                            $this->sendMessage($chatId, $lang->get("telegram-unbind-cancelled"));
                        }
                        return;
                    }

                    $this->commandHandler?->handle($message, $lang, $dataProvider);
                });
                return;
            }

            $this->commandHandler?->handle($message, $lang, $dataProvider);
        } elseif (isset($update['callback_query']) && is_array($update['callback_query'])) {
            /** @var array<string, mixed> $callbackQuery */
            $callbackQuery = $update['callback_query'];
            $this->callbackQueryHandler?->handle($callbackQuery);
        }
    }

    /**
     * @param int $chatId
     * @param string $text
     * @param array<string, mixed>|null $replyMarkup
     * @param (callable(?int): void)|null $callback
     */
    public function sendMessage(int $chatId, string $text, ?array $replyMarkup = null, ?callable $callback = null): void {
        $params = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        if ($replyMarkup !== null) {
            $encoded = json_encode($replyMarkup);
            if ($encoded !== false) {
                $params['reply_markup'] = $encoded;
            }
        }
        $this->request('sendMessage', $params, function (mixed $response) use ($callback): void {
            $messageId = null;
            if (is_string($response)) {
                $data = json_decode($response, true);
                if (
                    is_array($data)
                    && ($data['ok'] ?? false) === true
                    && is_array($data['result'] ?? null)
                    && isset($data['result']['message_id'])
                ) {
                    $messageId = (int)$data['result']['message_id'];
                } elseif (is_array($data) && isset($data['description']) && is_string($data['description'])) {
                    Server::getInstance()->getLogger()->error("[BindingManager] sendMessage API error: " . $data['description']);
                }
            }
            if ($callback !== null) {
                $callback($messageId);
            }
        });
    }

    /**
     * @param int $chatId
     * @param int $messageId
     * @param string $text
     * @param array<string, mixed>|null $replyMarkup
     */
    public function editMessageText(int $chatId, int $messageId, string $text, ?array $replyMarkup = null): void {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        if ($replyMarkup !== null) {
            $encoded = json_encode($replyMarkup);
            if ($encoded !== false) {
                $params['reply_markup'] = $encoded;
            }
        }
        $this->request('editMessageText', $params);
    }

    /**
     * @param int $chatId
     * @param int $messageId
     * @param array<string, mixed> $replyMarkup
     */
    public function editMessageReplyMarkup(int $chatId, int $messageId, array $replyMarkup): void {
        $encoded = json_encode($replyMarkup);
        if ($encoded === false) {
            return;
        }
        $this->request('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => $encoded
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function request(string $method, array $params = [], ?callable $callback = null): void {
        $url = 'https://api.telegram.org/bot' . $this->token . '/' . $method;
        $ch = curl_init();
        if ($ch === false) {
            Server::getInstance()->getLogger()->error("[BindingManager] Failed to initialize cURL");
            if ($callback !== null) {
                $callback(null);
            }
            return;
        }

        $curlOptions = $this->buildBaseCurlOptions($url, $method === 'getUpdates' ? 35 : 10);
        $curlOptions[CURLOPT_POSTFIELDS] = $params;

        curl_setopt_array($ch, $curlOptions);
        AsyncRequestManager::getInstance()->addRequest($ch, $callback);
    }

    /**
     * @param callable(array<int, mixed>): void $callback
     */
    public function getUpdates(callable $callback): void {
        $this->offsetManager->getOffset(function (int $offset) use ($callback): void {
            if (!$this->polling) {
                return;
            }
            $params = [
                'offset' => $offset,
                'timeout' => 30,
                'allowed_updates' => json_encode(['message', 'callback_query'])
            ];
            $this->request('getUpdates', $params, function (mixed $response) use ($callback): void {
                if (!$this->polling) {
                    return;
                }
                if (!is_string($response)) {
                    $callback([]);
                    return;
                }
                $data = json_decode($response, true);
                if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                    Server::getInstance()->getLogger()->error("[BindingManager] getUpdates JSON decode error: " . json_last_error_msg());
                    $callback([]);
                    return;
                }
                if (($data['ok'] ?? false) === true && is_array($data['result'] ?? null)) {
                    $callback($data['result']);
                    return;
                }
                if (isset($data['description']) && is_string($data['description'])) {
                    Server::getInstance()->getLogger()->error("[BindingManager] getUpdates error: " . $data['description']);
                }
                $callback([]);
            });
        });
    }

    public function startPolling(LanguageManager $lang, DataProviderInterface $dataProvider): void {
        if ($this->polling) {
            return;
        }
        $this->polling = true;
        $this->pollNext($lang, $dataProvider);
    }

    public function stopPolling(): void {
        $this->polling = false;
    }

    private function pollNext(LanguageManager $lang, DataProviderInterface $dataProvider): void {
        if (!$this->polling) {
            return;
        }
        $this->getUpdates(function (array $updates) use ($lang, $dataProvider): void {
            foreach ($updates as $update) {
                if (!is_array($update)) {
                    continue;
                }
                if (isset($update['update_id'])) {
                    $this->offsetManager->setOffset(((int)$update['update_id']) + 1);
                }
                /** @var array<string, mixed> $update */
                $this->processUpdate($update, $lang, $dataProvider);
            }
            $this->pollNext($lang, $dataProvider);
        });
    }

    /**
     * @return array<int, mixed>
     */
    private function buildBaseCurlOptions(string $url, int $timeout): array {
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout
        ];

        $forceResolveHosts = $this->config->getNested("network.force-resolve-hosts", []);
        if (is_array($forceResolveHosts) && count($forceResolveHosts) > 0) {
            $resolveArray = [];
            foreach ($forceResolveHosts as $host => $ip) {
                if (is_string($host) && is_string($ip)) {
                    $resolveArray[] = "{$host}:443:{$ip}";
                }
            }
            if (count($resolveArray) > 0) {
                $options[CURLOPT_RESOLVE] = $resolveArray;
            }
        }

        $customCaBundle = $this->config->getNested("network.custom-ca-bundle", "");
        if (is_string($customCaBundle) && $customCaBundle !== '') {
            $options[CURLOPT_CAINFO] = $customCaBundle;
        }

        return $options;
    }
}
