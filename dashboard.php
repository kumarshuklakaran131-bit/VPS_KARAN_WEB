<?php
require_once 'config.php';
requireLogin();

$db = getDB();
$user_id = getCurrentUserId();
$username = getCurrentUsername();

// Get user statistics
$stmt = $db->prepare('SELECT COUNT(*) as count FROM files WHERE user_id = :user_id');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$total_files = $result->fetchArray(SQLITE3_ASSOC)['count'];

$stmt = $db->prepare('SELECT COUNT(*) as count FROM websites WHERE user_id = :user_id');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$total_websites = $result->fetchArray(SQLITE3_ASSOC)['count'];

$stmt = $db->prepare('SELECT SUM(file_size) as total FROM files WHERE user_id = :user_id');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$total_storage = $result->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

$stmt = $db->prepare('SELECT SUM(downloads) as total FROM files WHERE user_id = :user_id');
$stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
$result = $stmt->execute();
$total_downloads = $result->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

// Get total users count
$stmt = $db->prepare('SELECT COUNT(*) as count FROM users');
$result = $stmt->execute();
$total_users = $result->fetchArray(SQLITE3_ASSOC)['count'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - FileShare Pro</title>
    <link rel="stylesheet" href="assets/theme.css">
</head>
<body>
    <div class="navbar">
        <h1>🚀 FileShare Pro</h1>
        <div class="user-info">
            <span class="username">👤 <?= htmlspecialchars($username) ?></span>
            <?php if (isAdmin()): ?><a href="bots.php" class="logout-btn">🤖 Bots</a><a href="admin.php" class="logout-btn">Admin Panel</a><?php endif; ?>
            <a href="logout.php" class="logout-btn">Logout</a>
        </div>
    </div>
    
    <div class="container">
        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card highlight">
                <div class="icon">👥</div>
                <div class="value"><?= $total_users ?></div>
                <div class="label">Total Users</div>
            </div>
            
            <div class="stat-card">
                <div class="icon">📁</div>
                <div class="value"><?= $total_files ?></div>
                <div class="label">Your Files</div>
            </div>
            
            <div class="stat-card">
                <div class="icon">🌐</div>
                <div class="value"><?= $total_websites ?></div>
                <div class="label">Your Websites</div>
            </div>
            
            <div class="stat-card">
                <div class="icon">💾</div>
                <div class="value"><?= formatFileSize($total_storage) ?></div>
                <div class="label">Storage Used</div>
            </div>
            
            <div class="stat-card">
                <div class="icon">⬇️</div>
                <div class="value"><?= $total_downloads ?></div>
                <div class="label">Downloads</div>
            </div>
        </div>
        
        <!-- Tools Section -->
        <div class="tools-section">
            <h2 class="section-title">📦 Your Tools</h2>
            <div class="tools-grid">
                <a href="website.php" class="tool-card website">
                    <div class="tool-icon">🌐</div>
                    <h3>Website Hosting</h3>
                    <p>Upload HTML, CSS, JS, PHP files or ZIP packages</p>
                </a>
                
                <a href="image.php" class="tool-card image">
                    <div class="tool-icon">🖼️</div>
                    <h3>Image Sharing</h3>
                    <p>Upload images and share with other users</p>
                </a>
                
                <a href="audio.php" class="tool-card audio">
                    <div class="tool-icon">🎵</div>
                    <h3>Audio Sharing</h3>
                    <p>Upload audio files and get shareable links</p>
                </a>
                
                <a href="video.php" class="tool-card video">
                    <div class="tool-icon">🎬</div>
                    <h3>Video Sharing</h3>
                    <p>Upload videos with direct download links</p>
                </a>
                
                <a href="files.php" class="tool-card files">
                    <div class="tool-icon">📄</div>
                    <h3>File Manager</h3>
                    <p>Upload any file type and manage content</p>
                </a>
                
                <a href="share.php" class="tool-card share">
                    <div class="tool-icon">📤</div>
                    <h3>File Sharing</h3>
                    <p>Share files with other users</p>
                </a>
                
                <a href="apk.php" class="tool-card apk">
                    <div class="tool-icon">📱</div>
                    <h3>APK Sharing</h3>
                    <p>Upload and share APK files</p>
                </a>
            </div>
        </div>
    </div>
</body>
</html>
