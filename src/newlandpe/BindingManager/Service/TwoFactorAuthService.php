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
 * @author Serhii Cherneha
 * @link https://chernega.eu.org/
 *
 *
 */

declare(strict_types=1);

namespace newlandpe\BindingManager\Service;

use ChernegaSergiy\XAuth\Main as XAuthMain;
use Closure;
use newlandpe\BindingManager\LanguageManager;
use newlandpe\BindingManager\Main;
use newlandpe\BindingManager\Steps\BindingManager2FAStep;
use newlandpe\BindingManager\Telegram\TelegramBot;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\utils\Config;

class TwoFactorAuthService {

    private TelegramBot $bot;
    private LanguageManager $languageManager;
    private BindingService $bindingService;
    private Config $config;
    private Main $plugin;

    /** @var array<string, array{chat_id: int, message_id: int, code: string, expiry: int}> */
    private array $activeRequests = [];

    public function __construct(TelegramBot $bot, LanguageManager $languageManager, BindingService $bindingService, Config $config, Main $plugin) {
        $this->bot = $bot;
        $this->languageManager = $languageManager;
        $this->bindingService = $bindingService;
        $this->config = $config;
        $this->plugin = $plugin;
    }

    public function start2FAProcess(Player $player): void {
        $playerName = $player->getName();
        $this->bindingService->isTwoFactorEnabled($playerName, function (bool $isTwoFactorEnabled) use ($playerName): void {
            $player = Server::getInstance()->getPlayerExact($playerName);
            if ($player === null) {
                return;
            }
            if (!$isTwoFactorEnabled) {
                $this->skipStep($player);
                return;
            }

            $this->bindingService->getTelegramIdByPlayerName($playerName, function (?int $telegramId) use ($playerName): void {
                $player = Server::getInstance()->getPlayerExact($playerName);
                if ($player === null) {
                    return;
                }
                if ($telegramId === null) {
                    $this->skipStep($player);
                    return;
                }

                $code = $this->generateUniqueCode();
                $timeout = (int)$this->config->get('2fa-timeout-seconds', 120);
                $expiry = time() + $timeout;

                $keyboard = [
                    'inline_keyboard' => [
                        [
                            ['text' => $this->languageManager->get('2fa-keyboard-confirm'), 'callback_data' => '2fa:confirm:' . $playerName . ':' . $code],
                            ['text' => $this->languageManager->get('2fa-keyboard-deny'), 'callback_data' => '2fa:deny:' . $playerName . ':' . $code]
                        ]
                    ]
                ];

                $message = $this->languageManager->get('2fa-login-attempt', [
                    'player_name' => $playerName,
                    'ip' => $player->getNetworkSession()->getIp()
                ]);

                $this->bot->sendMessage($telegramId, $message, $keyboard, function (?int $messageId) use ($playerName, $telegramId, $code, $expiry): void {
                    $player = Server::getInstance()->getPlayerExact($playerName);
                    if ($player === null) {
                        return;
                    }
                    if ($messageId === null) {
                        $this->plugin->getLogger()->warning("Failed to send 2FA Telegram prompt for {$playerName}; skipping step.");
                        $this->skipStep($player);
                        return;
                    }

                    $this->addRequest($playerName, $telegramId, $messageId, $code, $expiry);
                    $player->sendMessage($this->languageManager->get('2fa-prompt'));
                });
            });
        });
    }

    private function skipStep(Player $player): void {
        if ($this->plugin->isTwoFactorAvailable()) {
            XAuthMain::getInstance()?->getApi()?->skipAuthenticationStep($player, BindingManager2FAStep::STEP_ID);
        }
    }

    public function addRequest(string $playerName, int $chatId, int $messageId, string $code, int $expiry): void {
        $this->activeRequests[strtolower($playerName)] = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'code' => $code,
            'expiry' => $expiry
        ];
    }

    /**
     * @return array{chat_id: int, message_id: int, code: string, expiry: int}|null
     */
    public function getRequest(string $playerName): ?array {
        $playerName = strtolower($playerName);
        if (isset($this->activeRequests[$playerName])) {
            $request = $this->activeRequests[$playerName];
            if (time() > $request['expiry']) {
                $this->removeRequest($playerName);
                return null;
            }
            return $request;
        }
        return null;
    }

    public function removeRequest(string $playerName): void {
        unset($this->activeRequests[strtolower($playerName)]);
    }

    /**
     * @return array<string, array{chat_id: int, message_id: int, code: string, expiry: int}>
     */
    public function getAllRequests(): array {
        return $this->activeRequests;
    }

    public function cleanupExpiredRequests(): void {
        foreach ($this->activeRequests as $playerName => $request) {
            if (time() > $request['expiry']) {
                $player = Server::getInstance()->getPlayerExact($playerName);
                if ($player !== null) {
                    $player->kick($this->languageManager->get("2fa-login-expired-kick", ["player_name" => $playerName]));
                }

                $this->bot->editMessageText(
                    $request['chat_id'],
                    $request['message_id'],
                    $this->languageManager->get("2fa-login-expired", ["player_name" => $playerName])
                );
                $this->removeRequest($playerName);
            }
        }
    }

    public function generateUniqueCode(): string {
        return bin2hex(random_bytes(4));
    }

    public function get2FAStatus(string $playerName, Closure $callback): void {
        $this->bindingService->isTwoFactorEnabled($playerName, $callback);
    }

    public function toggle2FA(string $playerName, Closure $callback): void {
        $this->bindingService->isTwoFactorEnabled($playerName, function (bool $currentStatus) use ($playerName, $callback): void {
            $newStatus = !$currentStatus;
            $this->bindingService->setTwoFactor($playerName, $newStatus);
            $callback($newStatus);
        });
    }
}
