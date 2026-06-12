<?php
session_start();

// Database configuration
$db_host = "localhost";
$db_user = "root";
$db_pass = "";
$db_name = "telegram_bot_db";

// Bot configuration  
$bot_token = "8870161773:AAGbCJsiAoPOAe66cITk_eXnv7CbFg8TyT8"; // Get from @BotFather
$api_url = "https://api.telegram.org/bot" . $bot_token . "/";

// Connect to database
$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Create tables if not exists
$conn->query("CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    telegram_id BIGINT UNIQUE NOT NULL,
    username VARCHAR(255),
    first_name VARCHAR(255),
    last_name VARCHAR(255),
    phone_number VARCHAR(50),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_active TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

$conn->query("CREATE TABLE IF NOT EXISTS messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    telegram_id BIGINT,
    message TEXT,
    response TEXT,
    message_type VARCHAR(50),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (telegram_id) REFERENCES users(telegram_id)
)");

$conn->query("CREATE TABLE IF NOT EXISTS user_data (
    id INT AUTO_INCREMENT PRIMARY KEY,
    telegram_id BIGINT,
    data_key VARCHAR(255),
    data_value TEXT,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (telegram_id) REFERENCES users(telegram_id),
    UNIQUE KEY unique_user_key (telegram_id, data_key)
)");

// Handle Telegram webhook
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_USER_AGENT']) && strpos($_SERVER['HTTP_USER_AGENT'], 'Telegram') !== false) {
    handleTelegramWebhook($conn, $api_url);
    exit;
}

// Handle admin actions
$message = '';
if (isset($_POST['admin_action'])) {
    $admin_password = "admin123"; // Change this!
    
    if (!isset($_SESSION['logged_in']) && isset($_POST['password']) && $_POST['password'] == $admin_password) {
        $_SESSION['logged_in'] = true;
        $message = '<div class="alert success">✅ Login successful!</div>';
    } elseif (isset($_SESSION['logged_in']) && $_POST['admin_action'] == 'logout') {
        session_destroy();
        $message = '<div class="alert success">👋 Logged out successfully!</div>';
    } elseif (isset($_SESSION['logged_in']) && isset($_POST['delete_user'])) {
        $user_id = intval($_POST['user_id']);
        $conn->query("DELETE FROM user_data WHERE telegram_id = $user_id");
        $conn->query("DELETE FROM messages WHERE telegram_id = $user_id");
        $conn->query("DELETE FROM users WHERE telegram_id = $user_id");
        $message = '<div class="alert success">🗑️ User deleted successfully!</div>';
    } elseif (isset($_SESSION['logged_in']) && isset($_POST['send_broadcast'])) {
        $broadcast_msg = $conn->real_escape_string($_POST['broadcast_message']);
        $users = $conn->query("SELECT telegram_id FROM users");
        while($user = $users->fetch_assoc()) {
            sendMessage($user['telegram_id'], "📢 BROADCAST:\n\n$broadcast_msg", $api_url);
        }
        $message = '<div class="alert success">📡 Broadcast sent to all users!</div>';
    }
}

// Check login status
$is_logged_in = isset($_SESSION['logged_in']);

// Get statistics
$users_count = $conn->query("SELECT COUNT(*) as count FROM users")->fetch_assoc()['count'];
$messages_count = $conn->query("SELECT COUNT(*) as count FROM messages")->fetch_assoc()['count'];
$data_count = $conn->query("SELECT COUNT(*) as count FROM user_data")->fetch_assoc()['count'];

// Get recent users
$recent_users = $conn->query("SELECT * FROM users ORDER BY created_at DESC LIMIT 10");

// Get recent messages
$recent_messages = $conn->query("SELECT m.*, u.username, u.first_name FROM messages m LEFT JOIN users u ON m.telegram_id = u.telegram_id ORDER BY m.created_at DESC LIMIT 20");

// Get all user data for display
$all_user_data = $conn->query("SELECT ud.*, u.username, u.first_name FROM user_data ud LEFT JOIN users u ON ud.telegram_id = u.telegram_id ORDER BY ud.updated_at DESC LIMIT 30");

// Functions
function handleTelegramWebhook($conn, $api_url) {
    $content = file_get_contents("php://input");
    $update = json_decode($content, true);
    
    if (!$update || !isset($update["message"])) {
        return;
    }
    
    $message = $update["message"];
    $chat_id = $message["chat"]["id"];
    $telegram_id = $message["from"]["id"];
    $username = $message["from"]["username"] ?? "";
    $first_name = $message["from"]["first_name"] ?? "";
    $last_name = $message["from"]["last_name"] ?? "";
    $text = $message["text"] ?? "";
    
    // Save or update user
    $stmt = $conn->prepare("INSERT INTO users (telegram_id, username, first_name, last_name) 
                            VALUES (?, ?, ?, ?) 
                            ON DUPLICATE KEY UPDATE 
                            username = VALUES(username), 
                            first_name = VALUES(first_name), 
                            last_name = VALUES(last_name), 
                            last_active = CURRENT_TIMESTAMP");
    $stmt->bind_param("isss", $telegram_id, $username, $first_name, $last_name);
    $stmt->execute();
    $stmt->close();
    
    // Save message
    $stmt = $conn->prepare("INSERT INTO messages (telegram_id, message, message_type) VALUES (?, ?, 'text')");
    $stmt->bind_param("is", $telegram_id, $text);
    $stmt->execute();
    $stmt->close();
    
    // Process commands
    if (strpos($text, "/") === 0) {
        $response = handleCommand($text, $telegram_id, $conn);
    } else {
        $response = handleMessage($text);
    }
    
    // Save response
    $stmt = $conn->prepare("UPDATE messages SET response = ? WHERE telegram_id = ? AND message = ? AND response IS NULL ORDER BY id DESC LIMIT 1");
    $stmt->bind_param("sis", $response, $telegram_id, $text);
    $stmt->execute();
    $stmt->close();
    
    // Send response
    sendMessage($chat_id, $response, $api_url);
}

function handleCommand($text, $telegram_id, $conn) {
    $command = explode(" ", $text)[0];
    
    switch($command) {
        case "/start":
            return "Welcome to the Bot! 🎉\n\nAvailable commands:\n/start - Start the bot\n/save - Save data\n/get - Retrieve your data\n/mydata - Show all your saved data\n/delete - Delete data\n/help - Show help message";
            
        case "/help":
            return "🤖 Bot Commands:\n\n/save key:value - Save data (e.g., /save name:John)\n/get key - Get specific data\n/mydata - View all your saved data\n/delete key - Delete specific data\n/clear - Clear all your data";
            
        case "/save":
            $data = substr($text, 6);
            if (strpos($data, ":") !== false) {
                list($key, $value) = explode(":", $data, 2);
                $stmt = $conn->prepare("INSERT INTO user_data (telegram_id, data_key, data_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data_value = VALUES(data_value)");
                $stmt->bind_param("iss", $telegram_id, trim($key), trim($value));
                $stmt->execute();
                $stmt->close();
                return "✅ Data saved!\nKey: $key\nValue: $value";
            }
            return "❌ Use: /save key:value";
            
        case "/get":
            $key = trim(substr($text, 5));
            if ($key) {
                $stmt = $conn->prepare("SELECT data_value FROM user_data WHERE telegram_id = ? AND data_key = ?");
                $stmt->bind_param("is", $telegram_id, $key);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($row = $result->fetch_assoc()) {
                    return "📝 Data:\nKey: $key\nValue: " . $row['data_value'];
                }
                return "❌ No data found for: $key";
            }
            return "❌ Use: /get keyname";
            
        case "/mydata":
            $stmt = $conn->prepare("SELECT data_key, data_value FROM user_data WHERE telegram_id = ?");
            $stmt->bind_param("i", $telegram_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            if (count($data) > 0) {
                $response = "📊 Your data:\n\n";
                foreach($data as $item) {
                    $response .= "🔹 {$item['data_key']}: {$item['data_value']}\n";
                }
                return $response;
            }
            return "📭 No saved data. Use /save to add data.";
            
        case "/delete":
            $key = trim(substr($text, 8));
            if ($key) {
                $stmt = $conn->prepare("DELETE FROM user_data WHERE telegram_id = ? AND data_key = ?");
                $stmt->bind_param("is", $telegram_id, $key);
                $stmt->execute();
                $stmt->close();
                return "🗑️ Deleted: $key";
            }
            return "❌ Use: /delete keyname";
            
        case "/clear":
            $stmt = $conn->prepare("DELETE FROM user_data WHERE telegram_id = ?");
            $stmt->bind_param("i", $telegram_id);
            $stmt->execute();
            $stmt->close();
            return "🧹 All data cleared!";
            
        default:
            return "Unknown command. Use /help";
    }
}

function handleMessage($text) {
    $responses = [
        "hello" => "Hello! 👋 How can I help?",
        "hi" => "Hi there! 😊 Type /help",
        "how are you" => "I'm great! Thanks! 🤖",
        "bye" => "Goodbye! 👋",
        "thanks" => "You're welcome! 🎉",
        "love" => "Love you too! 💖",
        "data" => "Use /save to store, /get to retrieve!"
    ];
    
    $lower_text = strtolower($text);
    foreach($responses as $key => $reply) {
        if (strpos($lower_text, $key) !== false) {
            return $reply;
        }
    }
    return "Type /help to see commands! 📝";
}

function sendMessage($chat_id, $text, $api_url) {
    $url = $api_url . "sendMessage";
    $data = array('chat_id' => $chat_id, 'text' => $text, 'parse_mode' => 'HTML');
    $options = array('http' => array('method' => 'POST', 'header' => "Content-Type:application/x-www-form-urlencoded\r\n", 'content' => http_build_query($data)));
    $context = stream_context_create($options);
    @file_get_contents($url, false, $context);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Telegram Bot Manager - Complete Solution</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <div class="container">
        <!-- Header -->
        <div class="header">
            <div class="logo">
                <div class="logo-icon">🤖</div>
                <div>
                    <h1>Telegram Bot Manager</h1>
                    <p>Complete data storage and management system</p>
                </div>
            </div>
            <?php if($is_logged_in): ?>
            <form method="POST" class="logout-form">
                <input type="hidden" name="admin_action" value="logout">
                <button type="submit" class="btn btn-danger">🚪 Logout</button>
            </form>
            <?php endif; ?>
        </div>
        
        <?php echo $message; ?>
        
        <!-- Stats -->
        <div class="stats">
            <div class="stat-card">
                <div class="stat-number"><?php echo $users_count; ?></div>
                <div class="stat-label">Total Users</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?php echo $messages_count; ?></div>
                <div class="stat-label">Total Messages</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?php echo $data_count; ?></div>
                <div class="stat-label">Data Entries</div>
            </div>
        </div>
        
        <?php if(!$is_logged_in): ?>
        <!-- Login Form -->
        <div class="section">
            <h2>🔐 Admin Login</h2>
            <form method="POST" class="login-form">
                <input type="password" name="password" placeholder="Enter admin password" required>
                <button type="submit" class="btn btn-primary">Login</button>
            </form>
            <div class="info-box">
                <strong>ℹ️ Default Password:</strong> admin123<br>
                <small>Change this in the code for security!</small>
            </div>
        </div>
        <?php else: ?>
        
        <!-- Broadcast Section -->
        <div class="section">
            <h2>📢 Broadcast Message</h2>
            <form method="POST">
                <input type="hidden" name="admin_action" value="send_broadcast">
                <textarea name="broadcast_message" rows="3" placeholder="Type your broadcast message here..." required></textarea>
                <button type="submit" class="btn btn-primary">📡 Send to All Users</button>
            </form>
        </div>
        
        <!-- Recent Users -->
        <div class="section">
            <h2>👥 Recent Users</h2>
            <div class="table-container">
                <table>
                    <thead>
                        <tr><th>ID</th><th>Username</th><th>Name</th><th>Joined</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                        <?php while($user = $recent_users->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo $user['telegram_id']; ?></td>
                            <td><?php echo $user['username'] ?: '-'; ?></td>
                            <td><?php echo $user['first_name'] . ' ' . ($user['last_name'] ?? ''); ?></td>
                            <td><?php echo date('Y-m-d H:i', strtotime($user['created_at'])); ?></td>
                            <td>
                                <form method="POST" style="display:inline">
                                    <input type="hidden" name="admin_action" value="delete_user">
                                    <input type="hidden" name="user_id" value="<?php echo $user['telegram_id']; ?>">
                                    <button type="submit" class="btn-small btn-danger" onclick="return confirm('Delete user?')">Delete</button>
                                </form>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        <!-- User Data Storage -->
        <div class="section">
            <h2>💾 User Data Storage</h2>
            <div class="table-container">
                <table>
                    <thead>
                        <tr><th>User</th><th>Data Key</th><th>Data Value</th><th>Updated</th></tr>
                    </thead>
                    <tbody>
                        <?php while($data = $all_user_data->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo ($data['first_name'] ?: $data['username']) ?: $data['telegram_id']; ?></td>
                            <td><strong><?php echo $data['data_key']; ?></strong></td>
                            <td><?php echo htmlspecialchars(substr($data['data_value'], 0, 50)); ?></td>
                            <td><?php echo date('Y-m-d H:i', strtotime($data['updated_at'])); ?></td>
                        </tr>
                        <?php endwhile; ?>
                        <?php if($all_user_data->num_rows == 0): ?>
                        <tr><td colspan="4" style="text-align:center">No data stored yet</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        <!-- Recent Messages -->
        <div class="section">
            <h2>💬 Recent Messages</h2>
            <div class="messages-list">
                <?php while($msg = $recent_messages->fetch_assoc()): ?>
                <div class="message-item">
                    <div class="message-header">
                        <strong><?php echo ($msg['first_name'] ?: $msg['username']) ?: $msg['telegram_id']; ?></strong>
                        <small><?php echo date('Y-m-d H:i:s', strtotime($msg['created_at'])); ?></small>
                    </div>
                    <div class="message-text">📨 <?php echo htmlspecialchars($msg['message']); ?></div>
                    <?php if($msg['response']): ?>
                    <div class="message-response">🤖 <?php echo htmlspecialchars($msg['response']); ?></div>
                    <?php endif; ?>
                </div>
                <?php endwhile; ?>
            </div>
        </div>
        
        <!-- Bot Commands Reference -->
        <div class="section">
            <h2>📚 Bot Commands Reference</h2>
            <div class="commands-grid">
                <div class="command-card">
                    <code>/start</code>
                    <p>Start the bot</p>
                </div>
                <div class="command-card">
                    <code>/save key:value</code>
                    <p>Save any data</p>
                </div>
                <div class="command-card">
                    <code>/get key</code>
                    <p>Retrieve data</p>
                </div>
                <div class="command-card">
                    <code>/mydata</code>
                    <p>View all data</p>
                </div>
                <div class="command-card">
                    <code>/delete key</code>
                    <p>Delete specific data</p>
                </div>
                <div class="command-card">
                    <code>/clear</code>
                    <p>Clear all data</p>
                </div>
                <div class="command-card">
                    <code>/help</code>
                    <p>Show help</p>
                </div>
            </div>
        </div>
        
        <!-- Setup Instructions -->
        <div class="section">
            <h2>⚙️ Setup Instructions</h2>
            <div class="setup-steps">
                <div class="step">
                    <div class="step-number">1</div>
                    <div class="step-content">
                        <strong>Create Bot on Telegram</strong>
                        <p>Message @BotFather on Telegram and use /newbot command to create your bot. Copy the API token.</p>
                    </div>
                </div>
                <div class="step">
                    <div class="step-number">2</div>
                    <div class="step-content">
                        <strong>Update Configuration</strong>
                        <p>In this file, replace <code>YOUR_BOT_TOKEN_HERE</code> with your actual bot token.</p>
                    </div>
                </div>
                <div class="step">
                    <div class="step-number">3</div>
                    <div class="step-content">
                        <strong>Set Webhook</strong>
                        <p>Visit this URL in browser (replace with your domain):<br>
                        <code>https://api.telegram.org/botYOUR_TOKEN/setwebhook?url=https://YOUR_DOMAIN/index.php</code></p>
                    </div>
                </div>
                <div class="step">
                    <div class="step-number">4</div>
                    <div class="step-content">
                        <strong>Database Setup</strong>
                        <p>Update database credentials in this file. Tables will be created automatically.</p>
                    </div>
                </div>
            </div>
        </div>
        
        <?php endif; ?>
        
        <!-- Footer -->
        <div class="footer">
            <p>🤖 Tel
