<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\BackgroundJob;

use OCA\IntegrationSignd\Service\TransferSync;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class DownloadFinishedJob extends TimedJob {
    public function __construct(ITimeFactory $time, private TransferSync $sync) {
        parent::__construct($time);
        // TransferSync applies the configured polling interval separately from queue retries.
        $this->setInterval(59);
        $this->setAllowParallelRuns(false);
    }

    protected function run(mixed $argument): void {
        $this->sync->run();
    }
}
