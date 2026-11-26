<?php
function cpu_calc_metrics(array $procs, array $gantt, int $totalTime, int $quantum = 0): array {
    $n = count($procs);
    if ($n === 0) return ['gantt' => $gantt, 'processes' => [], 'metrics' => []];
    $sumW = 0; $sumT = 0; $sumR = 0; $sumB = 0; $waitings = [];
    foreach ($procs as $p) {
        $sumW += $p['waiting'];
        $sumT += $p['turnaround'];
        $sumR += $p['response'];
        $sumB += $p['burst'];
        $waitings[] = $p['waiting'];
    }
    $avgW = $sumW / $n;
    $avgT = $sumT / $n;
    $avgR = $sumR / $n;
    $thr = $totalTime > 0 ? $n / $totalTime : 0.0;
    $util = $totalTime > 0 ? ($sumB / $totalTime) * 100.0 : 0.0;
    $var = 0.0;
    foreach ($waitings as $w) $var += ($w - $avgW) * ($w - $avgW);
    $std = sqrt($var / $n);
    $fairness = $avgW > 0 ? max(0.0, 100.0 - ($std / $avgW * 100.0)) : 100.0;

    $out = [
        'gantt' => $gantt,
        'processes' => $procs,
        'metrics' => [
            'avg_waiting' => round($avgW, 2),
            'avg_turnaround' => round($avgT, 2),
            'avg_response' => round($avgR, 2),
            'throughput' => round($thr, 3),
            'cpu_utilization' => round($util, 2),
            'fairness' => round($fairness, 2),
            'total_time' => $totalTime,
        ],
    ];
    if ($quantum > 0) $out['quantum'] = $quantum;
    return $out;
}

function cpu_fcfs(array $procs): array {
    usort($procs, fn($a, $b) => $a['arrival'] <=> $b['arrival']);
    $gantt = []; $res = []; $t = 0;
    foreach ($procs as $p) {
        if ($t < $p['arrival']) {
            $gantt[] = ['pid' => 'IDLE', 'start' => $t, 'end' => $p['arrival']];
            $t = $p['arrival'];
        }
        $start = $t; $end = $t + $p['burst'];
        $gantt[] = ['pid' => $p['pid'], 'start' => $start, 'end' => $end];
        $tat = $end - $p['arrival'];
        $res[] = [
            'pid' => $p['pid'], 'arrival' => $p['arrival'], 'burst' => $p['burst'],
            'priority' => $p['priority'] ?? null, 'completion' => $end,
            'turnaround' => $tat, 'waiting' => $tat - $p['burst'], 'response' => $start - $p['arrival'],
        ];
        $t = $end;
    }
    return cpu_calc_metrics($res, $gantt, $t);
}

function cpu_sjf(array $procs): array {
    $n = count($procs); $done = array_fill(0, $n, false);
    $completed = 0; $t = 0; $gantt = []; $res = [];
    while ($completed < $n) {
        $sel = -1; $minB = PHP_INT_MAX;
        for ($i = 0; $i < $n; $i++) {
            if (!$done[$i] && $procs[$i]['arrival'] <= $t && $procs[$i]['burst'] < $minB) {
                $minB = $procs[$i]['burst']; $sel = $i;
            }
        }
        if ($sel === -1) {
            $nextA = PHP_INT_MAX;
            for ($i = 0; $i < $n; $i++) if (!$done[$i] && $procs[$i]['arrival'] < $nextA) $nextA = $procs[$i]['arrival'];
            $gantt[] = ['pid' => 'IDLE', 'start' => $t, 'end' => $nextA];
            $t = $nextA; continue;
        }
        $p = $procs[$sel]; $start = $t; $end = $t + $p['burst'];
        $gantt[] = ['pid' => $p['pid'], 'start' => $start, 'end' => $end];
        $tat = $end - $p['arrival'];
        $res[] = [
            'pid' => $p['pid'], 'arrival' => $p['arrival'], 'burst' => $p['burst'],
            'priority' => $p['priority'] ?? null, 'completion' => $end,
            'turnaround' => $tat, 'waiting' => $tat - $p['burst'], 'response' => $start - $p['arrival'],
        ];
        $t = $end; $done[$sel] = true; $completed++;
    }
    return cpu_calc_metrics($res, $gantt, $t);
}

function cpu_srtf(array $procs): array {
    $n = count($procs);
    $rem = array_map(fn($p) => $p['burst'], $procs);
    $startT = array_fill(0, $n, -1); $compT = array_fill(0, $n, 0);
    $t = 0; $completed = 0; $lastPid = ''; $segStart = 0; $gantt = [];
    while ($completed < $n) {
        $sel = -1; $minR = PHP_INT_MAX;
        for ($i = 0; $i < $n; $i++) {
            if ($procs[$i]['arrival'] <= $t && $rem[$i] > 0 && $rem[$i] < $minR) {
                $minR = $rem[$i]; $sel = $i;
            }
        }
        if ($sel === -1) {
            if ($lastPid !== '' && $lastPid !== 'IDLE') { $gantt[] = ['pid' => $lastPid, 'start' => $segStart, 'end' => $t]; $segStart = $t; }
            $lastPid = 'IDLE'; $t++; continue;
        }
        if ($startT[$sel] === -1) $startT[$sel] = $t;
        if ($lastPid !== $procs[$sel]['pid']) {
            if ($lastPid !== '') $gantt[] = ['pid' => $lastPid, 'start' => $segStart, 'end' => $t];
            $segStart = $t; $lastPid = $procs[$sel]['pid'];
        }
        $rem[$sel]--; $t++;
        if ($rem[$sel] === 0) { $completed++; $compT[$sel] = $t; }
    }
    if ($lastPid !== '') $gantt[] = ['pid' => $lastPid, 'start' => $segStart, 'end' => $t];
    $res = [];
    for ($i = 0; $i < $n; $i++) {
        $p = $procs[$i]; $tat = $compT[$i] - $p['arrival'];
        $res[] = [
            'pid' => $p['pid'], 'arrival' => $p['arrival'], 'burst' => $p['burst'],
            'priority' => $p['priority'] ?? null, 'completion' => $compT[$i],
            'turnaround' => $tat, 'waiting' => $tat - $p['burst'], 'response' => $startT[$i] - $p['arrival'],
        ];
    }
    return cpu_calc_metrics($res, $gantt, $t);
}

function cpu_rr(array $procs, int $quantum): array {
    $n = count($procs);
    $rem = array_map(fn($p) => $p['burst'], $procs);
    $firstR = array_fill(0, $n, -1); $compT = array_fill(0, $n, 0); $arrived = array_fill(0, $n, false);
    $idxOrder = range(0, $n - 1);
    usort($idxOrder, fn($a, $b) => $procs[$a]['arrival'] <=> $procs[$b]['arrival']);
    $t = $procs[$idxOrder[0]]['arrival'];
    $q = [$idxOrder[0]]; $arrived[$idxOrder[0]] = true; $gantt = [];
    while (!empty($q)) {
        $idx = array_shift($q);
        if ($firstR[$idx] === -1) $firstR[$idx] = $t;
        $exec = min($quantum, $rem[$idx]);
        $gantt[] = ['pid' => $procs[$idx]['pid'], 'start' => $t, 'end' => $t + $exec];
        $rem[$idx] -= $exec; $t += $exec;
        for ($i = 0; $i < $n; $i++) {
            if (!$arrived[$i] && $procs[$i]['arrival'] <= $t) { $q[] = $i; $arrived[$i] = true; }
        }
        if ($rem[$idx] > 0) $q[] = $idx; else $compT[$idx] = $t;
        if (empty($q)) {
            $nextP = -1; $nextA = PHP_INT_MAX;
            for ($i = 0; $i < $n; $i++) if (!$arrived[$i] && $procs[$i]['arrival'] < $nextA) { $nextA = $procs[$i]['arrival']; $nextP = $i; }
            if ($nextP !== -1) {
                $gantt[] = ['pid' => 'IDLE', 'start' => $t, 'end' => $nextA];
                $t = $nextA; $q[] = $nextP; $arrived[$nextP] = true;
            }
        }
    }
    $res = [];
    for ($i = 0; $i < $n; $i++) {
        $p = $procs[$i]; $tat = $compT[$i] - $p['arrival'];
        $res[] = [
            'pid' => $p['pid'], 'arrival' => $p['arrival'], 'burst' => $p['burst'],
            'priority' => $p['priority'] ?? null, 'completion' => $compT[$i],
            'turnaround' => $tat, 'waiting' => $tat - $p['burst'], 'response' => $firstR[$i] - $p['arrival'],
        ];
    }
    return cpu_calc_metrics($res, $gantt, $t, $quantum);
}

function cpu_priority_np(array $procs): array {
    $n = count($procs); $done = array_fill(0, $n, false);
    $completed = 0; $t = 0; $gantt = []; $res = [];
    while ($completed < $n) {
        $sel = -1; $minPr = PHP_INT_MAX;
        for ($i = 0; $i < $n; $i++) {
            if (!$done[$i] && $procs[$i]['arrival'] <= $t && ($procs[$i]['priority'] ?? 0) < $minPr) {
                $minPr = $procs[$i]['priority'] ?? 0; $sel = $i;
            }
        }
        if ($sel === -1) {
            $nextA = PHP_INT_MAX;
            for ($i = 0; $i < $n; $i++) if (!$done[$i] && $procs[$i]['arrival'] < $nextA) $nextA = $procs[$i]['arrival'];
            $gantt[] = ['pid' => 'IDLE', 'start' => $t, 'end' => $nextA];
            $t = $nextA; continue;
        }
        $p = $procs[$sel]; $start = $t; $end = $t + $p['burst'];
        $gantt[] = ['pid' => $p['pid'], 'start' => $start, 'end' => $end];
        $tat = $end - $p['arrival'];
        $res[] = [
            'pid' => $p['pid'], 'arrival' => $p['arrival'], 'burst' => $p['burst'],
            'priority' => $p['priority'] ?? 0, 'completion' => $end,
            'turnaround' => $tat, 'waiting' => $tat - $p['burst'], 'response' => $start - $p['arrival'],
        ];
        $t = $end; $done[$sel] = true; $completed++;
    }
    return cpu_calc_metrics($res, $gantt, $t);
}

function cpu_priority_p(array $procs): array {
    $n = count($procs);
    $rem = array_map(fn($p) => $p['burst'], $procs);
    $startT = array_fill(0, $n, -1); $compT = array_fill(0, $n, 0);
    $t = 0; $completed = 0; $lastPid = ''; $segStart = 0; $gantt = [];
    while ($completed < $n) {
        $sel = -1; $minPr = PHP_INT_MAX;
        for ($i = 0; $i < $n; $i++) {
            if ($procs[$i]['arrival'] <= $t && $rem[$i] > 0 && ($procs[$i]['priority'] ?? 0) < $minPr) {
                $minPr = $procs[$i]['priority'] ?? 0; $sel = $i;
            }
        }
        if ($sel === -1) {
            if ($lastPid !== '' && $lastPid !== 'IDLE') { $gantt[] = ['pid' => $lastPid, 'start' => $segStart, 'end' => $t]; $segStart = $t; }
            $lastPid = 'IDLE'; $t++; continue;
        }
        if ($startT[$sel] === -1) $startT[$sel] = $t;
        if ($lastPid !== $procs[$sel]['pid']) {
            if ($lastPid !== '') $gantt[] = ['pid' => $lastPid, 'start' => $segStart, 'end' => $t];
            $segStart = $t; $lastPid = $procs[$sel]['pid'];
        }
        $rem[$sel]--; $t++;
        if ($rem[$sel] === 0) { $completed++; $compT[$sel] = $t; }
    }
    if ($lastPid !== '') $gantt[] = ['pid' => $lastPid, 'start' => $segStart, 'end' => $t];
    $res = [];
    for ($i = 0; $i < $n; $i++) {
        $p = $procs[$i]; $tat = $compT[$i] - $p['arrival'];
        $res[] = [
            'pid' => $p['pid'], 'arrival' => $p['arrival'], 'burst' => $p['burst'],
            'priority' => $p['priority'] ?? 0, 'completion' => $compT[$i],
            'turnaround' => $tat, 'waiting' => $tat - $p['burst'], 'response' => $startT[$i] - $p['arrival'],
        ];
    }
    return cpu_calc_metrics($res, $gantt, $t);
}

function cpu_run_scheduler_php(array $processes, int $quantum): array {
    $results = [
        'FCFS' => cpu_fcfs($processes),
        'SJF'  => cpu_sjf($processes),
        'SRTF' => cpu_srtf($processes),
        'RR'   => cpu_rr($processes, $quantum),
    ];
    if (isset($processes[0]['priority']) && $processes[0]['priority'] !== null) {
        $results['Priority_NP'] = cpu_priority_np($processes);
        $results['Priority_P']  = cpu_priority_p($processes);
    }
    return $results;
}

function cpu_run_ai_php(array $processes, array $allResults): array {
    $n = count($processes);
    $bursts = array_column($processes, 'burst');
    $arrivals = array_column($processes, 'arrival');
    $avgB = array_sum($bursts) / $n;
    $var = 0.0;
    foreach ($bursts as $b) $var += ($b - $avgB) * ($b - $avgB);
    $std = sqrt($var / $n);
    $bv = $avgB > 0 ? $std / $avgB : 0.0;
    $isUniform = $bv < 0.3; $isMixed = !$isUniform && $bv < 0.7; $isDiverse = !$isUniform && !$isMixed;
    $wType = $isUniform ? 'Uniform' : ($isMixed ? 'Mixed' : 'Diverse');
    $sameA = count(array_unique($arrivals)) === 1;
    $hasPr = isset($processes[0]['priority']) && $processes[0]['priority'] !== null;

    $analysis = [
        'process_count' => $n, 'avg_burst' => round($avgB, 2),
        'max_burst' => max($bursts), 'min_burst' => min($bursts),
        'std_deviation' => round($std, 2), 'burst_variation' => round($bv, 3),
        'same_arrival' => $sameA, 'has_priority' => $hasPr,
        'workload_type' => $wType, 'is_uniform' => $isUniform, 'is_mixed' => $isMixed, 'is_diverse' => $isDiverse,
    ];

    $waiting = array_map(fn($r) => $r['metrics']['avg_waiting'], $allResults);
    $turnaround = array_map(fn($r) => $r['metrics']['avg_turnaround'], $allResults);
    $throughput = array_map(fn($r) => $r['metrics']['throughput'], $allResults);
    $fairness = array_map(fn($r) => $r['metrics']['fairness'], $allResults);
    $minW = min($waiting); $maxW = max($waiting);
    $minT = min($turnaround); $maxT = max($turnaround);
    $maxThr = max($throughput); $maxF = max($fairness);

    $scores = []; $reasoning = [];
    foreach ($allResults as $algo => $res) {
        $m = $res['metrics'];
        $s = ($maxW > $minW) ? 25 * (1 - ($m['avg_waiting'] - $minW) / ($maxW - $minW)) : 25;
        $s += ($maxT > $minT) ? 15 * (1 - ($m['avg_turnaround'] - $minT) / ($maxT - $minT)) : 15;
        if ($maxThr > 0) $s += 10 * ($m['throughput'] / $maxThr);
        if ($maxF > 0) $s += 10 * ($m['fairness'] / $maxF);

        $b = 0;
        if ($algo === 'FCFS') {
            if ($isUniform) $b += 15; if ($isDiverse) $b -= 10; if (!$sameA) $b += 10; $b += 5;
        } elseif ($algo === 'SJF') {
            $b += $isDiverse ? 25 : ($isMixed ? 18 : 8); $b += 10; if ($n > 6 && $isDiverse) $b -= 5;
        } elseif ($algo === 'SRTF') {
            $b += $isDiverse ? 22 : ($isMixed ? 18 : 10); if (!$sameA) $b += 12; if ($n > 6) $b -= 5;
        } elseif ($algo === 'RR') {
            $b += $isUniform ? 25 : ($isMixed ? 15 : 8); $b += 12;
        } elseif ($algo === 'Priority_NP') {
            if ($hasPr) { $b += 20; if ($isUniform) $b += 8; if ($n > 5) $b -= 5; } else $b -= 30;
        } elseif ($algo === 'Priority_P') {
            if ($hasPr) { $b += 22; if ($isDiverse) $b += 8; if ($n > 5) $b -= 3; } else $b -= 30;
        }
        $s += max(0, min(40, $b));
        $scores[$algo] = round($s, 2);

        $pts = [];
        if ($algo === 'FCFS') {
            $pts[] = $isDiverse ? ['type' => 'warning', 'text' => 'Convoy effect: long process delays short ones'] : ['type' => 'success', 'text' => 'Fair execution order, predictable timing'];
            $pts[] = ['type' => 'info', 'text' => 'Simple to implement, low overhead'];
        } elseif ($algo === 'SJF') {
            $pts[] = ['type' => 'success', 'text' => 'Optimal for minimizing waiting time (theoretically proven)'];
            if ($isDiverse) $pts[] = ['type' => 'success', 'text' => 'Excellent fit for diverse burst times'];
            if ($n > 5) $pts[] = ['type' => 'warning', 'text' => 'Long processes may face starvation'];
        } elseif ($algo === 'SRTF') {
            $pts[] = ['type' => 'success', 'text' => 'Best theoretical waiting time (preemptive optimization)'];
            if (!$sameA) $pts[] = ['type' => 'success', 'text' => 'Adapts efficiently to new arrivals'];
            $pts[] = ['type' => 'warning', 'text' => 'Higher context-switching overhead'];
        } elseif ($algo === 'RR') {
            $q = $res['quantum'] ?? 2;
            $pts[] = ['type' => 'info', 'text' => "Time quantum: $q units"];
            $pts[] = ['type' => 'success', 'text' => 'Fair to all processes, no starvation'];
            if ($isUniform) $pts[] = ['type' => 'success', 'text' => 'Ideal for uniform workload'];
            $pts[] = ['type' => 'success', 'text' => 'Excellent response time for interactive systems'];
        } elseif ($algo === 'Priority_NP') {
            if ($hasPr) { $pts[] = ['type' => 'success', 'text' => 'Respects user-defined priorities']; $pts[] = ['type' => 'warning', 'text' => 'Risk of low-priority starvation']; }
            else $pts[] = ['type' => 'error', 'text' => 'No priorities defined - not applicable'];
        } elseif ($algo === 'Priority_P') {
            if ($hasPr) { $pts[] = ['type' => 'success', 'text' => 'Immediate response for high-priority tasks']; $pts[] = ['type' => 'success', 'text' => 'Suitable for real-time systems']; $pts[] = ['type' => 'warning', 'text' => 'Higher context-switching overhead']; }
            else $pts[] = ['type' => 'error', 'text' => 'No priorities defined - not applicable'];
        }
        $reasoning[$algo] = $pts;
    }

    arsort($scores);
    $winner = array_key_first($scores);
    $names = [
        'FCFS' => 'First Come First Serve', 'SJF' => 'Shortest Job First',
        'SRTF' => 'Shortest Remaining Time First', 'RR' => 'Round Robin',
        'Priority_NP' => 'Priority (Non-preemptive)', 'Priority_P' => 'Priority (Preemptive)',
    ];
    $wm = $allResults[$winner]['metrics'];
    $summary = "Based on a {$wType} workload of {$n} processes (burst variation: {$analysis['burst_variation']}), **{$names[$winner]}** is the optimal choice. It achieves the best balance with waiting time of {$wm['avg_waiting']} units, throughput of {$wm['throughput']}, and fairness score of {$wm['fairness']}%.";

    return [
        'workload_analysis' => $analysis,
        'scores' => $scores,
        'reasoning' => $reasoning,
        'recommended' => $winner,
        'recommendation_summary' => $summary,
    ];
}
