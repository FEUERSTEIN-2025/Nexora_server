<?php
declare(strict_types=1);

/*
 * NEXORA - Test Editor
 * Requires:
 *   - PHP 8+
 *   - PDO MySQL
 *   - db_connect.php defining $pdo (PDO connection)
 *   - Database tables from schema.sql
 *
 * Table names are built from $prefix so this file can later be integrated
 * into WordPress by replacing the initial value with $wpdb->prefix . 'nexora_'.
 */

$prefix = 'nexora_';

require_once __DIR__ . '/db_connect.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('db_connect.php must provide a valid PDO connection in $pdo.');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

$success = '';
$error = '';

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tableName(string $prefix, string $suffix): string {
    // Prefix is controlled by the application, never by request data.
    return '`' . $prefix . $suffix . '`';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_test'])) {
    $testName = trim((string)($_POST['test_name'] ?? ''));
    $defaultStartTime = filter_var($_POST['default_start_time'] ?? null, FILTER_VALIDATE_INT);
    $defaultTimeout = filter_var($_POST['default_timeout'] ?? null, FILTER_VALIDATE_INT);
    $postedColors = $_POST['colors'] ?? [];
    $postedModules = $_POST['modules'] ?? [];
    $postedSequences = $_POST['sequences'] ?? [];

    try {
        if ($testName === '' || mb_strlen($testName) > 150) {
            throw new RuntimeException('Le nom du test est obligatoire (150 caractères maximum).');
        }
        if ($defaultStartTime === false || $defaultStartTime < 0 ||
            $defaultTimeout === false || $defaultTimeout < 0) {
            throw new RuntimeException('Les temps par défaut doivent être des entiers positifs ou nuls.');
        }
        if (!is_array($postedColors) || count($postedColors) < 1 || count($postedColors) > 32) {
            throw new RuntimeException('Le test doit contenir entre 1 et 32 couleurs.');
        }
        if (!is_array($postedModules) || count($postedModules) < 1 || count($postedModules) > 32) {
            throw new RuntimeException('Le test doit contenir entre 1 et 32 modules.');
        }
        if (!is_array($postedSequences) || count($postedSequences) < 1 || count($postedSequences) > 500) {
            throw new RuntimeException('Le test doit contenir entre 1 et 500 séquences.');
        }

        $colorIds = [];
        foreach ($postedColors as $color) {
            $id = filter_var($color['color_id'] ?? null, FILTER_VALIDATE_INT);
            $r = filter_var($color['r'] ?? null, FILTER_VALIDATE_INT);
            $g = filter_var($color['g'] ?? null, FILTER_VALIDATE_INT);
            $b = filter_var($color['b'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1 || in_array($id, $colorIds, true) ||
                $r === false || $g === false || $b === false ||
                min($r, $g, $b) < 0 || max($r, $g, $b) > 255) {
                throw new RuntimeException('Une couleur contient un identifiant ou une valeur RGB invalide.');
            }
            $colorIds[] = $id;
        }

        $moduleIds = [];
        foreach ($postedModules as $module) {
            $id = filter_var($module['module_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1 || in_array($id, $moduleIds, true)) {
                throw new RuntimeException('Un identifiant de module est invalide ou dupliqué.');
            }
            $moduleIds[] = $id;
        }

        foreach ($postedSequences as $sequence) {
            $start = filter_var($sequence['start_time'] ?? null, FILTER_VALIDATE_INT);
            $timeout = filter_var($sequence['timeout'] ?? null, FILTER_VALIDATE_INT);
            if ($start === false || $start < 0 || $timeout === false || $timeout < 0) {
                throw new RuntimeException('Une séquence contient un temps invalide.');
            }
            $cells = $sequence['cells'] ?? [];
            if (!is_array($cells)) {
                throw new RuntimeException('La structure des cellules est invalide.');
            }
            foreach ($moduleIds as $moduleId) {
                $cell = $cells[$moduleId] ?? [];
                $colorId = ($cell['color_id'] ?? '') === '' ? null :
                    filter_var($cell['color_id'], FILTER_VALIDATE_INT);
                if ($colorId !== null && ($colorId === false || !in_array($colorId, $colorIds, true))) {
                    throw new RuntimeException('Une cellule référence une couleur inexistante.');
                }
            }
        }

        $testsTable = tableName($prefix, 'tests');
        $colorsTable = tableName($prefix, 'colors');
        $modulesTable = tableName($prefix, 'modules');
        $sequencesTable = tableName($prefix, 'sequences');
        $sequenceModulesTable = tableName($prefix, 'sequence_modules');

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            "INSERT INTO {$testsTable} (test_name, default_start_time, default_timeout)
             VALUES (:name, :start_time, :timeout)"
        );
        $stmt->execute([
            ':name' => $testName,
            ':start_time' => $defaultStartTime,
            ':timeout' => $defaultTimeout,
        ]);
        $testId = (int)$pdo->lastInsertId();

        $insertColor = $pdo->prepare(
            "INSERT INTO {$colorsTable} (test_id, color_id, r, g, b)
             VALUES (:test_id, :color_id, :r, :g, :b)"
        );
        foreach ($postedColors as $color) {
            $insertColor->execute([
                ':test_id' => $testId,
                ':color_id' => (int)$color['color_id'],
                ':r' => (int)$color['r'],
                ':g' => (int)$color['g'],
                ':b' => (int)$color['b'],
            ]);
        }

        $insertModule = $pdo->prepare(
            "INSERT INTO {$modulesTable} (test_id, module_id) VALUES (:test_id, :module_id)"
        );
        foreach ($moduleIds as $moduleId) {
            $insertModule->execute([':test_id' => $testId, ':module_id' => $moduleId]);
        }

        $insertSequence = $pdo->prepare(
            "INSERT INTO {$sequencesTable} (test_id, sequence_number, start_time, timeout)
             VALUES (:test_id, :sequence_number, :start_time, :timeout)"
        );
        $insertCell = $pdo->prepare(
            "INSERT INTO {$sequenceModulesTable}
             (sequence_id, module_id, color_id, goodAns)
             VALUES (:sequence_id, :module_id, :color_id, :good_ans)"
        );

        foreach (array_values($postedSequences) as $sequenceNumber => $sequence) {
            $insertSequence->execute([
                ':test_id' => $testId,
                ':sequence_number' => $sequenceNumber,
                ':start_time' => (int)$sequence['start_time'],
                ':timeout' => (int)$sequence['timeout'],
            ]);
            $sequenceId = (int)$pdo->lastInsertId();

            foreach ($moduleIds as $moduleId) {
                $cell = $sequence['cells'][$moduleId] ?? [];
                $rawColor = $cell['color_id'] ?? '';
                $colorId = ($rawColor === '') ? null : (int)$rawColor;
                $goodAns = isset($cell['goodAns']) && (string)$cell['goodAns'] === '1' ? 1 : 0;

                $insertCell->execute([
                    ':sequence_id' => $sequenceId,
                    ':module_id' => $moduleId,
                    ':color_id' => $colorId,
                    ':good_ans' => $goodAns,
                ]);
            }
        }

        $pdo->commit();
        $success = "Test « {$testName} » enregistré (ID {$testId}).";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e instanceof PDOException && (string)$e->getCode() === '23000'
            ? 'Un test portant ce nom existe déjà ou une contrainte de la base a été violée.'
            : $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>NEXORA - Test Editor</title>
<style>
*{box-sizing:border-box}
body{font-family:Arial,sans-serif;background:#f3f5f7;color:#263238;margin:0;padding:25px}
.container{max-width:1250px;margin:auto}
h1{color:#176b87}
h2{font-size:19px;border-bottom:1px solid #ddd;padding-bottom:10px}
.panel{background:white;border-radius:8px;padding:20px;margin-bottom:20px;box-shadow:0 2px 5px #0000000d}
input,select,textarea{padding:8px;border:1px solid #ccc;border-radius:4px;max-width:100%}
input[type=number]{width:90px}
input[type=text]{width:100%}
label{display:block;font-size:13px;margin-bottom:5px}
.config-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:15px}
table{width:100%;border-collapse:collapse;margin-top:12px}
th,td{padding:10px;border-bottom:1px solid #eee;text-align:center}
th{background:#f5f7f8;font-size:13px}
.color-preview{display:inline-block;width:25px;height:25px;border:1px solid #aaa;border-radius:4px;vertical-align:middle}
button{padding:9px 14px;border:0;border-radius:5px;cursor:pointer;margin:3px;background:#176b87;color:white}
button:hover{opacity:.85}
.btn-danger{background:#c0392b}
.btn-secondary{background:#607d8b}
.btn-save{background:#218838;padding:13px 30px;font-size:16px}
.sequence-table{overflow-x:auto}
.sequence-table table{min-width:800px}
.sequence-table td{min-width:125px}
.sequence-table select{width:85px}
.module-cell{display:flex;flex-direction:column;align-items:center;gap:8px}
.message{padding:12px;border-radius:5px;margin-bottom:15px}
.success{background:#d4edda;color:#155724}
.error{background:#f8d7da;color:#721c24}
.actions{display:flex;flex-wrap:wrap;gap:5px}
.ai-panel{border:1px solid #b9dce8;background:#f8fcfd}
.ai-prompt{width:100%;min-height:110px;resize:vertical}
.ai-status{margin-top:10px;white-space:pre-wrap}
.ai-help{font-size:13px;color:#546e7a;line-height:1.5}
@media(max-width:600px){body{padding:10px}.panel{padding:12px}}
</style>
</head>
<body>
<div class="container">
<h1>NEXORA – Test Editor</h1>

<?php if ($success !== ''): ?><div class="message success"><?=h($success)?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="message error"><?=h($error)?></div><?php endif; ?>

<!-- L'IA ne sauvegarde jamais directement : elle ne fait que remplir l'éditeur. -->
<div class="panel ai-panel">
    <h2>Assistant IA – Générer un test</h2>
    <p class="ai-help">Décris le test souhaité. L'IA proposera les couleurs, les modules et les séquences. Tu pourras tout vérifier et modifier dans l'éditeur avant d'enregistrer.</p>
    <label for="aiPrompt">Description du test</label>
    <textarea id="aiPrompt" class="ai-prompt" maxlength="5000" placeholder="Ex. : Test de réaction avec 4 modules. À chaque séquence, un seul module s'allume en vert et constitue la bonne réponse. Les autres restent éteints. Prévoir 20 séquences..."></textarea>
    <div class="config-grid" style="margin-top:12px">
        <div><label for="aiModulesCount">Nombre de modules</label><input id="aiModulesCount" type="number" min="1" max="16" value="4"></div>
        <div><label for="aiSequencesCount">Nombre de séquences</label><input id="aiSequencesCount" type="number" min="1" max="50" value="10"></div>
        <div style="display:flex;align-items:end"><button type="button" id="generateAiButton" onclick="generateTestWithAI()">Générer avec l'IA</button></div>
    </div>
    <div id="aiStatus" class="ai-status" role="status" aria-live="polite"></div>
</div>

<form method="POST" id="testForm">
<input type="hidden" name="save_test" value="1">

<div class="panel">
<h2>1. Test configuration</h2>
<div class="config-grid">
<div><label>Test name</label><input type="text" name="test_name" maxlength="150" required></div>
<div><label>Default start time (ms)</label><input type="number" name="default_start_time" value="1000" min="0" required></div>
<div><label>Default timeout (ms)</label><input type="number" name="default_timeout" value="3000" min="0" required></div>
</div>
</div>

<div class="panel">
<h2>2. Colors configuration</h2>
<div id="colorsContainer"></div>
<button type="button" onclick="addColor()">+ Add color</button>
</div>

<div class="panel">
<h2>3. Modules configuration</h2>
<div id="modulesContainer"></div>
<button type="button" onclick="addModule()">+ Add module</button>
</div>

<div class="panel">
<h2>4. Sequences configuration</h2>
<div class="sequence-table" id="sequencesContainer"></div>
<button type="button" onclick="addSequence()">+ Add sequence</button>
</div>

<div class="panel" style="text-align:center">
<button type="submit" class="btn-save">Save test</button>
</div>
</form>
</div>

<script>
'use strict';

let colors = [];
let modules = [];
let sequences = [];
let nextColorId = 1;
let nextModuleId = 1;

function addColor(data = null) {
    const id = data?.id ?? nextColorId++;
    nextColorId = Math.max(nextColorId, id + 1);
    colors.push({id, r:data?.r ?? 255, g:data?.g ?? 0, b:data?.b ?? 0});
    renderColors();
    renderSequences();
}

function removeColor(id) {
    const referenced = sequences.some(seq =>
        modules.some(module => seq.cells[module.id]?.color === id)
    );
    if (referenced) {
        alert("This color is used in a sequence.");
        return;
    }
    colors = colors.filter(c => c.id !== id);
    renderColors();
    renderSequences();
}

function updateColor(id, field, value) {
    const color = colors.find(c => c.id === id);
    if (!color) return;
    color[field] = Math.max(0, Math.min(255, Number(value)));
    const preview = document.getElementById('preview_' + id);
    if (preview) preview.style.background = `rgb(${color.r},${color.g},${color.b})`;
}

function renderColors() {
    let html = `<table><thead><tr><th>Color ID</th><th>Preview</th><th>R</th><th>G</th><th>B</th><th></th></tr></thead><tbody>`;
    colors.forEach((c, i) => {
        html += `<tr><td>${c.id}<input type="hidden" name="colors[${i}][color_id]" value="${c.id}"></td>
        <td><span class="color-preview" id="preview_${c.id}" style="background:rgb(${c.r},${c.g},${c.b})"></span></td>
        ${['r','g','b'].map(field => `<td><input type="number" name="colors[${i}][${field}]" value="${c[field]}" min="0" max="255" required onchange="updateColor(${c.id},'${field}',this.value)"></td>`).join('')}
        <td><button type="button" class="btn-danger" onclick="removeColor(${c.id})">X</button></td></tr>`;
    });
    document.getElementById('colorsContainer').innerHTML = html + '</tbody></table>';
}

function addModule(data = null) {
    const id = data?.id ?? nextModuleId++;
    nextModuleId = Math.max(nextModuleId, id + 1);
    if (modules.some(m => m.id === id)) return;
    modules.push({id});
    sequences.forEach(seq => {
        seq.cells[id] = {color:null, goodAns:false};
    });
    renderModules();
    renderSequences();
}

function removeModule(id) {
    if (!confirm("Remove module " + id + "?")) return;
    modules = modules.filter(m => m.id !== id);
    sequences.forEach(seq => { delete seq.cells[id]; });
    renderModules();
    renderSequences();
}

function renderModules() {
    let html = `<table><thead><tr><th>Module ID</th><th>Actions</th></tr></thead><tbody>`;
    modules.forEach((m, i) => {
        html += `<tr><td>Module ${m.id}<input type="hidden" name="modules[${i}][module_id]" value="${m.id}"></td>
        <td><button type="button" class="btn-danger" onclick="removeModule(${m.id})">Remove</button></td></tr>`;
    });
    document.getElementById('modulesContainer').innerHTML = html + '</tbody></table>';
}

function addSequence(data = null) {
    const cells = {};
    modules.forEach(m => {
        const source = data?.cells?.[m.id] ?? data?.cells?.[String(m.id)];
        cells[m.id] = {color:source?.color ?? null, goodAns:source?.goodAns ?? false};
    });
    sequences.push({
        start_time:data?.start_time ?? Number(document.querySelector('[name="default_start_time"]').value || 1000),
        timeout:data?.timeout ?? Number(document.querySelector('[name="default_timeout"]').value || 3000),
        cells
    });
    renderSequences();
}

function removeSequence(index) {
    sequences.splice(index, 1);
    renderSequences();
}

function updateCell(index, moduleId, field, value) {
    if (!sequences[index] || !sequences[index].cells[moduleId]) return;
    sequences[index].cells[moduleId][field] = value;
}

function renderSequences() {
    let html = `<table><thead><tr><th>Sequence</th>`;
    modules.forEach(m => { html += `<th>Module ${m.id}</th>`; });
    html += `<th>Start time (ms)</th><th>Timeout (ms)</th><th>Actions</th></tr></thead><tbody>`;

    sequences.forEach((seq, index) => {
        html += `<tr><td>${index}</td>`;
        modules.forEach(m => {
            const cell = seq.cells[m.id] ?? {color:null, goodAns:false};
            html += `<td><div class="module-cell">
            <select name="sequences[${index}][cells][${m.id}][color_id]"
            onchange="updateCell(${index},${m.id},'color',this.value === '' ? null : Number(this.value))">
            <option value="">Inactive</option>
            ${colors.map(c => `<option value="${c.id}" ${cell.color === c.id ? 'selected' : ''}>${c.id}</option>`).join('')}
            </select>
            <label><input type="checkbox" name="sequences[${index}][cells][${m.id}][goodAns]" value="1"
            ${cell.goodAns ? 'checked' : ''} onchange="updateCell(${index},${m.id},'goodAns',this.checked)"> Good answer</label>
            </div></td>`;
        });
        html += `<td><input type="number" name="sequences[${index}][start_time]" value="${seq.start_time}" min="0" required
        onchange="sequences[${index}].start_time=Number(this.value)"></td>
        <td><input type="number" name="sequences[${index}][timeout]" value="${seq.timeout}" min="0" required
        onchange="sequences[${index}].timeout=Number(this.value)"></td>
        <td><button type="button" class="btn-danger" onclick="removeSequence(${index})">X</button></td></tr>`;
    });
    document.getElementById('sequencesContainer').innerHTML = html + '</tbody></table>';
}

function loadGeneratedTest(test) {
    if (!test || !Array.isArray(test.colors) || !Array.isArray(test.modules) || !Array.isArray(test.sequences)) {
        throw new Error("La structure du test retourné par l'IA est incomplète.");
    }

    colors = [];
    modules = [];
    sequences = [];
    nextColorId = 1;
    nextModuleId = 1;

    test.colors.forEach(c => addColor({id:Number(c.id), r:Number(c.r), g:Number(c.g), b:Number(c.b)}));
    test.modules.forEach(m => addModule({id:Number(m.id)}));

    test.sequences.forEach(seq => {
        // Les IDs de module sont des clés d'objet JSON (donc souvent des chaînes).
        const normalizedCells = {};
        Object.entries(seq.cells || {}).forEach(([id, cell]) => {
            normalizedCells[Number(id)] = {
                color:cell.color === null ? null : Number(cell.color),
                goodAns:Boolean(cell.goodAns)
            };
        });
        addSequence({...seq, cells:normalizedCells});
    });

    document.querySelector('[name="test_name"]').value = test.test_name || 'Test généré par IA';
    document.querySelector('[name="default_start_time"]').value = Number(test.default_start_time ?? 1000);
    document.querySelector('[name="default_timeout"]').value = Number(test.default_timeout ?? 3000);

    renderColors();
    renderModules();
    renderSequences();
}

async function generateTestWithAI() {
    const prompt = document.getElementById('aiPrompt').value.trim();
    const modulesCount = Number(document.getElementById('aiModulesCount').value);
    const sequencesCount = Number(document.getElementById('aiSequencesCount').value);
    const button = document.getElementById('generateAiButton');
    const status = document.getElementById('aiStatus');

    if (!prompt) {
        status.textContent = 'Décris le test avant de lancer la génération.';
        return;
    }
    if (!Number.isInteger(modulesCount) || modulesCount < 1 || modulesCount > 16 ||
        !Number.isInteger(sequencesCount) || sequencesCount < 1 || sequencesCount > 50) {
        status.textContent = 'Modules : 1 à 16. Séquences : 1 à 50.';
        return;
    }

    button.disabled = true;
    button.textContent = 'Génération en cours…';
    status.textContent = 'L’IA prépare le test. Cela peut prendre quelques secondes…';

    try {
        const response = await fetch('generate_test.php', {
            method:'POST',
            headers:{'Content-Type':'application/json'},
            body:JSON.stringify({prompt, modules_count:modulesCount, sequences_count:sequencesCount})
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.error || `Erreur HTTP ${response.status}`);
        if (data.error) throw new Error(data.error);
        loadGeneratedTest(data.test);
        status.textContent = 'Test chargé dans l’éditeur. Vérifie-le et clique sur « Save test » pour l’enregistrer.';
    } catch (err) {
        status.textContent = 'Erreur : ' + (err?.message || String(err));
    } finally {
        button.disabled = false;
        button.textContent = 'Générer avec l’IA';
    }
}

// État initial
addColor();
addModule();
addSequence();

// Empêche un double clic pendant l'enregistrement.
document.getElementById('testForm').addEventListener('submit', function() {
    const button = this.querySelector('button[type="submit"]');
    if (button) { button.disabled = true; button.textContent = 'Saving…'; }
});
</script>
</body>
</html>
