<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */
declare(strict_types=1);

namespace App\Services\Ebollo;

/**
 * Body di `createMbdV2` (pagopa-mbd-service v2, `CreateMbdRequestV2`): una sola marca per
 * richiesta (paymentNotices maxItems=1). Funzione pura: nessun I/O, valida l'input e lancia
 * InvalidArgumentException con messaggio senza dati personali.
 */
final class EbolloV2Payload
{
    public const RETURN_URL_KEYS = ['successUrl', 'cancelUrl', 'errorUrl', 'waitingUrl'];

    /**
     * @param array{
     *   amountCents:int, email:string, fullName:string, subjectType:string, fiscalCode:string,
     *   documentHash:string, province:string, returnUrls:array<string,string>
     * } $in
     * @return array{paymentNotices:list<array<string,mixed>>, returnUrls:array<string,string>}
     */
    public static function build(array $in): array
    {
        $amount = (int)($in['amountCents'] ?? 0);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Importo marca da bollo non valido.');
        }

        $email = trim((string)($in['email'] ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Email del pagatore non valida.');
        }

        $fullName = trim((string)preg_replace('/\s+/u', ' ', (string)($in['fullName'] ?? '')));
        if ($fullName === '') {
            throw new \InvalidArgumentException('Nominativo del pagatore mancante.');
        }
        $fullName = mb_substr($fullName, 0, 140);

        $type = strtoupper(trim((string)($in['subjectType'] ?? '')));
        if (!in_array($type, ['F', 'G'], true)) {
            throw new \InvalidArgumentException('Tipo soggetto non valido.');
        }

        $fiscalCode = strtoupper((string)preg_replace('/\s+/', '', (string)($in['fiscalCode'] ?? '')));
        if ($fiscalCode === '' || preg_match('/^[A-Z0-9]{11,16}$/', $fiscalCode) !== 1) {
            throw new \InvalidArgumentException('Codice fiscale/partita IVA non valido.');
        }

        $hash = trim((string)($in['documentHash'] ?? ''));
        if (!self::isValidDocumentHash($hash)) {
            throw new \InvalidArgumentException('Impronta documento non valida.');
        }

        $province = strtoupper(trim((string)($in['province'] ?? '')));
        if (preg_match('/^[A-Z]{2}$/', $province) !== 1) {
            throw new \InvalidArgumentException('Provincia non valida.');
        }

        $urls = is_array($in['returnUrls'] ?? null) ? $in['returnUrls'] : [];
        $returnUrls = [];
        foreach (self::RETURN_URL_KEYS as $k) {
            $u = trim((string)($urls[$k] ?? ''));
            $parts = parse_url($u);
            if ($u === '' || !is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || ($parts['host'] ?? '') === '') {
                throw new \InvalidArgumentException("URL di ritorno {$k} non valido (https obbligatorio).");
            }
            $returnUrls[$k] = $u;
        }

        return [
            'paymentNotices' => [[
                'amount' => $amount,
                'debtor' => [
                    'email' => $email,
                    'fullName' => $fullName,
                    'uniqueIdentifier' => ['type' => $type, 'value' => $fiscalCode],
                ],
                'documentHash' => $hash,
                'province' => $province,
            ]],
            'returnUrls' => $returnUrls,
        ];
    }

    /** SHA-256 in base64 (44 caratteri, 32 byte): formato scelto da GIL, la spec non lo fissa. */
    public static function isValidDocumentHash(string $hash): bool
    {
        if (strlen($hash) !== 44) {
            return false;
        }
        $raw = base64_decode($hash, true);
        return $raw !== false && strlen($raw) === 32;
    }

    /**
     * Impronta del documento: hash del contenuto del file se allegato, altrimenti hash di
     * titolo + timestamp in microsecondi + 8 byte casuali (univoco per richiesta).
     */
    public static function documentHash(?string $fileContent, string $titolo): string
    {
        if ($fileContent !== null && $fileContent !== '') {
            return base64_encode(hash('sha256', $fileContent, true));
        }
        $source = $titolo . '|' . sprintf('%.6F', microtime(true)) . '|' . bin2hex(random_bytes(8));
        return base64_encode(hash('sha256', $source, true));
    }
}
