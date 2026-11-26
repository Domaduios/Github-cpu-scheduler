<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
require_once __DIR__ . '/../includes/datasets.php';
require_once __DIR__ . '/engine_fallback.php';

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || !is_array($input)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON input']);
    exit;
}

if (isset($input['action']) && $input['action'] === 'get_dataset') {
    $name = $input['name'] ?? 'classic';
    echo json_encode([
        'success' => true,
        'dataset' => Datasets::getDataset($name),
    ]);
    exit;
}

if (!isset($input['processes']) || !is_array($input['processes']) || count($input['processes']) === 0) {
    http_response_code(400);
    echo json_encode(['error' => 'At least one process required']);
    exit;
}

if (count($input['processes']) > 50) {
    http_response_code(400);
    echo json_encode(['error' => 'Maximum 50 processes allowed per simulation']);
    exit;
}

$processes = [];
foreach ($input['processes'] as $idx => $p) {
    $pid = trim((string)($p['pid'] ?? ('P' . ($idx + 1))));
    $arrival = (int)($p['arrival'] ?? 0);
    $burst = (int)($p['burst'] ?? 0);
    if ($arrival < 0 || $burst <= 0) {
        http_response_code(400);
        echo json_encode(['error' => "Invalid arrival/burst for process $pid (arrival >= 0, burst >= 1 required)"]);
        exit;
    }
    $item = ['pid' => $pid, 'arrival' => $arrival, 'burst' => $burst];
    if (array_key_exists('priority', $p) && $p['priority'] !== null && $p['priority'] !== '') {
        $item['priority'] = (int)$p['priority'];
    }
    $processes[] = $item;
}

$quantum = max(1, min(100, (int)($input['quantum'] ?? 2)));

try {
    $algoEngine = 'C++';
    try {
        $results = runCppScheduler($processes, $quantum);
        if (isset($results['error'])) throw new Exception($results['error']);
    } catch (Throwable $e) {
        $results = cpu_run_scheduler_php($processes, $quantum);
        $algoEngine = 'PHP (C++ parity engine)';
    }

    $aiEngine = 'Python';
    try {
        $recommendation = runPythonAI($processes, $results);
        if (isset($recommendation['error'])) throw new Exception($recommendation['error']);
    } catch (Throwable $e) {
        $recommendation = cpu_run_ai_php($processes, $results);
        $aiEngine = 'PHP (Python parity AI)';
    }

    $winnerMetrics = $results[$recommendation['recommended']]['metrics'];
    @Datasets::saveSimulationHistory(
        $recommendation['workload_analysis']['workload_type'],
        $recommendation['workload_analysis']['process_count'],
        $recommendation['recommended'],
        $winnerMetrics
    );

    echo json_encode([
        'success' => true,
        'results' => $results,
        'ai' => $recommendation,
        'engines' => [
            'algorithms' => $algoEngine,
            'ai' => $aiEngine,
            'storage' => 'MySQL / In-Memory',
            'glue' => 'PHP',
        ],
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Calculation error: ' . $e->getMessage()]);
}

function runCppScheduler($processes, $quantum) {
    $isWindows = stripos(PHP_OS, 'WIN') === 0;
    $exeName = $isWindows ? 'scheduler.exe' : 'scheduler';
    $exePath = realpath(__DIR__ . '/../cpp/' . $exeName);
    if (!$exePath || !file_exists($exePath)) {
        throw new Exception("C++ binary not found");
    }
    $inputJson = json_encode(['processes' => $processes, 'quantum' => $quantum]);
    return executeViaStdin($exePath, $inputJson, 'C++ scheduler');
}

function runPythonAI($processes, $results) {
    $scriptPath = realpath(__DIR__ . '/../python/ai_recommender.py');
    if (!$scriptPath || !file_exists($scriptPath)) {
        throw new Exception('Python AI script not found');
    }
    $pythonCmd = detectPythonCommand();
    if (!$pythonCmd) {
        throw new Exception('Python not available');
    }
    $inputJson = json_encode(['processes' => $processes, 'results' => $results]);
    $command = escapeshellcmd($pythonCmd) . ' ' . escapeshellarg($scriptPath);
    return executeViaStdin($command, $inputJson, 'Python AI');
}

function executeViaStdin($command, $stdinData, $name) {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) throw new Exception("Failed to execute $name");
    fwrite($pipes[0], $stdinData);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $returnCode = proc_close($process);
    if ($returnCode !== 0) throw new Exception("$name failed: " . ($stderr ?: 'Unknown error'));
    $decoded = json_decode($stdout, true);
    if ($decoded === null) throw new Exception("$name returned invalid JSON");
    return $decoded;
}

function detectPythonCommand() {
    foreach (['python3', 'python', 'py'] as $cmd) {
        $checkCommand = stripos(PHP_OS, 'WIN') === 0 ? "where $cmd 2>NUL" : "which $cmd 2>/dev/null";
        $output = @shell_exec($checkCommand);
        if (!empty($output)) return $cmd;
    }
    return null;
}
