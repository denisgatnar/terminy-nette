<?php
declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;
use DomainException;
use Nette\Database\Explorer;
use Nette\Database\Row;
use Throwable;

final class ExamFacade
{
    public function __construct(
        private Explorer $db,
    ) {}

    // =========================================================================
    // ČÁST PRO PEDAGOGA
    // =========================================================================

    /** @return Row[] */
    public function getTeacherSubjects(string $kodPedagoga): array
    {
        return $this->db->query('
            SELECT p.*
            FROM predmety p
            JOIN pedagogove_predmety pp ON pp.zkratka_predmetu = p.zkratka_predmetu
            WHERE pp.kod_pedagoga = ?
            ORDER BY p.zkratka_predmetu
        ', $kodPedagoga)->fetchAll();
    }

    /** @return array<string, string> */
    public function getTeacherSubjectPairs(string $kodPedagoga): array
    {
        return $this->db->query('
            SELECT p.zkratka_predmetu, CONCAT(p.zkratka_predmetu, " – ", p.nazev) AS label
            FROM predmety p
            JOIN pedagogove_predmety pp ON pp.zkratka_predmetu = p.zkratka_predmetu
            WHERE pp.kod_pedagoga = ?
            ORDER BY p.zkratka_predmetu
        ', $kodPedagoga)->fetchPairs('zkratka_predmetu', 'label');
    }

    /** @return array<string, string> */
    public function getRoomPairs(): array
    {
        return $this->db->query('
            SELECT zkratka_mistnosti, CONCAT(zkratka_mistnosti, " – ", popis, " (kap. ", kapacita, ")") AS label
            FROM mistnosti
            ORDER BY zkratka_mistnosti
        ')->fetchPairs('zkratka_mistnosti', 'label');
    }

    /** @return Row[] */
    public function getTeacherTerms(string $kodPedagoga): array
	{
		return $this->db->query('
			SELECT
				vt.*,
				p.nazev AS nazev_predmetu,
				p.ukonceni,
				m.popis AS popis_mistnosti,
				CONCAT_WS(" ", ped.tituly_pred_jmenem, ped.jmeno, ped.prijmeni, ped.tituly_za_jmenem) AS pedagog_jmeno,
				(SELECT COUNT(*) FROM zapsane_terminy zt WHERE zt.id_terminu = vt.id_terminu) AS pocet_prihlasenych
			FROM vypsane_terminy vt
			JOIN pedagogove_predmety pp
				ON pp.zkratka_predmetu = vt.zkratka_predmetu AND pp.kod_pedagoga = ?
			JOIN predmety p ON p.zkratka_predmetu = vt.zkratka_predmetu
			JOIN mistnosti m ON m.zkratka_mistnosti = vt.zkratka_mistnosti
			JOIN pedagogove ped ON ped.kod_pedagoga = vt.kod_pedagoga
			ORDER BY vt.datum_cas DESC
		', $kodPedagoga)->fetchAll();
	}

	public function getTeacherTermById(int $idTerminu, string $kodPedagoga): ?Row
	{
		return $this->db->query('
			SELECT vt.*, p.nazev AS nazev_predmetu, p.ukonceni
			FROM vypsane_terminy vt
			JOIN pedagogove_predmety pp
				ON pp.zkratka_predmetu = vt.zkratka_predmetu AND pp.kod_pedagoga = ?
			JOIN predmety p ON p.zkratka_predmetu = vt.zkratka_predmetu
			WHERE vt.id_terminu = ? AND vt.kod_pedagoga = ?
		', $kodPedagoga, $idTerminu, $kodPedagoga)->fetch();
	}

    public function createTerm(
        string $kodPedagoga,
        string $zkratkaPredmetu,
        string $zkratkaMistnosti,
        DateTimeImmutable $datumCas,
        int $maxPocet,
        ?string $poznamka,
    ): int {
        $this->assertTeacherTeachesSubject($kodPedagoga, $zkratkaPredmetu);
        $this->assertFutureDateTime($datumCas);
        $this->assertRoomCapacity($zkratkaMistnosti, $maxPocet);
        $this->assertRoomAvailable($zkratkaMistnosti, $datumCas);

        $this->db->query('INSERT INTO vypsane_terminy', [
            'zkratka_mistnosti' => $zkratkaMistnosti,
            'kod_pedagoga' => $kodPedagoga,
            'zkratka_predmetu' => $zkratkaPredmetu,
            'datum_cas' => $datumCas->format('Y-m-d H:i:s'),
            'max_pocet_prihlasenych' => $maxPocet,
            'poznamka' => $poznamka ?: null,
        ]);

        return (int) $this->db->getInsertId();
    }

    public function updateTerm(
        int $idTerminu,
        string $kodPedagoga,
        string $zkratkaPredmetu,
        string $zkratkaMistnosti,
        DateTimeImmutable $datumCas,
        int $maxPocet,
        ?string $poznamka,
    ): void {
        $term = $this->getTeacherTermById($idTerminu, $kodPedagoga);
        if ($term === null) {
            throw new DomainException('Termín nebyl nalezen nebo k němu nemáte oprávnění.');
        }

        $this->assertTeacherTeachesSubject($kodPedagoga, $zkratkaPredmetu);
        $this->assertFutureDateTime($datumCas);
        $this->assertRoomCapacity($zkratkaMistnosti, $maxPocet);
        $this->assertRoomAvailable($zkratkaMistnosti, $datumCas, $idTerminu);

        $enrolled = (int) $this->db->query(
            'SELECT COUNT(*) FROM zapsane_terminy WHERE id_terminu = ?',
            $idTerminu,
        )->fetchField();

        if ($maxPocet < $enrolled) {
            throw new DomainException("Maximální počet nelze snížit pod počet již přihlášených studentů ($enrolled).");
        }

        $this->db->query('UPDATE vypsane_terminy SET ? WHERE id_terminu = ?', [
            'zkratka_mistnosti' => $zkratkaMistnosti,
            'zkratka_predmetu' => $zkratkaPredmetu,
            'datum_cas' => $datumCas->format('Y-m-d H:i:s'),
            'max_pocet_prihlasenych' => $maxPocet,
            'poznamka' => $poznamka ?: null,
        ], $idTerminu);
    }

    public function deleteTerm(int $idTerminu, string $kodPedagoga): void
    {
        $term = $this->getTeacherTermById($idTerminu, $kodPedagoga);
        if ($term === null) {
            throw new DomainException('Termín nebyl nalezen nebo k němu nemáte oprávnění.');
        }

        $this->db->query('DELETE FROM vypsane_terminy WHERE id_terminu = ?', $idTerminu);
    }

    // --- Nepovinná funkčnost: hodnocení proběhlých termínů ---

    /** @return Row[] */
    public function getEnrolledStudents(int $idTerminu): array
    {
        return $this->db->query('
            SELECT s.kod_studenta, s.jmeno, s.prijmeni, zt.id_vysledku, v.popis AS vysledek_popis
            FROM zapsane_terminy zt
            JOIN studenti s ON s.kod_studenta = zt.kod_studenta
            LEFT JOIN vysledky v ON v.id_vysledku = zt.id_vysledku
            WHERE zt.id_terminu = ?
            ORDER BY s.prijmeni, s.jmeno
        ', $idTerminu)->fetchAll();
    }

    /** @return array<int, string> */
    public function getResultPairs(): array
    {
        return $this->db->query(
            'SELECT id_vysledku, CONCAT(popis, " [", typ, "]") AS label FROM vysledky ORDER BY id_vysledku'
        )->fetchPairs('id_vysledku', 'label');
    }

    public function saveGrades(int $idTerminu, string $kodPedagoga, array $gradesByStudent): void
    {
        $term = $this->getTeacherTermById($idTerminu, $kodPedagoga);
        if ($term === null) {
            throw new DomainException('Termín nebyl nalezen.');
        }
        if ($term->datum_cas > new DateTimeImmutable()) {
            throw new DomainException('Hodnocení lze zadávat pouze u již proběhlých termínů.');
        }

        foreach ($gradesByStudent as $kodStudenta => $idVysledku) {
            $this->db->query(
                'UPDATE zapsane_terminy SET id_vysledku = ? WHERE id_terminu = ? AND kod_studenta = ?',
                $idVysledku ?: null,
                $idTerminu,
                $kodStudenta,
            );
        }
    }

    // =========================================================================
    // ČÁST PRO STUDENTA
    // =========================================================================

    /** @return Row[] */
    public function getStudentSubjects(string $kodStudenta): array
    {
        return $this->db->query('
            SELECT p.*
            FROM predmety p
            JOIN studenti_predmety sp ON sp.zkratka_predmetu = p.zkratka_predmetu
            WHERE sp.kod_studenta = ?
            ORDER BY p.zkratka_predmetu
        ', $kodStudenta)->fetchAll();
    }

    /** @return Row[] */
    public function getStudentTerms(string $kodStudenta): array
    {
        return $this->db->query('
            SELECT
                vt.*,
                p.nazev AS nazev_predmetu,
                p.ukonceni,
                m.popis AS popis_mistnosti,
                CONCAT_WS(" ", ped.tituly_pred_jmenem, ped.jmeno, ped.prijmeni, ped.tituly_za_jmenem) AS pedagog_jmeno,
                (SELECT COUNT(*) FROM zapsane_terminy zt_all WHERE zt_all.id_terminu = vt.id_terminu) AS pocet_prihlasenych,
                (zt_me.kod_studenta IS NOT NULL) AS je_prihlasen,
                v.popis AS vysledek_popis,
                EXISTS (
                    SELECT 1
                    FROM zapsane_terminy zt_subj
                    JOIN vypsane_terminy vt_subj ON vt_subj.id_terminu = zt_subj.id_terminu
                    WHERE zt_subj.kod_studenta = ?
                      AND vt_subj.zkratka_predmetu = vt.zkratka_predmetu
                      AND vt_subj.datum_cas > NOW()
                ) AS ma_jiny_platny_termin
            FROM vypsane_terminy vt
            JOIN studenti_predmety sp
                ON sp.zkratka_predmetu = vt.zkratka_predmetu AND sp.kod_studenta = ?
            JOIN predmety p ON p.zkratka_predmetu = vt.zkratka_predmetu
            JOIN mistnosti m ON m.zkratka_mistnosti = vt.zkratka_mistnosti
            JOIN pedagogove ped ON ped.kod_pedagoga = vt.kod_pedagoga
            LEFT JOIN zapsane_terminy zt_me
                ON zt_me.id_terminu = vt.id_terminu AND zt_me.kod_studenta = ?
            LEFT JOIN vysledky v ON v.id_vysledku = zt_me.id_vysledku
            ORDER BY vt.datum_cas ASC
        ', $kodStudenta, $kodStudenta, $kodStudenta)->fetchAll();
    }

    public function registerStudent(int $idTerminu, string $kodStudenta): void
    {
        $this->db->beginTransaction();
        try {
            // Zamknutí řádku termínu proti souběžnému zápisu přes limit
            $term = $this->db->query(
                'SELECT * FROM vypsane_terminy WHERE id_terminu = ? FOR UPDATE',
                $idTerminu,
            )->fetch();

            if ($term === null) {
                throw new DomainException('Zvolený termín neexistuje.');
            }

            // 1. Kontrola, zda student daný předmět vůbec studuje
            $studies = $this->db->query(
                'SELECT 1 FROM studenti_predmety WHERE kod_studenta = ? AND zkratka_predmetu = ?',
                $kodStudenta,
                $term->zkratka_predmetu,
            )->fetchField();

            if (!$studies) {
                throw new DomainException('Nemůžete se přihlásit na termín předmětu, který nestudujete.');
            }

            // 2. Kontrola, zda je termín v budoucnu
            if ($term->datum_cas <= new DateTimeImmutable()) {
                throw new DomainException('Na již proběhlý termín se nelze přihlásit.');
            }

            // 3. Zákaz opakovaného zápisu na stejný konkrétní termín
            $alreadyEnrolled = $this->db->query(
                'SELECT 1 FROM zapsane_terminy WHERE id_terminu = ? AND kod_studenta = ?',
                $idTerminu,
                $kodStudenta,
            )->fetchField();

            if ($alreadyEnrolled) {
                throw new DomainException('Na tento konkrétní termín jste již zapsán/a.');
            }

            // 4. Zákaz zápisu na více platných termínů stejného předmětu
            $hasActiveForSubject = $this->db->query('
                SELECT 1
                FROM zapsane_terminy zt
                JOIN vypsane_terminy vt ON vt.id_terminu = zt.id_terminu
                WHERE zt.kod_studenta = ?
                  AND vt.zkratka_predmetu = ?
                  AND vt.datum_cas > NOW()
                LIMIT 1
            ', $kodStudenta, $term->zkratka_predmetu)->fetchField();

            if ($hasActiveForSubject) {
                throw new DomainException(
                    "Pro předmět {$term->zkratka_predmetu} již máte zapsán jiný platný termín. Nejprve se z něj odhlaste."
                );
            }

            // 5. Kontrola maximální kapacity termínu
            $enrolledCount = (int) $this->db->query(
                'SELECT COUNT(*) FROM zapsane_terminy WHERE id_terminu = ?',
                $idTerminu,
            )->fetchField();

            if ($enrolledCount >= (int) $term->max_pocet_prihlasenych) {
                throw new DomainException('Kapacita tohoto termínu je již plně obsazena.');
            }

            // Zápis studenta
            $this->db->query('INSERT INTO zapsane_terminy', [
                'id_terminu' => $idTerminu,
                'kod_studenta' => $kodStudenta,
                'id_vysledku' => null,
            ]);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function unregisterStudent(int $idTerminu, string $kodStudenta): void
    {
        $term = $this->db->query(
            'SELECT datum_cas FROM vypsane_terminy WHERE id_terminu = ?',
            $idTerminu,
        )->fetch();

        if ($term === null) {
            throw new DomainException('Termín nebyl nalezen.');
        }
        if ($term->datum_cas <= new DateTimeImmutable()) {
            throw new DomainException('Z již proběhlého termínu se nelze odhlásit.');
        }

        $this->db->query(
            'DELETE FROM zapsane_terminy WHERE id_terminu = ? AND kod_studenta = ?',
            $idTerminu,
            $kodStudenta,
        );
    }

    // =========================================================================
    // POMOCNÉ VALIDACE
    // =========================================================================

    private function assertTeacherTeachesSubject(string $kodPedagoga, string $zkratkaPredmetu): void
    {
        $teaches = $this->db->query(
            'SELECT 1 FROM pedagogove_predmety WHERE kod_pedagoga = ? AND zkratka_predmetu = ?',
            $kodPedagoga,
            $zkratkaPredmetu,
        )->fetchField();

        if (!$teaches) {
            throw new DomainException('Termín lze spravovat pouze u předmětů, které vyučujete.');
        }
    }

    private function assertFutureDateTime(DateTimeImmutable $datumCas): void
    {
        if ($datumCas <= new DateTimeImmutable()) {
            throw new DomainException('Termín zápočtu/zkoušky musí mít datum a čas v budoucnosti.');
        }
    }

    private function assertRoomCapacity(string $zkratkaMistnosti, int $maxPocet): void
    {
        if ($maxPocet < 1) {
            throw new DomainException('Maximální počet přihlášených musí být alespoň 1.');
        }

        $kapacita = $this->db->query(
            'SELECT kapacita FROM mistnosti WHERE zkratka_mistnosti = ?',
            $zkratkaMistnosti,
        )->fetchField();

        if ($kapacita === false) {
            throw new DomainException('Zvolená místnost neexistuje.');
        }
        if ($maxPocet > (int) $kapacita) {
            throw new DomainException("Maximální počet ($maxPocet) přesahuje kapacitu místnosti ($kapacita).");
        }
    }
    private function assertRoomAvailable(
		string $zkratkaMistnosti,
		DateTimeImmutable $datumCas,
		?int $ignoreTermId = null,
	): void {
		$conflict = $this->db->query('
			SELECT zkratka_predmetu, datum_cas
			FROM vypsane_terminy
			WHERE zkratka_mistnosti = ?
			  AND ABS(TIMESTAMPDIFF(MINUTE, datum_cas, ?)) < 90
			  AND id_terminu != ?
			LIMIT 1
		', $zkratkaMistnosti, $datumCas->format('Y-m-d H:i:s'), $ignoreTermId ?? 0)->fetch();

		if ($conflict !== null) {
			throw new DomainException(
				"Místnost {$zkratkaMistnosti} je v termínu {$conflict->datum_cas->format('d.m.Y H:i')} již obsazena jiným termínem ({$conflict->zkratka_predmetu})."
			);
		}
	}
}