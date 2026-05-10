<?php
/**
 * PK 68 - Teen Patti Admin Panel
 * Manage users, games, settings, and stats
 */

session_start();

// ==================== DATABASE ====================
$db = new SQLite3(__DIR__ . '/teen_patti.db');
$db->exec("PRAGMA journal_mode=WAL");
$db->exec("CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT UNIQUE NOT NULL,
    password TEXT NOT NULL,
    balance REAL DEFAULT 10000,
    total_won REAL DEFAULT 0,
    total_lost REAL DEFAULT 0,
    games_played INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$db->exec("CREATE TABLE IF NOT EXISTS games (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    bet_amount REAL,
    player_hand TEXT,
    dealer_hand TEXT,
    player_rank TEXT,
    dealer_rank TEXT,
    result TEXT,
    winnings REAL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$db->exec("CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT
)");
$db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('min_bet', '100')");
$db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('max_bet', '50000')");
$db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('site_name', 'PK 68 - Teen Patti')");
$db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('admin_pass', '" . password_hash('admin123', PASSWORD_DEFAULT) . "')");

function getSetting($db, $key) {
    $stmt = $db->prepare("SELECT value FROM settings WHERE key = :key");
    $stmt->bindValue(':key', $key, SQLITE3_TEXT);
    $r = $stmt->execute()->fetchArray();
    return $r ? $r['value'] : null;
}

// ==================== ADMIN AUTH ====================
$error = '';
$success = '';

if (isset($_POST['admin_login'])) {
    $pass = $_POST['password'] ?? '';
    $stored = getSetting($db, 'admin_pass');
    if ($stored && password_verify($pass, $stored)) {
        $_SESSION['is_admin'] = true;
        header('Location: admin.php');
        exit;
    } else {
        // Fallback default password check
        if ($pass === 'admin123' && !$stored) {
            $_SESSION['is_admin'] = true;
            header('Location: admin.php');
            exit;
        }
        $error = 'Invalid admin password.';
    }
}

if (isset($_GET['logout'])) {
    unset($_SESSION['is_admin']);
    header('Location: admin.php');
    exit;
}

// ==================== ADMIN ACTIONS ====================
if (isset($_SESSION['is_admin'])) {

    // Update settings
    if (isset($_POST['save_settings'])) {
        $fields = ['site_name', 'min_bet', 'max_bet'];
        foreach ($fields as $f) {
            if (isset($_POST[$f])) {
                $stmt = $db->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (:k, :v)");
                $stmt->bindValue(':k', $f, SQLITE3_TEXT);
                $stmt->bindValue(':v', trim($_POST[$f]), SQLITE3_TEXT);
                $stmt->execute();
            }
        }
        $success = 'Settings saved successfully!';
    }

    // Change admin password
    if (isset($_POST['change_password'])) {
        $newPass = $_POST['new_password'] ?? '';
        if (strlen($newPass) >= 4) {
            $stmt = $db->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('admin_pass', :v)");
            $stmt->bindValue(':v', password_hash($newPass, PASSWORD_DEFAULT), SQLITE3_TEXT);
            $stmt->execute();
            $success = 'Admin password changed!';
        } else {
            $error = 'Password must be 4+ characters.';
        }
    }

    // Add balance to user
    if (isset($_POST['add_balance'])) {
        $userId = (int)($_POST['user_id'] ?? 0);
        $amount = (float)($_POST['amount'] ?? 0);
        if ($userId > 0 && $amount != 0) {
            $db->exec("UPDATE users SET balance = balance + $amount WHERE id = $userId");
            $success = "Balance updated! Added Rs. " . number_format($amount) . " to user #$userId";
        }
    }

    // Set balance for user
    if (isset($_POST['set_balance'])) {
        $userId = (int)($_POST['user_id'] ?? 0);
        $amount = (float)($_POST['set_amount'] ?? 0);
        if ($userId > 0 && $amount >= 0) {
            $db->exec("UPDATE users SET balance = $amount WHERE id = $userId");
            $success = "Balance set to Rs. " . number_format($amount) . " for user #$userId";
        }
    }

    // Delete user
    if (isset($_POST['delete_user'])) {
        $userId = (int)($_POST['user_id'] ?? 0);
        if ($userId > 0) {
            $db->exec("DELETE FROM users WHERE id = $userId");
            $db->exec("DELETE FROM games WHERE user_id = $userId");
            $success = "User #$userId deleted.";
        }
    }

    // Reset user stats
    if (isset($_POST['reset_stats'])) {
        $userId = (int)($_POST['user_id'] ?? 0);
        if ($userId > 0) {
            $db->exec("UPDATE users SET total_won = 0, total_lost = 0, games_played = 0 WHERE id = $userId");
            $success = "Stats reset for user #$userId";
        }
    }

    // Clear game history
    if (isset($_POST['clear_history'])) {
        $db->exec("DELETE FROM games");
        $db->exec("UPDATE users SET total_won = 0, total_lost = 0, games_played = 0");
        $success = 'All game history cleared!';
    }
}

// ==================== FETCH DATA ====================
$page = $_GET['page'] ?? 'dashboard';

// Dashboard stats
$totalUsers = $db->querySingle("SELECT COUNT(*) FROM users") ?: 0;
$totalGames = $db->querySingle("SELECT COUNT(*) FROM games") ?: 0;
$totalBets = $db->querySingle("SELECT COALESCE(SUM(bet_amount),0) FROM games") ?: 0;
$totalPayouts = $db->querySingle("SELECT COALESCE(SUM(CASE WHEN winnings > 0 THEN winnings ELSE 0 END),0) FROM games") ?: 0;
$houseProfit = $totalBets - $totalPayouts;
$todayGames = $db->querySingle("SELECT COUNT(*) FROM games WHERE DATE(created_at) = DATE('now')") ?: 0;
$todayBets = $db->querySingle("SELECT COALESCE(SUM(bet_amount),0) FROM games WHERE DATE(created_at) = DATE('now')") ?: 0;

// Users list
$users = [];
$res = $db->query("SELECT * FROM users ORDER BY created_at DESC");
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $users[] = $row;
}

// Recent games
$recentGames = [];
$res = $db->query("SELECT g.*, u.username FROM games g LEFT JOIN users u ON g.user_id = u.id ORDER BY g.created_at DESC LIMIT 50");
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $recentGames[] = $row;
}

// Top players
$topPlayers = [];
$res = $db->query("SELECT username, balance, total_won, games_played FROM users ORDER BY total_won DESC LIMIT 10");
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $topPlayers[] = $row;
}

$siteName = getSetting($db, 'site_name') ?: 'PK 68 - Teen Patti';
$minBet = getSetting($db, 'min_bet') ?: '100';
$maxBet = getSetting($db, 'max_bet') ?: '50000';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Panel - <?= htmlspecialchars($siteName) ?></title>
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body {
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    background: #0f0f23;
    color: #e0e0e0;
    min-height: 100vh;
}

/* Admin Login */
.admin-login {
    max-width: 400px;
    margin: 100px auto;
    padding: 40px;
    background: linear-gradient(145deg, #1a1a3e, #12122e);
    border-radius: 20px;
    border: 2px solid #d4af37;
    box-shadow: 0 20px 60px rgba(0,0,0,0.5);
    text-align: center;
}
.admin-login h2 {
    color: #d4af37;
    margin-bottom: 10px;
    font-size: 26px;
}
.admin-login p { color: #888; margin-bottom: 25px; font-size: 14px; }
.admin-login input {
    width: 100%;
    padding: 14px 18px;
    margin-bottom: 15px;
    border: 2px solid #333;
    border-radius: 12px;
    background: #0a0a1e;
    color: #fff;
    font-size: 16px;
    outline: none;
}
.admin-login input:focus { border-color: #d4af37; }
.admin-login button {
    width: 100%;
    padding: 14px;
    background: linear-gradient(135deg, #d4af37, #f4d03f);
    color: #1a0a2e;
    border: none;
    border-radius: 12px;
    font-size: 18px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.3s;
}
.admin-login button:hover { transform: translateY(-2px); box-shadow: 0 5px 20px rgba(212,175,55,0.4); }

/* Layout */
.admin-header {
    background: linear-gradient(90deg, #1a1a3e, #0d0d2e);
    padding: 15px 25px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 2px solid #d4af37;
}
.admin-header h1 {
    color: #d4af37;
    font-size: 22px;
}
.admin-header .admin-links {
    display: flex;
    gap: 8px;
    align-items: center;
}
.admin-header a {
    color: #d4af37;
    text-decoration: none;
    padding: 8px 16px;
    border-radius: 8px;
    font-size: 14px;
    font-weight: 600;
    transition: 0.3s;
    border: 1px solid transparent;
}
.admin-header a:hover, .admin-header a.active {
    background: rgba(212,175,55,0.15);
    border-color: #d4af37;
}
.admin-header a.logout-btn {
    background: rgba(231,76,60,0.2);
    color: #e74c3c;
    border-color: #e74c3c;
}

.admin-body { padding: 25px; max-width: 1200px; margin: 0 auto; }

/* Stats Cards */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 15px;
    margin-bottom: 30px;
}
.stat-card {
    background: linear-gradient(145deg, #1e1e4a, #15153a);
    border-radius: 15px;
    padding: 20px;
    border: 1px solid rgba(212,175,55,0.2);
    text-align: center;
}
.stat-card .stat-value {
    font-size: 28px;
    font-weight: 800;
    color: #d4af37;
    margin-bottom: 5px;
}
.stat-card .stat-label {
    font-size: 13px;
    color: #888;
    text-transform: uppercase;
    letter-spacing: 1px;
}
.stat-card.profit .stat-value { color: #2ecc71; }
.stat-card.loss .stat-value { color: #e74c3c; }

/* Sections */
.section {
    background: linear-gradient(145deg, #1a1a40, #12122e);
    border-radius: 15px;
    padding: 25px;
    margin-bottom: 25px;
    border: 1px solid rgba(212,175,55,0.15);
}
.section h3 {
    color: #d4af37;
    font-size: 18px;
    margin-bottom: 20px;
    padding-bottom: 10px;
    border-bottom: 1px solid rgba(212,175,55,0.2);
}

/* Tables */
.data-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 14px;
}
.data-table th {
    background: rgba(212,175,55,0.1);
    padding: 10px 12px;
    text-align: left;
    color: #d4af37;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: 1px;
}
.data-table td {
    padding: 10px 12px;
    border-bottom: 1px solid rgba(255,255,255,0.05);
}
.data-table tr:hover { background: rgba(212,175,55,0.05); }

/* Forms */
.form-row {
    display: flex;
    gap: 12px;
    margin-bottom: 15px;
    flex-wrap: wrap;
    align-items: end;
}
.form-group {
    flex: 1;
    min-width: 150px;
}
.form-group label {
    display: block;
    margin-bottom: 6px;
    font-size: 13px;
    color: #aaa;
    font-weight: 600;
}
.form-group input, .form-group select {
    width: 100%;
    padding: 10px 14px;
    border: 2px solid #333;
    border-radius: 10px;
    background: #0a0a1e;
    color: #fff;
    font-size: 14px;
    outline: none;
}
.form-group input:focus, .form-group select:focus { border-color: #d4af37; }
.btn {
    padding: 10px 20px;
    border: none;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    transition: 0.3s;
}
.btn:hover { transform: translateY(-1px); }
.btn-gold { background: linear-gradient(135deg, #d4af37, #f4d03f); color: #1a0a2e; }
.btn-green { background: linear-gradient(135deg, #27ae60, #2ecc71); color: #fff; }
.btn-red { background: linear-gradient(135deg, #c0392b, #e74c3c); color: #fff; }
.btn-blue { background: linear-gradient(135deg, #2980b9, #3498db); color: #fff; }
.btn-sm { padding: 6px 14px; font-size: 12px; }

.badge-win { color: #2ecc71; font-weight: 700; }
.badge-loss { color: #e74c3c; font-weight: 700; }
.badge-draw { color: #f1c40f; font-weight: 700; }

.alert {
    padding: 12px 20px;
    border-radius: 10px;
    margin-bottom: 15px;
    font-weight: 600;
    text-align: center;
}
.alert-error { background: rgba(231,76,60,0.15); border: 1px solid #e74c3c; color: #e74c3c; }
.alert-success { background: rgba(46,204,113,0.15); border: 1px solid #27ae60; color: #27ae60; }

/* User Action Forms (inline) */
.user-actions {
    display: flex;
    gap: 5px;
    flex-wrap: wrap;
}
.user-actions form { display: inline; }
.inline-input {
    width: 80px !important;
    padding: 5px 8px !important;
    font-size: 12px !important;
    display: inline-block;
}

@media (max-width: 768px) {
    .admin-header { flex-direction: column; gap: 10px; }
    .admin-header .admin-links { flex-wrap: wrap; justify-content: center; }
    .stats-grid { grid-template-columns: repeat(2, 1fr); }
    .data-table { font-size: 12px; }
    .data-table th, .data-table td { padding: 6px 8px; }
}
</style>
</head>
<body>

<?php if (!isset($_SESSION['is_admin'])): ?>
<!-- ========== ADMIN LOGIN ========== -->
<?php if ($error): ?><div class="alert alert-error" style="max-width:400px;margin:20px auto;"><?= htmlspecialchars($error) ?></div><?php endif; ?>
<div class="admin-login">
    <h2>Admin Panel</h2>
    <p>PK 68 - Teen Patti Management</p>
    <form method="POST">
        <input type="password" name="password" placeholder="Admin Password" required autofocus>
        <button type="submit" name="admin_login">Login</button>
    </form>
    <p style="margin-top:15px;font-size:11px;color:#666;">Default: admin123</p>
</div>

<?php else: ?>
<!-- ========== ADMIN DASHBOARD ========== -->
<div class="admin-header">
    <h1>Admin Panel</h1>
    <div class="admin-links">
        <a href="?page=dashboard" class="<?= $page === 'dashboard' ? 'active' : '' ?>">Dashboard</a>
        <a href="?page=users" class="<?= $page === 'users' ? 'active' : '' ?>">Users</a>
        <a href="?page=games" class="<?= $page === 'games' ? 'active' : '' ?>">Games</a>
        <a href="?page=settings" class="<?= $page === 'settings' ? 'active' : '' ?>">Settings</a>
        <a href="index.php" target="_blank">View Site</a>
        <a href="?logout=1" class="logout-btn">Logout</a>
    </div>
</div>

<div class="admin-body">
    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>

    <?php if ($page === 'dashboard'): ?>
    <!-- ========== DASHBOARD ========== -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-value"><?= number_format($totalUsers) ?></div>
            <div class="stat-label">Total Users</div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= number_format($totalGames) ?></div>
            <div class="stat-label">Total Games</div>
        </div>
        <div class="stat-card">
            <div class="stat-value">Rs. <?= number_format($totalBets) ?></div>
            <div class="stat-label">Total Bets</div>
        </div>
        <div class="stat-card">
            <div class="stat-value">Rs. <?= number_format($totalPayouts) ?></div>
            <div class="stat-label">Total Payouts</div>
        </div>
        <div class="stat-card <?= $houseProfit >= 0 ? 'profit' : 'loss' ?>">
            <div class="stat-value">Rs. <?= number_format(abs($houseProfit)) ?></div>
            <div class="stat-label"><?= $houseProfit >= 0 ? 'House Profit' : 'House Loss' ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= number_format($todayGames) ?></div>
            <div class="stat-label">Today's Games</div>
        </div>
    </div>

    <!-- Top Players -->
    <div class="section">
        <h3>Top Players by Winnings</h3>
        <?php if (empty($topPlayers)): ?>
            <p style="color:#888;text-align:center;">No players yet.</p>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Player</th>
                    <th>Balance</th>
                    <th>Total Won</th>
                    <th>Games</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($topPlayers as $i => $p): ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td><strong><?= htmlspecialchars($p['username']) ?></strong></td>
                    <td>Rs. <?= number_format($p['balance']) ?></td>
                    <td class="badge-win">Rs. <?= number_format($p['total_won']) ?></td>
                    <td><?= $p['games_played'] ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <!-- Recent Activity -->
    <div class="section">
        <h3>Recent Games</h3>
        <?php if (empty($recentGames)): ?>
            <p style="color:#888;text-align:center;">No games played yet.</p>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Time</th>
                    <th>Player</th>
                    <th>Bet</th>
                    <th>Player Hand</th>
                    <th>Dealer Hand</th>
                    <th>Result</th>
                    <th>Winnings</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_slice($recentGames, 0, 15) as $g): ?>
                <tr>
                    <td><?= date('M d, H:i', strtotime($g['created_at'])) ?></td>
                    <td><?= htmlspecialchars($g['username'] ?? 'Deleted') ?></td>
                    <td>Rs. <?= number_format($g['bet_amount']) ?></td>
                    <td><?= htmlspecialchars($g['player_rank']) ?></td>
                    <td><?= htmlspecialchars($g['dealer_rank']) ?></td>
                    <td class="badge-<?= strtolower($g['result']) ?>"><?= $g['result'] ?></td>
                    <td class="<?= $g['winnings'] >= 0 ? 'badge-win' : 'badge-loss' ?>">
                        <?= $g['winnings'] >= 0 ? '+' : '' ?>Rs. <?= number_format(abs($g['winnings'])) ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <?php elseif ($page === 'users'): ?>
    <!-- ========== USERS ========== -->
    <div class="section">
        <h3>All Users (<?= count($users) ?>)</h3>
        <?php if (empty($users)): ?>
            <p style="color:#888;text-align:center;">No users registered yet.</p>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Username</th>
                    <th>Balance</th>
                    <th>Won</th>
                    <th>Lost</th>
                    <th>Games</th>
                    <th>Joined</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                <tr>
                    <td>#<?= $u['id'] ?></td>
                    <td><strong><?= htmlspecialchars($u['username']) ?></strong></td>
                    <td>Rs. <?= number_format($u['balance']) ?></td>
                    <td class="badge-win">Rs. <?= number_format($u['total_won']) ?></td>
                    <td class="badge-loss">Rs. <?= number_format($u['total_lost']) ?></td>
                    <td><?= $u['games_played'] ?></td>
                    <td><?= date('M d, Y', strtotime($u['created_at'])) ?></td>
                    <td>
                        <div class="user-actions">
                            <!-- Add Balance -->
                            <form method="POST" style="display:flex;gap:3px;align-items:center;">
                                <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                <input type="number" name="amount" class="inline-input" placeholder="+/-" value="1000">
                                <button type="submit" name="add_balance" class="btn btn-green btn-sm" title="Add/Subtract Balance">+/-</button>
                            </form>
                            <!-- Set Balance -->
                            <form method="POST" style="display:flex;gap:3px;align-items:center;">
                                <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                <input type="number" name="set_amount" class="inline-input" placeholder="Set" value="<?= (int)$u['balance'] ?>">
                                <button type="submit" name="set_balance" class="btn btn-blue btn-sm" title="Set Exact Balance">Set</button>
                            </form>
                            <!-- Reset Stats -->
                            <form method="POST" onsubmit="return confirm('Reset stats for <?= htmlspecialchars($u['username']) ?>?')">
                                <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                <button type="submit" name="reset_stats" class="btn btn-gold btn-sm" title="Reset Stats">Reset</button>
                            </form>
                            <!-- Delete -->
                            <form method="POST" onsubmit="return confirm('DELETE user <?= htmlspecialchars($u['username']) ?>? This cannot be undone!')">
                                <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                <button type="submit" name="delete_user" class="btn btn-red btn-sm" title="Delete User">Del</button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <?php elseif ($page === 'games'): ?>
    <!-- ========== GAME HISTORY ========== -->
    <div class="section">
        <h3>Game History (Last 50)</h3>
        <form method="POST" style="text-align:right;margin-bottom:15px;" onsubmit="return confirm('Clear ALL game history? This cannot be undone!')">
            <button type="submit" name="clear_history" class="btn btn-red">Clear All History</button>
        </form>
        <?php if (empty($recentGames)): ?>
            <p style="color:#888;text-align:center;">No games played yet.</p>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Time</th>
                    <th>Player</th>
                    <th>Bet</th>
                    <th>Player Hand</th>
                    <th>Dealer Hand</th>
                    <th>Result</th>
                    <th>Winnings</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentGames as $g): ?>
                <tr>
                    <td>#<?= $g['id'] ?></td>
                    <td><?= date('M d, H:i:s', strtotime($g['created_at'])) ?></td>
                    <td><?= htmlspecialchars($g['username'] ?? 'Deleted') ?></td>
                    <td>Rs. <?= number_format($g['bet_amount']) ?></td>
                    <td><?= htmlspecialchars($g['player_rank']) ?></td>
                    <td><?= htmlspecialchars($g['dealer_rank']) ?></td>
                    <td class="badge-<?= strtolower($g['result']) ?>"><?= $g['result'] ?></td>
                    <td class="<?= $g['winnings'] >= 0 ? 'badge-win' : 'badge-loss' ?>">
                        <?= $g['winnings'] >= 0 ? '+' : '' ?>Rs. <?= number_format(abs($g['winnings'])) ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <?php elseif ($page === 'settings'): ?>
    <!-- ========== SETTINGS ========== -->
    <div class="section">
        <h3>Game Settings</h3>
        <form method="POST">
            <div class="form-row">
                <div class="form-group">
                    <label>Site Name</label>
                    <input type="text" name="site_name" value="<?= htmlspecialchars($siteName) ?>">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Minimum Bet (Rs.)</label>
                    <input type="number" name="min_bet" value="<?= htmlspecialchars($minBet) ?>">
                </div>
                <div class="form-group">
                    <label>Maximum Bet (Rs.)</label>
                    <input type="number" name="max_bet" value="<?= htmlspecialchars($maxBet) ?>">
                </div>
            </div>
            <button type="submit" name="save_settings" class="btn btn-gold">Save Settings</button>
        </form>
    </div>

    <div class="section">
        <h3>Change Admin Password</h3>
        <form method="POST">
            <div class="form-row">
                <div class="form-group">
                    <label>New Admin Password</label>
                    <input type="password" name="new_password" placeholder="Enter new password (4+ chars)">
                </div>
                <div class="form-group" style="flex:0;">
                    <label>&nbsp;</label>
                    <button type="submit" name="change_password" class="btn btn-green">Change</button>
                </div>
            </div>
        </form>
    </div>

    <div class="section">
        <h3>Payout Multipliers</h3>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;">
            <div style="padding:12px;background:rgba(212,175,55,0.1);border-radius:10px;text-align:center;">
                <strong style="color:#d4af37;">Trail</strong><br>3.0x
            </div>
            <div style="padding:12px;background:rgba(212,175,55,0.08);border-radius:10px;text-align:center;">
                <strong style="color:#d4af37;">Pure Sequence</strong><br>3.0x
            </div>
            <div style="padding:12px;background:rgba(212,175,55,0.06);border-radius:10px;text-align:center;">
                <strong style="color:#d4af37;">Sequence</strong><br>2.5x
            </div>
            <div style="padding:12px;background:rgba(212,175,55,0.04);border-radius:10px;text-align:center;">
                <strong style="color:#d4af37;">Color / Pair / High</strong><br>1.95x
            </div>
        </div>
        <p style="margin-top:10px;font-size:12px;color:#888;">Payout multipliers are set in the game code (index.php).</p>
    </div>

    <div class="section">
        <h3>Danger Zone</h3>
        <form method="POST" onsubmit="return confirm('Are you SURE you want to clear ALL game history and reset all user stats? This CANNOT be undone!')">
            <p style="color:#e74c3c;margin-bottom:15px;font-size:14px;">Clear all game history and reset user stats to zero.</p>
            <button type="submit" name="clear_history" class="btn btn-red">Clear All Game History</button>
        </form>
    </div>

    <?php endif; ?>
</div>

<?php endif; ?>

</body>
</html>
