<?php
declare(strict_types=1);

namespace Tests\Services\Ebollo;

use App\Services\Ebollo\EbolloV2Payload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EbolloV2PayloadTest extends TestCase
{
    private const HASH = 'n4bQgYhMfWWaL+qgxVrQFaO/TxsrC4Is0V1sFbDwCgg=';

    /** @return array<string,mixed> */
    private function input(array $over = []): array
    {
        return array_replace([
            'amountCents'   => 1600,
            'email'         => 'mario.rossi@example.org',
            'fullName'      => 'Mario Rossi',
            'subjectType'   => 'F',
            'fiscalCode'    => 'rssmra80a01h501u',
            'documentHash'  => self::HASH,
            'province'      => 'pe',
            'returnUrls'    => [
                'successUrl' => 'https://fo.example.org/bollo/esito?r=ok',
                'cancelUrl'  => 'https://fo.example.org/bollo/esito?r=cancel',
                'errorUrl'   => 'https://fo.example.org/bollo/esito?r=error',
                'waitingUrl' => 'https://fo.example.org/bollo/esito?r=waiting',
            ],
        ], $over);
    }

    public function testShapeEsattoCreateMbdRequestV2(): void
    {
        $body = EbolloV2Payload::build($this->input());

        self::assertSame([
            'paymentNotices' => [[
                'amount' => 1600,
                'debtor' => [
                    'email' => 'mario.rossi@example.org',
                    'fullName' => 'Mario Rossi',
                    'uniqueIdentifier' => ['type' => 'F', 'value' => 'RSSMRA80A01H501U'],
                ],
                'documentHash' => self::HASH,
                'province' => 'PE',
            ]],
            'returnUrls' => [
                'successUrl' => 'https://fo.example.org/bollo/esito?r=ok',
                'cancelUrl'  => 'https://fo.example.org/bollo/esito?r=cancel',
                'errorUrl'   => 'https://fo.example.org/bollo/esito?r=error',
                'waitingUrl' => 'https://fo.example.org/bollo/esito?r=waiting',
            ],
        ], $body);
        self::assertArrayNotHasKey('idCIService', $body);
    }

    public function testPersonaGiuridica(): void
    {
        $body = EbolloV2Payload::build($this->input(['subjectType' => 'G', 'fiscalCode' => '01234567890', 'fullName' => 'ACME SRL']));
        self::assertSame(['type' => 'G', 'value' => '01234567890'], $body['paymentNotices'][0]['debtor']['uniqueIdentifier']);
    }

    public function testFullNameTroncatoA140(): void
    {
        $body = EbolloV2Payload::build($this->input(['fullName' => str_repeat('À', 200)]));
        self::assertSame(140, mb_strlen($body['paymentNotices'][0]['debtor']['fullName']));
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function invalidi(): iterable
    {
        yield 'provincia 3 lettere' => [['province' => 'PES']];
        yield 'provincia numeri' => [['province' => '12']];
        yield 'hash vuoto' => [['documentHash' => '']];
        yield 'hash non base64 32 byte' => [['documentHash' => base64_encode('corto')]];
        yield 'email' => [['email' => 'non-una-mail']];
        yield 'nome vuoto' => [['fullName' => '  ']];
        yield 'importo zero' => [['amountCents' => 0]];
        yield 'tipo soggetto' => [['subjectType' => 'X']];
        yield 'cf vuoto' => [['fiscalCode' => '']];
        yield 'url http' => [['returnUrls' => ['successUrl' => 'http://x.it', 'cancelUrl' => 'https://x.it', 'errorUrl' => 'https://x.it', 'waitingUrl' => 'https://x.it']]];
        yield 'url mancante' => [['returnUrls' => ['successUrl' => 'https://x.it', 'cancelUrl' => 'https://x.it', 'errorUrl' => 'https://x.it']]];
    }

    #[DataProvider('invalidi')]
    public function testInputNonValidoLanciaEccezione(array $over): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EbolloV2Payload::build($this->input($over));
    }

    public function testHashDocumentoDaContenuto(): void
    {
        $h = EbolloV2Payload::documentHash('contenuto', 'Titolo');
        self::assertSame(base64_encode(hash('sha256', 'contenuto', true)), $h);
        self::assertSame($h, EbolloV2Payload::documentHash('contenuto', 'Altro titolo'));
    }

    public function testHashSenzaFileUnivoco(): void
    {
        $a = EbolloV2Payload::documentHash(null, 'Domanda');
        $b = EbolloV2Payload::documentHash(null, 'Domanda');
        self::assertNotSame($a, $b);
        self::assertSame(32, strlen((string)base64_decode($a, true)));
    }
}
