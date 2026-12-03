<?php

declare(strict_types=1);

namespace mammoth\network\packet;

use mammoth\network\ServerboundPacket;
use mammoth\utils\Binary;

final readonly class ModalFormResponsePacket implements ServerboundPacket {

    public const USER_CLOSED = 0;
    public const USER_BUSY = 1;

    private function __construct(private int $formId, private string|int $result) {
        if ($formId < 0 || $formId > 0xFFFFFFFF) {
            throw new \InvalidArgumentException('the form id must fit in an unsigned 32-bit integer');
        }
    }

    public static function respond(int $formId, bool|int|array $response): self {
        return new self($formId, json_encode($response, JSON_THROW_ON_ERROR));
    }

    public static function cancel(int $formId, int $reason = self::USER_CLOSED): self {
        if ($reason !== self::USER_CLOSED && $reason !== self::USER_BUSY) {
            throw new \InvalidArgumentException('unknown form cancel reason');
        }

        return new self($formId, $reason);
    }

    public function getPacketId(): int {
        return 0x65;
    }

    public function encodePayload(): string {
        $id = Binary::writeUnsignedVarInt($this->formId);
        // the optional json response and cancel reason each start with a presence byte
        if (is_int($this->result)) {
            return $id . "\x00\x01" . chr($this->result);
        }

        return $id . "\x01" . Binary::writeUnsignedVarInt(strlen($this->result)) . $this->result . "\x00";
    }
}
