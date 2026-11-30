<?php
/**
 * @doc-file
 * @doc-id tests.lib.db
 * @doc-kind test-library
 * @doc-purpose Testdatenbank-Zugriff und Fixture-Helfer: stellt eine PDO-Verbindung zur Test-DB her,
 *             prueft Verfuegbarkeit und erzeugt/entfernt deterministische Testdatensaetze fuer die Suiten.
 * @doc-entry Wird von lib/harness.php eingebunden.
 * @doc-input Test-DB-Zugangsdaten (TH_DB_* bzw. DB_*) aus Umgebung/tests/.env.test.
 * @doc-output PDO-Verbindung sowie Fixture-IDs.
 * @doc-side-effects Liest und schreibt ausschliesslich in der (guarded) Testdatenbank.
 * @doc-note Alle Schreibzugriffe laufen nur gegen eine DB mit Test-/Staging-Hinweis (siehe Guardrails).
 */
declare(strict_types=1);

/**
 * Baut (lazy) eine PDO-Verbindung zur Testdatenbank auf.
 *
 * @doc-function tests.lib.db.th_db
 * @doc-purpose Liefert eine wiederverwendete PDO-Verbindung zur Testdatenbank oder null.
 * @return PDO|null Verbindung oder null, wenn nicht konfiguriert/erreichbar.
 */
function th_db(): ?PDO
{
    static $pdo = false; // false = noch nicht versucht, null = fehlgeschlagen
    if ($pdo !== false) {
        return $pdo;
    }

    $host = (string)th_cfg('TH_DB_HOST', '');
    $name = (string)th_cfg('TH_DB_NAME', '');
    $user = (string)th_cfg('TH_DB_USER', '');
    $pass = (string)th_cfg('TH_DB_PASS', '');
    if ($host === '' || $name === '' || $user === '') {
        $pdo = null;
        return null;
    }

    try {
        $pdo = new PDO('mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4', $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
    } catch (Throwable $e) {
        $pdo = null;
    }
    return $pdo;
}

/**
 * Verlangt eine Testdatenbank und bricht die Suite sonst als SKIP ab.
 *
 * @doc-function tests.lib.db.th_db_required
 * @doc-purpose Stellt sicher, dass DB-gestuetzte Tests eine Verbindung haben.
 * @return PDO Verbindung.
 */
function th_db_required(): PDO
{
    $pdo = th_db();
    if ($pdo === null) {
        th_skip('Testdatenbank verfuegbar', 'TH_DB_* nicht konfiguriert oder nicht erreichbar.');
        th_finish();
        exit(TH_EXIT_SKIP);
    }
    return $pdo;
}

/**
 * Fuehrt eine Abfrage aus und liefert die erste Spalte der ersten Zeile.
 *
 * @doc-function tests.lib.db.th_db_scalar
 * @doc-purpose Kurzabfrage fuer Zaehlwerte/Einzelwerte.
 * @param PDO $pdo Verbindung.
 * @param string $sql SQL mit Platzhaltern.
 * @param array<int,mixed> $params Parameter.
 * @return mixed Wert oder null.
 */
function th_db_scalar(PDO $pdo, string $sql, array $params = []): mixed
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $v = $stmt->fetchColumn();
    return $v === false ? null : $v;
}

/**
 * Fuehrt eine Abfrage aus und liefert alle Zeilen.
 *
 * @doc-function tests.lib.db.th_db_rows
 * @doc-purpose Tabellarische Auswertung fuer Verifikationen.
 * @param PDO $pdo Verbindung.
 * @param string $sql SQL mit Platzhaltern.
 * @param array<int,mixed> $params Parameter.
 * @return array<int,array<string,mixed>> Zeilen.
 */
function th_db_rows(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Erzeugt einen gueltigen Teilnehmer-Code (9-stelliger Body + Luhn-Pruefziffer).
 *
 * @doc-function tests.lib.db.th_fixture_code
 * @doc-purpose Erzeugt eindeutige, regelkonforme Codes fuer Testteilnehmer.
 * @return string Code.
 */
function th_fixture_code(): string
{
    $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $n = strlen($alphabet);
    $body = '';
    for ($i = 0; $i < 9; $i++) {
        $body .= $alphabet[random_int(0, $n - 1)];
    }
    $factor = 2;
    $sum = 0;
    for ($i = strlen($body) - 1; $i >= 0; $i--) {
        $cp = (int)strpos($alphabet, $body[$i]);
        $addend = $factor * $cp;
        $factor = ($factor === 2) ? 1 : 2;
        $sum += intdiv($addend, $n) + ($addend % $n);
    }
    return $body . $alphabet[($n - ($sum % $n)) % $n];
}

/**
 * Legt einen Testteilnehmer direkt in der Testdatenbank an.
 *
 * @doc-function tests.lib.db.th_fixture_participant
 * @doc-purpose Erzeugt einen deterministischen Teilnehmer fuer Funktions-, Last- und Sicherheitstests.
 * @param PDO $pdo Verbindung.
 * @param array<string,mixed> $overrides Ueberschreibungen (vorname, nachname, bezahlt, startnummer, ...).
 * @return array{id:int,code:string} Angelegte Kennung.
 */
function th_fixture_participant(PDO $pdo, array $overrides = []): array
{
    $code = (string)($overrides['code'] ?? th_fixture_code());
    $vorname = (string)($overrides['vorname'] ?? 'Test');
    $nachname = (string)($overrides['nachname'] ?? 'Teilnehmer' . random_int(1000, 9999));

    $cols = [
        'code' => $code,
        'vorname' => $vorname,
        'nachname' => $nachname,
        'volljaehrig' => (int)($overrides['volljaehrig'] ?? 1),
        'geschlecht' => (string)($overrides['geschlecht'] ?? 'Divers'),
        'teilnahmebedingungen_akzeptiert' => 1,
        'dsgvo_akzeptiert' => 1,
        'bild_ton_akzeptiert' => 1,
        'bezahlt' => (int)($overrides['bezahlt'] ?? 0),
        'startnummer' => $overrides['startnummer'] ?? null,
    ];

    $placeholders = implode(', ', array_fill(0, count($cols), '?'));
    $stmt = $pdo->prepare('INSERT INTO teilnehmer (`' . implode('`, `', array_keys($cols)) . '`) VALUES (' . $placeholders . ')');
    $stmt->execute(array_values($cols));

    return ['id' => (int)$pdo->lastInsertId(), 'code' => $code];
}

/**
 * Sucht eine freie Startnummer im Testpool.
 *
 * @doc-function tests.lib.db.th_fixture_free_number
 * @doc-purpose Liefert eine freie Nummer fuer Startnummern-Race-Tests.
 * @param PDO $pdo Verbindung.
 * @param int $from Untere Grenze.
 * @param int $to Obere Grenze.
 * @return int|null Nummer oder null.
 */
function th_fixture_free_number(PDO $pdo, int $from = 1, int $to = 999): ?int
{
    $row = th_db_rows($pdo, "SELECT nummer FROM startnummern WHERE status = 'frei' AND nummer BETWEEN ? AND ? ORDER BY RAND() LIMIT 1", [$from, $to]);
    return $row === [] ? null : (int)$row[0]['nummer'];
}

/**
 * Entfernt einen Testteilnehmer samt abhaengiger Startnummer-Verknuepfung (Teardown).
 *
 * @doc-function tests.lib.db.th_fixture_remove_participant
 * @doc-purpose Rollback einzelner Testdaten nach dem Lauf.
 * @param PDO $pdo Verbindung.
 * @param int $id Teilnehmer-ID.
 * @return void
 */
function th_fixture_remove_participant(PDO $pdo, int $id): void
{
    try {
        $pdo->prepare("UPDATE startnummern SET status = 'frei', teilnehmer_id = NULL, reserviert_fuer = NULL, team_id = NULL WHERE teilnehmer_id = ?")->execute([$id]);
        $pdo->prepare('DELETE FROM bahn_ereignisse WHERE teilnehmer_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM teilnehmer WHERE id = ?')->execute([$id]);
    } catch (Throwable $e) {
        // Teardown-Fehler bewusst nicht eskalieren.
    }
}
