<?php
declare(strict_types=1);

namespace Tests\Services\Ebollo;

use App\Services\Ebollo\PagopaRedirectGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PagopaRedirectGuardTest extends TestCase
{
    /** @return iterable<string,array{0:string,1:bool}> */
    public static function urls(): iterable
    {
        yield 'checkout prod' => ['https://checkout.pagopa.it/c/123', true];
        yield 'checkout uat' => ['https://uat.checkout.pagopa.it/c/abc?x=1', true];
        yield 'apex' => ['https://pagopa.it/', true];
        yield 'porta 443' => ['https://checkout.pagopa.it:443/c/1', true];
        yield 'http' => ['http://checkout.pagopa.it/c/1', false];
        yield 'suffisso senza punto' => ['https://evilpagopa.it/c/1', false];
        yield 'host prefisso' => ['https://pagopa.it.evil.com/c/1', false];
        yield 'userinfo' => ['https://checkout.pagopa.it@evil.com/c/1', false];
        yield 'user e pass' => ['https://a:b@checkout.pagopa.it/c/1', false];
        yield 'backslash' => ['https://evil.com\\@checkout.pagopa.it/', false];
        yield 'tab' => ["https://checkout.pagopa.it\t.evil.com/", false];
        yield 'porta altra' => ['https://checkout.pagopa.it:8443/c/1', false];
        yield 'dev doppio it' => ['https://dev.checkout.pagopa.it.it/c/123', false];
        yield 'protocol relative' => ['//checkout.pagopa.it/c/1', false];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'vuoto' => ['', false];
    }

    #[DataProvider('urls')]
    public function testIsAllowed(string $url, bool $expected): void
    {
        self::assertSame($expected, PagopaRedirectGuard::isAllowed($url));
    }
}
