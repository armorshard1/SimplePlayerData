<?php

declare(strict_types=1);

namespace armorshard\simpleplayerdata;

use armorshard\xuidlib\XuidInterface;

final readonly class PlayerData {
    public function __construct(
        public XuidInterface $xuid,
        public string $username,
        public int $firstSeen,
        public int $lastSeen,
    ) {}
}
