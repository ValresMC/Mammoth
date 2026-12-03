<?php

declare(strict_types=1);

namespace mammoth\network;

use mammoth\native;
use mammoth\utils\Binary;

final class NetworkSession {

    public function sendPacket(ServerboundPacket $packet): bool {
        $id = $packet->getPacketId();
        if ($id < 0 || $id > 0x3FF) {
            throw new \InvalidArgumentException('a Bedrock packet id must fit in 10 bits');
        }

        return $this->sendRawPacket(Binary::packet($id, $packet->encodePayload()));
    }

    /**
     * the buffer starts with the header varint; true means the client send function ran
     */
    public function sendRawPacket(string $buffer): bool {
        return $buffer !== '' && native\in_world() && native\send_packet($buffer);
    }
}
