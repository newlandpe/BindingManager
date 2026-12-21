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

namespace newlandpe\BindingManager\Steps;

use ChernegaSergiy\XAuth\Application\Auth\Pipeline\Steps\AuthenticationStep;
use ChernegaSergiy\XAuth\Main as XAuthMain;
use newlandpe\BindingManager\Main;
use newlandpe\BindingManager\Service\TwoFactorAuthService;
use pocketmine\player\Player;

class BindingManager2FAStep implements AuthenticationStep {

    public const STEP_ID = 'binding_manager_2fa';

    private Main $plugin;

    public function __construct(Main $plugin) {
        $this->plugin = $plugin;
    }

    public function getId(): string {
        return self::STEP_ID;
    }

    public function start(Player $player): void {
        /** @var TwoFactorAuthService $twoFactorAuthService */
        $twoFactorAuthService = $this->plugin->getContainer()->get(TwoFactorAuthService::class);
        $twoFactorAuthService->start2FAProcess($player);
    }

    public function complete(Player $player): void {
        $this->plugin->getLogger()->debug("BindingManager 2FA step completed for " . $player->getName());
        XAuthMain::getInstance()?->getApi()?->completeAuthenticationStep($player, $this->getId());
    }

    public function skip(Player $player): void {
        $this->plugin->getLogger()->debug("BindingManager 2FA step skipped for " . $player->getName());
        XAuthMain::getInstance()?->getApi()?->skipAuthenticationStep($player, $this->getId());
    }
}
