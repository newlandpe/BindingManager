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

namespace newlandpe\BindingManager\Handler;

use ChernegaSergiy\XAuth\Main as XAuthMain;
use newlandpe\BindingManager\Command\CommandContext;
use newlandpe\BindingManager\Factory\KeyboardFactory;
use newlandpe\BindingManager\LanguageManager;
use newlandpe\BindingManager\Main;
use newlandpe\BindingManager\Service\BindingService;
use newlandpe\BindingManager\Service\TwoFactorAuthService;
use newlandpe\BindingManager\Service\UserStateManager;
use newlandpe\BindingManager\Telegram\TelegramBot;
use newlandpe\BindingManager\Util\ServiceContainer;
use pocketmine\Server;

class CallbackQueryHandler {

    private ServiceContainer $container;

    public function __construct(ServiceContainer $container) {
        $this->container = $container;
    }

    /**
     * @param array<string, mixed> $callbackQuery
     */
    public function handle(array $callbackQuery): void {
        $message = is_array($callbackQuery['message'] ?? null) ? $callbackQuery['message'] : null;
        if ($message === null) {
            return;
        }

        $bot = $this->container->get(TelegramBot::class);
        $lang = $this->container->get(LanguageManager::class);

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        if (($chat['type'] ?? 'private') !== 'private') {
            $bot->request('answerCallbackQuery', [
                'callback_query_id' => $callbackQuery['id'] ?? '',
                'text' => $lang->get("telegram-command-private-only"),
                'show_alert' => true
            ]);
            return;
        }

        $from = is_array($callbackQuery['from'] ?? null) ? $callbackQuery['from'] : [];
        $fromId = (int)($from['id'] ?? 0);
        if ($fromId === 0) {
            return;
        }

        $data = $callbackQuery['data'] ?? null;
        if (!is_string($data)) {
            return;
        }

        $explodedData = explode(':', $data);
        $menu = $explodedData[0];
        $action = $explodedData[1] ?? '';
        $playerName = $explodedData[2] ?? '';

        $bot->request('answerCallbackQuery', ['callback_query_id' => $callbackQuery['id'] ?? '']);

        $context = new CommandContext($message, [], $callbackQuery);

        switch ($menu) {
            case 'menu':
                $this->handleMainMenu($context, $action, $fromId);
                break;
            case 'binding':
                $this->handleBindingMenu($context, $action, $fromId);
                break;
            case 'unbind':
                $this->handleUnbindMenu($context, $action, $fromId);
                break;
            case 'account':
                $this->handleAccountMenu($context, $action, $fromId, $playerName);
                break;
            case '2fa':
                $this->handle2FAMenu($context, $action, $playerName);
                break;
        }
    }

    private function handleMainMenu(CommandContext $context, string $action, int $fromId): void {
        $chatId = (int)(is_array($context->message['chat'] ?? null) ? ($context->message['chat']['id'] ?? 0) : 0);
        $messageId = (int)($context->message['message_id'] ?? 0);
        $bot = $this->container->get(TelegramBot::class);
        $lang = $this->container->get(LanguageManager::class);
        $keyboardFactory = $this->container->get(KeyboardFactory::class);
        $bindingService = $this->container->get(BindingService::class);

        switch ($action) {
            case 'help':
                $bot->sendMessage($chatId, $lang->get('telegram-help'));
                break;
            case 'start':
                $this->handleMainMenu($context, 'binding', $fromId);
                break;
            case 'initial':
                $keyboard = $keyboardFactory->createInitialMenu();
                $bot->editMessageText($chatId, $messageId, $lang->get('telegram-binding-menu-message'), $keyboard);
                break;
            case 'binding':
                $bindingService->getBoundPlayerNames($fromId, function (array $playerNames) use ($bot, $keyboardFactory, $lang, $chatId, $messageId): void {
                    $keyboard = $keyboardFactory->createAccountListMenu($playerNames);
                    $text = empty($playerNames)
                        ? $lang->get('telegram-no-accounts-bound')
                        : $lang->get('telegram-select-account');
                    $bot->editMessageText($chatId, $messageId, $text, $keyboard);
                });
                break;
        }
    }

    private function handleBindingMenu(CommandContext $context, string $action, int $fromId): void {
        $chatId = (int)(is_array($context->message['chat'] ?? null) ? ($context->message['chat']['id'] ?? 0) : 0);
        $messageId = (int)($context->message['message_id'] ?? 0);
        $bot = $this->container->get(TelegramBot::class);
        $lang = $this->container->get(LanguageManager::class);

        switch ($action) {
            case 'bind':
                $this->container->get(UserStateManager::class)->setUserState($fromId, 'awaiting_nickname');
                $bot->sendMessage($chatId, $lang->get('telegram-enter-nickname'));
                break;
            case 'cancel':
                $this->container->get(UserStateManager::class)->setUserState($fromId, null);
                $data = $context->callbackQuery['data'] ?? '';
                if (is_string($data)) {
                    $explodedData = explode(':', $data);
                    $code = $explodedData[2] ?? '';
                    if ($code !== '') {
                        $this->container->get(BindingService::class)->deleteTemporaryBinding($code);
                    }
                }
                if ($messageId !== 0) {
                    $bot->editMessageText($chatId, $messageId, $lang->get('telegram-binding-cancelled'));
                } else {
                    $bot->sendMessage($chatId, $lang->get('telegram-binding-cancelled'));
                }
                break;
        }
    }

    private function handleUnbindMenu(CommandContext $context, string $action, int $fromId): void {
        $chatId = (int)(is_array($context->message['chat'] ?? null) ? ($context->message['chat']['id'] ?? 0) : 0);
        $messageId = (int)($context->message['message_id'] ?? 0);
        $bot = $this->container->get(TelegramBot::class);
        $lang = $this->container->get(LanguageManager::class);

        if ($action === 'cancel') {
            $this->container->get(UserStateManager::class)->setUserState($fromId, null);
            if ($messageId !== 0) {
                $bot->editMessageText($chatId, $messageId, $lang->get('telegram-unbind-cancelled'));
            } else {
                $bot->sendMessage($chatId, $lang->get('telegram-unbind-cancelled'));
            }
        }
    }

    private function handleAccountMenu(CommandContext $context, string $action, int $fromId, string $playerName): void {
        $chatId = (int)(is_array($context->message['chat'] ?? null) ? ($context->message['chat']['id'] ?? 0) : 0);
        $messageId = (int)($context->message['message_id'] ?? 0);
        $bot = $this->container->get(TelegramBot::class);
        $lang = $this->container->get(LanguageManager::class);
        $keyboardFactory = $this->container->get(KeyboardFactory::class);
        $bindingService = $this->container->get(BindingService::class);
        $twoFactorAuthService = $this->container->get(TwoFactorAuthService::class);
        $twoFaAvailable = $this->container->get(Main::class)->isTwoFactorAvailable();

        $bindingService->getBoundPlayerNames($fromId, function (array $boundPlayerNames) use (
            $action,
            $playerName,
            $chatId,
            $messageId,
            $context,
            $bot,
            $lang,
            $keyboardFactory,
            $bindingService,
            $twoFactorAuthService,
            $twoFaAvailable
        ): void {
            if (!in_array(strtolower($playerName), array_map('strtolower', $boundPlayerNames), true)) {
                $bot->sendMessage($chatId, $lang->get('telegram-account-not-found'));
                return;
            }

            switch ($action) {
                case 'select':
                    $bindingService->areNotificationsEnabled($playerName, function (bool $notificationsEnabled) use (
                        $twoFactorAuthService,
                        $twoFaAvailable,
                        $keyboardFactory,
                        $bot,
                        $lang,
                        $playerName,
                        $chatId,
                        $messageId
                    ): void {
                        if (!$twoFaAvailable) {
                            $keyboard = $keyboardFactory->createAccountManagementMenu($playerName, $notificationsEnabled, false, false);
                            $bot->editMessageText($chatId, $messageId, $lang->get('telegram-manage-account', ['player' => $playerName]), $keyboard);
                            return;
                        }
                        $twoFactorAuthService->get2FAStatus($playerName, function (bool $twoFaEnabled) use (
                            $keyboardFactory,
                            $bot,
                            $lang,
                            $playerName,
                            $chatId,
                            $messageId,
                            $notificationsEnabled
                        ): void {
                            $keyboard = $keyboardFactory->createAccountManagementMenu($playerName, $notificationsEnabled, $twoFaEnabled, true);
                            $bot->editMessageText($chatId, $messageId, $lang->get('telegram-manage-account', ['player' => $playerName]), $keyboard);
                        });
                    });
                    break;
                case 'info':
                    $command = $bot->getCommandHandler()?->findCommand('myinfo');
                    if ($command !== null) {
                        $context->setArgs([$playerName]);
                        $command->execute($context);
                    }
                    break;
                case 'notifications':
                    $bindingService->toggleNotifications($playerName, function (bool $isEnabled) use (
                        $twoFactorAuthService,
                        $twoFaAvailable,
                        $keyboardFactory,
                        $bot,
                        $lang,
                        $playerName,
                        $chatId,
                        $messageId
                    ): void {
                        $status = $isEnabled ? 'enabled' : 'disabled';
                        $bot->sendMessage($chatId, $lang->get("telegram-notifications-status-changed-{$status}", ['player' => $playerName]));
                        if (!$twoFaAvailable) {
                            $keyboard = $keyboardFactory->createAccountManagementMenu($playerName, $isEnabled, false, false);
                            $bot->editMessageReplyMarkup($chatId, $messageId, $keyboard);
                            return;
                        }
                        $twoFactorAuthService->get2FAStatus($playerName, function (bool $twoFaEnabled) use (
                            $keyboardFactory,
                            $bot,
                            $playerName,
                            $chatId,
                            $messageId,
                            $isEnabled
                        ): void {
                            $keyboard = $keyboardFactory->createAccountManagementMenu($playerName, $isEnabled, $twoFaEnabled, true);
                            $bot->editMessageReplyMarkup($chatId, $messageId, $keyboard);
                        });
                    });
                    break;
                case '2fa':
                    if (!$twoFaAvailable) {
                        $bot->sendMessage($chatId, $lang->get('2fa-unavailable'));
                        return;
                    }
                    $twoFactorAuthService->toggle2FA($playerName, function (bool $isEnabled) use (
                        $bindingService,
                        $keyboardFactory,
                        $bot,
                        $lang,
                        $playerName,
                        $chatId,
                        $messageId
                    ): void {
                        $status = $isEnabled ? 'enabled' : 'disabled';
                        $bot->sendMessage($chatId, $lang->get("2fa-status-{$status}", ['player' => $playerName]));
                        $bindingService->areNotificationsEnabled($playerName, function (bool $notificationsEnabled) use (
                            $keyboardFactory,
                            $bot,
                            $playerName,
                            $chatId,
                            $messageId,
                            $isEnabled
                        ): void {
                            $keyboard = $keyboardFactory->createAccountManagementMenu($playerName, $notificationsEnabled, $isEnabled, true);
                            $bot->editMessageReplyMarkup($chatId, $messageId, $keyboard);
                        });
                    });
                    break;
                case 'unbind':
                    $command = $bot->getCommandHandler()?->findCommand('unbind');
                    if ($command !== null) {
                        $context->setArgs([$playerName]);
                        $command->execute($context);
                    }
                    break;
            }
        });
    }

    private function handle2FAMenu(CommandContext $context, string $action, string $playerName): void {
        $player = $this->container->get(Server::class)->getPlayerExact($playerName);
        if ($player === null) {
            return;
        }

        $twoFactorAuthService = $this->container->get(TwoFactorAuthService::class);
        $lang = $this->container->get(LanguageManager::class);
        $bot = $this->container->get(TelegramBot::class);

        $data = $context->callbackQuery['data'] ?? '';
        $explodedData = is_string($data) ? explode(':', $data) : [];
        $code = $explodedData[3] ?? '';

        $request = $twoFactorAuthService->getRequest($playerName);

        $chatId = (int)(is_array($context->message['chat'] ?? null) ? ($context->message['chat']['id'] ?? 0) : 0);
        $messageId = (int)($context->message['message_id'] ?? 0);

        if ($request === null || $request['code'] !== $code) {
            if ($chatId !== 0 && $messageId !== 0) {
                $bot->editMessageText($chatId, $messageId, $lang->get("2fa-login-invalid-code"));
            }
            return;
        }

        $twoFactorAuthService->removeRequest($playerName);

        if ($action === 'confirm') {
            $player->sendMessage($lang->get("2fa-login-confirmed"));
            if ($this->container->get(Main::class)->isTwoFactorAvailable()) {
                XAuthMain::getInstance()?->getApi()?->completeAuthenticationStep($player, "binding_manager_2fa");
            }
        } elseif ($action === 'deny') {
            $player->kick($lang->get("2fa-login-denied"));
        }

        if ($chatId !== 0 && $messageId !== 0) {
            $bot->editMessageText($chatId, $messageId, $lang->get("2fa-selection-made"));
        }
    }
}
