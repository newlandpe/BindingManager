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

namespace newlandpe\BindingManager\Provider;

use poggit\libasynql\DataConnector;

class SqliteProvider extends AbstractDataProvider {

    public function __construct(DataConnector $db) {
        parent::__construct($db);
        $this->db->executeGeneric("binding.init.bindings");
        $this->db->executeGeneric("binding.init.temporary_codes");
        $this->db->executeGeneric("binding.init.idx_temp_telegram_id");
        $this->db->executeGeneric("binding.init.idx_temp_player_name");
        $this->db->executeGeneric("binding.init.meta_data");
        $this->db->waitAll();
    }
}
