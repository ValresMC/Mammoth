<?php

declare(strict_types=1);

namespace mammoth\network\packet;

use mammoth\network\ServerboundPacket;
use mammoth\utils\Binary;

final readonly class RequestChunkRadiusPacket implements ServerboundPacket {

    public function __construct(private int $radius, private int $maxRadius) {
        if ($radius < 1 || $radius > $maxRadius || $maxRadius > 255) {
            throw new \InvalidArgumentException('require 1 <= radius <= maxRadius <= 255');
        }
    }

    public function getPacketId(): int {
        return 0x45;
    }

    public function encodePayload(): string {
        // the radius is positive, so zigzag encoding just shifts it left
        return Binary::writeUnsignedVarInt($this->radius << 1) . chr($this->maxRadius);
    }
}
