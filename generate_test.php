<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

function jsonError(string $message, int $status = 400): never {
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Méthode non autorisée. Utilise une requête POST depuis create_test.php.', 405);
}

$configFile = __DIR__ . '/ai_config.php';
if (!is_file($configFile)) jsonError('Fichier ai_config.php introuvable.', 500);
$config = require $configFile;

$apiKey = trim((string)($config['api_key'] ?? ''));
$model = trim((string)($config['model'] ?? 'gpt-4.1-mini'));
if ($apiKey === '' || $apiKey === 'YOUR_OPENAI_API_KEY') {
    jsonError('Configure ta clé API OpenAI dans ai_config.php.', 500);
}

$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) jsonError('Corps JSON invalide.');

$prompt = trim((string)($input['prompt'] ?? ''));
$modulesCount = filter_var($input['modules_count'] ?? null, FILTER_VALIDATE_INT);
$sequencesCount = filter_var($input['sequences_count'] ?? null, FILTER_VALIDATE_INT);

if ($prompt === '' || mb_strlen($prompt) > 5000) jsonError('La description est obligatoire (5000 caractères maximum).');
if ($modulesCount === false || $modulesCount < 1 || $modulesCount > 16) jsonError('Nombre de modules invalide (1 à 16).');
if ($sequencesCount === false || $sequencesCount < 1 || $sequencesCount > 50) jsonError('Nombre de séquences invalide (1 à 50).');


$cellSchema = [
    'type' => 'object',
    'additionalProperties' => false,
    'properties' => [],
    'required' => []
];

for ($i = 1; $i <= $modulesCount; $i++) {
    $moduleId = (string)$i;

    $cellSchema['properties'][$moduleId] = [
        'type' => 'object',
        'additionalProperties' => false,
        'properties' => [
            'color' => [
                'anyOf' => [
                    ['type' => 'integer'],
                    ['type' => 'null']
                ]
            ],
            'goodAns' => ['type' => 'boolean']
        ],
        'required' => ['color', 'goodAns']
    ];

    $cellSchema['required'][] = $moduleId;
}



$schema = [
    'type' => 'object',
    'additionalProperties' => false,
    'properties' => [
        'test_name' => ['type' => 'string'],
        'default_start_time' => ['type' => 'integer', 'minimum' => 0],
        'default_timeout' => ['type' => 'integer', 'minimum' => 0],
        'colors' => [
            'type' => 'array',
            'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1],
                    'r' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 255],
                    'g' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 255],
                    'b' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 255],
                ],
                'required' => ['id','r','g','b']
            ]
        ],
        'modules' => [
            'type' => 'array',
            'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => ['id' => ['type' => 'integer', 'minimum' => 1]],
                'required' => ['id']
            ]
        ],
        'sequences' => [
            'type' => 'array',
            'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'start_time' => ['type' => 'integer', 'minimum' => 0],
                    'timeout' => ['type' => 'integer', 'minimum' => 0],
                'cells' => $cellSchema,
                ],
                'required' => ['start_time','timeout','cells']
            ]
        ]
    ],
    'required' => ['test_name','default_start_time','default_timeout','colors','modules','sequences']
];

$systemPrompt = "Tu es un assistant qui construit des configurations de tests pour le système NEXORA. " .
    "Réponds uniquement avec un objet conforme au schéma. " .
    "Les IDs de couleurs et modules commencent à 1. " .
    "Chaque séquence doit contenir une cellule pour chaque module, avec color=null si le module est inactif. " .
    "goodAns indique si l'activation de ce module constitue une bonne réponse. " .
    "Les valeurs RGB sont des entiers entre 0 et 255. N'invente pas de fonctions matérielles non décrites.";

$userPrompt = "Description du test :\n{$prompt}\n\n" .
    "Contraintes impératives : exactement {$modulesCount} modules et {$sequencesCount} séquences. " .
    "Ajoute les couleurs RGB nécessaires. Toutes les séquences doivent référencer uniquement des couleurs déclarées. " .
    "Les cellules doivent couvrir exactement les IDs des modules de 1 à {$modulesCount}.";

$payload = [
    'model' => $model,
    'input' => [
        ['role' => 'system', 'content' => [['type' => 'input_text', 'text' => $systemPrompt]]],
        ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $userPrompt]]],
    ],
    'text' => [
        'format' => [
            'type' => 'json_schema',
            'name' => 'nexora_test',
            'strict' => true,
            'schema' => $schema
        ]
    ]
];

$ch = curl_init('https://api.openai.com/v1/responses');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json'
    ],
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_TIMEOUT => 90
]);

$responseBody = curl_exec($ch);
$curlError = curl_error($ch);
$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($responseBody === false) jsonError('Erreur de communication avec OpenAI : ' . $curlError, 502);

$response = json_decode($responseBody, true);
if ($status < 200 || $status >= 300) {
    $message = $response['error']['message'] ?? ('Erreur API OpenAI HTTP ' . $status);
    jsonError((string)$message, 502);
}

$outputText = null;
foreach (($response['output'] ?? []) as $item) {
    foreach (($item['content'] ?? []) as $content) {
        if (($content['type'] ?? '') === 'output_text') {
            $outputText = $content['text'] ?? null;
            break 2;
        }
    }
}
if (!is_string($outputText) || $outputText === '') jsonError('La réponse OpenAI ne contient pas de JSON exploitable.', 502);

$test = json_decode($outputText, true);
if (!is_array($test)) jsonError('Le JSON généré par OpenAI est invalide.', 502);

if (count($test['modules'] ?? []) !== $modulesCount ||
    count($test['sequences'] ?? []) !== $sequencesCount) {
    jsonError('La réponse IA ne respecte pas le nombre demandé de modules ou de séquences.', 502);
}

$moduleIds = array_map(static fn($m) => (int)$m['id'], $test['modules']);
$colorIds = array_map(static fn($c) => (int)$c['id'], $test['colors']);
foreach ($test['sequences'] as $sequence) {
    foreach ($moduleIds as $moduleId) {
        if (!array_key_exists((string)$moduleId, $sequence['cells']) &&
            !array_key_exists($moduleId, $sequence['cells'])) {
            jsonError("Une séquence ne contient pas la cellule du module {$moduleId}.", 502);
        }
        $cell = $sequence['cells'][(string)$moduleId] ?? $sequence['cells'][$moduleId];
        if ($cell['color'] !== null && !in_array((int)$cell['color'], $colorIds, true)) {
            jsonError('Une séquence référence une couleur non déclarée.', 502);
        }
    }
}

echo json_encode(['test' => $test], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
