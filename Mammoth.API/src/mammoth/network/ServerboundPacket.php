<?php

declare(strict_types=1);

namespace mammoth\network;

interface ServerboundPacket {

    public function getPacketId(): int;

    /**
     * the packet body for the connected server's protocol, without the header
     */
    public function encodePayload(): string;
}
