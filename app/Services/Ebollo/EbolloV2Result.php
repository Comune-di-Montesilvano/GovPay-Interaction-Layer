<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */
declare(strict_types=1);

namespace App\Services\Ebollo;

/**
 * Esito di una chiamata a pagopa-mbd-service v2. Contiene solo status HTTP e `title` ProblemJson
 * (mai `detail` ne' corpo: possono riecheggiare dati del pagatore). status 0 = errore di rete.
 */
final class EbolloV2Result
{
    public function __construct(
        public readonly bool $ok,
        public readonly int $status,
        public readonly string $title = '',
        public readonly string $checkoutRedirectUrl = '',
        public readonly string $nav = '',
        public readonly ?string $receipt = null,
        public readonly string $transportError = ''
    ) {}

    public function notFound(): bool
    {
        return $this->status === 404;
    }

    public function rateLimited(): bool
    {
        return $this->status === 429;
    }

    /** Motivo sicuro da salvare in DB / log. */
    public function reason(): string
    {
        if ($this->status === 0) {
            return 'Errore di rete (' . ($this->transportError !== '' ? $this->transportError : 'sconosciuto') . ')';
        }
        $r = 'HTTP ' . $this->status;
        if ($this->title !== '') {
            $r .= ' ' . $this->title;
        }
        return mb_substr($r, 0, 255);
    }
}
