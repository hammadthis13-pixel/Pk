<?php
/**
 * PK 68 - Teen Patti (3 Patti) Game
 * Main Player Interface
 */

session_start();

// ==================== DATABASE SETUP ====================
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
// Default settings
$db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('min_bet', '100')");
$db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('max_bet', '50000')");
$db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('site_name', 'PK 68 - Teen Patti')");

function getSetting($db, $key) {
    $stmt = $db->prepare("SELECT value FROM settings WHERE key = :key");
    $stmt->bindValue(':key', $key, SQLITE3_TEXT);
    $r = $stmt->execute()->fetchArray();
    return $r ? $r['value'] : null;
}

$siteName = getSetting($db, 'site_name') ?: 'PK 68 - Teen Patti';
$minBet = (int)(getSetting($db, 'min_bet') ?: 100);
$maxBet = (int)(getSetting($db, 'max_bet') ?: 50000);

// ==================== AUTH ====================
$error = '';
$success = '';

if (isset($_POST['register'])) {
    $u = trim($_POST['username'] ?? '');
    $p = $_POST['password'] ?? '';
    if (strlen($u) < 3 || strlen($p) < 4) {
        $error = 'Username 3+ chars, password 4+ chars required.';
    } else {
        $stmt = $db->prepare("INSERT INTO users (username, password) VALUES (:u, :p)");
        $stmt->bindValue(':u', $u, SQLITE3_TEXT);
        $stmt->bindValue(':p', password_hash($p, PASSWORD_DEFAULT), SQLITE3_TEXT);
        if (@$stmt->execute()) {
            $success = 'Account created! Please login.';
        } else {
            $error = 'Username already taken.';
        }
    }
}

if (isset($_POST['login'])) {
    $u = trim($_POST['username'] ?? '');
    $p = $_POST['password'] ?? '';
    $stmt = $db->prepare("SELECT * FROM users WHERE username = :u");
    $stmt->bindValue(':u', $u, SQLITE3_TEXT);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if ($row && password_verify($p, $row['password'])) {
        $_SESSION['user_id'] = $row['id'];
        $_SESSION['username'] = $row['username'];
        header('Location: index.php');
        exit;
    } else {
        $error = 'Invalid username or password.';
    }
}

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: index.php');
    exit;
}

// ==================== CARD LOGIC ====================
$suits = ['hearts', 'diamonds', 'clubs', 'spades'];
$suitSymbols = ['hearts' => "\u{2665}", 'diamonds' => "\u{2666}", 'clubs' => "\u{2663}", 'spades' => "\u{2660}"];
$suitColors = ['hearts' => '#e74c3c', 'diamonds' => '#e74c3c', 'clubs' => '#2c3e50', 'spades' => '#2c3e50'];
$ranks = ['2','3','4','5','6','7','8','9','10','J','Q','K','A'];

function createDeck() {
    global $suits, $ranks;
    $deck = [];
    foreach ($suits as $s) {
        foreach ($ranks as $r) {
            $deck[] = ['suit' => $s, 'rank' => $r];
        }
    }
    shuffle($deck);
    return $deck;
}

function rankValue($r) {
    $map = ['2'=>2,'3'=>3,'4'=>4,'5'=>5,'6'=>6,'7'=>7,'8'=>8,'9'=>9,'10'=>10,'J'=>11,'Q'=>12,'K'=>13,'A'=>14];
    return $map[$r] ?? 0;
}

function evaluateHand($hand) {
    $vals = array_map(function($c) { return rankValue($c['rank']); }, $hand);
    sort($vals);
    $sameSuit = ($hand[0]['suit'] === $hand[1]['suit'] && $hand[1]['suit'] === $hand[2]['suit']);

    // Trail (Three of a Kind)
    if ($vals[0] === $vals[1] && $vals[1] === $vals[2]) {
        return ['rank' => 6, 'name' => 'Trail (Three of a Kind)', 'high' => $vals[2], 'vals' => $vals];
    }

    // Check sequence
    $isSeq = false;
    if ($vals[2] - $vals[1] === 1 && $vals[1] - $vals[0] === 1) $isSeq = true;
    if ($vals[0] === 2 && $vals[1] === 3 && $vals[2] === 14) $isSeq = true; // A-2-3

    // Pure Sequence (Straight Flush)
    if ($sameSuit && $isSeq) {
        return ['rank' => 5, 'name' => 'Pure Sequence', 'high' => $vals[2], 'vals' => $vals];
    }

    // Sequence (Straight)
    if ($isSeq) {
        return ['rank' => 4, 'name' => 'Sequence (Straight)', 'high' => $vals[2], 'vals' => $vals];
    }

    // Color (Flush)
    if ($sameSuit) {
        return ['rank' => 3, 'name' => 'Color (Flush)', 'high' => $vals[2], 'vals' => $vals];
    }

    // Pair
    if ($vals[0] === $vals[1] || $vals[1] === $vals[2] || $vals[0] === $vals[2]) {
        $pairVal = 0;
        $kicker = 0;
        if ($vals[0] === $vals[1]) { $pairVal = $vals[0]; $kicker = $vals[2]; }
        elseif ($vals[1] === $vals[2]) { $pairVal = $vals[1]; $kicker = $vals[0]; }
        else { $pairVal = $vals[0]; $kicker = $vals[1]; }
        return ['rank' => 2, 'name' => 'Pair', 'high' => $pairVal, 'kicker' => $kicker, 'vals' => $vals];
    }

    // High Card
    return ['rank' => 1, 'name' => 'High Card', 'high' => $vals[2], 'vals' => $vals];
}

function compareHands($h1, $h2) {
    $e1 = evaluateHand($h1);
    $e2 = evaluateHand($h2);
    if ($e1['rank'] !== $e2['rank']) return $e1['rank'] > $e2['rank'] ? 1 : -1;
    // Same rank - compare high cards
    for ($i = count($e1['vals']) - 1; $i >= 0; $i--) {
        if ($e1['vals'][$i] !== $e2['vals'][$i]) {
            return $e1['vals'][$i] > $e2['vals'][$i] ? 1 : -1;
        }
    }
    return 0;
}

// ==================== GAME LOGIC ====================
$gameResult = null;
if (isset($_SESSION['user_id']) && isset($_POST['play'])) {
    $betAmount = (int)($_POST['bet'] ?? 0);
    $stmt = $db->prepare("SELECT * FROM users WHERE id = :id");
    $stmt->bindValue(':id', $_SESSION['user_id'], SQLITE3_INTEGER);
    $user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    if ($betAmount < $minBet) {
        $error = "Minimum bet is Rs. " . number_format($minBet);
    } elseif ($betAmount > $maxBet) {
        $error = "Maximum bet is Rs. " . number_format($maxBet);
    } elseif ($betAmount > $user['balance']) {
        $error = "Insufficient balance! You have Rs. " . number_format($user['balance']);
    } else {
        $deck = createDeck();
        $playerHand = [$deck[0], $deck[1], $deck[2]];
        $dealerHand = [$deck[3], $deck[4], $deck[5]];

        $playerEval = evaluateHand($playerHand);
        $dealerEval = evaluateHand($dealerHand);
        $cmp = compareHands($playerHand, $dealerHand);

        if ($cmp > 0) {
            $result = 'WIN';
            $multiplier = 1.95;
            if ($playerEval['rank'] >= 5) $multiplier = 3.0;
            elseif ($playerEval['rank'] >= 4) $multiplier = 2.5;
            $winnings = round($betAmount * $multiplier);
            $db->exec("UPDATE users SET balance = balance + $winnings, total_won = total_won + $winnings, games_played = games_played + 1 WHERE id = " . $_SESSION['user_id']);
        } elseif ($cmp < 0) {
            $result = 'LOSS';
            $winnings = -$betAmount;
            $db->exec("UPDATE users SET balance = balance - $betAmount, total_lost = total_lost + $betAmount, games_played = games_played + 1 WHERE id = " . $_SESSION['user_id']);
        } else {
            $result = 'DRAW';
            $winnings = 0;
            $db->exec("UPDATE users SET games_played = games_played + 1 WHERE id = " . $_SESSION['user_id']);
        }

        // Save game
        $stmt = $db->prepare("INSERT INTO games (user_id, bet_amount, player_hand, dealer_hand, player_rank, dealer_rank, result, winnings) VALUES (:uid, :bet, :ph, :dh, :pr, :dr, :res, :win)");
        $stmt->bindValue(':uid', $_SESSION['user_id'], SQLITE3_INTEGER);
        $stmt->bindValue(':bet', $betAmount, SQLITE3_FLOAT);
        $stmt->bindValue(':ph', json_encode($playerHand), SQLITE3_TEXT);
        $stmt->bindValue(':dh', json_encode($dealerHand), SQLITE3_TEXT);
        $stmt->bindValue(':pr', $playerEval['name'], SQLITE3_TEXT);
        $stmt->bindValue(':dr', $dealerEval['name'], SQLITE3_TEXT);
        $stmt->bindValue(':res', $result, SQLITE3_TEXT);
        $stmt->bindValue(':win', $winnings, SQLITE3_FLOAT);
        $stmt->execute();

        $gameResult = [
            'playerHand' => $playerHand,
            'dealerHand' => $dealerHand,
            'playerEval' => $playerEval,
            'dealerEval' => $dealerEval,
            'result' => $result,
            'winnings' => $winnings,
            'bet' => $betAmount
        ];
    }
}

// Fetch user data
$user = null;
$recentGames = [];
if (isset($_SESSION['user_id'])) {
    $stmt = $db->prepare("SELECT * FROM users WHERE id = :id");
    $stmt->bindValue(':id', $_SESSION['user_id'], SQLITE3_INTEGER);
    $user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    $stmt = $db->prepare("SELECT * FROM games WHERE user_id = :uid ORDER BY created_at DESC LIMIT 10");
    $stmt->bindValue(':uid', $_SESSION['user_id'], SQLITE3_INTEGER);
    $res = $stmt->execute();
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $recentGames[] = $row;
    }
}

function renderCard($card) {
    global $suitSymbols, $suitColors;
    $sym = $suitSymbols[$card['suit']];
    $color = $suitColors[$card['suit']];
    return '<div class="card" style="color:'.$color.'">
        <div class="card-corner top-left"><span class="card-rank">'.$card['rank'].'</span><span class="card-suit">'.$sym.'</span></div>
        <div class="card-center">'.$sym.'</div>
        <div class="card-corner bottom-right"><span class="card-rank">'.$card['rank'].'</span><span class="card-suit">'.$sym.'</span></div>
    </div>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($siteName) ?></title>
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body {
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    background: linear-gradient(135deg, #0a0e27 0%, #1a1a4e 30%, #0d2137 70%, #0a0e27 100%);
    color: #fff;
    min-height: 100vh;
}

/* Header */
.header {
    background: linear-gradient(90deg, #d4af37, #f4d03f, #d4af37);
    padding: 12px 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    box-shadow: 0 4px 20px rgba(212,175,55,0.4);
}
.header .logo {
    font-size: 28px;
    font-weight: 900;
    color: #1a0a2e;
    text-shadow: 1px 1px 2px rgba(255,255,255,0.3);
    letter-spacing: 2px;
}
.header .logo span { color: #c0392b; }
.header .user-info {
    display: flex;
    align-items: center;
    gap: 15px;
}
.header .balance-box {
    background: #1a0a2e;
    color: #f4d03f;
    padding: 8px 18px;
    border-radius: 25px;
    font-weight: 700;
    font-size: 16px;
}
.header a {
    color: #1a0a2e;
    text-decoration: none;
    font-weight: 600;
    padding: 6px 14px;
    border-radius: 15px;
    transition: 0.3s;
}
.header a:hover { background: rgba(0,0,0,0.1); }

/* Auth */
.auth-container {
    max-width: 420px;
    margin: 80px auto;
    padding: 40px;
    background: linear-gradient(145deg, #1e1e5a, #0d0d3b);
    border-radius: 20px;
    border: 2px solid #d4af37;
    box-shadow: 0 20px 60px rgba(0,0,0,0.5);
}
.auth-container h2 {
    text-align: center;
    color: #f4d03f;
    margin-bottom: 25px;
    font-size: 24px;
}
.auth-container input {
    width: 100%;
    padding: 14px 18px;
    margin-bottom: 15px;
    border: 2px solid #333;
    border-radius: 12px;
    background: #0a0a2e;
    color: #fff;
    font-size: 16px;
    outline: none;
    transition: 0.3s;
}
.auth-container input:focus { border-color: #d4af37; }
.auth-container button {
    width: 100%;
    padding: 14px;
    border: none;
    border-radius: 12px;
    font-size: 18px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.3s;
    margin-bottom: 10px;
}
.btn-login {
    background: linear-gradient(135deg, #d4af37, #f4d03f);
    color: #1a0a2e;
}
.btn-register {
    background: linear-gradient(135deg, #27ae60, #2ecc71);
    color: #fff;
}
.btn-login:hover, .btn-register:hover { transform: translateY(-2px); box-shadow: 0 5px 20px rgba(212,175,55,0.4); }
.auth-tabs {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
}
.auth-tabs button {
    flex: 1;
    padding: 10px;
    border: 2px solid #d4af37;
    border-radius: 10px;
    background: transparent;
    color: #d4af37;
    font-size: 16px;
    font-weight: 600;
    cursor: pointer;
    transition: 0.3s;
}
.auth-tabs button.active {
    background: #d4af37;
    color: #1a0a2e;
}

/* Game Area */
.game-container {
    max-width: 900px;
    margin: 30px auto;
    padding: 0 20px;
}
.game-table {
    background: radial-gradient(ellipse at center, #1a5c2a 0%, #0d3d1a 50%, #0a2e14 100%);
    border-radius: 30px;
    padding: 40px 30px;
    border: 6px solid #d4af37;
    box-shadow: 0 0 60px rgba(212,175,55,0.3), inset 0 0 80px rgba(0,0,0,0.3);
    position: relative;
    overflow: hidden;
}
.game-table::before {
    content: '';
    position: absolute;
    top: 10px; left: 10px; right: 10px; bottom: 10px;
    border: 2px solid rgba(212,175,55,0.3);
    border-radius: 24px;
    pointer-events: none;
}

.hand-section {
    text-align: center;
    margin: 20px 0;
}
.hand-label {
    font-size: 14px;
    text-transform: uppercase;
    letter-spacing: 3px;
    color: #d4af37;
    margin-bottom: 15px;
    font-weight: 700;
}
.cards-row {
    display: flex;
    justify-content: center;
    gap: 15px;
    perspective: 1000px;
}

/* Cards */
.card {
    width: 100px;
    height: 145px;
    background: linear-gradient(145deg, #fff, #f0f0f0);
    border-radius: 12px;
    position: relative;
    box-shadow: 0 8px 25px rgba(0,0,0,0.4);
    transition: transform 0.3s;
    animation: dealCard 0.5s ease-out;
}
.card:hover { transform: translateY(-10px) rotateZ(-2deg); }
@keyframes dealCard {
    from { transform: translateY(-100px) rotateY(180deg) scale(0.5); opacity: 0; }
    to { transform: translateY(0) rotateY(0) scale(1); opacity: 1; }
}
.card:nth-child(2) { animation-delay: 0.15s; }
.card:nth-child(3) { animation-delay: 0.3s; }
.card-corner {
    position: absolute;
    display: flex;
    flex-direction: column;
    align-items: center;
    line-height: 1;
}
.top-left { top: 8px; left: 10px; }
.bottom-right { bottom: 8px; right: 10px; transform: rotate(180deg); }
.card-rank { font-size: 20px; font-weight: 800; }
.card-suit { font-size: 16px; }
.card-center { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); font-size: 42px; }

.card-back {
    width: 100px;
    height: 145px;
    background: linear-gradient(135deg, #c0392b, #e74c3c);
    border-radius: 12px;
    box-shadow: 0 8px 25px rgba(0,0,0,0.4);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 36px;
    color: rgba(255,255,255,0.3);
    border: 3px solid #d4af37;
}

.hand-rank {
    margin-top: 12px;
    font-size: 18px;
    font-weight: 700;
    padding: 6px 20px;
    display: inline-block;
    border-radius: 20px;
}
.vs-divider {
    text-align: center;
    font-size: 28px;
    font-weight: 900;
    color: #d4af37;
    margin: 10px 0;
    text-shadow: 0 0 20px rgba(212,175,55,0.5);
}

/* Bet Form */
.bet-section {
    text-align: center;
    margin-top: 25px;
}
.bet-form {
    display: flex;
    gap: 12px;
    justify-content: center;
    align-items: center;
    flex-wrap: wrap;
}
.bet-input {
    width: 200px;
    padding: 14px 18px;
    border: 3px solid #d4af37;
    border-radius: 15px;
    background: rgba(0,0,0,0.5);
    color: #f4d03f;
    font-size: 20px;
    font-weight: 700;
    text-align: center;
    outline: none;
}
.bet-input:focus { border-color: #f4d03f; box-shadow: 0 0 15px rgba(244,208,63,0.3); }
.play-btn {
    padding: 14px 40px;
    background: linear-gradient(135deg, #d4af37, #f4d03f);
    color: #1a0a2e;
    border: none;
    border-radius: 15px;
    font-size: 20px;
    font-weight: 800;
    cursor: pointer;
    text-transform: uppercase;
    letter-spacing: 2px;
    transition: 0.3s;
}
.play-btn:hover {
    transform: scale(1.05);
    box-shadow: 0 5px 30px rgba(212,175,55,0.5);
}
.quick-bets {
    display: flex;
    gap: 8px;
    justify-content: center;
    margin-top: 12px;
    flex-wrap: wrap;
}
.quick-bet {
    padding: 8px 18px;
    background: rgba(212,175,55,0.2);
    border: 1px solid #d4af37;
    border-radius: 20px;
    color: #d4af37;
    cursor: pointer;
    font-weight: 600;
    transition: 0.3s;
    font-size: 14px;
}
.quick-bet:hover { background: #d4af37; color: #1a0a2e; }

/* Result */
.result-banner {
    text-align: center;
    padding: 20px;
    border-radius: 15px;
    margin: 20px 0;
    animation: popIn 0.4s ease-out;
}
@keyframes popIn {
    from { transform: scale(0.5); opacity: 0; }
    to { transform: scale(1); opacity: 1; }
}
.result-win {
    background: linear-gradient(135deg, rgba(39,174,96,0.3), rgba(46,204,113,0.2));
    border: 2px solid #27ae60;
}
.result-lose {
    background: linear-gradient(135deg, rgba(231,76,60,0.3), rgba(192,57,43,0.2));
    border: 2px solid #e74c3c;
}
.result-draw {
    background: linear-gradient(135deg, rgba(241,196,15,0.3), rgba(243,156,18,0.2));
    border: 2px solid #f1c40f;
}
.result-text {
    font-size: 32px;
    font-weight: 900;
    margin-bottom: 5px;
}
.result-amount { font-size: 20px; font-weight: 600; }

/* History */
.history-section {
    max-width: 900px;
    margin: 30px auto;
    padding: 0 20px;
}
.history-section h3 {
    color: #d4af37;
    font-size: 20px;
    margin-bottom: 15px;
    text-align: center;
}
.history-table {
    width: 100%;
    border-collapse: collapse;
    background: rgba(255,255,255,0.05);
    border-radius: 15px;
    overflow: hidden;
}
.history-table th {
    background: rgba(212,175,55,0.2);
    padding: 12px;
    text-align: center;
    color: #d4af37;
    font-size: 13px;
    text-transform: uppercase;
    letter-spacing: 1px;
}
.history-table td {
    padding: 10px 12px;
    text-align: center;
    border-bottom: 1px solid rgba(255,255,255,0.05);
    font-size: 14px;
}
.badge-win { color: #2ecc71; font-weight: 700; }
.badge-loss { color: #e74c3c; font-weight: 700; }
.badge-draw { color: #f1c40f; font-weight: 700; }

.alert {
    max-width: 500px;
    margin: 10px auto;
    padding: 12px 20px;
    border-radius: 10px;
    text-align: center;
    font-weight: 600;
}
.alert-error { background: rgba(231,76,60,0.2); border: 1px solid #e74c3c; color: #e74c3c; }
.alert-success { background: rgba(46,204,113,0.2); border: 1px solid #27ae60; color: #27ae60; }

.footer {
    text-align: center;
    padding: 30px;
    color: rgba(255,255,255,0.3);
    font-size: 13px;
}

/* Responsive */
@media (max-width: 600px) {
    .card { width: 80px; height: 120px; }
    .card-rank { font-size: 16px; }
    .card-suit { font-size: 13px; }
    .card-center { font-size: 32px; }
    .header .logo { font-size: 20px; }
    .bet-input { width: 150px; font-size: 16px; }
    .play-btn { padding: 12px 30px; font-size: 16px; }
    .result-text { font-size: 24px; }
    .game-table { padding: 25px 15px; }
}

/* Sparkle animation */
@keyframes sparkle {
    0%, 100% { opacity: 0; }
    50% { opacity: 1; }
}
.sparkle {
    position: absolute;
    width: 4px; height: 4px;
    background: #f4d03f;
    border-radius: 50%;
    animation: sparkle 2s infinite;
}
</style>
</head>
<body>

<?php if (!isset($_SESSION['user_id'])): ?>
<!-- ========== LOGIN / REGISTER ========== -->
<div class="header">
    <div class="logo">PK <span>68</span> - Teen Patti</div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>

<div class="auth-container">
    <h2>Welcome to <?= htmlspecialchars($siteName) ?></h2>
    <div class="auth-tabs">
        <button id="tab-login" class="active" onclick="showTab('login')">Login</button>
        <button id="tab-register" onclick="showTab('register')">Register</button>
    </div>

    <form id="form-login" method="POST">
        <input type="text" name="username" placeholder="Username" required autocomplete="username">
        <input type="password" name="password" placeholder="Password" required autocomplete="current-password">
        <button type="submit" name="login" class="btn-login">Login</button>
    </form>

    <form id="form-register" method="POST" style="display:none;">
        <input type="text" name="username" placeholder="Choose Username" required autocomplete="username">
        <input type="password" name="password" placeholder="Choose Password (4+ chars)" required autocomplete="new-password">
        <button type="submit" name="register" class="btn-register">Create Account</button>
    </form>

    <p style="text-align:center;margin-top:15px;color:#888;font-size:13px;">New players get Rs. 10,000 free chips!</p>
</div>

<script>
function showTab(tab) {
    document.getElementById('form-login').style.display = tab === 'login' ? 'block' : 'none';
    document.getElementById('form-register').style.display = tab === 'register' ? 'block' : 'none';
    document.getElementById('tab-login').classList.toggle('active', tab === 'login');
    document.getElementById('tab-register').classList.toggle('active', tab === 'register');
}
</script>

<?php else: ?>
<!-- ========== GAME INTERFACE ========== -->
<div class="header">
    <div class="logo">PK <span>68</span></div>
    <div class="user-info">
        <div class="balance-box">Rs. <?= number_format($user['balance']) ?></div>
        <span style="color:#1a0a2e;font-weight:600;"><?= htmlspecialchars($user['username']) ?></span>
        <a href="?logout=1">Logout</a>
    </div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<div class="game-container">
    <div class="game-table">
        <!-- Sparkles -->
        <div class="sparkle" style="top:15%;left:10%;animation-delay:0s;"></div>
        <div class="sparkle" style="top:25%;right:15%;animation-delay:0.5s;"></div>
        <div class="sparkle" style="bottom:20%;left:20%;animation-delay:1s;"></div>
        <div class="sparkle" style="bottom:30%;right:10%;animation-delay:1.5s;"></div>

        <?php if ($gameResult): ?>
            <!-- Result -->
            <div class="result-banner <?= $gameResult['result'] === 'WIN' ? 'result-win' : ($gameResult['result'] === 'LOSS' ? 'result-lose' : 'result-draw') ?>">
                <div class="result-text">
                    <?php if ($gameResult['result'] === 'WIN'): ?>
                        YOU WIN!
                    <?php elseif ($gameResult['result'] === 'LOSS'): ?>
                        YOU LOSE!
                    <?php else: ?>
                        DRAW!
                    <?php endif; ?>
                </div>
                <div class="result-amount">
                    <?php if ($gameResult['result'] === 'WIN'): ?>
                        +Rs. <?= number_format($gameResult['winnings']) ?>
                    <?php elseif ($gameResult['result'] === 'LOSS'): ?>
                        -Rs. <?= number_format($gameResult['bet']) ?>
                    <?php else: ?>
                        Bet Returned
                    <?php endif; ?>
                </div>
            </div>

            <!-- Dealer Hand -->
            <div class="hand-section">
                <div class="hand-label">Dealer's Hand</div>
                <div class="cards-row">
                    <?php foreach ($gameResult['dealerHand'] as $card): ?>
                        <?= renderCard($card) ?>
                    <?php endforeach; ?>
                </div>
                <div class="hand-rank" style="background:rgba(255,255,255,0.1);">
                    <?= $gameResult['dealerEval']['name'] ?>
                </div>
            </div>

            <div class="vs-divider">VS</div>

            <!-- Player Hand -->
            <div class="hand-section">
                <div class="hand-label">Your Hand</div>
                <div class="cards-row">
                    <?php foreach ($gameResult['playerHand'] as $card): ?>
                        <?= renderCard($card) ?>
                    <?php endforeach; ?>
                </div>
                <div class="hand-rank" style="background:rgba(255,255,255,0.1);">
                    <?= $gameResult['playerEval']['name'] ?>
                </div>
            </div>
        <?php else: ?>
            <!-- Dealer Cards (Hidden) -->
            <div class="hand-section">
                <div class="hand-label">Dealer's Hand</div>
                <div class="cards-row">
                    <div class="card-back">&#x1F0A0;</div>
                    <div class="card-back">&#x1F0A0;</div>
                    <div class="card-back">&#x1F0A0;</div>
                </div>
            </div>

            <div class="vs-divider">VS</div>

            <!-- Player Cards (Hidden) -->
            <div class="hand-section">
                <div class="hand-label">Your Hand</div>
                <div class="cards-row">
                    <div class="card-back">&#x1F0A0;</div>
                    <div class="card-back">&#x1F0A0;</div>
                    <div class="card-back">&#x1F0A0;</div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Bet Section -->
        <div class="bet-section">
            <form method="POST" class="bet-form">
                <input type="number" name="bet" class="bet-input" placeholder="Bet Amount" 
                       min="<?= $minBet ?>" max="<?= $maxBet ?>" value="<?= $minBet ?>" id="betInput">
                <button type="submit" name="play" class="play-btn">Deal Cards</button>
            </form>
            <div class="quick-bets">
                <span class="quick-bet" onclick="setBet(<?= $minBet ?>)"><?= number_format($minBet) ?></span>
                <span class="quick-bet" onclick="setBet(500)">500</span>
                <span class="quick-bet" onclick="setBet(1000)">1,000</span>
                <span class="quick-bet" onclick="setBet(5000)">5,000</span>
                <span class="quick-bet" onclick="setBet(10000)">10,000</span>
                <span class="quick-bet" onclick="setBet(<?= min($maxBet, (int)$user['balance']) ?>)">ALL IN</span>
            </div>
            <p style="margin-top:10px;color:rgba(255,255,255,0.5);font-size:12px;">
                Min: Rs. <?= number_format($minBet) ?> | Max: Rs. <?= number_format($maxBet) ?>
            </p>
        </div>
    </div>
</div>

<!-- Hand Rankings Guide -->
<div style="max-width:900px;margin:25px auto;padding:0 20px;">
    <div style="background:rgba(255,255,255,0.05);border-radius:15px;padding:20px;border:1px solid rgba(212,175,55,0.2);">
        <h3 style="color:#d4af37;text-align:center;margin-bottom:15px;font-size:16px;">Hand Rankings (Highest to Lowest)</h3>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;text-align:center;font-size:13px;">
            <div style="padding:8px;background:rgba(212,175,55,0.1);border-radius:8px;">
                <strong style="color:#f4d03f;">Trail</strong><br><span style="color:#aaa;">Three of a Kind (3x payout)</span>
            </div>
            <div style="padding:8px;background:rgba(212,175,55,0.08);border-radius:8px;">
                <strong style="color:#f4d03f;">Pure Sequence</strong><br><span style="color:#aaa;">Straight Flush (3x payout)</span>
            </div>
            <div style="padding:8px;background:rgba(212,175,55,0.06);border-radius:8px;">
                <strong style="color:#f4d03f;">Sequence</strong><br><span style="color:#aaa;">Straight (2.5x payout)</span>
            </div>
            <div style="padding:8px;background:rgba(212,175,55,0.04);border-radius:8px;">
                <strong style="color:#f4d03f;">Color</strong><br><span style="color:#aaa;">Flush (1.95x payout)</span>
            </div>
            <div style="padding:8px;background:rgba(212,175,55,0.03);border-radius:8px;">
                <strong style="color:#f4d03f;">Pair</strong><br><span style="color:#aaa;">Two of a Kind (1.95x payout)</span>
            </div>
            <div style="padding:8px;background:rgba(212,175,55,0.02);border-radius:8px;">
                <strong style="color:#f4d03f;">High Card</strong><br><span style="color:#aaa;">No combination (1.95x payout)</span>
            </div>
        </div>
    </div>
</div>

<!-- Game History -->
<?php if (!empty($recentGames)): ?>
<div class="history-section">
    <h3>Recent Games</h3>
    <table class="history-table">
        <thead>
            <tr>
                <th>Time</th>
                <th>Bet</th>
                <th>Your Hand</th>
                <th>Dealer</th>
                <th>Result</th>
                <th>Winnings</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($recentGames as $g): ?>
            <tr>
                <td><?= date('H:i', strtotime($g['created_at'])) ?></td>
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

<script>
function setBet(amount) {
    document.getElementById('betInput').value = amount;
}
</script>

<?php endif; ?>

<div class="footer">
    &copy; <?= date('Y') ?> <?= htmlspecialchars($siteName) ?> | Play Responsibly
</div>

</body>
</html>
