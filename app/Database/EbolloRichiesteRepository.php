<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */
declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Richieste marca da bollo @e.bollo 2.0 (tabella ebollo_richieste, migrazione 039).
 *
 * Gli aggiornamenti di stato sono condizionali (WHERE stato ...): worker, pagina di esito,
 * area personale e backoffice possono verificare la stessa riga in parallelo.
 */
class EbolloRichiesteRepository
{
    /** Colonne restituite nelle liste (mai il blob ricevuta). */
    private const LIST_COLUMNS = 'id, id_dominio, nav, tipo_soggetto, cf_debitore, cf_sessione, nominativo, email,
        documento_titolo, provincia, importo_cent, stato, errore, (ricevuta IS NOT NULL) AS has_ricevuta,
        ricevuta_tipo, pagata_at, ultimo_controllo_at, dati_rimossi_at, created_at';

    public const STATI = ['CREATA', 'IN_ATTESA', 'PAGATA', 'SCADUTA', 'ERRORE'];

    /**
     * Eta' calcolate dal DB (mai confronti tra orologio PHP e DATETIME MariaDB: i fusi dei due
     * container possono differire).
     */
    private const AGE_COLUMNS = 'TIMESTAMPDIFF(SECOND, ultimo_controllo_at, NOW()) AS secondi_da_controllo,
        TIMESTAMPDIFF(DAY, created_at, NOW()) AS giorni_eta';

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Connection::getPDO();
    }

    /**
     * @param array{public_token_hash:string,id_dominio:string,tipo_soggetto:string,cf_debitore:string,
     *   cf_sessione:?string,nominativo:string,email:string,documento_titolo:string,document_hash:string,
     *   provincia:string,importo_cent:int} $r
     */
    public function insert(array $r): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ebollo_richieste
                (public_token_hash, id_dominio, tipo_soggetto, cf_debitore, cf_sessione, nominativo, email,
                 documento_titolo, document_hash, provincia, importo_cent, stato)
             VALUES
                (:h, :dom, :tipo, :cf, :cfs, :nom, :email, :tit, :hash, :prov, :imp, \'CREATA\')'
        );
        $stmt->execute([
            ':h' => $r['public_token_hash'],
            ':dom' => $r['id_dominio'],
            ':tipo' => $r['tipo_soggetto'],
            ':cf' => $r['cf_debitore'],
            ':cfs' => $r['cf_sessione'] ?? null,
            ':nom' => mb_substr($r['nominativo'], 0, 140),
            ':email' => mb_substr($r['email'], 0, 255),
            ':tit' => mb_substr($r['documento_titolo'], 0, 200),
            ':hash' => $r['document_hash'],
            ':prov' => $r['provincia'],
            ':imp' => $r['importo_cent'],
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function markInAttesa(int $id, string $nav): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ebollo_richieste SET stato = \'IN_ATTESA\', nav = :nav, errore = NULL
             WHERE id = :id AND stato = \'CREATA\''
        );
        $stmt->execute([':nav' => $nav, ':id' => $id]);
        return $stmt->rowCount() === 1;
    }

    public function markErroreCreazione(int $id, string $reason): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ebollo_richieste SET stato = \'ERRORE\', errore = :e WHERE id = :id AND stato = \'CREATA\''
        );
        $stmt->execute([':e' => mb_substr($reason, 0, 255), ':id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /** PAGATA da IN_ATTESA, SCADUTA o ERRORE con NAV (pagamento arrivato dopo). */
    public function markPagata(int $id, string $ricevuta, string $tipo): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ebollo_richieste
             SET stato = \'PAGATA\', ricevuta = :r, ricevuta_tipo = :t, pagata_at = NOW(),
                 ultimo_controllo_at = NOW(), errore = NULL
             WHERE id = :id AND nav IS NOT NULL AND stato IN (\'IN_ATTESA\', \'SCADUTA\', \'ERRORE\')'
        );
        $stmt->bindValue(':r', $ricevuta, PDO::PARAM_LOB);
        $stmt->bindValue(':t', $tipo);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() === 1;
    }

    public function touchControllo(int $id, ?string $reason = null): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ebollo_richieste SET ultimo_controllo_at = NOW(), errore = COALESCE(:e, errore)
             WHERE id = :id AND stato <> \'PAGATA\''
        );
        $stmt->execute([':e' => $reason !== null ? mb_substr($reason, 0, 255) : null, ':id' => $id]);
    }

    /** @return array<string,mixed>|null riga completa (con ricevuta) */
    public function findByTokenHash(string $hash): ?array
    {
        $stmt = $this->pdo->prepare('SELECT *, ' . self::AGE_COLUMNS . ' FROM ebollo_richieste WHERE public_token_hash = :h LIMIT 1');
        $stmt->execute([':h' => $hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null riga completa (con ricevuta) */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT *, ' . self::AGE_COLUMNS . ' FROM ebollo_richieste WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Condizione "da verificare": IN_ATTESA con controllo scaduto secondo l'eta' della riga
     * (15 min nelle prime 2 h, 60 min fino a 48 h, poi 6 h).
     */
    private const DUE_WHERE = 'stato = \'IN_ATTESA\' AND nav IS NOT NULL AND (
            ultimo_controllo_at IS NULL
            OR ultimo_controllo_at < NOW() - INTERVAL (CASE
                WHEN created_at > NOW() - INTERVAL 2 HOUR THEN 15
                WHEN created_at > NOW() - INTERVAL 48 HOUR THEN 60
                ELSE 360 END) MINUTE)';

    /** @return list<array<string,mixed>> id, id_dominio, nav */
    public function dueForCheck(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, id_dominio, nav FROM ebollo_richieste WHERE ' . self::DUE_WHERE . ' ORDER BY id ASC LIMIT :l'
        );
        $stmt->bindValue(':l', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function countDue(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM ebollo_richieste WHERE ' . self::DUE_WHERE)->fetchColumn();
    }

    /** IN_ATTESA piu' vecchie di $days giorni -> SCADUTA. */
    public function expire(int $days): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ebollo_richieste SET stato = \'SCADUTA\'
             WHERE stato = \'IN_ATTESA\' AND created_at < NOW() - INTERVAL :d DAY'
        );
        $stmt->bindValue(':d', max(1, $days), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** CREATA da oltre 1 h (processo morto tra INSERT e risposta API) -> ERRORE. */
    public function failOrphans(): int
    {
        return (int)$this->pdo->exec(
            'UPDATE ebollo_richieste SET stato = \'ERRORE\', errore = \'Creazione non completata\'
             WHERE stato = \'CREATA\' AND created_at < NOW() - INTERVAL 1 HOUR'
        );
    }

    /** Retention: azzera email, nominativo e ricevuta delle righe piu' vecchie di $months mesi. */
    public function purgePersonalData(int $months): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ebollo_richieste SET email = NULL, nominativo = NULL, ricevuta = NULL, dati_rimossi_at = NOW()
             WHERE dati_rimossi_at IS NULL AND created_at < NOW() - INTERVAL :m MONTH'
        );
        $stmt->bindValue(':m', max(1, $months), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** Richieste create oggi (data del DB; limiti anti-abuso), opzionalmente per CF debitore. */
    public function countCreatedToday(?string $cfDebitore = null): int
    {
        $sql = 'SELECT COUNT(*) FROM ebollo_richieste WHERE created_at >= CURDATE()';
        $params = [];
        if ($cfDebitore !== null) {
            $sql .= ' AND cf_debitore = :cf';
            $params[':cf'] = $cfDebitore;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public function listByCf(string $cf, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::LIST_COLUMNS . ' FROM ebollo_richieste
             WHERE cf_debitore = :cf AND stato <> \'CREATA\' ORDER BY created_at DESC, id DESC LIMIT :l'
        );
        $stmt->bindValue(':cf', $cf);
        $stmt->bindValue(':l', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Ricerca backoffice.
     *
     * @param array{stato?:string,cf?:string,nav?:string} $filters
     * @return array{rows:list<array<string,mixed>>,total:int}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $where = [];
        $params = [];
        $stato = strtoupper(trim((string)($filters['stato'] ?? '')));
        if (in_array($stato, self::STATI, true)) {
            $where[] = 'stato = :stato';
            $params[':stato'] = $stato;
        }
        $cf = strtoupper(trim((string)($filters['cf'] ?? '')));
        if ($cf !== '') {
            $where[] = 'cf_debitore = :cf';
            $params[':cf'] = $cf;
        }
        $nav = preg_replace('/\D/', '', (string)($filters['nav'] ?? ''));
        if (is_string($nav) && $nav !== '') {
            $where[] = 'nav = :nav';
            $params[':nav'] = $nav;
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM ebollo_richieste' . $whereSql);
        $count->execute($params);
        $total = (int)$count->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT ' . self::LIST_COLUMNS . ' FROM ebollo_richieste' . $whereSql
            . ' ORDER BY created_at DESC, id DESC LIMIT :l OFFSET :o'
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':l', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(':o', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }
}
