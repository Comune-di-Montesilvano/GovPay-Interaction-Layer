<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */
declare(strict_types=1);

namespace App\Services\Ebollo;

/**
 * Redirect ammesso verso il checkout pagoPA: https, nessuna credenziale nell'URL, porta assente o
 * 443, host `pagopa.it` o sottodominio. Rifiuta caratteri di controllo e backslash nel valore
 * grezzo (i browser li normalizzano diversamente da parse_url).
 */
final class PagopaRedirectGuard
{
    public static function isAllowed(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return false;
        }
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string)($p['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        if (isset($p['port']) && (int)$p['port'] !== 443) {
            return false;
        }
        $host = strtolower((string)($p['host'] ?? ''));
        return $host === 'pagopa.it' || str_ends_with($host, '.pagopa.it');
    }
}
