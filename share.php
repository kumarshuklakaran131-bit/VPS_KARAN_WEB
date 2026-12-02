<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$message = '';
$message_type = '';

// Create file_shares table if not exists
$db->exec("CREATE TABLE IF NOT EXISTS file_shares (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    file_id INTEGER NOT NULL,
    shared_with_user_id INTEGER NOT NULL,
    shared_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (file_id) REFERENCES files(id),
    FOREIGN KEY (shared_with_user_id) REFERENCES users(id)
)");

// Handle file upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'share') {
        $file_id = $_POST['file_id'] ?? 0;
        $share_username = trim($_POST['share_username'] ?? '');
        
        if (empty($share_username)) {
            $message = 'Please enter a username';
            $message_type = 'error';
        } else {
            $stmt = $db->prepare('SELECT id FROM users WHERE username = :username');
            $stmt->bindValue(':username', $share_username, SQLITE3_TEXT);
            $result = $stmt->execute();
            $share_user = $result->fetchArray(SQLITE3_ASSOC);
            
            if (!$share_user) {
                $message = 'User not found';
                $message_type = 'error';
            } elseif ($share_user['id'] == $user_id) {
                $message = 'Cannot share with yourself';
                $message_type = 'error';
            } else {
                $stmt = $db->prepare('INSERT OR IGNORE INTO file_shares (file_id, shared_with_user_id) VALUES (:file_id, :user_id)');
                $stmt->bindValue(':file_id', $file_id, SQLITE3_INTEGER);
                $stmt->bindValue(':user_id', $share_user['id'], SQLITE3_INTEGER);
                $stmt->execute();
                
                $message = 'File shared with ' . htmlspecialchars($share_username) . '!';
                $message_type = 'success';
            }
        }
    } elseif (isset($_FILES['share_file']) && $_FILES['share_file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['share_file'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if ($file['size'] > UPLOAD_MAX_SIZE) {
            $message = 'File too large. Maximum size: ' . formatFileSize(UPLOAD_MAX_SIZE);
            $message_type = 'error';
        } else {
            $upload_dir = __DIR__ . '/uploads/files';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $stored_name = generateRandomString() . '.' . $file_ext;
            $target_path = $upload_dir . '/' . $stored_name;
            
            if (move_uploaded_file($file['tmp_name'], $target_path)) {
                $download_link = getBaseUrl() . '/download.php?file=' . $stored_name . '&type=files&name=' . urlencode($file['name']);
                
                $stmt = $db->prepare('INSERT INTO files (user_id, file_type, original_name, stored_name, file_size, download_link) VALUES (:user_id, :file_type, :original_name, :stored_name, :file_size, :download_link)');
                $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
                $stmt->bindValue(':file_type', 'files', SQLITE3_TEXT);
                $stmt->bindValue(':original_name', $file['name'], SQLITE3_TEXT);
                $stmt->bindValue(':stored_name', $stored_name, SQLITE3_TEXT);
                $stmt->bindValue(':file_size', $file['size'], SQLITE3_INTEGER);
                $stmt->bindValue(':download_link', $download_link, SQLITE3_TEXT);
                $stmt->execute();
                
                $message = 'File uploaded successfully! <button onclick="copyLink(\'' . htmlspecialchars($download_link) . '\')" style="background: #667eea; color: white; border: none; padding: 4px 10px; border-radius: 3px; cursor: pointer; font-size: 11px; margin-left: 8px;">📋 Copy Link</button>';
                $message_type = 'success';
            } else {
                $message = 'Failed to upload file';
                $message_type = 'error';
            }
        }
    }
}

// Get all user files with share info
$stmt = $db->prepare('
    SELECT f.*, 
           COUNT(DISTINCT s.shared_with_user_id) as share_count,
           GROUP_CONCAT(u.username, ", ") as shared_with_users
    FROM files f
    LEFT JOIN file_shares s ON f.id = s.file_id
    LEFT JOIN users u ON s.shared_with_user_id = u.id
    WHERE f.user_id = :user_id AND f.file_type IN ("files", "audio", "video")
    GROUP BY f.id
    ORDER BY f.created_at DESC
');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$all_files = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $all_files[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>File Sharing - FileShare Pro</title>
    <link rel="stylesheet" href="assets/theme.css">
</head>
<body>
    <div class="navbar">
        <h1>📤 File Sharing</h1>
        <a href="dashboard.php">← Back</a>
    </div>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <?= $message ?>
            </div>
        <?php endif; ?>
        
        <div class="upload-section">
            <h2 class="section-title">📤 Upload & Share File</h2>
            <form method="POST" enctype="multipart/form-data" id="uploadForm">
                <div class="form-group">
                    <label>Select File</label>
                    <input type="file" name="share_file" id="fileInput" required>
                    <small style="color: #666; font-size: 10px;">Max: <?= formatFileSize(UPLOAD_MAX_SIZE) ?></small>
                </div>
                
                <div class="progress-container" id="progressContainer">
                    <div class="progress-info">
                        <span id="fileName"></span>
                        <span id="uploadStatus"></span>
                    </div>
                    <div class="progress-bar-bg">
                        <div class="progress-bar" id="progressBar">0%</div>
                    </div>
                </div>
                
                <div style="display: flex; gap: 6px;">
                    <button type="submit" class="btn" id="submitBtn">Upload</button>
                    <button type="button" class="btn btn-cancel" id="cancelBtn" style="display: none;" onclick="cancelUpload()">Cancel</button>
                </div>
            </form>
        </div>
        
        <div class="files-list">
            <h2 class="section-title">📁 Your Files (<?= count($all_files) ?>)</h2>
            
            <?php if (empty($all_files)): ?>
                <div class="empty-state">
                    📤 No files to share yet.
                </div>
            <?php else: ?>
                <?php foreach ($all_files as $file): ?>
                    <div class="file-item">
                        <div class="file-info">
                            <h3>
                                <span class="badge"><?= strtoupper($file['file_type']) ?></span>
                                <?= htmlspecialchars($file['original_name']) ?>
                            </h3>
                            <p>Size: <?= formatFileSize($file['file_size']) ?> | Downloads: <?= $file['downloads'] ?> | <?= date('M d, y', strtotime($file['created_at'])) ?></p>
                            <p style="font-size: 9px; color: #999;">Real: <?= htmlspecialchars($file['stored_name']) ?></p>
                            
                            <div class="link-box">
                                <input type="text" value="<?= htmlspecialchars($file['download_link']) ?>" readonly id="link-<?= $file['id'] ?>">
                                <button onclick="copyLink(<?= $file['id'] ?>)">Copy</button>
                            </div>
                            
                            <div class="share-form">
                                <form method="POST" style="display: flex; gap: 4px; width: 100%;">
                                    <input type="hidden" name="action" value="share">
                                    <input type="hidden" name="file_id" value="<?= $file['id'] ?>">
                                    <input type="text" name="share_username" placeholder="Share with..." required style="flex: 1;">
                                    <button type="submit">Share</button>
                                </form>
                            </div>
                            
                            <?php if ($file['share_count'] > 0): ?>
                                <div class="share-info">
                                    <strong>Shared:</strong> <?= htmlspecialchars($file['shared_with_users']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        const uploadForm = document.getElementById('uploadForm');
        const fileInput = document.getElementById('fileInput');
        const progressContainer = document.getElementById('progressContainer');
        const progressBar = document.getElementById('progressBar');
        const fileName = document.getElementById('fileName');
        const uploadStatus = document.getElementById('uploadStatus');
        const submitBtn = document.getElementById('submitBtn');
        const cancelBtn = document.getElementById('cancelBtn');
        let xhr = null;
        
        fileInput.addEventListener('change', function() {
            if (this.files.length > 0) {
                const file = this.files[0];
                fileName.textContent = file.name + ' (' + formatFileSize(file.size) + ')';
            }
        });
        
        uploadForm.addEventListener('submit', function(e) {
            e.preventDefault();
            
            if (!fileInput.files.length) {
                alert('Please select a file');
                return;
            }
            
            const file = fileInput.files[0];
            const formData = new FormData();
            formData.append('share_file', file);
            
            progressContainer.style.display = 'block';
            submitBtn.disabled = true;
            cancelBtn.style.display = 'inline-block';
            
            xhr = new XMLHttpRequest();
            
            xhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable) {
                    const percentComplete = (e.loaded / e.total) * 100;
                    progressBar.style.width = percentComplete + '%';
                    progressBar.textContent = Math.round(percentComplete) + '%';
                    uploadStatus.textContent = formatFileSize(e.loaded) + ' / ' + formatFileSize(e.total);
                }
            });
            
            xhr.addEventListener('load', function() {
                if (xhr.status === 200) {
                    progressBar.style.width = '100%';
                    progressBar.textContent = '100%';
                    uploadStatus.textContent = 'Complete!';
                    setTimeout(() => {
                        location.reload();
                    }, 800);
                }
            });
            
            xhr.addEventListener('error', function() {
                alert('Upload failed');
                resetUpload();
            });
            
            xhr.addEventListener('abort', function() {
                alert('Upload cancelled');
                resetUpload();
            });
            
            xhr.open('POST', window.location.href);
            xhr.send(formData);
        });
        
        function cancelUpload() {
            if (xhr) {
                xhr.abort();
            }
        }
        
        function resetUpload() {
            submitBtn.disabled = false;
            cancelBtn.style.display = 'none';
            progressContainer.style.display = 'none';
            progressBar.style.width = '0%';
            progressBar.textContent = '0%';
            uploadStatus.textContent = '';
        }
        
        function formatFileSize(bytes) {
            if (bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return Math.round((bytes / Math.pow(k, i)) * 100) / 100 + ' ' + sizes[i];
        }
        
        function copyLink(id) {
            const input = document.getElementById('link-' + id);
            input.select();
            document.execCommand('copy');
            alert('Link copied!');
        }
    </script>
</body>
</html>
