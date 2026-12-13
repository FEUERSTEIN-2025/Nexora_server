
<?php

/*
 * NEXORA - getstates.php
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
            "SELECT id, test_name
             FROM nexora_tests
             WHERE id = :test
             LIMIT 1"
        );

    } else {

        $stmt = $pdo->prepare(
            "SELECT id, test_name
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
    // 4. VERIFICATION DU NOMBRE DE MODULES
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

    // =================================================
    // 5. RECUPERATION DES ETATS
    // =================================================

    $stmt = $pdo->prepare(
        "SELECT color_id, r, g, b
         FROM nexora_colors
         WHERE test_id = :test_id
         ORDER BY color_id ASC"
    );

    $stmt->execute(['test_id' => $testId]);

    $states = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($states) === 0) {
        sendError('Test has no states', 422);
    }

    // =================================================
    // 6. CONSTRUCTION DU CSV
    // =================================================

    $csv = [];

    $csv[] = 'FORMAT;1';

    $csv[] = 'TYPE;ID;R;G;B';

    foreach ($states as $state) {

        $stateId = (int) $state['color_id'];

        $red   = (int) $state['r'];
        $green = (int) $state['g'];
        $blue  = (int) $state['b'];

        // Vérification des données RGB
        if (
            $red < 0 || $red > 255 ||
            $green < 0 || $green > 255 ||
            $blue < 0 || $blue > 255
        ) {
            sendError(
                'Invalid RGB values for state ' . $stateId,
                422
            );
        }

        $csv[] = implode(';', [
            'STATE',
            $stateId,
            $red,
            $green,
            $blue
        ]);
    }

    // =================================================
    // 7. ENVOI AU MOBILE
    // =================================================

    echo implode("\n", $csv) . "\n";

} catch (PDOException $e) {

    error_log('NEXORA getstates DB error: ' . $e->getMessage());

    sendError('Database error', 500);

} catch (Throwable $e) {

    error_log('NEXORA getstates error: ' . $e->getMessage());

    sendError('Internal server error', 500);
}
