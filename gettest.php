
<?php

/*
 * NEXORA - gettest.php
 *
 * Paramètres GET :
 *   test         : ID ou nom du test
 *   modules_count: nombre de modules attendus
 *
 * Réponse : CSV
 */

// =====================================================
// 1. CONFIGURATION ET CONNEXION DB
// =====================================================

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function sendError(string $message, int $status = 400): void
{
    http_response_code($status);
    echo "ERROR;" . $message;
    exit;
}

try {

    require_once __DIR__ . '/db_connect.php';

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        sendError('Database connection unavailable', 500);
    }

    // =================================================
    // 2. VERIFICATION DES PARAMETRES GET
    // =================================================

    if (!isset($_GET['test']) || trim($_GET['test']) === '') {
        sendError('Missing parameter: test');
    }

    if (!isset($_GET['modules_count'])) {
        sendError('Missing parameter: modules_count');
    }

    $testParam = trim($_GET['test']);

    $modulesCount = filter_var(
        $_GET['modules_count'],
        FILTER_VALIDATE_INT
    );

    if ($modulesCount === false || $modulesCount < 1) {
        sendError('Invalid modules_count');
    }

    // =================================================
    // 3. RECHERCHE DU TEST
    // =================================================

    if (ctype_digit($testParam)) {

        $stmt = $pdo->prepare(
            "SELECT id, test_name,
                    default_start_time,
                    default_timeout
             FROM nexora_tests
             WHERE id = :test
             LIMIT 1"
        );

    } else {

        $stmt = $pdo->prepare(
            "SELECT id, test_name,
                    default_start_time,
                    default_timeout
             FROM nexora_tests
             WHERE test_name = :test
             LIMIT 1"
        );
    }

    $stmt->execute(['test' => $testParam]);

    $test = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$test) {
        sendError('Test not found', 404);
    }

    $testId = (int) $test['id'];

    // =================================================
    // 4. RECUPERATION DES MODULES
    // =================================================

    $stmt = $pdo->prepare(
        "SELECT module_id
         FROM nexora_modules
         WHERE test_id = :test_id
         ORDER BY module_id ASC"
    );

    $stmt->execute(['test_id' => $testId]);

    $modules = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (count($modules) !== $modulesCount) {
        sendError(
            'Module count mismatch: expected ' .
            $modulesCount . ', found ' . count($modules),
            422
        );
    }

    $modules = array_map('intval', $modules);

    // =================================================
    // 5. RECUPERATION DES SEQUENCES
    // =================================================

    $stmt = $pdo->prepare(
        "SELECT id, sequence_number, start_time, timeout
         FROM nexora_sequences
         WHERE test_id = :test_id
         ORDER BY sequence_number ASC"
    );

    $stmt->execute(['test_id' => $testId]);

    $sequences = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($sequences) === 0) {
        sendError('Test has no sequences', 422);
    }

    // =================================================
    // 6. RECUPERATION DES CELLULES
    // =================================================

    $stmt = $pdo->prepare(
        "SELECT module_id, color_id, goodAns
         FROM nexora_sequence_modules
         WHERE sequence_id = :sequence_id
         ORDER BY module_id ASC"
    );

    // =================================================
    // 7. CONSTRUCTION DU CSV
    // =================================================

    $csv = [];

    $csv[] = 'FORMAT;1';

    $csv[] = 'TYPE;ID;START_DELAY;TIMEOUT;COLORS;ANSWERS';

    foreach ($sequences as $sequence) {

        $sequenceId = (int) $sequence['id'];

        $stmt->execute([
            'sequence_id' => $sequenceId
        ]);

        $cells = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Indexation des cellules par module
        $cellsByModule = [];

        foreach ($cells as $cell) {
            $cellsByModule[(int) $cell['module_id']] = $cell;
        }

        $colors = [];
        $answers = [];

        foreach ($modules as $moduleId) {

            if (!isset($cellsByModule[$moduleId])) {
                sendError(
                    'Missing module ' . $moduleId .
                    ' in sequence ' . $sequence['sequence_number'],
                    422
                );
            }

            $cell = $cellsByModule[$moduleId];

            // Une cellule inactive (NULL) est transmise comme 0
            $colorId = $cell['color_id'] === null
                ? 0
                : (int) $cell['color_id'];

            $goodAns = (int) $cell['goodAns'];

            $colors[] = $colorId;
            $answers[] = $goodAns;
        }

        $csv[] = implode(';', [
            'SEQ',
            (int) $sequence['sequence_number'],
            (int) $sequence['start_time'],
            (int) $sequence['timeout'],
            implode(',', $colors),
            implode(',', $answers)
        ]);
    }

    // =================================================
    // 8. ENVOI AU MOBILE
    // =================================================

    echo implode("\n", $csv) . "\n";

} catch (PDOException $e) {

    error_log('NEXORA gettest DB error: ' . $e->getMessage());

    sendError('Database error', 500);

} catch (Throwable $e) {

    error_log('NEXORA gettest error: ' . $e->getMessage());

    sendError('Internal server error', 500);
}
