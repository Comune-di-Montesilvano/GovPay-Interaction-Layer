<?php
declare(strict_types=1);

namespace Tests\Database;

use App\Database\EbolloRichiesteRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\DbTestCase;

#[Group('db')]
final class EbolloRichiesteRepositoryTest extends DbTestCase
{
    protected static array $tables = ['ebollo_richieste'];

    private function insert(EbolloRichiesteRepository $repo, string $token = 'a', string $cf = 'RSSMRA80A01H501U'): int
    {
        return $repo->insert([
            'public_token_hash' => hash('sha256', $token),
            'id_dominio' => '00000000001',
            'tipo_soggetto' => 'F',
            'cf_debitore' => $cf,
            'cf_sessione' => null,
            'nominativo' => 'Mario Rossi',
            'email' => 'mario.rossi@example.org',
            'documento_titolo' => 'Istanza',
            'document_hash' => 'n4bQgYhMfWWaL+qgxVrQFaO/TxsrC4Is0V1sFbDwCgg=',
            'provincia' => 'PE',
            'importo_cent' => 1600,
        ]);
    }

    private static function age(int $id, string $interval): void
    {
        self::pdo()->exec("UPDATE ebollo_richieste SET created_at = NOW() - INTERVAL {$interval} WHERE id = {$id}");
    }

    public function testCicloDiVitaECondizioni(): void
    {
        $repo = new EbolloRichiesteRepository();
        $id = $this->insert($repo);
        self::assertSame('CREATA', $repo->findById($id)['stato']);
        self::assertFalse($repo->markPagata($id, 'x', 'application/xml'), 'senza NAV non si paga');

        self::assertTrue($repo->markInAttesa($id, '300000000000000001'));
        self::assertFalse($repo->markInAttesa($id, '300000000000000002'), 'solo da CREATA');
        self::assertFalse($repo->markErroreCreazione($id, 'x'), 'solo da CREATA');

        self::assertSame([['id' => (string)$id, 'id_dominio' => '00000000001', 'nav' => '300000000000000001']], array_map(
            static fn (array $r): array => array_map('strval', $r),
            $repo->dueForCheck(10)
        ));
        $repo->touchControllo($id);
        self::assertSame([], $repo->dueForCheck(10), 'appena controllata: non dovuta');
        self::assertSame(0, $repo->countDue());

        self::assertTrue($repo->markPagata($id, "\x00binario<xml>", 'application/xml'));
        $row = $repo->findById($id);
        self::assertSame('PAGATA', $row['stato']);
        self::assertSame("\x00binario<xml>", $row['ricevuta']);
        self::assertFalse($repo->markPagata($id, 'altro', 'application/xml'), 'gia\' pagata');

        self::assertSame($id, (int)$repo->findByTokenHash(hash('sha256', 'a'))['id']);
        self::assertNull($repo->findByTokenHash(hash('sha256', 'b')));
    }

    public function testBackoffPerEta(): void
    {
        $repo = new EbolloRichiesteRepository();
        $giovane = $this->insert($repo, 'g');
        $repo->markInAttesa($giovane, '300000000000000011');
        $vecchia = $this->insert($repo, 'v');
        $repo->markInAttesa($vecchia, '300000000000000012');
        self::age($vecchia, '3 DAY');
        // ultimo controllo 30 min fa: la giovane (soglia 15 min) e' dovuta, la vecchia (6 h) no
        self::pdo()->exec('UPDATE ebollo_richieste SET ultimo_controllo_at = NOW() - INTERVAL 30 MINUTE');

        $due = array_map(static fn (array $r): int => (int)$r['id'], $repo->dueForCheck(10));
        self::assertSame([$giovane], $due);
    }

    public function testScadenzaOrfaneRetention(): void
    {
        $repo = new EbolloRichiesteRepository();
        $attesa = $this->insert($repo, '1');
        $repo->markInAttesa($attesa, '300000000000000021');
        self::age($attesa, '20 DAY');
        $orfana = $this->insert($repo, '2');
        self::age($orfana, '2 HOUR');
        $vecchia = $this->insert($repo, '3');
        $repo->markInAttesa($vecchia, '300000000000000023');
        $repo->markPagata($vecchia, 'r', 'application/xml');
        self::age($vecchia, '30 MONTH');

        self::assertSame(1, $repo->expire(15));
        self::assertSame('SCADUTA', $repo->findById($attesa)['stato']);
        self::assertSame(1, $repo->failOrphans());
        self::assertSame('ERRORE', $repo->findById($orfana)['stato']);

        // SCADUTA si puo' ancora pagare (NAV pagabile su pagoPA)
        self::assertTrue($repo->markPagata($attesa, 'r', 'application/xml'));

        self::assertSame(1, $repo->purgePersonalData(24));
        $row = $repo->findById($vecchia);
        self::assertNull($row['email']);
        self::assertNull($row['nominativo']);
        self::assertNull($row['ricevuta']);
        self::assertNotNull($row['dati_rimossi_at']);
        self::assertSame(0, $repo->purgePersonalData(24), 'idempotente');
    }

    public function testConteggiListaRicerca(): void
    {
        $repo = new EbolloRichiesteRepository();
        $a = $this->insert($repo, '1');
        $repo->markInAttesa($a, '300000000000000031');
        $this->insert($repo, '2', 'VRDLGU80A01H501X');
        $old = $this->insert($repo, '3');
        self::age($old, '2 DAY');

        $today = new \DateTimeImmutable('today');
        self::assertSame(2, $repo->countCreatedSince($today));
        self::assertSame(1, $repo->countCreatedSince($today, 'RSSMRA80A01H501U'));

        $list = $repo->listByCf('RSSMRA80A01H501U');
        self::assertSame([$a], array_map(static fn (array $r): int => (int)$r['id'], $list), 'CREATA escluse');
        self::assertArrayNotHasKey('ricevuta', $list[0]);

        $res = $repo->search(['stato' => 'IN_ATTESA'], 10, 0);
        self::assertSame(1, $res['total']);
        $res = $repo->search(['nav' => '3000 0000 0000 0000 31'], 10, 0);
        self::assertSame(1, $res['total']);
        self::assertSame(3, $repo->search([], 10, 0)['total']);
    }

    public function testMigrazioneAbilitaIlLavoro(): void
    {
        // altri test svuotano gil_jobs: riapplica la migrazione (idempotente) su tabella vuota
        $pdo = self::pdo();
        $pdo->exec("DELETE FROM gil_jobs WHERE name = 'ebollo'");
        $sql = file_get_contents(dirname(__DIR__, 2) . '/migrations/039_ebollo_richieste.sql');
        self::assertIsString($sql);
        $pdo->exec($sql);
        self::assertSame(1, (int)$pdo->query("SELECT enabled FROM gil_jobs WHERE name = 'ebollo'")->fetchColumn());

        // un lavoro messo in pausa resta in pausa se la migrazione gira di nuovo
        $pdo->exec("UPDATE gil_jobs SET enabled = 0 WHERE name = 'ebollo'");
        $pdo->exec($sql);
        self::assertSame(0, (int)$pdo->query("SELECT enabled FROM gil_jobs WHERE name = 'ebollo'")->fetchColumn());
    }
}
