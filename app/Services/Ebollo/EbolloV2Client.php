<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */
declare(strict_types=1);

namespace App\Services\Ebollo;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Client pagopa-mbd-service v2 (@e.bollo 2.0): createMbdV2 + getPaymentReceiptsV2.
 *
 * - Base URL solo su host pagoPA ammessi (le subscription key non escono verso altri host).
 * - Subscription key primaria -> secondaria su 401/403.
 * - Timeout 5 s connessione + 15 s totali: sotto i 30 s del frontoffice, che altrimenti
 *   abbandonerebbe una creazione poi riuscita (NAV doppio al nuovo tentativo).
 * - Mai eccezioni di rete verso il chiamante, mai URL/corpi nei motivi d'errore.
 */
final class EbolloV2Client
{
    public const ALLOWED_HOSTS = ['api.platform.pagopa.it', 'api.uat.platform.pagopa.it'];
    private const BASE_PATH = '/pagopa-mbd-service';
    private const MAX_RECEIPT_BYTES = 5 * 1024 * 1024;

    private readonly string $baseUrl;
    /** @var list<string> */
    private readonly array $keys;
    private readonly ClientInterface $http;

    /** @param list<string> $subscriptionKeys */
    public function __construct(string $baseUrl, array $subscriptionKeys, ?ClientInterface $http = null)
    {
        $normalized = self::normalizeBaseUrl($baseUrl);
        if ($normalized === null) {
            throw new \InvalidArgumentException('Base URL @e.bollo non ammesso (https su ' . implode(' o ', self::ALLOWED_HOSTS) . ').');
        }
        $keys = array_values(array_unique(array_filter(
            array_map(static fn ($k): string => trim((string)$k), $subscriptionKeys),
            static fn (string $k): bool => $k !== ''
        )));
        if ($keys === []) {
            throw new \InvalidArgumentException('Subscription key @e.bollo mancante.');
        }
        $this->baseUrl = $normalized;
        $this->keys = $keys;
        $this->http = $http ?? new Client([
            'connect_timeout' => 5,
            'timeout' => 15,
            'allow_redirects' => false,
            'http_errors' => false,
        ]);
    }

    /**
     * Normalizza il base URL configurato a `https://<host>/pagopa-mbd-service/v2`; accetta anche
     * il vecchio valore `/v1`, solo l'host, o il path senza versione. null = non ammesso.
     */
    public static function normalizeBaseUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string)($p['scheme'] ?? '')) !== 'https'
            || isset($p['user']) || isset($p['pass']) || isset($p['port']) || isset($p['query']) || isset($p['fragment'])) {
            return null;
        }
        $host = strtolower((string)($p['host'] ?? ''));
        if (!in_array($host, self::ALLOWED_HOSTS, true)) {
            return null;
        }
        $path = rtrim((string)($p['path'] ?? ''), '/');
        $path = (string)preg_replace('#/v\d+$#', '', $path);
        if ($path === '') {
            $path = self::BASE_PATH;
        }
        return 'https://' . $host . $path . '/v2';
    }

    /** @param array<string,mixed> $body vedi EbolloV2Payload::build */
    public function create(string $organizationFiscalCode, array $body): EbolloV2Result
    {
        $r = $this->send('POST', '/organizations/' . rawurlencode(self::orgCf($organizationFiscalCode)) . '/mbd', $body);
        if ($r instanceof EbolloV2Result) {
            return $r;
        }
        [$status, $json] = $r;
        if ($status === 200) {
            $nav = trim((string)($json['nav'] ?? ''));
            $redirect = trim((string)($json['checkoutRedirectUrl'] ?? ''));
            if (preg_match('/^\d{18}$/', $nav) === 1 && $redirect !== '') {
                return new EbolloV2Result(true, 200, '', $redirect, $nav);
            }
            return new EbolloV2Result(false, 200, 'Risposta senza nav/checkoutRedirectUrl');
        }
        return new EbolloV2Result(false, $status, self::title($json));
    }

    public function receipt(string $organizationFiscalCode, string $nav): EbolloV2Result
    {
        if (preg_match('/^\d{18}$/', $nav) !== 1) {
            throw new \InvalidArgumentException('NAV non valido.');
        }
        $r = $this->send('GET', '/organizations/' . rawurlencode(self::orgCf($organizationFiscalCode)) . '/noticeNumbers/' . $nav . '/mbd', null);
        if ($r instanceof EbolloV2Result) {
            return $r;
        }
        [$status, $json] = $r;
        if ($status !== 200) {
            return new EbolloV2Result(false, $status, self::title($json));
        }
        $content = $json['content'] ?? null;
        $first = is_array($content) ? ($content[0] ?? null) : null;
        if (!is_string($first) || $first === '' || strlen($first) > self::MAX_RECEIPT_BYTES * 4 / 3 + 4) {
            return new EbolloV2Result(false, 200, 'Ricevuta assente o troppo grande');
        }
        $bytes = base64_decode($first, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_RECEIPT_BYTES) {
            return new EbolloV2Result(false, 200, 'Ricevuta non decodificabile');
        }
        return new EbolloV2Result(true, 200, '', '', $nav, $bytes);
    }

    /**
     * @param array<string,mixed>|null $body
     * @return EbolloV2Result|array{0:int,1:array<string,mixed>} errore di rete, oppure [status, json]
     */
    private function send(string $method, string $path, ?array $body): EbolloV2Result|array
    {
        $status = 0;
        $json = [];
        foreach ($this->keys as $key) {
            $options = [
                'http_errors' => false,
                'allow_redirects' => false,
                'headers' => [
                    'Accept' => 'application/json',
                    'Ocp-Apim-Subscription-Key' => $key,
                    'X-Request-Id' => bin2hex(random_bytes(16)),
                ],
            ];
            if ($body !== null) {
                $options['json'] = $body;
            }
            try {
                $resp = $this->http->request($method, $this->baseUrl . $path, $options);
            } catch (GuzzleException $e) {
                return new EbolloV2Result(false, 0, '', '', '', null, (new \ReflectionClass($e))->getShortName());
            }
            $status = $resp->getStatusCode();
            $decoded = json_decode((string)$resp->getBody(), true);
            $json = is_array($decoded) ? $decoded : [];
            if ($status !== 401 && $status !== 403) {
                break;
            }
        }
        return [$status, $json];
    }

    /** @param array<string,mixed> $json */
    private static function title(array $json): string
    {
        $t = $json['title'] ?? '';
        return is_string($t) ? mb_substr(trim((string)preg_replace('/[\x00-\x1f]/', ' ', $t)), 0, 120) : '';
    }

    private static function orgCf(string $cf): string
    {
        $cf = trim($cf);
        if (preg_match('/^\d{11}$/', $cf) !== 1) {
            throw new \InvalidArgumentException('Codice fiscale ente non valido.');
        }
        return $cf;
    }
}
