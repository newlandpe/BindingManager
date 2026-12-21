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

use CurlHandle;
use CurlMultiHandle;
use pocketmine\Server;

class AsyncRequestManager {

    private static ?self $instance = null;
    private CurlMultiHandle $multiHandle;
    /**
     * @var array<int, array{handle: CurlHandle, callback: ?callable}>
     */
    private array $requests = [];

    private function __construct() {
        $this->multiHandle = curl_multi_init();
    }

    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function addRequest(CurlHandle $ch, ?callable $callback = null): void {
        curl_multi_add_handle($this->multiHandle, $ch);
        $this->requests[spl_object_id($ch)] = ['handle' => $ch, 'callback' => $callback];
    }

    public function tick(): void {
        if (count($this->requests) === 0) {
            return;
        }

        do {
            $active = 0;
            $status = curl_multi_exec($this->multiHandle, $active);
        } while ($status === CURLM_CALL_MULTI_PERFORM);

        while (($done = curl_multi_info_read($this->multiHandle)) !== false) {
            $ch = $done['handle'] ?? null;
            if (!$ch instanceof CurlHandle) {
                continue;
            }
            $id = spl_object_id($ch);
            $requestInfo = $this->requests[$id] ?? null;
            if ($requestInfo === null) {
                curl_multi_remove_handle($this->multiHandle, $ch);
                curl_close($ch);
                continue;
            }

            $error = curl_errno($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $response = curl_multi_getcontent($ch);

            curl_multi_remove_handle($this->multiHandle, $ch);
            curl_close($ch);
            unset($this->requests[$id]);

            $callback = $requestInfo['callback'];
            if ($callback !== null) {
                if ($response === null || $response === "" || $error !== CURLE_OK || $httpCode !== 200) {
                    Server::getInstance()->getLogger()->debug("[BindingManager] cURL request failed with error {$error} and HTTP code {$httpCode}");
                    $callback(null);
                } else {
                    $callback($response);
                }
            }
        }
    }

    public function close(): void {
        foreach ($this->requests as $requestInfo) {
            curl_multi_remove_handle($this->multiHandle, $requestInfo['handle']);
            curl_close($requestInfo['handle']);
        }
        $this->requests = [];
        curl_multi_close($this->multiHandle);
        self::$instance = null;
    }
}
