<?php

declare(strict_types=1);

namespace mammoth\tests\network;

use mammoth\network\ServerboundPacket;
use mammoth\network\packet\ModalFormResponsePacket;
use mammoth\network\packet\RequestChunkRadiusPacket;
use mammoth\network\packet\ServerSettingsRequestPacket;
use mammoth\utils\Binary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServerboundPacketTest extends TestCase {

    /** @return iterable<string, array{ServerboundPacket, string}> */
    public static function wirePackets(): iterable {
        yield 'chunk radius' => [new RequestChunkRadiusPacket(8, 12), "\x45\x10\x0c"];
        yield 'multi-byte signed radius' => [new RequestChunkRadiusPacket(64, 255), "\x45\x80\x01\xff"];
        yield 'form response' => [ModalFormResponsePacket::respond(300, [true, 2]), "\x65\xac\x02\x01\x08[true,2]\x00"];
        yield 'form closed' => [ModalFormResponsePacket::cancel(1), "\x65\x01\x00\x01\x00"];
        yield 'form busy' => [ModalFormResponsePacket::cancel(1, ModalFormResponsePacket::USER_BUSY), "\x65\x01\x00\x01\x01"];
        yield 'settings request' => [new ServerSettingsRequestPacket(), "\x66"];
    }

    #[DataProvider('wirePackets')]
    public function testEncodesTheBedrockPacket(ServerboundPacket $packet, string $expected): void {
        self::assertSame($expected, Binary::packet($packet->getPacketId(), $packet->encodePayload()));
    }
}
