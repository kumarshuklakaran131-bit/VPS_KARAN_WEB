<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$message = '';
$message_type = '';

// Handle audio upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $file_id = $_POST['file_id'] ?? 0;
        $stmt = $db->prepare('SELECT stored_name FROM files WHERE id = :id AND user_id = :user_id AND file_type = "audio"');
        $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
        $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $file = $result->fetchArray(SQLITE3_ASSOC);
        
        if ($file) {
            $file_path = __DIR__ . '/uploads/audio/' . $file['stored_name'];
            if (file_exists($file_path)) {
                unlink($file_path);
            }
            
            $stmt = $db->prepare('DELETE FROM files WHERE id = :id');
            $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $message = 'Audio file deleted successfully!';
            $message_type = 'success';
        }
    } elseif (isset($_FILES['audio_file']) && $_FILES['audio_file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['audio_file'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed_ext = ['mp3', 'wav', 'ogg', 'm4a', 'flac'];
        
        if (!in_array($file_ext, $allowed_ext)) {
            $message = 'Invalid file type. Allowed: MP3, WAV, OGG, M4A, FLAC';
            $message_type = 'error';
        } elseif ($file['size'] > UPLOAD_MAX_SIZE) {
            $message = 'File too large. Maximum size: ' . formatFileSize(UPLOAD_MAX_SIZE);
            $message_type = 'error';
        } else {
            $upload_dir = __DIR__ . '/uploads/audio';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $stored_name = generateRandomString() . '.' . $file_ext;
            $target_path = $upload_dir . '/' . $stored_name;
            
            if (move_uploaded_file($file['tmp_name'], $target_path)) {
                $download_link = getBaseUrl() . '/download.php?file=' . $stored_name . '&type=audio';
                
                $stmt = $db->prepare('INSERT INTO files (user_id, file_type, original_name, stored_name, file_size, download_link) VALUES (:user_id, :file_type, :original_name, :stored_name, :file_size, :download_link)');
                $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
                $stmt->bindValue(':file_type', 'audio', SQLITE3_TEXT);
                $stmt->bindValue(':original_name', $file['name'], SQLITE3_TEXT);
                $stmt->bindValue(':stored_name', $stored_name, SQLITE3_TEXT);
                $stmt->bindValue(':file_size', $file['size'], SQLITE3_INTEGER);
                $stmt->bindValue(':download_link', $download_link, SQLITE3_TEXT);
                $stmt->execute();
                
                $message = 'Audio uploaded successfully!';
                $message_type = 'success';
            } else {
                $message = 'Failed to upload audio file';
                $message_type = 'error';
            }
        }
    }
}

// Get user audio files
$stmt = $db->prepare('SELECT * FROM files WHERE user_id = :user_id AND file_type = "audio" ORDER BY created_at DESC');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$audio_files = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $audio_files[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audio Sharing - FileShare Pro</title>
    <link rel="stylesheet" href="assets/theme.css">
</head>
<body>
    <div class="navbar">
        <h1>🎵 Audio Sharing</h1>
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        
        <div class="upload-section">
            <h2 class="section-title">Upload Audio</h2>
            <form method="POST" enctype="multipart/form-data">
                <div class="form-group">
                    <label>Select Audio File (MP3, WAV, OGG, M4A, FLAC)</label>
                    <input type="file" name="audio_file" id="audioInput" accept=".mp3,.wav,.ogg,.m4a,.flac" required>
                    <small style="color: #666;">Maximum file size: <?= formatFileSize(UPLOAD_MAX_SIZE) ?></small>
                </div>
                
                <div id="audioProgressContainer" style="display: none; margin-bottom: 8px;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 10px;">
                        <span id="audioFileName"></span>
                        <span id="audioUploadStatus"></span>
                    </div>
                    <div style="background: #e0e0e0; border-radius: 5px; height: 20px; overflow: hidden;">
                        <div id="audioProgressBar" style="background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-size: 10px; font-weight: 600;">0%</div>
                    </div>
                </div>
                
                <div style="display: flex; gap: 6px;">
                    <button type="submit" class="btn" id="audioSubmitBtn">Upload Audio</button>
                    <button type="button" class="btn" id="audioCancelBtn" style="display: none; background: #999;" onclick="cancelAudioUpload()">Cancel</button>
                </div>
            </form>
        </div>
        
        <div class="files-list">
            <h2 class="section-title">Your Audio Files (<?= count($audio_files) ?>)</h2>
            
            <?php if (empty($audio_files)): ?>
                <div class="empty-state">
                    <p>No audio files uploaded yet. Upload your first audio above!</p>
                </div>
            <?php else: ?>
                <?php foreach ($audio_files as $file): ?>
                    <div class="file-item">
                        <div class="file-info">
                            <h3>🎵 <?= htmlspecialchars($file['original_name']) ?></h3>
                            <p>Size: <?= formatFileSize($file['file_size']) ?> | Downloads: <?= $file['downloads'] ?> | Uploaded: <?= date('M d, Y', strtotime($file['created_at'])) ?></p>
                            <div class="link-box">
                                <input type="text" value="<?= htmlspecialchars($file['download_link']) ?>" readonly id="link-<?= $file['id'] ?>">
                                <button onclick="copyLink(<?= $file['id'] ?>)">Copy</button>
                            </div>
                        </div>
                        <div class="file-actions">
                            <a href="<?= htmlspecialchars($file['download_link']) ?>" class="btn btn-small">Download</a>
                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this file?')">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="file_id" value="<?= $file['id'] ?>">
                                <button type="submit" class="btn btn-small btn-danger">Delete</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        const audioForm = document.querySelector('form');
        const audioInput = document.getElementById('audioInput');
        const audioProgressContainer = document.getElementById('audioProgressContainer');
        const audioProgressBar = document.getElementById('audioProgressBar');
        const audioFileName = document.getElementById('audioFileName');
        const audioUploadStatus = document.getElementById('audioUploadStatus');
        const audioSubmitBtn = document.getElementById('audioSubmitBtn');
        const audioCancelBtn = document.getElementById('audioCancelBtn');
        let audioXhr = null;
        
        audioInput.addEventListener('change', function() {
            if (this.files.length > 0) {
                const file = this.files[0];
                audioFileName.textContent = 'File: ' + file.name + ' (' + formatFileSize(file.size) + ')';
            }
        });
        
        audioForm.addEventListener('submit', function(e) {
            e.preventDefault();
            
            if (!audioInput.files.length) {
                alert('Please select an audio file');
                return;
            }
            
            const file = audioInput.files[0];
            const formData = new FormData();
            formData.append('audio_file', file);
            
            audioProgressContainer.style.display = 'block';
            audioSubmitBtn.disabled = true;
            audioCancelBtn.style.display = 'inline-block';
            
            audioXhr = new XMLHttpRequest();
            
            audioXhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable) {
                    const percentComplete = (e.loaded / e.total) * 100;
                    audioProgressBar.style.width = percentComplete + '%';
                    audioProgressBar.textContent = Math.round(percentComplete) + '%';
                    audioUploadStatus.textContent = formatFileSize(e.loaded) + ' / ' + formatFileSize(e.total);
                }
            });
            
            audioXhr.addEventListener('load', function() {
                if (audioXhr.status === 200) {
                    audioProgressBar.style.width = '100%';
                    audioProgressBar.textContent = '100%';
                    audioUploadStatus.textContent = 'Complete!';
                    setTimeout(() => {
                        location.reload();
                    }, 800);
                }
            });
            
            audioXhr.addEventListener('error', function() {
                alert('Upload failed');
                resetAudioUpload();
            });
            
            audioXhr.addEventListener('abort', function() {
                alert('Upload cancelled');
                resetAudioUpload();
            });
            
            function resetAudioUpload() {
                audioSubmitBtn.disabled = false;
                audioCancelBtn.style.display = 'none';
                audioProgressContainer.style.display = 'none';
                audioProgressBar.style.width = '0%';
                audioProgressBar.textContent = '0%';
                audioUploadStatus.textContent = '';
            }
            
            function cancelAudioUpload() {
                if (audioXhr) {
                    audioXhr.abort();
                }
            }
            
            audioXhr.open('POST', window.location.href);
            audioXhr.send(formData);
        });
        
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
            alert('Link copied to clipboard!');
        }
    </script>
</body>
</html>
