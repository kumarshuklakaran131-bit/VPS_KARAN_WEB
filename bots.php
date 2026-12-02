<?php
require_once 'config.php';
requireAdmin();

// ---------- Settings ----------
const BOT_RUNTIMES = ['python' => '🐍 Python', 'node' => '🟢 Node.js'];
const BOT_SOURCES  = ['upload' => 'Single file upload', 'github' => 'GitHub repo'];
const BOT_LOG_LINES = 300;

$db = getDB();
$admin_id = (int)getCurrentUserId();
$message = '';
$message_type = 'success';

// ---------- Helpers ----------
function dbq($db, $sql, $params = []) {
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue(':' . $key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    return $stmt->execute();
}

function getBot($db, $id) {
    return dbq($db, 'SELECT * FROM bots WHERE id = :id', ['id' => (int)$id])->fetchArray(SQLITE3_ASSOC);
}

function botDir($id) {
    return rtrim(BOTS_DIR, '/') . '/' . (int)$id;
}

function shQuote($value) {
    return "'" . str_replace("'", "'\\''", (string)$value) . "'";
}

function rrmdir($dir) {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

// Process zombie to nahi hai, ye /proc se check hota hai (Linux/Docker)
function pidRunning($pid) {
    $pid = (int)$pid;
    if ($pid <= 0) {
        return false;
    }
    $stat = @file_get_contents('/proc/' . $pid . '/stat');
    if ($stat === false) {
        return false;
    }
    $after = substr($stat, strrpos($stat, ')') + 2);
    $state = $after[0] ?? '';
    return $state !== 'Z' && $state !== 'X';
}

function stopBot($bot) {
    $pid = (int)($bot['pid'] ?? 0);
    if ($pid <= 0 || !pidRunning($pid)) {
        return;
    }
    // Poore process group ko band karo (runner + bot dono)
    shell_exec('kill -TERM -' . $pid . ' 2>/dev/null'); // dash: '--' use nahi hota
    for ($i = 0; $i < 25 && pidRunning($pid); $i++) {
        usleep(200000);
    }
    if (pidRunning($pid)) {
        shell_exec('kill -KILL -' . $pid . ' 2>/dev/null');
    }
}

function parseEnvText($text) {
    $vars = [];
    foreach (preg_split('/\r\n|\n|\r/', (string)$text) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
            $vars[$m[1]] = trim($m[2]);
        }
    }
    return $vars;
}

function writeEnvFile($dir, $envText) {
    $lines = [];
    foreach (parseEnvText($envText) as $key => $value) {
        $lines[] = $key . '=' . shQuote($value);
    }
    file_put_contents($dir . '/bot.env', implode("\n", $lines) . "\n");
    @chmod($dir . '/bot.env', 0600);
}

// Har bot ke liye runner script: build, phir start (same process group me)
function writeRunner($dir, $bot) {
    $packages = array_filter(preg_split('/[\s,]+/', trim((string)$bot['packages'])));
    $pkg_args = implode(' ', array_map('escapeshellarg', $packages));
    $entry = escapeshellarg($bot['entry_file']);

    if ($bot['runtime'] === 'python') {
        $build = "python3 -m venv venv\n"
            . "./venv/bin/pip install -q --upgrade pip\n"
            . "if [ -f requirements.txt ]; then ./venv/bin/pip install -q -r requirements.txt; fi\n";
        if ($pkg_args !== '') {
            $build .= "./venv/bin/pip install -q $pkg_args\n";
        }
        $start = trim((string)$bot['start_cmd']) !== '' ? trim($bot['start_cmd']) : "./venv/bin/python -u $entry";
    } else {
        $build = "if [ -f package.json ]; then npm install --omit=dev --no-audit --no-fund; fi\n";
        if ($pkg_args !== '') {
            $build .= "npm install --no-audit --no-fund $pkg_args\n";
        }
        $start = trim((string)$bot['start_cmd']) !== '' ? trim($bot['start_cmd']) : "node $entry";
    }

    $script = "#!/bin/sh\n"
        . "cd \"\$(dirname \"\$0\")/src\" || exit 1\n"
        . "set -a\n. ../bot.env\nset +a\n"
        . "export PYTHONUNBUFFERED=1\n"
        . "echo \"[deploy] \$(date '+%Y-%m-%d %H:%M:%S') build shuru\"\n"
        . "if [ -d .git ]; then git pull --ff-only || echo '[deploy] git pull fail hua, purana code chalega'; fi\n"
        . "( set -e\n" . $build . ")\n"
        . "if [ \$? -ne 0 ]; then echo '[deploy] build FAILED'; exit 1; fi\n"
        . "echo '[deploy] build OK, bot start ho raha hai'\n"
        . "exec $start\n";

    file_put_contents($dir . '/runner.sh', $script);
}

function startBot($db, $bot) {
    $dir = botDir($bot['id']);
    stopBot($bot);
    if (!is_dir($dir . '/src')) {
        return false;
    }
    writeEnvFile($dir, $bot['env_text']);
    writeRunner($dir, $bot);

    // setsid se alag session, taaki Apache request khatam hone par bhi bot chale
    $cmd = 'cd ' . escapeshellarg($dir) . ' && (setsid sh runner.sh > ' . escapeshellarg($dir . '/bot.log')
        . ' 2>&1 < /dev/null & echo $!)';
    $pid = (int)trim((string)shell_exec($cmd));

    dbq($db, 'UPDATE bots SET pid = :pid, last_started = CURRENT_TIMESTAMP WHERE id = :id', [
        'pid' => $pid,
        'id' => (int)$bot['id'],
    ]);
    return $pid > 0;
}

function readLogTail($file, $lines) {
    if (!is_file($file)) {
        return '(abhi koi log nahi)';
    }
    $all = @file($file, FILE_IGNORE_NEW_LINES);
    if ($all === false) {
        return '(log read nahi ho paaya)';
    }
    return implode("\n", array_slice($all, -$lines));
}

// Status: running (process zinda hai) / failed (build fail) / stopped
function botStatus($bot) {
    if (pidRunning($bot['pid'])) {
        return 'running';
    }
    $tail = readLogTail(botDir($bot['id']) . '/bot.log', 15);
    return (strpos($tail, 'build FAILED') !== false) ? 'failed' : 'stopped';
}

function statusBadge($status) {
    $labels = ['running' => '● Running', 'stopped' => '○ Stopped', 'failed' => '✕ Failed'];
    return '<span class="badge badge-' . $status . '">' . $labels[$status] . '</span>';
}

function validEntry($name) {
    return (bool)preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,80}$/', $name);
}

function validPackages($text) {
    return $text === '' || (bool)preg_match('/^[A-Za-z0-9_.@<>=!~*\-\[\], \/:]{0,300}$/', $text);
}

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        $message = 'Request expire ho gayi. Page refresh karke dobara try karo.';
        $message_type = 'error';
    } else {
        @set_time_limit(600);
        $action = $_POST['action'] ?? '';

        if ($action === 'create') {
            $name = trim($_POST['name'] ?? '');
            $source = $_POST['source'] ?? 'upload';
            $runtime = $_POST['runtime'] ?? 'python';
            $packages = trim($_POST['packages'] ?? '');
            $start_cmd = trim($_POST['start_cmd'] ?? '');
            $env_text = (string)($_POST['env_text'] ?? '');
            $repo_url = trim($_POST['repo_url'] ?? '');
            $entry = trim($_POST['entry_file'] ?? 'main.py');
            $ext = $runtime === 'node' ? 'js' : 'py';

            if ($name === '' || mb_strlen($name) > 60) {
                $message = 'Bot ka naam 1 se 60 characters ka hona chahiye.';
                $message_type = 'error';
            } elseif (!isset(BOT_RUNTIMES[$runtime]) || !isset(BOT_SOURCES[$source])) {
                $message = 'Runtime ya source galat hai.';
                $message_type = 'error';
            } elseif (!validPackages($packages)) {
                $message = 'Packages ke naam me galat characters hain.';
                $message_type = 'error';
            } elseif (mb_strlen($start_cmd) > 300 || strlen($env_text) > 5000) {
                $message = 'Start command ya env vars bahut lambe hain.';
                $message_type = 'error';
            } else {
                $upload_ok = false;
                if ($source === 'upload') {
                    $file = $_FILES['bot_file'] ?? null;
                    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                        $message = 'Bot ki file select karo (max 1 MB).';
                        $message_type = 'error';
                    } elseif ($file['size'] > UPLOAD_MAX_SIZE) {
                        $message = 'File bahut badi hai. Maximum size: ' . formatFileSize(UPLOAD_MAX_SIZE);
                        $message_type = 'error';
                    } elseif (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== $ext) {
                        $message = "Is runtime ke liye file .$ext honi chahiye.";
                        $message_type = 'error';
                    } else {
                        $entry = basename($file['name']);
                        $upload_ok = validEntry($entry);
                        if (!$upload_ok) {
                            $message = 'File ka naam sirf letters, numbers, _ . - ho sakta hai.';
                            $message_type = 'error';
                        }
                    }
                } else {
                    if (!preg_match('#^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(\.git)?/?$#', $repo_url)) {
                        $message = 'GitHub URL sahi nahi hai. Example: https://github.com/user/repo';
                        $message_type = 'error';
                    } elseif (!validEntry($entry)) {
                        $message = 'Entry file ka naam sahi nahi hai (jaise main.py ya index.js).';
                        $message_type = 'error';
                    } else {
                        $upload_ok = true;
                    }
                }

                if ($upload_ok) {
                    dbq($db, 'INSERT INTO bots (owner_id, name, source, repo_url, runtime, entry_file, packages, start_cmd, env_text)
                              VALUES (:owner, :name, :source, :repo, :runtime, :entry, :packages, :start, :env)', [
                        'owner' => $admin_id,
                        'name' => $name,
                        'source' => $source,
                        'repo' => $repo_url,
                        'runtime' => $runtime,
                        'entry' => $entry,
                        'packages' => $packages,
                        'start' => $start_cmd,
                        'env' => $env_text,
                    ]);
                    $id = $db->lastInsertRowID();
                    $dir = botDir($id);
                    $src = $dir . '/src';
                    @mkdir($src, 0755, true);

                    $prepared = true;
                    if ($source === 'upload') {
                        $prepared = move_uploaded_file($_FILES['bot_file']['tmp_name'], $src . '/' . $entry);
                    } else {
                        $clone = shell_exec('timeout 180 git clone --depth 1 --quiet ' . escapeshellarg($repo_url) . ' '
                            . escapeshellarg($src) . ' 2>&1; echo "EXIT:$?"');
                        $prepared = is_dir($src . '/.git');
                        if (!$prepared) {
                            @mkdir($dir, 0755, true);
                            file_put_contents($dir . '/bot.log', "[deploy] GitHub clone fail hua (repo public hona chahiye):\n" . $clone);
                        }
                    }

                    if (!$prepared) {
                        rrmdir($dir);
                        dbq($db, 'DELETE FROM bots WHERE id = :id', ['id' => $id]);
                        $message = 'Source taiyar nahi ho paaya. Repo (public?) ya file check karo.';
                        $message_type = 'error';
                    } else {
                        $bot = getBot($db, $id);
                        if (startBot($db, $bot)) {
                            $message = "\"$name\" deploy ho gaya aur start ho raha hai. Logs dekho.";
                        } else {
                            $message = "\"$name\" save ho gaya, par start nahi hua. Logs dekho.";
                            $message_type = 'error';
                        }
                    }
                }
            }
        } elseif (in_array($action, ['restart', 'stop', 'delete', 'update_env'], true)) {
            $bot = getBot($db, $_POST['bot_id'] ?? 0);
            if (!$bot) {
                $message = 'Bot nahi mila.';
                $message_type = 'error';
            } elseif ($action === 'restart') {
                $ok = startBot($db, $bot);
                $message = $ok ? "\"{$bot['name']}\" restart ho raha hai." : 'Restart fail hua. Logs dekho.';
                $message_type = $ok ? 'success' : 'error';
            } elseif ($action === 'stop') {
                stopBot($bot);
                dbq($db, 'UPDATE bots SET pid = 0 WHERE id = :id', ['id' => (int)$bot['id']]);
                $message = "\"{$bot['name']}\" stop ho gaya.";
            } elseif ($action === 'update_env') {
                $env_text = (string)($_POST['env_text'] ?? '');
                if (strlen($env_text) > 5000) {
                    $message = 'Env vars bahut lambe hain.';
                    $message_type = 'error';
                } else {
                    dbq($db, 'UPDATE bots SET env_text = :env WHERE id = :id', ['env' => $env_text, 'id' => (int)$bot['id']]);
                    $bot['env_text'] = $env_text;
                    if (pidRunning($bot['pid'])) {
                        startBot($db, $bot);
                        $message = 'Env vars save ho gaye, bot naye settings ke saath restart ho raha hai.';
                    } else {
                        $message = 'Env vars save ho gaye. Bot start karo to ye lagu honge.';
                    }
                }
            } elseif ($action === 'delete') {
                stopBot($bot);
                rrmdir(botDir($bot['id']));
                dbq($db, 'DELETE FROM bots WHERE id = :id', ['id' => (int)$bot['id']]);
                $message = "\"{$bot['name']}\" delete ho gaya.";
            }
        }
    }
}

// ---------- Logs view ----------
$log_bot = null;
if (isset($_GET['logs'])) {
    $log_bot = getBot($db, $_GET['logs']);
}

$bots = [];
if (!$log_bot) {
    $res = dbq($db, 'SELECT * FROM bots ORDER BY id DESC');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $bots[] = $row;
    }
}
$csrf = csrfToken();
?>
<!DOCTYPE html>
<html lang="hi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bot Hosting - FileShare Pro</title>
    <link rel="stylesheet" href="assets/theme.css">
</head>
<body>
    <div class="navbar">
        <h1>🤖 Bot Hosting</h1>
        <div class="user-info">
            <span>👤 <?= htmlspecialchars(getCurrentUsername()) ?></span>
            <a href="dashboard.php">Dashboard</a>
            <a href="admin.php">Admin</a>
            <a href="logout.php">Logout</a>
        </div>
    </div>

    <div class="container">
        <?php if ($message): ?>
            <div class="msg msg-<?= $message_type === 'success' ? 'success' : 'error' ?>"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <?php if ($log_bot): ?>
            <div class="card">
                <div class="bot-head">
                    <h2>📜 Logs: <?= htmlspecialchars($log_bot['name']) ?></h2>
                    <div class="btn-row">
                        <?= statusBadge(botStatus($log_bot)) ?>
                        <a class="btn-small btn-blue" href="bots.php?logs=<?= (int)$log_bot['id'] ?>">🔄 Refresh</a>
                        <a class="btn-small btn-gray" href="bots.php">← Wapas</a>
                    </div>
                </div>
                <pre class="log-box"><?= htmlspecialchars(readLogTail(botDir($log_bot['id']) . '/bot.log', BOT_LOG_LINES)) ?></pre>
            </div>
            <script>setTimeout(function () { location.reload(); }, 5000);</script>
        <?php else: ?>

        <div class="card">
            <h2 class="rainbow-text">🚀 Naya Bot Deploy Karo</h2>
            <p class="hint" style="margin-bottom: 14px;">Telegram bot ka code do, BOT_TOKEN env me dalo, aur deploy dabao. Build aur start apne aap ho jayenge.</p>
            <form method="post" enctype="multipart/form-data" class="block">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="create">

                <div class="form-group">
                    <label>Bot ka naam</label>
                    <input type="text" name="name" maxlength="60" placeholder="Mera Telegram Bot" required>
                </div>

                <div class="form-group">
                    <label>Runtime</label>
                    <select name="runtime">
                        <?php foreach (BOT_RUNTIMES as $key => $label): ?>
                            <option value="<?= $key ?>"><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Source (kahan se deploy karein)</label>
                    <div class="tabs">
                        <label class="tab" style="margin:0"><input type="radio" name="source" value="upload" checked style="width:auto"> 📄 Single file upload</label>
                        <label class="tab" style="margin:0"><input type="radio" name="source" value="github" style="width:auto"> 🐙 GitHub repo</label>
                    </div>
                </div>

                <div class="form-group">
                    <label>Bot file (single file: .py ya .js, max 1 MB)</label>
                    <input type="file" name="bot_file" accept=".py,.js">
                    <p class="hint">Upload ke liye sirf ye file use hogi. Yaad rakho, <b>Entry file</b> ka naam bhi wahi hona chahiye (upload me automatic hai).</p>
                </div>

                <div class="form-group">
                    <label>GitHub repo URL (sirf public repo)</label>
                    <input type="url" name="repo_url" placeholder="https://github.com/user/my-telegram-bot">
                </div>

                <div class="form-group">
                    <label>Entry file (GitHub ke liye, jaise main.py ya index.js)</label>
                    <input type="text" name="entry_file" value="main.py" maxlength="81">
                </div>

                <div class="form-group">
                    <label>Extra packages (space se alag karo)</label>
                    <input type="text" name="packages" placeholder="python-telegram-bot==21.* (node ke liye: node-telegram-bot-api)">
                    <p class="hint">Python: <code>python-telegram-bot==21.*</code> &nbsp; Node: <code>node-telegram-bot-api</code></p>
                </div>

                <div class="form-group">
                    <label>Start command (khali chhodo to default chalega)</label>
                    <input type="text" name="start_cmd" placeholder="./venv/bin/python -u main.py   ya   node index.js">
                </div>

                <div class="form-group">
                    <label>Env vars (ek line me ek: KEY=VALUE)</label>
                    <textarea name="env_text" placeholder="BOT_TOKEN=123456:ABC-your-telegram-token"></textarea>
                    <p class="hint">Telegram token @BotFather se milta hai. Ye token kisi ko dikhaya nahi jata (list me masked rehta hai).</p>
                </div>

                <button type="submit" class="btn-full">🚀 Deploy Bot</button>
            </form>
        </div>

        <div class="section-title">📦 Deployed Bots</div>

        <?php if (!$bots): ?>
            <div class="empty-state card">
                <div class="icon">🤖</div>
                <p>Abhi koi bot deploy nahi hua. Upar form se pehla bot deploy karo.</p>
            </div>
        <?php else: ?>
            <div class="bot-grid">
            <?php foreach ($bots as $bot): $status = botStatus($bot); ?>
                <div class="card bot-card">
                    <div class="bot-head">
                        <h3>🤖 <?= htmlspecialchars($bot['name']) ?></h3>
                        <?= statusBadge($status) ?>
                    </div>
                    <div class="bot-meta">
                        Runtime: <b><?= htmlspecialchars(BOT_RUNTIMES[$bot['runtime']] ?? $bot['runtime']) ?></b><br>
                        Entry: <code><?= htmlspecialchars($bot['entry_file']) ?></code><br>
                        Source: <?= $bot['source'] === 'github' ? '<code>' . htmlspecialchars($bot['repo_url']) . '</code>' : 'Single file' ?><br>
                        Start: <code><?= htmlspecialchars($bot['start_cmd'] !== '' ? $bot['start_cmd'] : 'default') ?></code><br>
                        Last start: <?= htmlspecialchars($bot['last_started'] ?? 'kabhi nahi') ?>
                    </div>
                    <div class="btn-row">
                        <form method="post"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="restart"><input type="hidden" name="bot_id" value="<?= (int)$bot['id'] ?>"><button class="btn-small btn-green" type="submit"><?= $bot['source'] === 'github' ? '⬇️ Pull & Restart' : '▶ Start / Restart' ?></button></form>
                        <form method="post"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="stop"><input type="hidden" name="bot_id" value="<?= (int)$bot['id'] ?>"><button class="btn-small btn-orange" type="submit">■ Stop</button></form>
                        <a class="btn-small btn-blue" href="bots.php?logs=<?= (int)$bot['id'] ?>">📜 Logs</a>
                        <form method="post" onsubmit="return confirm('Bot aur uski files permanently delete ho jayengi. Pakka?');"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="bot_id" value="<?= (int)$bot['id'] ?>"><button class="btn-small btn-red" type="submit">🗑 Delete</button></form>
                    </div>
                    <details class="env-box">
                        <summary>⚙️ Env vars edit karo (BOT_TOKEN)</summary>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="update_env">
                            <input type="hidden" name="bot_id" value="<?= (int)$bot['id'] ?>">
                            <textarea name="env_text"><?= htmlspecialchars($bot['env_text'] ?? '') ?></textarea>
                            <button class="btn-small btn-blue" type="submit" style="margin-top:8px">💾 Save & Apply</button>
                        </form>
                    </details>
                </div>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</body>
</html>
