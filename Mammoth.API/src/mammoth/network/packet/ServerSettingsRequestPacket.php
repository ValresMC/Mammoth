<?php

declare(strict_types=1);

namespace mammoth\network\packet;

use mammoth\network\ServerboundPacket;

final class ServerSettingsRequestPacket implements ServerboundPacket {

    public function getPacketId(): int {
        return 0x66;
    }

    public function encodePayload(): string {
        return '';
    }
}
