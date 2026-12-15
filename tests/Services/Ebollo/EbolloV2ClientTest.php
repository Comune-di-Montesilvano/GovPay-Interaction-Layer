<?php
declare(strict_types=1);

namespace Tests\Services\Ebollo;

use App\Services\Ebollo\EbolloV2Client;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EbolloV2ClientTest extends TestCase
{
    /** @var list<array{request:\Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    /** @param list<mixed> $responses */
    private function client(array $responses, array $keys = ['k1', 'k2'], string $base = 'https://api.uat.platform.pagopa.it/pagopa-mbd-service/v2'): EbolloV2Client
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new EbolloV2Client($base, $keys, new Client(['handler' => $stack]));
    }

    public function testCreateOk(): void
    {
        $c = $this->client([new Response(200, [], json_encode([
            'checkoutRedirectUrl' => 'https://uat.checkout.pagopa.it/c/123',
            'mbdDownloadLink' => 'https://x',
            'nav' => '300996299640641032',
        ]))]);

        $r = $c->create('00193460680', ['paymentNotices' => [], 'returnUrls' => []]);

        self::assertTrue($r->ok);
        self::assertSame(200, $r->status);
        self::assertSame('300996299640641032', $r->nav);
        self::assertSame('https://uat.checkout.pagopa.it/c/123', $r->checkoutRedirectUrl);
        $req = $this->history[0]['request'];
        self::assertSame('POST', $req->getMethod());
        self::assertSame('https://api.uat.platform.pagopa.it/pagopa-mbd-service/v2/organizations/00193460680/mbd', (string)$req->getUri());
        self::assertSame('k1', $req->getHeaderLine('Ocp-Apim-Subscription-Key'));
    }

    public function testCreate200SenzaNavNonOk(): void
    {
        $c = $this->client([new Response(200, [], json_encode(['checkoutRedirectUrl' => 'https://checkout.pagopa.it/c/1']))]);
        $r = $c->create('00193460680', []);
        self::assertFalse($r->ok);
    }

    public function testCreate400ProblemJsonSoloTitle(): void
    {
        $c = $this->client([new Response(400, [], json_encode(['status' => 400, 'title' => 'Bad Request', 'detail' => 'debtor RSSMRA80A01H501U invalid']))]);
        $r = $c->create('00193460680', []);
        self::assertFalse($r->ok);
        self::assertSame(400, $r->status);
        self::assertSame('HTTP 400 Bad Request', $r->reason());
        self::assertStringNotContainsString('RSSMRA', $r->reason());
    }

    public function testCreate500ErrorUrlNonSeguito(): void
    {
        $c = $this->client([new Response(500, [], json_encode(['errorUrl' => 'https://evil.example/x']))]);
        $r = $c->create('00193460680', []);
        self::assertFalse($r->ok);
        self::assertSame('HTTP 500', $r->reason());
        self::assertSame('', $r->checkoutRedirectUrl);
    }

    public function test401PassaAllaChiaveSecondaria(): void
    {
        $c = $this->client([new Response(401), new Response(200, [], json_encode(['checkoutRedirectUrl' => 'https://checkout.pagopa.it/c/1', 'nav' => '300000000000000001']))]);
        $r = $c->create('00193460680', []);
        self::assertTrue($r->ok);
        self::assertCount(2, $this->history);
        self::assertSame('k2', $this->history[1]['request']->getHeaderLine('Ocp-Apim-Subscription-Key'));
    }

    public function testErroreDiReteNonLancia(): void
    {
        $c = $this->client([new ConnectException('cURL error 28 https://api...', new Request('POST', 'https://x'))]);
        $r = $c->create('00193460680', []);
        self::assertFalse($r->ok);
        self::assertSame(0, $r->status);
        self::assertSame('Errore di rete (ConnectException)', $r->reason());
    }

    public function testReceiptPagata(): void
    {
        $c = $this->client([new Response(200, [], json_encode(['content' => [base64_encode('<marca/>')]]))]);
        $r = $c->receipt('00193460680', '300000000000000001');
        self::assertTrue($r->ok);
        self::assertSame('<marca/>', $r->receipt);
        self::assertSame('https://api.uat.platform.pagopa.it/pagopa-mbd-service/v2/organizations/00193460680/noticeNumbers/300000000000000001/mbd', (string)$this->history[0]['request']->getUri());
    }

    public function testReceiptNonPagata404(): void
    {
        $c = $this->client([new Response(404, [], json_encode(['status' => 404, 'title' => 'Not Found']))]);
        $r = $c->receipt('00193460680', '300000000000000001');
        self::assertFalse($r->ok);
        self::assertTrue($r->notFound());
    }

    public function testReceiptBase64NonValido(): void
    {
        $c = $this->client([new Response(200, [], json_encode(['content' => ['%%%non-base64']]))]);
        $r = $c->receipt('00193460680', '300000000000000001');
        self::assertFalse($r->ok);
        self::assertSame(200, $r->status);
    }

    public function testReceiptNavNonValidoNessunaChiamata(): void
    {
        $c = $this->client([]);
        $this->expectException(\InvalidArgumentException::class);
        $c->receipt('00193460680', '../x');
    }

    /** @return iterable<string,array{0:string,1:string}> */
    public static function baseUrls(): iterable
    {
        yield 'v2' => ['https://api.platform.pagopa.it/pagopa-mbd-service/v2', 'https://api.platform.pagopa.it/pagopa-mbd-service/v2'];
        yield 'slash finale' => ['https://api.platform.pagopa.it/pagopa-mbd-service/v2/', 'https://api.platform.pagopa.it/pagopa-mbd-service/v2'];
        yield 'v1 vecchio placeholder' => ['https://api.platform.pagopa.it/pagopa-mbd-service/v1', 'https://api.platform.pagopa.it/pagopa-mbd-service/v2'];
        yield 'senza versione' => ['https://api.uat.platform.pagopa.it/pagopa-mbd-service', 'https://api.uat.platform.pagopa.it/pagopa-mbd-service/v2'];
        yield 'solo host' => ['https://api.platform.pagopa.it', 'https://api.platform.pagopa.it/pagopa-mbd-service/v2'];
    }

    #[DataProvider('baseUrls')]
    public function testNormalizzaBaseUrl(string $in, string $expected): void
    {
        self::assertSame($expected, EbolloV2Client::normalizeBaseUrl($in));
    }

    /** @return iterable<string,array{0:string}> */
    public static function baseUrlsNonAmmessi(): iterable
    {
        yield 'http' => ['http://api.platform.pagopa.it/pagopa-mbd-service/v2'];
        yield 'host estraneo' => ['https://evil.example/pagopa-mbd-service/v2'];
        yield 'suffisso ingannevole' => ['https://api.platform.pagopa.it.evil.example/x'];
        yield 'userinfo' => ['https://api.platform.pagopa.it@evil.example/x'];
        yield 'porta' => ['https://api.platform.pagopa.it:8443/pagopa-mbd-service/v2'];
        yield 'vuoto' => [''];
    }

    #[DataProvider('baseUrlsNonAmmessi')]
    public function testBaseUrlNonAmmesso(string $in): void
    {
        self::assertNull(EbolloV2Client::normalizeBaseUrl($in));
    }

    public function testCostruttoreRifiutaBaseUrlNonAmmesso(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new EbolloV2Client('https://evil.example', ['k']);
    }

    public function testCostruttoreRichiedeChiave(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new EbolloV2Client('https://api.platform.pagopa.it', ['', ' ']);
    }
}
