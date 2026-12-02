<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$message = '';
$message_type = '';

// Handle website upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        // Delete website
        $site_id = $_POST['site_id'] ?? 0;
        $stmt = $db->prepare('SELECT site_name FROM websites WHERE id = :id AND user_id = :user_id');
        $stmt->bindValue(':id', $site_id, SQLITE3_INTEGER);
        $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $site = $result->fetchArray(SQLITE3_ASSOC);
        
        if ($site) {
            $site_path = __DIR__ . '/uploads/websites/' . $user_id . '/' . $site['site_name'];
            if (is_dir($site_path)) {
                deleteDirectory($site_path);
            }
            
            $stmt = $db->prepare('DELETE FROM websites WHERE id = :id');
            $stmt->bindValue(':id', $site_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $message = 'Website deleted successfully!';
            $message_type = 'success';
        }
    } elseif (isset($_FILES['website_file']) || isset($_POST['html_code'])) {
        $site_name = trim($_POST['site_name'] ?? '');
        
        if (empty($site_name)) {
            $message = 'Please enter a site name';
            $message_type = 'error';
        } else {
            $site_name = preg_replace('/[^a-z0-9-]/', '', strtolower($site_name));
            
            // Check if site name exists
            $stmt = $db->prepare('SELECT id FROM websites WHERE site_name = :site_name');
            $stmt->bindValue(':site_name', $site_name, SQLITE3_TEXT);
            $result = $stmt->execute();
            
            if ($result->fetchArray()) {
                $message = 'Site name already taken. Please choose another.';
                $message_type = 'error';
            } else {
                $upload_dir = __DIR__ . '/uploads/websites/' . $user_id . '/' . $site_name;
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }
                
                $success = false;
                
                // Handle file upload
                if (isset($_FILES['website_file']) && $_FILES['website_file']['error'] === UPLOAD_ERR_OK) {
                    $file = $_FILES['website_file'];
                    $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                    
                    if ($file_ext === 'zip') {
                        // Extract ZIP
                        $zip = new ZipArchive();
                        if ($zip->open($file['tmp_name']) === TRUE) {
                            $zip->extractTo($upload_dir);
                            $zip->close();
                            $success = true;
                        }
                    } else {
                        // Single file
                        $target_file = $upload_dir . '/index.' . $file_ext;
                        if (move_uploaded_file($file['tmp_name'], $target_file)) {
                            $success = true;
                        }
                    }
                }
                
                // Handle code editor
                if (isset($_POST['html_code']) && !empty($_POST['html_code'])) {
                    $html_code = $_POST['html_code'];
                    file_put_contents($upload_dir . '/index.html', $html_code);
                    $success = true;
                }
                
                if ($success) {
                    $site_url = getBaseUrl() . '/view_site.php?user=' . $user_id . '&site=' . $site_name;
                    
                    $stmt = $db->prepare('INSERT INTO websites (user_id, site_name, site_url) VALUES (:user_id, :site_name, :site_url)');
                    $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
                    $stmt->bindValue(':site_name', $site_name, SQLITE3_TEXT);
                    $stmt->bindValue(':site_url', $site_url, SQLITE3_TEXT);
                    $stmt->execute();
                    
                    $message = 'Website uploaded successfully!';
                    $message_type = 'success';
                } else {
                    $message = 'Failed to upload website';
                    $message_type = 'error';
                }
            }
        }
    }
}

// Get user websites
$stmt = $db->prepare('SELECT * FROM websites WHERE user_id = :user_id ORDER BY created_at DESC');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$websites = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $websites[] = $row;
}

function deleteDirectory($dir) {
    if (!is_dir($dir)) return;
    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
        $path = $dir . '/' . $file;
        is_dir($path) ? deleteDirectory($path) : unlink($path);
    }
    rmdir($dir);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Website Hosting - FileShare Pro</title>
    <link rel="stylesheet" href="assets/theme.css">
</head>
<body>
    <div class="navbar">
        <h1>🌐 Website Hosting</h1>
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        
        <div class="upload-section">
            <h2 class="section-title">Upload Website</h2>
            
            <div class="tabs">
                <button class="tab active" onclick="switchTab('file')">📁 Upload File</button>
                <button class="tab" onclick="switchTab('code')">💻 Code Editor</button>
            </div>
            
            <div id="file-tab" class="tab-content active">
                <form method="POST" enctype="multipart/form-data">
                    <div class="form-group">
                        <label>Site Name (URL)</label>
                        <input type="text" name="site_name" placeholder="my-awesome-site" required>
                        <small style="color: #666;">Only lowercase letters, numbers, and hyphens allowed</small>
                    </div>
                    
                    <div class="form-group">
                        <label>Upload File (HTML, CSS, JS, PHP, or ZIP)</label>
                        <input type="file" name="website_file" accept=".html,.htm,.css,.js,.php,.zip" required>
                    </div>
                    
                    <button type="submit" class="btn">Upload Website</button>
                </form>
            </div>
            
            <div id="code-tab" class="tab-content">
                <form method="POST">
                    <div class="form-group">
                        <label>Site Name (URL)</label>
                        <input type="text" name="site_name" placeholder="my-awesome-site" required>
                    </div>
                    
                    <div class="form-group">
                        <label>HTML Code</label>
                        <textarea name="html_code" placeholder="<!DOCTYPE html>&#10;<html>&#10;<head>&#10;    <title>My Website</title>&#10;</head>&#10;<body>&#10;    <h1>Hello World!</h1>&#10;</body>&#10;</html>" required></textarea>
                    </div>
                    
                    <button type="submit" class="btn">Create Website</button>
                </form>
            </div>
        </div>
        
        <div class="websites-list">
            <h2 class="section-title">Your Websites (<?= count($websites) ?>)</h2>
            
            <?php if (empty($websites)): ?>
                <div class="empty-state">
                    <p>No websites uploaded yet. Upload your first website above!</p>
                </div>
            <?php else: ?>
                <?php foreach ($websites as $site): ?>
                    <div class="website-item">
                        <div class="website-info">
                            <h3><?= htmlspecialchars($site['site_name']) ?></h3>
                            <p><a href="<?= htmlspecialchars($site['site_url']) ?>" target="_blank"><?= htmlspecialchars($site['site_url']) ?></a></p>
                            <p style="margin-top: 5px;">Views: <?= $site['views'] ?> | Created: <?= date('M d, Y', strtotime($site['created_at'])) ?></p>
                        </div>
                        <div class="website-actions">
                            <a href="<?= htmlspecialchars($site['site_url']) ?>" target="_blank" class="btn btn-small">Visit</a>
                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this website?')">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="site_id" value="<?= $site['id'] ?>">
                                <button type="submit" class="btn btn-small btn-danger">Delete</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        function switchTab(tab) {
            document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            
            if (tab === 'file') {
                document.querySelector('.tab:nth-child(1)').classList.add('active');
                document.getElementById('file-tab').classList.add('active');
            } else {
                document.querySelector('.tab:nth-child(2)').classList.add('active');
                document.getElementById('code-tab').classList.add('active');
            }
        }
    </script>
</body>
</html>
