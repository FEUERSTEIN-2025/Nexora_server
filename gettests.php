
<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

try {

    // Connexion à la base de données
    require_once __DIR__ . '/db_connect.php';

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new Exception('Database connection unavailable');
    }

    // Récupération des tests
    $stmt = $pdo->prepare(
        "SELECT id, test_name
         FROM nexora_tests
         ORDER BY test_name ASC"
    );

    $stmt->execute();

    $tests = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Préparation de la réponse
    $result = [];

    foreach ($tests as $test) {
        $result[] = [
            'id'   => (int) $test['id'],
            'name' => $test['test_name']
        ];
    }

    echo json_encode([
        'success' => true,
        'tests' => $result
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {

    error_log('NEXORA gettests error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Unable to retrieve tests'
    ]);
}
