<?php
require_once 'config.php';
requireAdmin();

$db = getDB();
$admin_id = (int)getCurrentUserId();
$admin_name = getCurrentUsername();
$env_admin = getenv('ADMIN_USERNAME') ?: '';
$message = '';
$message_type = '';

function dbRun($db, $sql, $params = []) {
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue(':' . $key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    return $stmt->execute();
}

function deleteStoredFile($file) {
    $path = __DIR__ . '/uploads/' . basename($file['file_type']) . '/' . basename($file['stored_name']);
    if (is_file($path)) {
        @unlink($path);
    }
}

function getUserById($db, $id) {
    return dbRun($db, 'SELECT id, username, is_admin FROM users WHERE id = :id', ['id' => $id])
        ->fetchArray(SQLITE3_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        $message = 'Invalid request. Page refresh karke dobara try karo.';
        $message_type = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        $target_id = (int)($_POST['target_id'] ?? 0);

        if ($action === 'toggle_admin') {
            $user = getUserById($db, $target_id);
            if (!$user) {
                $message = 'User nahi mila.';
                $message_type = 'error';
            } elseif ($target_id === $admin_id) {
                $message = 'Apni admin role change nahi kar sakte.';
                $message_type = 'error';
            } elseif ($user['username'] === $env_admin) {
                $message = 'Main admin (ADMIN_USERNAME) ki role change nahi ho sakti.';
                $message_type = 'error';
            } else {
                $new_role = $user['is_admin'] ? 0 : 1;
                dbRun($db, 'UPDATE users SET is_admin = :role WHERE id = :id', ['role' => $new_role, 'id' => $target_id]);
                $message = $user['username'] . ($new_role ? ' ab admin hai.' : ' ki admin role hata di gayi.');
                $message_type = 'success';
            }
        } elseif ($action === 'delete_user') {
            $user = getUserById($db, $target_id);
            if (!$user) {
                $message = 'User nahi mila.';
                $message_type = 'error';
            } elseif ($target_id === $admin_id) {
                $message = 'Apni account delete nahi kar sakte.';
                $message_type = 'error';
            } elseif ($user['username'] === $env_admin) {
                $message = 'Main admin (ADMIN_USERNAME) delete nahi ho sakta.';
                $message_type = 'error';
            } else {
                $db->exec('BEGIN');
                $files = dbRun($db, 'SELECT id, stored_name, file_type FROM files WHERE user_id = :id', ['id' => $target_id]);
                while ($file = $files->fetchArray(SQLITE3_ASSOC)) {
                    deleteStoredFile($file);
                }
                dbRun($db, 'DELETE FROM image_shares WHERE file_id IN (SELECT id FROM files WHERE user_id = :id) OR shared_with_user_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM files WHERE user_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM websites WHERE user_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM remember_tokens WHERE user_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM users WHERE id = :id', ['id' => $target_id]);
                $db->exec('COMMIT');
                $message = $user['username'] . ' aur uski saari files delete ho gayi.';
                $message_type = 'success';
            }
        } elseif ($action === 'delete_file') {
            $file = dbRun($db, 'SELECT id, stored_name, file_type, original_name FROM files WHERE id = :id', ['id' => $target_id])
                ->fetchArray(SQLITE3_ASSOC);
            if (!$file) {
                $message = 'File nahi mili.';
                $message_type = 'error';
            } else {
                deleteStoredFile($file);
                dbRun($db, 'DELETE FROM image_shares WHERE file_id = :id', ['id' => $target_id]);
                dbRun($db, 'DELETE FROM files WHERE id = :id', ['id' => $target_id]);
                $message = '"' . $file['original_name'] . '" delete ho gayi.';
                $message_type = 'success';
            }
        }
    }
}

// Stats
$stats = [
    'users'     => dbRun($db, 'SELECT COUNT(*) AS c FROM users')->fetchArray(SQLITE3_ASSOC)['c'],
    'admins'    => dbRun($db, 'SELECT COUNT(*) AS c FROM users WHERE is_admin = 1')->fetchArray(SQLITE3_ASSOC)['c'],
    'files'     => dbRun($db, 'SELECT COUNT(*) AS c FROM files')->fetchArray(SQLITE3_ASSOC)['c'],
    'websites'  => dbRun($db, 'SELECT COUNT(*) AS c FROM websites')->fetchArray(SQLITE3_ASSOC)['c'],
    'storage'   => dbRun($db, 'SELECT COALESCE(SUM(file_size), 0) AS c FROM files')->fetchArray(SQLITE3_ASSOC)['c'],
    'downloads' => dbRun($db, 'SELECT COALESCE(SUM(downloads), 0) AS c FROM files')->fetchArray(SQLITE3_ASSOC)['c'],
];

// Users list
$users = [];
$res = dbRun($db, 'SELECT u.id, u.username, u.email, u.is_admin, u.created_at, u.last_login,
                          (SELECT COUNT(*) FROM files f WHERE f.user_id = u.id) AS file_count
                   FROM users u ORDER BY u.id DESC LIMIT 200');
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $users[] = $row;
}

// Files list
$files = [];
$res = dbRun($db, 'SELECT f.id, f.original_name, f.file_type, f.file_size, f.downloads, f.created_at, u.username
                   FROM files f JOIN users u ON u.id = f.user_id
                   ORDER BY f.id DESC LIMIT 200');
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $files[] = $row;
}

$csrf = csrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel - FileShare Pro</title>
    <link rel="stylesheet" href="assets/theme.css">
</head>
<body>
    <div class="navbar">
        <h1>🛡️ Admin Panel</h1>
        <div>
            <span>👤 <?= htmlspecialchars($admin_name) ?></span>
            <a href="dashboard.php">Dashboard</a>
            <a href="bots.php">🤖 Bots</a>
            <a href="logout.php">Logout</a>
        </div>
    </div>

    <div class="container">
        <?php if ($message): ?>
            <div class="msg msg-<?= $message_type === 'success' ? 'success' : 'error' ?>"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <div class="stats">
            <div class="stat"><div class="value"><?= (int)$stats['users'] ?></div><div class="label">Users</div></div>
            <div class="stat"><div class="value"><?= (int)$stats['admins'] ?></div><div class="label">Admins</div></div>
            <div class="stat"><div class="value"><?= (int)$stats['files'] ?></div><div class="label">Files</div></div>
            <div class="stat"><div class="value"><?= (int)$stats['websites'] ?></div><div class="label">Websites</div></div>
            <div class="stat"><div class="value"><?= formatFileSize((int)$stats['storage']) ?></div><div class="label">Storage</div></div>
            <div class="stat"><div class="value"><?= (int)$stats['downloads'] ?></div><div class="label">Downloads</div></div>
        </div>

        <div class="card">
            <h2>Users (latest 200)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>ID</th><th>Username</th><th>Email</th><th>Role</th><th>Files</th><th>Joined</th><th>Last login</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($users as $u): ?>
                        <?php $is_self = (int)$u['id'] === $admin_id; $is_main = $u['username'] === $env_admin; ?>
                        <tr>
                            <td><?= (int)$u['id'] ?></td>
                            <td><?= htmlspecialchars($u['username']) ?><?= $is_self ? ' <span class="muted">(you)</span>' : '' ?></td>
                            <td><?= htmlspecialchars($u['email']) ?></td>
                            <td><span class="badge <?= $u['is_admin'] ? 'badge-admin' : 'badge-user' ?>"><?= $u['is_admin'] ? 'Admin' : 'User' ?></span></td>
                            <td><?= (int)$u['file_count'] ?></td>
                            <td><?= htmlspecialchars($u['created_at']) ?></td>
                            <td><?= htmlspecialchars($u['last_login'] ?? '-') ?></td>
                            <td>
                                <?php if (!$is_self && !$is_main): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                        <input type="hidden" name="action" value="toggle_admin">
                                        <input type="hidden" name="target_id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn btn-blue" type="submit"><?= $u['is_admin'] ? 'Remove admin' : 'Make admin' ?></button>
                                    </form>
                                    <form method="post" onsubmit="return confirm('<?= htmlspecialchars($u['username'], ENT_QUOTES) ?> aur uski saari files permanently delete ho jayengi. Pakka?');">
                                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                        <input type="hidden" name="action" value="delete_user">
                                        <input type="hidden" name="target_id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn btn-red" type="submit">Delete</button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted">protected</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <h2>Files (latest 200)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>ID</th><th>Name</th><th>Type</th><th>Size</th><th>Owner</th><th>Downloads</th><th>Uploaded</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($files as $f): ?>
                        <tr>
                            <td><?= (int)$f['id'] ?></td>
                            <td><?= htmlspecialchars($f['original_name']) ?></td>
                            <td><?= htmlspecialchars($f['file_type']) ?></td>
                            <td><?= formatFileSize((int)$f['file_size']) ?></td>
                            <td><?= htmlspecialchars($f['username']) ?></td>
                            <td><?= (int)$f['downloads'] ?></td>
                            <td><?= htmlspecialchars($f['created_at']) ?></td>
                            <td>
                                <form method="post" onsubmit="return confirm('Ye file permanently delete ho jayegi. Pakka?');">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="delete_file">
                                    <input type="hidden" name="target_id" value="<?= (int)$f['id'] ?>">
                                    <button class="btn btn-red" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>
