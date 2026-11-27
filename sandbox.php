<?php
date_default_timezone_set('Europe/Kiev');
ini_set('memory_limit', '64M');
ignore_user_abort(true);

$bot_file   = __DIR__ . '/bot.php';
$run_log    = __DIR__ . '/bot_run.log';
$state_file = __DIR__ . '/sandbox_state.json';
$log_file   = __DIR__ . '/sandbox.log';
$php_bin    = '/data/data/com.alfanla.android.pws/bin/php';

function is_proc_alive($pid) {
    if (!$pid || $pid <= 0) return false;
    clearstatcache(true, "/proc/{$pid}");
    return file_exists("/proc/{$pid}");
}

function s_log($msg) {
    global $log_file;
    @file_put_contents($log_file, "[" . date("H:i:s") . "] " . $msg . "\n", FILE_APPEND | LOCK_EX);
}

$default_state = array('pid' => 0, 'active' => false);
if (!file_exists($state_file)) {
    file_put_contents($state_file, json_encode($default_state), LOCK_EX);
}

$state = json_decode(file_get_contents($state_file), true);
if (!is_array($state)) {
    $state = $default_state;
}

// ==========================================
// API ОБРОБНИК
// ==========================================
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = isset($_GET['action']) ? $_GET['action'] : '';

    if ($action === 'clear_log') {
        @file_put_contents($log_file, "[" . date("H:i:s") . "] 🧹 Журнал очищено.\n", LOCK_EX);
        echo json_encode(array('ok' => true));
        exit();
    }

    if ($action === 'toggle') {
        $pid = isset($state['pid']) ? (int)$state['pid'] : 0;
        $alive = is_proc_alive($pid);

        if (!$alive) {
            $php_exec = file_exists($php_bin) ? $php_bin : PHP_BINARY;

            if (!file_exists($bot_file)) {
                s_log("❌ Файл бота не знайдено: {$bot_file}");
            } else {
                @unlink($run_log);

                $cmd = "cd " . escapeshellarg(__DIR__) . " && exec " . escapeshellarg($php_exec) . " " . escapeshellarg($bot_file) . " </dev/null > " . escapeshellarg($run_log) . " 2>&1 & echo $!";
                $out = array();
                exec($cmd, $out);
                $new_pid = (!empty($out[0])) ? (int)trim($out[0]) : 0;

                usleep(250000);

                if ($new_pid > 0 && is_proc_alive($new_pid)) {
                    $state['pid'] = $new_pid;
                    $state['active'] = true;
                    s_log("▶️ Запущено бота (PID: {$new_pid})");
                } else {
                    $raw_err = file_exists($run_log) ? trim(file_get_contents($run_log)) : '';
                    $clean_err = trim(str_ireplace(array('Content-type: text/html; charset=utf-8', 'X-Powered-By: PHP/5.5.15'), '', $raw_err));
                    $err_short = substr(str_replace("\n", " ", $clean_err), 0, 110);

                    s_log("❌ Збій старту: " . ($err_short ? $err_short : "Не вдалося закріпити процес"));
                    $state['pid'] = 0;
                    $state['active'] = false;
                }
            }
        } else {
            exec("kill -9 {$pid} 2>/dev/null");
            s_log("⏹ Зупинено бота (PID: {$pid})");
            $state['pid'] = 0;
            $state['active'] = false;
        }

        file_put_contents($state_file, json_encode($state), LOCK_EX);
        echo json_encode(array('ok' => true, 'bot' => $state));
        exit();
    }

    if ($action === 'status') {
        $curr_pid = isset($state['pid']) ? (int)$state['pid'] : 0;
        if ($curr_pid > 0 && !is_proc_alive($curr_pid)) {
            $state['pid'] = 0;
            $state['active'] = false;
            file_put_contents($state_file, json_encode($state), LOCK_EX);
            s_log("ℹ️ Процес бота завершився");
        }

        $raw = file_exists($log_file) ? file($log_file) : array();
        echo json_encode(array('bot' => $state, 'logs' => implode("", array_slice($raw, -12))));
        exit();
    }
}

$init_pid = isset($state['pid']) ? (int)$state['pid'] : 0;
$init_alive = is_proc_alive($init_pid);
?>
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>🎛 Пульт бота</title>
    <style>
        body { font-family: monospace; background: #0d1117; color: #c9d1d9; padding: 14px; display: flex; justify-content: center; }
        .box { width: 100%; max-width: 640px; }
        .card { background: #161b22; border: 1px solid #30363d; border-radius: 8px; padding: 14px; margin-bottom: 12px; }
        .row { display: flex; justify-content: space-between; align-items: center; background: #21262d; padding: 12px 14px; border-radius: 6px; }
        .btn { padding: 8px 16px; border-radius: 6px; border: none; cursor: pointer; font-weight: bold; font-size: 0.85rem; }
        .btn-on { background: rgba(46,160,67,0.2); color: #3fb950; border: 1px solid #3fb950; }
        .btn-off { background: rgba(218,54,51,0.2); color: #f85149; border: 1px solid #f85149; }
        .btn-action { background: #30363d; color: #f0f6fc; padding: 5px 10px; font-size: 0.75rem; border-radius: 4px; border: none; cursor: pointer; }
        .btn-action:hover { background: #484f58; }
        .log-win { background: #05070a; border: 1px solid #30363d; border-radius: 6px; padding: 10px; font-size: 0.78rem; height: 150px; overflow-y: auto; color: #8b949e; white-space: pre-wrap; word-break: break-all; }
    </style>
</head>
<body>
<div class="box">
    <div class="card">
        <h3 style="margin: 0 0 12px 0; color: #f0f6fc;">🎛 Пульт керування ботом</h3>
        <div class="row">
            <div>
                <strong style="color: #f0f6fc;">bot.php</strong>
                <div style="font-size: 0.75rem; color: #8b949e;" id="pid-info">
                    <?php echo $init_alive ? "PID: {$init_pid} (Працює)" : "Вимкнено"; ?>
                </div>
            </div>
            <button id="btn-toggle" onclick="toggleBot()" class="btn <?php echo $init_alive ? 'btn-on' : 'btn-off'; ?>">
                <?php echo $init_alive ? 'УВІМКНЕНО' : 'ВИМКНЕНО'; ?>
            </button>
        </div>
    </div>

    <div class="card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span style="font-size: 0.8rem; text-transform: uppercase; color: #8b949e;">Журнал подій</span>
            <div style="display: flex; gap: 6px;">
                <button onclick="copyLog()" id="btn-copy" class="btn-action">📋 Копіювати лог</button>
                <button onclick="clearLog()" class="btn-action">🧹 Очистити</button>
            </div>
        </div>
        <div class="log-win" id="log-box">Завантаження журналу...</div>
    </div>
</div>

<script>
async function toggleBot() {
    const btn = document.getElementById('btn-toggle');
    if (btn) btn.textContent = '...';
    try {
        await fetch('sandbox.php?api=1&action=toggle');
    } catch (e) {}
    setTimeout(refresh, 300);
}

async function clearLog() {
    await fetch('sandbox.php?api=1&action=clear_log');
    refresh();
}

function copyLog() {
    const logBox = document.getElementById('log-box');
    const text = logBox.textContent || '';
    const btn = document.getElementById('btn-copy');

    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(() => flashCopy(btn));
    } else {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try {
            document.execCommand('copy');
            flashCopy(btn);
        } catch (err) {}
        document.body.removeChild(ta);
    }
}

function flashCopy(btn) {
    const orig = btn.textContent;
    btn.textContent = '✅ Скопійовано!';
    setTimeout(() => { btn.textContent = orig; }, 2000);
}

async function refresh() {
    try {
        const res = await fetch('sandbox.php?api=1&action=status');
        if (!res.ok) return;
        const d = await res.json();
        const b = d.bot || { pid: 0 };
        const alive = b.pid > 0;

        const btn = document.getElementById('btn-toggle');
        const pInfo = document.getElementById('pid-info');
        if (btn) {
            btn.className = 'btn ' + (alive ? 'btn-on' : 'btn-off');
            btn.textContent = alive ? 'УВІМКНЕНО' : 'ВИМКНЕНО';
        }
        if (pInfo) {
            pInfo.textContent = alive ? ('PID: ' + b.pid + ' (Працює)') : 'Вимкнено';
        }

        const lBox = document.getElementById('log-box');
        lBox.textContent = d.logs || '(Порожньо)';
        lBox.scrollTop = lBox.scrollHeight;
    } catch (e) {}
}

setInterval(refresh, 4000);
refresh();
</script>
</body>
</html>
