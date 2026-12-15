<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */
declare(strict_types=1);

namespace App\Services\Ebollo;

use App\Config\SettingsRepository;
use App\Database\EbolloRichiesteRepository;
use App\Logger;

/**
 * Flusso marca da bollo @e.bollo 2.0: creazione richiesta (limiti anti-abuso, createMbdV2),
 * verifica pagamento (getPaymentReceiptsV2) e manutenzione (scadenza locale, retention).
 *
 * Il token del link pubblico (64 hex) esiste in chiaro solo negli URL di ritorno: in DB c'e'
 * il suo sha256. Log: mai token, CF, email o corpi upstream.
 */
class EbolloService
{
    public const IMPORTO_CENT = 1600;
    public const MAX_PER_CF_GIORNO = 5;
    public const DEFAULT_GIORNI_VALIDITA = 15;
    public const DEFAULT_MAX_GIORNALIERE = 200;
    public const DEFAULT_RETENTION_MESI = 24;
    /** Validita' del link pubblico oltre la scadenza locale. */
    public const LINK_EXTRA_GIORNI = 90;
    /** Verifiche on-demand ravvicinate servono lo stato in DB. */
    public const MIN_SECONDS_BETWEEN_CHECKS = 60;

    /** @var \Closure(): EbolloV2Client */
    private \Closure $clientFactory;

    /**
     * @param (\Closure(): EbolloV2Client)|null $clientFactory default: da settings
     * @param (\Closure(): \DateTimeImmutable)|null $now
     */
    public function __construct(
        private readonly EbolloRichiesteRepository $repo,
        ?\Closure $clientFactory = null,
        private readonly ?\Closure $now = null
    ) {
        $this->clientFactory = $clientFactory ?? static fn (): EbolloV2Client => self::clientFromSettings();
    }

    // ── Configurazione ────────────────────────────────────────────────────────

    public static function isV2Mode(): bool
    {
        $mode = strtolower(trim((string)SettingsRepository::get('pagopa', 'ebollo_mode', 'legacy')));
        return in_array($mode, ['v2', '2.0', 'v2.0'], true);
    }

    /** Motivo per cui il client non e' configurabile, null se ok. */
    public static function configError(): ?string
    {
        if (EbolloV2Client::normalizeBaseUrl((string)SettingsRepository::get('pagopa', 'ebollo_base_url', '')) === null) {
            return 'Base URL @e.bollo mancante o non ammesso.';
        }
        if (self::subscriptionKeys() === []) {
            return 'Subscription key @e.bollo mancante.';
        }
        return null;
    }

    public static function clientFromSettings(): EbolloV2Client
    {
        return new EbolloV2Client((string)SettingsRepository::get('pagopa', 'ebollo_base_url', ''), self::subscriptionKeys());
    }

    /** @return list<string> primaria, secondaria (mai la key del Checkout) */
    private static function subscriptionKeys(): array
    {
        return array_values(array_filter([
            trim((string)SettingsRepository::get('pagopa', 'ebollo_subscription_key', '')),
            trim((string)SettingsRepository::get('pagopa', 'ebollo_subscription_key_secondary', '')),
        ], static fn (string $k): bool => $k !== ''));
    }

    public static function giorniValidita(): int
    {
        return self::intSetting('ebollo_giorni_validita', self::DEFAULT_GIORNI_VALIDITA, 1, 365);
    }

    public static function maxGiornaliere(): int
    {
        return self::intSetting('ebollo_max_giornaliere', self::DEFAULT_MAX_GIORNALIERE, 1, 100000);
    }

    public static function retentionMesi(): int
    {
        return self::intSetting('ebollo_retention_mesi', self::DEFAULT_RETENTION_MESI, 1, 240);
    }

    private static function intSetting(string $key, int $default, int $min, int $max): int
    {
        $raw = trim((string)SettingsRepository::get('pagopa', $key, ''));
        if ($raw === '' || preg_match('/^\d+$/', $raw) !== 1) {
            return $default;
        }
        return max($min, min($max, (int)$raw));
    }

    // ── Token ─────────────────────────────────────────────────────────────────

    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function isValidToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    // ── Creazione ─────────────────────────────────────────────────────────────

    /**
     * @param array{subjectType:string,fiscalCode:string,fullName:string,email:string,titolo:string,
     *   documentHash:string,province:string} $in
     * @return array{ok:bool,status:int,message:string,checkoutRedirectUrl?:string,token?:string}
     */
    public function create(array $in, ?string $cfSessione): array
    {
        $idDominio = trim((string)SettingsRepository::get('entity', 'id_dominio', ''));
        $foBase = rtrim(trim((string)SettingsRepository::get('frontoffice', 'public_base_url', '')), '/');
        if ($idDominio === '' || $foBase === '' || self::configError() !== null) {
            return ['ok' => false, 'status' => 503, 'message' => 'Servizio marca da bollo non configurato. Contatta l\'ente.'];
        }

        $cf = strtoupper((string)preg_replace('/\s+/', '', (string)($in['fiscalCode'] ?? '')));
        $titolo = trim((string)($in['titolo'] ?? ''));
        if ($titolo === '' || mb_strlen($titolo) > 200) {
            return ['ok' => false, 'status' => 422, 'message' => 'Descrizione del documento non valida.'];
        }

        $today = $this->now()->setTime(0, 0);
        if ($this->repo->countCreatedSince($today) >= self::maxGiornaliere()) {
            Logger::getInstance()->warning('ebollo: tetto giornaliero richieste raggiunto');
            return ['ok' => false, 'status' => 429, 'message' => 'Il servizio ha raggiunto il numero massimo di richieste per oggi. Riprova domani.'];
        }
        if ($this->repo->countCreatedSince($today, $cf) >= self::MAX_PER_CF_GIORNO) {
            return ['ok' => false, 'status' => 429, 'message' => 'Hai raggiunto il numero massimo di marche da bollo per oggi per questo codice fiscale.'];
        }

        $token = self::newToken();
        $returnBase = $foBase . '/bollo/esito?t=' . $token . '&r=';
        try {
            $body = EbolloV2Payload::build([
                'amountCents' => self::IMPORTO_CENT,
                'email' => (string)($in['email'] ?? ''),
                'fullName' => (string)($in['fullName'] ?? ''),
                'subjectType' => (string)($in['subjectType'] ?? ''),
                'fiscalCode' => $cf,
                'documentHash' => (string)($in['documentHash'] ?? ''),
                'province' => (string)($in['province'] ?? ''),
                'returnUrls' => [
                    'successUrl' => $returnBase . 'ok',
                    'cancelUrl' => $returnBase . 'cancel',
                    'errorUrl' => $returnBase . 'error',
                    'waitingUrl' => $returnBase . 'waiting',
                ],
            ]);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'status' => 422, 'message' => $e->getMessage()];
        }

        $notice = $body['paymentNotices'][0];
        $id = $this->repo->insert([
            'public_token_hash' => self::hashToken($token),
            'id_dominio' => $idDominio,
            'tipo_soggetto' => $notice['debtor']['uniqueIdentifier']['type'],
            'cf_debitore' => $cf,
            'cf_sessione' => $cfSessione !== null && $cfSessione !== '' ? strtoupper($cfSessione) : null,
            'nominativo' => $notice['debtor']['fullName'],
            'email' => $notice['debtor']['email'],
            'documento_titolo' => $titolo,
            'document_hash' => $notice['documentHash'],
            'provincia' => $notice['province'],
            'importo_cent' => self::IMPORTO_CENT,
        ]);

        $result = ($this->clientFactory)()->create($idDominio, $body);
        if (!$result->ok) {
            $this->repo->markErroreCreazione($id, $result->reason());
            Logger::getInstance()->warning('ebollo: createMbdV2 fallita', ['id' => $id, 'reason' => $result->reason()]);
            return ['ok' => false, 'status' => 503, 'message' => 'Al momento non riusciamo ad avviare il pagamento della marca da bollo. Riprova più tardi.'];
        }
        if (!PagopaRedirectGuard::isAllowed($result->checkoutRedirectUrl)) {
            $this->repo->markErroreCreazione($id, 'checkoutRedirectUrl non ammesso');
            Logger::getInstance()->error('ebollo: checkoutRedirectUrl fuori da pagopa.it', ['id' => $id]);
            return ['ok' => false, 'status' => 503, 'message' => 'Al momento non riusciamo ad avviare il pagamento della marca da bollo. Riprova più tardi.'];
        }
        $this->repo->markInAttesa($id, $result->nav);
        Logger::getInstance()->info('ebollo: richiesta creata', ['id' => $id, 'nav' => $result->nav]);

        return [
            'ok' => true,
            'status' => 200,
            'message' => 'OK',
            'checkoutRedirectUrl' => $result->checkoutRedirectUrl,
            'token' => $token,
        ];
    }

    // ── Verifica ──────────────────────────────────────────────────────────────

    /** Riga per token del link pubblico, null se token non valido, sconosciuto o scaduto. */
    public function findByPublicToken(string $token): ?array
    {
        if (!self::isValidToken($token)) {
            return null;
        }
        $row = $this->repo->findByTokenHash(self::hashToken($token));
        if ($row === null) {
            return null;
        }
        $created = new \DateTimeImmutable((string)$row['created_at']);
        $limit = $created->modify('+' . (self::giorniValidita() + self::LINK_EXTRA_GIORNI) . ' days');
        return $this->now() > $limit ? null : $row;
    }

    /**
     * Verifica il pagamento di una riga e ritorna la riga aggiornata. Righe gia' PAGATE, senza NAV
     * o controllate da meno di MIN_SECONDS_BETWEEN_CHECKS (se !$force) non chiamano pagoPA.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function verify(array $row, bool $force = false): array
    {
        $this->check($row, $force);
        return $this->repo->findById((int)$row['id']) ?? $row;
    }

    /**
     * @param array<string,mixed> $row almeno id, id_dominio, nav, stato?, ultimo_controllo_at?
     * @return 'PAGATA'|'IN_ATTESA'|'SKIP'|'RATE_LIMITED'|'ERRORE'
     */
    public function check(array $row, bool $force = true): string
    {
        $nav = (string)($row['nav'] ?? '');
        $stato = (string)($row['stato'] ?? 'IN_ATTESA');
        if ($nav === '' || $stato === 'PAGATA' || $stato === 'CREATA') {
            return 'SKIP';
        }
        if (!$force && !empty($row['ultimo_controllo_at'])) {
            $last = new \DateTimeImmutable((string)$row['ultimo_controllo_at']);
            if ($this->now()->getTimestamp() - $last->getTimestamp() < self::MIN_SECONDS_BETWEEN_CHECKS) {
                return 'SKIP';
            }
        }

        try {
            $result = ($this->clientFactory)()->receipt((string)$row['id_dominio'], $nav);
        } catch (\InvalidArgumentException $e) {
            $this->repo->touchControllo((int)$row['id'], 'Configurazione o NAV non validi');
            return 'ERRORE';
        }

        if ($result->ok && $result->receipt !== null) {
            $this->repo->markPagata((int)$row['id'], $result->receipt, self::sniffType($result->receipt));
            Logger::getInstance()->info('ebollo: marca pagata', ['id' => (int)$row['id'], 'nav' => $nav]);
            return 'PAGATA';
        }
        if ($result->notFound()) {
            $this->repo->touchControllo((int)$row['id']);
            return 'IN_ATTESA';
        }
        $this->repo->touchControllo((int)$row['id'], $result->reason());
        return $result->rateLimited() ? 'RATE_LIMITED' : 'ERRORE';
    }

    /** MIME della ricevuta dai primi byte (solo tipi ammessi in download). */
    public static function sniffType(string $bytes): string
    {
        if (str_starts_with($bytes, '%PDF')) {
            return 'application/pdf';
        }
        $head = ltrim(substr($bytes, 0, 64), "\xEF\xBB\xBF \t\r\n");
        if (str_starts_with($head, '<')) {
            return 'application/xml';
        }
        return 'application/octet-stream';
    }

    public static function receiptExtension(string $type): string
    {
        return match ($type) {
            'application/pdf' => 'pdf',
            'application/xml' => 'xml',
            default => 'bin',
        };
    }

    // ── Manutenzione (lavoro worker) ──────────────────────────────────────────

    /** @return array{scadute:int,orfane:int} */
    public function housekeeping(): array
    {
        return [
            'scadute' => $this->repo->expire(self::giorniValidita()),
            'orfane' => $this->repo->failOrphans(),
        ];
    }

    public function retention(): int
    {
        return $this->repo->purgePersonalData(self::retentionMesi());
    }

    private function now(): \DateTimeImmutable
    {
        return $this->now !== null ? ($this->now)() : new \DateTimeImmutable('now');
    }
}
