<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$message = '';
$message_type = '';

// Handle video upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $file_id = $_POST['file_id'] ?? 0;
        $stmt = $db->prepare('SELECT stored_name FROM files WHERE id = :id AND user_id = :user_id AND file_type = "video"');
        $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
        $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $file = $result->fetchArray(SQLITE3_ASSOC);
        
        if ($file) {
            $file_path = __DIR__ . '/uploads/video/' . $file['stored_name'];
            if (file_exists($file_path)) {
                unlink($file_path);
            }
            
            $stmt = $db->prepare('DELETE FROM files WHERE id = :id');
            $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $message = 'Video file deleted successfully!';
            $message_type = 'success';
        }
    } elseif (isset($_FILES['video_file']) && $_FILES['video_file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['video_file'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed_ext = ['mp4', 'avi', 'mov', 'wmv', 'flv', 'webm', 'mkv'];
        
        if (!in_array($file_ext, $allowed_ext)) {
            $message = 'Invalid file type. Allowed: MP4, AVI, MOV, WMV, FLV, WEBM, MKV';
            $message_type = 'error';
        } elseif ($file['size'] > UPLOAD_MAX_SIZE) {
            $message = 'File too large. Maximum size: ' . formatFileSize(UPLOAD_MAX_SIZE);
            $message_type = 'error';
        } else {
            $upload_dir = __DIR__ . '/uploads/video';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $stored_name = generateRandomString() . '.' . $file_ext;
            $target_path = $upload_dir . '/' . $stored_name;
            
            if (move_uploaded_file($file['tmp_name'], $target_path)) {
                $download_link = getBaseUrl() . '/download.php?file=' . $stored_name . '&type=video';
                
                $stmt = $db->prepare('INSERT INTO files (user_id, file_type, original_name, stored_name, file_size, download_link) VALUES (:user_id, :file_type, :original_name, :stored_name, :file_size, :download_link)');
                $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
                $stmt->bindValue(':file_type', 'video', SQLITE3_TEXT);
                $stmt->bindValue(':original_name', $file['name'], SQLITE3_TEXT);
                $stmt->bindValue(':stored_name', $stored_name, SQLITE3_TEXT);
                $stmt->bindValue(':file_size', $file['size'], SQLITE3_INTEGER);
                $stmt->bindValue(':download_link', $download_link, SQLITE3_TEXT);
                $stmt->execute();
                
                $message = 'Video uploaded successfully!';
                $message_type = 'success';
            } else {
                $message = 'Failed to upload video file';
                $message_type = 'error';
            }
        }
    }
}

// Get user video files
$stmt = $db->prepare('SELECT * FROM files WHERE user_id = :user_id AND file_type = "video" ORDER BY created_at DESC');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$video_files = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $video_files[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Video Sharing - FileShare Pro</title>
    <link rel="stylesheet" href="assets/theme.css">
</head>
<body>
    <div class="navbar">
        <h1>🎬 Video Sharing</h1>
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?= $message_type ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        
        <div class="upload-section">
            <h2 class="section-title">Upload Video</h2>
            <form method="POST" enctype="multipart/form-data">
                <div class="form-group">
                    <label>Select Video File (MP4, AVI, MOV, WMV, FLV, WEBM, MKV)</label>
                    <input type="file" name="video_file" id="videoInput" accept=".mp4,.avi,.mov,.wmv,.flv,.webm,.mkv" required>
                    <small style="color: #666;">Maximum file size: <?= formatFileSize(UPLOAD_MAX_SIZE) ?></small>
                </div>
                
                <div id="videoProgressContainer" style="display: none; margin-bottom: 8px;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 10px;">
                        <span id="videoFileName"></span>
                        <span id="videoUploadStatus"></span>
                    </div>
                    <div style="background: #e0e0e0; border-radius: 5px; height: 20px; overflow: hidden;">
                        <div id="videoProgressBar" style="background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%); height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-size: 10px; font-weight: 600;">0%</div>
                    </div>
                </div>
                
                <div style="display: flex; gap: 6px;">
                    <button type="submit" class="btn" id="videoSubmitBtn">Upload Video</button>
                    <button type="button" class="btn" id="videoCancelBtn" style="display: none; background: #999;" onclick="cancelVideoUpload()">Cancel</button>
                </div>
            </form>
        </div>
        
        <div class="files-list">
            <h2 class="section-title">Your Video Files (<?= count($video_files) ?>)</h2>
            
            <?php if (empty($video_files)): ?>
                <div class="empty-state">
                    <p>No video files uploaded yet. Upload your first video above!</p>
                </div>
            <?php else: ?>
                <?php foreach ($video_files as $file): ?>
                    <div class="file-item">
                        <div class="file-info">
                            <h3>🎬 <?= htmlspecialchars($file['original_name']) ?></h3>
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
        const videoForm = document.querySelector('form');
        const videoInput = document.getElementById('videoInput');
        const videoProgressContainer = document.getElementById('videoProgressContainer');
        const videoProgressBar = document.getElementById('videoProgressBar');
        const videoFileName = document.getElementById('videoFileName');
        const videoUploadStatus = document.getElementById('videoUploadStatus');
        const videoSubmitBtn = document.getElementById('videoSubmitBtn');
        const videoCancelBtn = document.getElementById('videoCancelBtn');
        let videoXhr = null;
        
        videoInput.addEventListener('change', function() {
            if (this.files.length > 0) {
                const file = this.files[0];
                videoFileName.textContent = 'File: ' + file.name + ' (' + formatFileSize(file.size) + ')';
            }
        });
        
        videoForm.addEventListener('submit', function(e) {
            e.preventDefault();
            
            if (!videoInput.files.length) {
                alert('Please select a video file');
                return;
            }
            
            const file = videoInput.files[0];
            const formData = new FormData();
            formData.append('video_file', file);
            
            videoProgressContainer.style.display = 'block';
            videoSubmitBtn.disabled = true;
            videoCancelBtn.style.display = 'inline-block';
            
            videoXhr = new XMLHttpRequest();
            
            videoXhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable) {
                    const percentComplete = (e.loaded / e.total) * 100;
                    videoProgressBar.style.width = percentComplete + '%';
                    videoProgressBar.textContent = Math.round(percentComplete) + '%';
                    videoUploadStatus.textContent = formatFileSize(e.loaded) + ' / ' + formatFileSize(e.total);
                }
            });
            
            videoXhr.addEventListener('load', function() {
                if (videoXhr.status === 200) {
                    videoProgressBar.style.width = '100%';
                    videoProgressBar.textContent = '100%';
                    videoUploadStatus.textContent = 'Complete!';
                    setTimeout(() => {
                        location.reload();
                    }, 800);
                }
            });
            
            videoXhr.addEventListener('error', function() {
                alert('Upload failed');
                resetVideoUpload();
            });
            
            videoXhr.addEventListener('abort', function() {
                alert('Upload cancelled');
                resetVideoUpload();
            });
            
            function resetVideoUpload() {
                videoSubmitBtn.disabled = false;
                videoCancelBtn.style.display = 'none';
                videoProgressContainer.style.display = 'none';
                videoProgressBar.style.width = '0%';
                videoProgressBar.textContent = '0%';
                videoUploadStatus.textContent = '';
            }
            
            function cancelVideoUpload() {
                if (videoXhr) {
                    videoXhr.abort();
                }
            }
            
            videoXhr.open('POST', window.location.href);
            videoXhr.send(formData);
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
