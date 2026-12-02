<?php
require_once 'session_config.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once 'db.php';
require_once 'csrf_helper.php';
require_once 'logo_helper.php';
if (!isset($_SESSION['user_id'])) { header("Location: login.php"); exit; }
$user_id = $_SESSION['user_id'];

try {
    $stmt = $pdo->prepare("SELECT available_balance FROM wallets WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $wallet = $stmt->fetch();
    $available_balance = floatval($wallet['available_balance'] ?? 0);
} catch (Exception $e) { $available_balance = 0.00; }

// Fetch user profile for online checkout
try {
    $uStmt = $pdo->prepare("SELECT name, email, phone FROM users WHERE id = ?");
    $uStmt->execute([$user_id]);
    $currentUser = $uStmt->fetch() ?: ['name' => $_SESSION['name'] ?? '', 'email' => '', 'phone' => ''];
} catch (Exception $e) {
    $currentUser = ['name' => $_SESSION['name'] ?? '', 'email' => '', 'phone' => ''];
}

// Slot context passed from book_slot.php
$ctx_ground_id = intval($_GET['ground_id'] ?? 0);
$ctx_date      = trim($_GET['date'] ?? '');
$ctx_hour      = intval($_GET['hour']  ?? -1);
$ctx_price     = floatval($_GET['price'] ?? 0);
$ctx_quarter   = floatval($_GET['quarter'] ?? ($_GET['half'] ?? round($ctx_price * 0.25, 2)));
$ctx_half      = $ctx_quarter;
$has_context   = ($ctx_ground_id > 0 && $ctx_date !== '' && $ctx_hour >= 0 && $ctx_price > 0);

// Fetch ground info if context provided
$ctx_ground = null;
if ($has_context) {
    try {
        $stmt = $pdo->prepare("SELECT title, sport_type FROM grounds WHERE id = ?");
        $stmt->execute([$ctx_ground_id]);
        $ctx_ground = $stmt->fetch();
    } catch (Exception $e) {}

    // Format time label
    $h = $ctx_hour;
    $suffix   = $h < 12 ? 'AM' : 'PM';
    $displayH = $h === 0 ? 12 : ($h > 12 ? $h - 12 : $h);
    $nextH    = $h + 1;
    $nextDisp = $nextH === 0 ? 12 : ($nextH > 12 ? $nextH - 12 : ($nextH === 12 ? 12 : $nextH));
    $nextSuf  = $nextH < 12 ? 'AM' : 'PM';
    $ctx_time_label = sprintf('%d:00 %s – %d:00 %s', $displayH, $suffix, $nextDisp, $nextSuf);
}

// Fetch real players & stats from users and match_scores
$teams = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            u.id, 
            u.name, 
            u.city,
            u.profile_picture,
            COUNT(
                CASE
                    WHEN (ms.team_a_user = u.id AND ms.score_a = 1)
                      OR (ms.team_b_user = u.id AND ms.score_b = 1) THEN 1
                END
            ) AS won,
            COUNT(
                CASE
                    WHEN (ms.team_a_user = u.id AND ms.score_a = 0)
                      OR (ms.team_b_user = u.id AND ms.score_b = 0) THEN 1
                END
            ) AS lost,
            COUNT(
                CASE
                    WHEN ms.team_a_user = u.id OR ms.team_b_user = u.id THEN 1
                END
            ) AS played
        FROM users u
        LEFT JOIN match_scores ms ON (ms.team_a_user = u.id OR ms.team_b_user = u.id)
        WHERE u.current_role IN ('Player','Owner') AND u.status = 'Active' AND u.id != ?
        GROUP BY u.id, u.name, u.city, u.profile_picture
        ORDER BY won DESC, played DESC, u.name ASC
    ");
    $stmt->execute([$user_id]);
    $raw_users = $stmt->fetchAll();
    foreach ($raw_users as $u) {
        $teams[] = [
            'id'              => $u['id'],
            'name'            => $u['name'],
            'city'            => !empty($u['city']) ? $u['city'] : 'General',
            'profile_picture' => $u['profile_picture'] ?? null,
            'avatar'          => strtoupper(substr(trim($u['name']), 0, 2)),
            'played'          => intval($u['played']),
            'won'             => intval($u['won']),
            'lost'            => intval($u['lost']),
        ];
    }
} catch (Exception $e) { $teams = []; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Challenge a Team – ArenaReserve</title>
<script src="https://cdn.tailwindcss.com"></script>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
body { font-family:'Inter',sans-serif; background:#f8fafc; }

.team-card { border:1.5px solid #e2e8f0; border-radius:14px; background:white; padding:20px; transition:all 0.18s ease; cursor:pointer; }
.team-card:hover { border-color:#059669; box-shadow:0 6px 24px rgba(5,150,105,0.12); transform:translateY(-2px); }

/* Payment method selector cards */
.pay-method-card {
    border: 2px solid #e2e8f0; border-radius: 14px; padding: 12px 14px; cursor: pointer;
    transition: all 0.18s ease;
}
.pay-method-card:hover { border-color: #f97316; background: #fff7ed; }
.pay-method-card.selected { border-color: #f97316; background: #fff7ed; box-shadow: 0 0 0 2px rgba(249,115,22,0.2); }

/* Modal */
#challenge-overlay {
    position:fixed;inset:0;background:rgba(0,0,0,0.55);backdrop-filter:blur(4px);
    z-index:1000;display:flex;align-items:center;justify-content:center;padding:16px;
    opacity:0;pointer-events:none;transition:opacity 0.2s;
}
#challenge-overlay.open { opacity:1;pointer-events:all; }
#challenge-modal {
    background:white;border-radius:20px;box-shadow:0 25px 80px rgba(0,0,0,0.25);
    max-width:480px;width:100%;transform:scale(0.92) translateY(20px);
    transition:transform 0.25s cubic-bezier(.34,1.56,.64,1),opacity 0.2s;opacity:0;overflow:hidden;
}
#challenge-overlay.open #challenge-modal { transform:scale(1) translateY(0);opacity:1; }

/* Toast */
#ct-toast {
    position:fixed;top:20px;right:20px;z-index:9999;
    padding:12px 20px;border-radius:12px;font-size:14px;font-weight:500;
    box-shadow:0 8px 30px rgba(0,0,0,0.3);transform:translateX(120%);
    transition:transform 0.3s cubic-bezier(.34,1.56,.64,1);
    display:flex;align-items:center;gap:8px;max-width:360px;color:white;
}
#ct-toast.show { transform:translateX(0); }
#ct-toast.success { background:linear-gradient(135deg,#059669,#047857); }
#ct-toast.error   { background:linear-gradient(135deg,#dc2626,#b91c1c); }

.context-banner {
    background:linear-gradient(135deg,#f97316,#ea580c);
    border-radius:14px;padding:16px;color:white;margin-bottom:20px;
}

.search-highlight { background:#fef08a; border-radius:3px; }
</style>
    <?php
    $page_description = 'Challenge another team on ArenaReserve – Set the ground, time, and stakes for your next competitive sports match.';
    include 'logo_head.php';
    ?>
</head>
<body class="bg-slate-50 min-h-screen flex flex-col">
<!-- Toast -->
<div id="ct-toast"></div>

<!-- Header -->
<header class="bg-white border-b border-slate-200 sticky top-0 z-40 shadow-sm">
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex justify-between h-16 items-center">
    <div class="flex items-center gap-2">
      <button type="button" onclick="toggleMobileMenu()" class="lg:hidden text-slate-500 hover:text-slate-700 focus:outline-none p-1 rounded-md" title="Toggle Navigation">
        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
        </svg>
      </button>
      <a href="explore.php" class="flex items-center gap-1 sm:gap-2 text-emerald-600 text-[12px] sm:text-xl font-bold flex-shrink-0">
        <?php echo get_logo_markup('h-[18px] w-[18px] sm:h-7 sm:w-7 flex-shrink-0'); ?>
        <span class="hidden min-[360px]:inline">ArenaReserve</span>
      </a>
    </div>
    <div class="flex-shrink-0 flex items-center gap-1 sm:gap-2">
      <a href="wallet.php" class="hidden sm:flex items-center bg-emerald-50 text-emerald-700 px-3 py-1.5 rounded-full text-xs font-semibold border border-emerald-200">
        <span class="w-2 h-2 rounded-full bg-emerald-500 mr-2"></span><?php echo number_format($available_balance, 0); ?> PKR
      </a>
      <!-- Mode Toggle -->
      <div class="flex-shrink-0 flex items-center gap-1 bg-slate-100 p-1 rounded-full border border-slate-200/80 shadow-inner">
          <a href="<?php echo ($_SESSION['current_active_mode'] === 'Owner') ? 'switch_role.php' : '#'; ?>" 
             class="text-[11px] sm:text-xs font-semibold px-2 py-1 sm:px-2.5 sm:py-1.5 rounded-full transition-all duration-300 flex items-center gap-1 <?php echo ($_SESSION['current_active_mode'] === 'Player') ? 'bg-emerald-600 text-white shadow-sm' : 'text-slate-500 hover:text-slate-800'; ?>" title="Switch to Player Mode">
             <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
             <span class="hidden sm:inline">Player</span>
          </a>
          <a href="<?php echo ($_SESSION['current_active_mode'] === 'Player') ? 'switch_role.php' : '#'; ?>" 
             class="text-[11px] sm:text-xs font-semibold px-2 py-1 sm:px-2.5 sm:py-1.5 rounded-full transition-all duration-300 flex items-center gap-1 <?php echo ($_SESSION['current_active_mode'] === 'Owner') ? 'bg-emerald-600 text-white shadow-sm' : 'text-slate-500 hover:text-slate-800'; ?>" title="Switch to Owner Mode">
             <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
             <span class="hidden sm:inline">Owner</span>
          </a>
      </div>
      <div class="flex items-center gap-2">
        <!-- Notification Bell -->
        <?php include __DIR__ . '/assets/notification_bell.php'; ?>
        <!-- Profile Dropdown -->
        <div class="relative">
          <button id="profileDropdownBtn" onclick="toggleProfileDropdown()" class="flex items-center gap-2 hover:opacity-90 focus:outline-none transition-opacity" title="User Menu">
            <div class="w-8 h-8 rounded-full overflow-hidden bg-emerald-600 text-white flex items-center justify-center font-bold text-sm flex-shrink-0 shadow-sm border border-emerald-500">
              <?php if (!empty($_SESSION['profile_picture']) && file_exists(__DIR__ . '/' . $_SESSION['profile_picture'])): ?>
                <img src="<?php echo htmlspecialchars($_SESSION['profile_picture']); ?>" alt="Profile" class="w-full h-full object-cover">
              <?php else: ?>
                <?php $uName = $_SESSION['name'] ?? $_SESSION['user_name'] ?? 'Player'; echo strtoupper(substr($uName, 0, 1)); ?>
              <?php endif; ?>
            </div>
            <div class="hidden md:block text-left">
              <div class="text-xs font-semibold text-slate-800 flex items-center gap-1">
                <?php echo htmlspecialchars($_SESSION['name'] ?? $_SESSION['user_name'] ?? 'Player'); ?>
                <svg class="w-3 h-3 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
              </div>
              <div class="text-[10px] text-slate-400">Player</div>
            </div>
          </button>
          <!-- Dropdown Menu -->
          <div id="profileDropdownMenu" class="hidden absolute right-0 top-11 w-48 bg-white rounded-xl shadow-xl border border-slate-200 py-1.5 z-50 transform opacity-0 scale-95 transition-all duration-150">
            <a href="player_profile.php" class="flex items-center px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 hover:text-emerald-600 transition-colors">
              <svg class="mr-2.5 h-4 w-4 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
              Profile Settings
            </a>
            <div class="border-t border-slate-100 my-1"></div>
            <a href="logout.php" class="flex items-center px-4 py-2 text-xs font-semibold text-red-600 hover:bg-red-50 transition-colors">
              <svg class="mr-2.5 h-4 w-4 text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
              Logout
            </a>
          </div>
        </div>
      </div>
    </div>
  </div>
  <!-- Mobile Navigation Menu -->
  <div id="mobileNavigationMenu" class="hidden lg:hidden border-t border-slate-100 bg-white py-3 px-4 shadow-inner space-y-1">
      <?php if ($_SESSION['current_active_mode'] === 'Owner'): ?>
          <a href="owner_dashboard.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">My Venues</a>
          <a href="add_ground.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">List New Venue</a>
          <a href="owner_analytics.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">Analytics & Wallet</a>
          <a href="owner_scores.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">Score Entry</a>
      <?php else: ?>
          <a href="explore.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">Explore Grounds</a>
          <a href="book_slot.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">Book Slot</a>
          <a href="match_history.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">Match History</a>
          <a href="challenge_team.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">Challenge Team</a>
          <a href="leaderboard.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">Leaderboard</a>
          <a href="wallet.php" class="block px-3 py-2 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50">My Wallet</a>
      <?php endif; ?>
  </div>
</header>

<div class="flex-1 flex max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6 gap-6">
  <!-- Sidebar -->
  <aside class="hidden lg:block w-64 flex-shrink-0">
    <nav class="space-y-1 bg-white rounded-xl border border-slate-200 p-3 shadow-sm">
      <a href="explore.php" class="text-slate-600 hover:bg-slate-50 flex items-center px-3 py-2.5 text-sm font-medium rounded-lg"><svg class="mr-3 h-5 w-5 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/></svg>Explore Grounds</a>
      <a href="book_slot.php" class="text-slate-600 hover:bg-slate-50 flex items-center px-3 py-2.5 text-sm font-medium rounded-lg"><svg class="mr-3 h-5 w-5 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>Book Slot</a>
      <a href="match_history.php" class="text-slate-600 hover:bg-slate-50 flex items-center px-3 py-2.5 text-sm font-medium rounded-lg"><svg class="mr-3 h-5 w-5 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>Match History</a>
      <a href="challenge_team.php" class="bg-emerald-50 text-emerald-700 flex items-center px-3 py-2.5 text-sm font-semibold rounded-lg"><svg class="mr-3 h-5 w-5 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>Challenge Team</a>
      <a href="leaderboard.php" class="text-slate-600 hover:bg-slate-50 flex items-center px-3 py-2.5 text-sm font-medium rounded-lg"><svg class="mr-3 h-5 w-5 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>Leaderboard</a>
      <div class="border-t border-slate-100 mt-2 pt-2">
        <a href="wallet.php" class="text-slate-600 hover:bg-slate-50 flex items-center px-3 py-2.5 text-sm font-medium rounded-lg"><svg class="mr-3 h-5 w-5 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>My Wallet</a>
      </div>
    </nav>
  </aside>

  <!-- Main -->
  <main class="flex-1 min-w-0">
    <div class="flex items-center justify-between mb-4">
      <div>
        <h1 class="text-2xl font-bold text-slate-900">Challenge a Team</h1>
        <p class="text-sm text-slate-500 mt-1">
          <?php if ($has_context): ?>
            Select a team to challenge for your chosen slot, then proceed to checkout
          <?php else: ?>
            Select a team to challenge — next, choose a ground, time slot, and checkout
          <?php endif; ?>
        </p>
      </div>
      <?php if ($has_context): ?>
      <a href="book_slot.php?ground=<?php echo $ctx_ground_id; ?>&date=<?php echo $ctx_date; ?>" class="text-xs text-slate-500 hover:text-slate-700 flex items-center gap-1">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
        Back to slots
      </a>
      <?php endif; ?>
    </div>

    <!-- Slot Context Banner (shown when coming from book_slot) -->
    <?php if ($has_context && $ctx_ground): ?>
    <div class="context-banner mb-6">
      <div class="flex items-start gap-3">
        <div class="w-10 h-10 rounded-xl bg-white/20 flex items-center justify-center flex-shrink-0">
          <svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
        </div>
        <div class="flex-1">
          <div class="text-xs font-semibold opacity-80 mb-0.5">Booking for this slot</div>
          <div class="font-extrabold text-lg"><?php echo htmlspecialchars($ctx_ground['title']); ?></div>
          <div class="flex flex-wrap gap-3 mt-1 text-sm opacity-90">
            <span> <?php echo date('D, d M Y', strtotime($ctx_date)); ?></span>
            <span>⏰ <?php echo $ctx_time_label; ?></span>
            <span> Your share: <strong><?php echo number_format($ctx_quarter, 0); ?> PKR</strong> (25% advance · 50% paid at venue)</span>
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <!-- Search -->
    <div class="bg-white border border-slate-200 rounded-xl shadow-sm p-4 mb-6">
      <div class="relative">
        <input type="text" id="teamSearch" placeholder="Search teams by name or city…"
               class="w-full pl-10 pr-4 py-2.5 border border-slate-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500"
               oninput="filterTeams(this.value)">
        <div class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">
          <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
        </div>
      </div>
    </div>

    <!-- Teams Grid -->
    <?php if (empty($teams)): ?>
    <div class="text-center py-16 text-slate-400">
      <svg class="h-12 w-12 mx-auto mb-3 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
      <p class="font-semibold">No teams found</p>
    </div>
    <?php else: ?>
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4" id="teams-grid">
      <?php foreach ($teams as $team):
        $team_target_url = $has_context
          ? ('checkout.php?ground_id=' . intval($ctx_ground_id) . '&date=' . urlencode($ctx_date) . '&hours=' . intval($ctx_hour) . '&type=team_challenge&challenged_user_id=' . intval($team['id']))
          : ('explore.php?challenge_team_id=' . intval($team['id']));
      ?>
      <div class="team-card flex flex-col justify-between"
           data-name="<?php echo htmlspecialchars(strtolower($team['name']), ENT_QUOTES, 'UTF-8'); ?>"
           data-city="<?php echo htmlspecialchars(strtolower($team['city']), ENT_QUOTES, 'UTF-8'); ?>"
           onclick="openChallengeModal(<?php echo intval($team['id']); ?>)">

        <div>
          <!-- Player Info (Rating removed) -->
          <div class="flex items-center gap-3.5 mb-4">
            <div class="w-12 h-12 rounded-xl bg-emerald-100 text-emerald-700 flex items-center justify-center font-extrabold text-sm flex-shrink-0 border border-emerald-200 overflow-hidden">
              <?php if (!empty($team['profile_picture']) && file_exists(__DIR__ . '/' . $team['profile_picture'])): ?>
                <img src="<?php echo htmlspecialchars($team['profile_picture']); ?>" alt="" class="w-full h-full object-cover">
              <?php else: ?>
                <?php echo $team['avatar']; ?>
              <?php endif; ?>
            </div>
            <div class="flex-1 min-w-0">
              <h3 class="font-bold text-slate-900 text-base truncate team-name"><?php echo htmlspecialchars($team['name']); ?></h3>
              <p class="text-xs text-slate-500 flex items-center gap-1 mt-0.5">
                <svg class="w-3.5 h-3.5 text-slate-400 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                <span class="truncate"><?php echo htmlspecialchars($team['city']); ?></span>
              </p>
            </div>
          </div>

          <!-- Real Stats: Played, Won, Lost -->
          <div class="grid grid-cols-3 gap-2 text-center bg-slate-50 rounded-xl p-3 mb-4 border border-slate-100">
            <div>
              <div class="text-lg font-extrabold text-slate-800"><?php echo $team['played']; ?></div>
              <div class="text-[10px] text-slate-400 uppercase font-bold tracking-wider">Played</div>
            </div>
            <div>
              <div class="text-lg font-extrabold text-emerald-600"><?php echo $team['won']; ?></div>
              <div class="text-[10px] text-emerald-600/80 uppercase font-bold tracking-wider">Won</div>
            </div>
            <div>
              <div class="text-lg font-extrabold text-rose-500"><?php echo $team['lost']; ?></div>
              <div class="text-[10px] text-rose-500/80 uppercase font-bold tracking-wider">Lost</div>
            </div>
          </div>
        </div>

        <!-- Action: Challenge Button -->
        <div>
          <a href="<?php echo htmlspecialchars($team_target_url, ENT_QUOTES, 'UTF-8'); ?>"
             onclick="event.stopPropagation();"
             class="w-full bg-gradient-to-r from-orange-500 to-amber-500 hover:from-orange-600 hover:to-amber-600 active:from-orange-700 active:to-amber-700 text-white text-xs font-bold py-2.5 px-4 rounded-xl transition-all shadow-sm flex items-center justify-center gap-1.5">
             <span><?php echo $has_context ? 'Proceed to Checkout →' : 'Challenge Team →'; ?></span>
          </a>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </main>
</div>

<?php include __DIR__ . '/footer.php'; ?>

<!-- ============================================================
     CHALLENGE PAYMENT MODAL
============================================================ -->
<div id="challenge-overlay">
  <div id="challenge-modal">
    <!-- Header -->
    <div class="bg-gradient-to-r from-orange-500 to-red-500 px-6 pt-6 pb-5 text-white">
      <div class="flex items-center justify-between">
        <div>
          <div class="text-xs font-semibold opacity-80 mb-0.5">Challenging</div>
          <h2 class="text-xl font-extrabold" id="m-team-name">Team Name</h2>
          <p class="text-xs opacity-80 mt-0.5" id="m-team-city">City</p>
        </div>
        <button onclick="closeChModal()" class="w-9 h-9 rounded-full bg-white/20 hover:bg-white/30 flex items-center justify-center transition-colors">
          <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
      </div>
    </div>

    <div class="p-6">
      <!-- No slot context: show slot picker -->
      <?php if (!$has_context): ?>
      <div class="bg-amber-50 border border-amber-200 rounded-xl p-3 mb-4 text-xs text-amber-700">
         No slot selected. Please <a href="book_slot.php" class="font-bold underline">go to Book Slot</a> first and choose "Challenge a Team" from there to pre-fill slot details.
      </div>
      <?php endif; ?>

      <?php if ($has_context && $ctx_ground): ?>
      <!-- Slot Summary -->
      <div class="bg-orange-50 border border-orange-200 rounded-xl p-4 mb-4 space-y-2 text-sm">
        <div class="flex justify-between"><span class="text-slate-500">Venue</span><span class="font-semibold text-slate-800"><?php echo htmlspecialchars($ctx_ground['title']); ?></span></div>
        <div class="flex justify-between"><span class="text-slate-500">Date</span><span class="font-semibold text-slate-800"><?php echo date('D, d M Y', strtotime($ctx_date)); ?></span></div>
        <div class="flex justify-between"><span class="text-slate-500">Time</span><span class="font-semibold text-slate-800"><?php echo $ctx_time_label; ?></span></div>
        <div class="flex justify-between text-xs text-slate-500"><span>Slot Full Price</span><span><?php echo number_format($ctx_price, 0); ?> PKR</span></div>
        <div class="border-t border-orange-200 pt-2 flex justify-between">
          <span class="font-bold text-slate-700">Your 25% Share (Advance)</span>
          <span class="font-extrabold text-orange-600 text-base"><?php echo number_format($ctx_quarter, 0); ?> PKR</span>
        </div>
        <div class="flex justify-between text-xs font-semibold text-amber-700 bg-amber-50 rounded-lg p-2">
          <span>Remaining 50% paid at venue:</span>
          <span><?php echo number_format($ctx_price - ($ctx_quarter * 2), 0); ?> PKR</span>
        </div>
        <div class="flex justify-between text-xs">
          <span class="text-slate-400">Wallet Balance</span>
          <span class="font-semibold text-slate-600"><?php echo number_format($available_balance, 0); ?> PKR</span>
        </div>
      </div>
      <?php else: ?>
      <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 mb-4 text-sm">
        <div class="text-slate-500 mb-2 text-xs font-semibold uppercase">Enter Slot Details</div>
        <input type="date" id="ch-date" min="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d'); ?>" class="w-full border border-slate-300 rounded-lg px-3 py-2 text-sm mb-2 focus:outline-none focus:ring-2 focus:ring-orange-400">
        <input type="number" id="ch-price" placeholder="Slot price (PKR)" class="w-full border border-slate-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-orange-400">
      </div>
      <?php endif; ?>

      <!-- Optional message -->
      <div class="mb-4">
        <label class="block text-xs font-semibold text-slate-700 mb-1">Challenge Message (optional)</label>
        <textarea id="ch-message" rows="2" placeholder="Game on! See you on the field " class="w-full border border-slate-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-orange-400 resize-none"></textarea>
      </div>

      <!-- Payment Method Switcher -->
      <div class="mb-4">
        <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-2">Select Payment Method</label>
        <div class="grid grid-cols-2 gap-2.5">
          <!-- Wallet Card Option -->
          <div id="ct-payopt-wallet" onclick="selectCTPaymentMethod('wallet')" class="pay-method-card selected">
            <div class="flex items-center gap-1.5 mb-1">
              <span class="text-base"></span>
              <span class="font-bold text-xs text-slate-800">My Wallet</span>
            </div>
            <div class="text-[10px] text-slate-500">Balance: <span class="font-bold text-slate-700"><?php echo number_format($available_balance, 0); ?> PKR</span></div>
          </div>

          <!-- JazzCash Card Option -->
          <div id="ct-payopt-jazzcash" onclick="selectCTPaymentMethod('jazzcash')" class="pay-method-card">
            <div class="flex items-center gap-1.5 mb-1">
              <span class="text-base"></span>
              <span class="font-bold text-xs text-slate-800">JazzCash</span>
            </div>
            <div class="text-[10px] text-red-600 font-semibold truncate">Mobile · Cards · Voucher</div>
          </div>
        </div>
      </div>

      <!-- Panel: JazzCash details -->
      <div id="ct-panel-jazzcash" class="hidden space-y-3 mb-4">
        <div class="bg-gradient-to-r from-red-50 to-amber-50 border border-red-200 rounded-xl p-3 text-xs space-y-1.5">
          <div class="flex items-center justify-between">
            <span class="font-bold text-slate-800"> JazzCash Online Checkout</span>
            <div class="flex items-center gap-1">
              <span class="px-1.5 py-0.5 bg-white border border-red-200 text-[10px] font-bold text-red-700 rounded shadow-2xs">JazzCash</span>
              <span class="px-1.5 py-0.5 bg-white border border-red-200 text-[10px] font-bold text-red-700 rounded shadow-2xs">Cards</span>
            </div>
          </div>
          <p class="text-[11px] text-slate-600">Pay your 25% challenge share directly via JazzCash online checkout.</p>
        </div>
        <div class="grid grid-cols-2 gap-2 text-xs">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Mobile Number</label>
            <input type="text" id="ct-ap-phone" value="<?php echo htmlspecialchars($currentUser['phone'] ?? ''); ?>" placeholder="03001234567"
                   class="w-full border border-slate-300 rounded-lg px-2.5 py-1.5 text-xs text-slate-800 focus:ring-1 focus:ring-orange-400 focus:outline-none">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Email Address</label>
            <input type="email" id="ct-ap-email" value="<?php echo htmlspecialchars($currentUser['email'] ?? ''); ?>" placeholder="player@example.com"
                   class="w-full border border-slate-300 rounded-lg px-2.5 py-1.5 text-xs text-slate-800 focus:ring-1 focus:ring-orange-400 focus:outline-none">
          </div>
        </div>
      </div>

      <div class="flex gap-3">
        <button onclick="closeChModal()" class="flex-1 py-2.5 border border-slate-300 text-slate-700 text-sm font-semibold rounded-xl hover:bg-slate-50 transition-colors">Cancel</button>
        <button onclick="submitChallenge()" id="ch-submit-btn"
                class="flex-1 py-2.5 bg-orange-500 hover:bg-orange-600 text-white text-sm font-bold rounded-xl shadow transition-all <?php echo (!$has_context) ? 'opacity-50 cursor-not-allowed' : ''; ?>"
                <?php echo (!$has_context) ? 'disabled' : ''; ?>>
           Pay 25% from Wallet & Send
        </button>
      </div>
    </div>
  </div>
</div>

<script>
const HAS_CONTEXT = <?php echo $has_context ? 'true' : 'false'; ?>;
const CTX = {
  ground_id: <?php echo $ctx_ground_id; ?>,
  date:      '<?php echo $ctx_date; ?>',
  hour:      <?php echo $ctx_hour >= 0 ? $ctx_hour : 0; ?>,
  price:     <?php echo $ctx_price; ?>,
  half:      <?php echo $ctx_half; ?>
};

let selectedTeamId   = null;
let selectedTeamName = '';
let ctSelectedMethod = 'wallet';

function selectCTPaymentMethod(method) {
  ctSelectedMethod = method;
  const wCard = document.getElementById('ct-payopt-wallet');
  const jcCard = document.getElementById('ct-payopt-jazzcash');
  const jcPanel = document.getElementById('ct-panel-jazzcash');
  const submitBtn = document.getElementById('ch-submit-btn');

  if (method === 'wallet') {
    if (wCard) wCard.className = 'pay-method-card selected';
    if (jcCard) jcCard.className = 'pay-method-card';
    if (jcPanel) jcPanel.classList.add('hidden');
    if (submitBtn) submitBtn.textContent = ' Pay 25% from Wallet & Send';
  } else {
    if (wCard) wCard.className = 'pay-method-card';
    if (jcCard) jcCard.className = 'pay-method-card selected';
    if (jcPanel) jcPanel.classList.remove('hidden');
    if (submitBtn) submitBtn.textContent = ' Pay 25% via JazzCash & Send';
  }
}

function openChallengeModal(id) {
  if (!HAS_CONTEXT) {
    // Flow 1: Team Challenge tab -> Ground page -> Slot page -> Checkout
    window.location.href = 'explore.php?challenge_team_id=' + encodeURIComponent(id);
    return;
  }
  // If slot context is already present, proceed directly to checkout with team selected
  window.location.href = 'checkout.php?ground_id=' + encodeURIComponent(CTX.ground_id)
    + '&date=' + encodeURIComponent(CTX.date)
    + '&hours=' + encodeURIComponent(CTX.hour)
    + '&type=team_challenge&challenged_user_id=' + encodeURIComponent(id);
}
function closeChModal() {
  document.getElementById('challenge-overlay').classList.remove('open');
}

function submitChallenge() {
  if (!selectedTeamId || !HAS_CONTEXT) return;

  const btn = document.getElementById('ch-submit-btn');
  btn.disabled    = true;
  btn.textContent = 'Securing slot…';

  // 1. If JazzCash chosen, initiate hosted checkout directly
  if (ctSelectedMethod === 'jazzcash') {
    btn.textContent = 'Initiating Checkout…';
    const phone = document.getElementById('ct-ap-phone')?.value || '';
    const email = document.getElementById('ct-ap-email')?.value || '';

    fetch('initiate_checkout.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        'Accept': 'application/json'
      },
      body: new URLSearchParams({
        purpose:              'slot_booking',
        format:               'json',
        ground_id:            CTX.ground_id,
        slot_date:            CTX.date,
        slot_hour:            CTX.hour,
        booking_type:         'team_challenge',
        challenger_team_name: selectedTeamName,
        challenged_user_id:   selectedTeamId,
        ch_message:           (document.getElementById('ch-message')?.value || ''),
        payment_method:       'JazzCash',
        phone:                phone,
        email:                email
      })
    })
    .then(r => r.json())
    .then(res => {
      if (res.success && res.redirect_url) {
        btn.textContent = ' Payment Approved! Redirecting…';
        window.location.href = res.redirect_url;
      } else if (res.success && res.post_url && res.params) {
        btn.textContent = 'Redirecting to JazzCash…';
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = res.post_url;
        for (const key in res.params) {
          if (res.params.hasOwnProperty(key)) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = key;
            input.value = res.params[key];
            form.appendChild(input);
          }
        }
        document.body.appendChild(form);
        form.submit();
      } else {
        showCTToast(' ' + (res.message || 'Payment initiation failed.'), 'error');
        btn.disabled = false;
        btn.textContent = ' Pay 25% via JazzCash & Send';
      }
    })
    .catch(() => {
      showCTToast(' Network error while initiating checkout.', 'error');
      btn.disabled = false;
      btn.textContent = ' Pay 25% via JazzCash & Send';
    });
    return;
  }

  // 2. Otherwise pay from Wallet
  fetch('hold_slot.php', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded'},
    body: new URLSearchParams({
      ground_id: CTX.ground_id,
      slot_date: CTX.date,
      slot_hour: CTX.hour
    })
  })
  .then(r => r.json())
  .then(holdRes => {
    if (!holdRes.success) {
      showCTToast(' ' + (holdRes.message || 'Slot is no longer available.'), 'error');
      btn.disabled    = false;
      btn.textContent = ' Pay 25% from Wallet & Send';
      return;
    }

    btn.textContent = 'Processing payment…';

    const formData = new URLSearchParams({
      ground_id:            CTX.ground_id,
      slot_date:            CTX.date,
      slot_hour:            CTX.hour,
      booking_type:         'team_challenge',
      challenger_team_name: selectedTeamName,
      challenged_user_id:   selectedTeamId,
      ch_message:           (document.getElementById('ch-message')?.value || '')
    });

    return fetch('process_booking.php', {
      method: 'POST',
      headers: {'Content-Type':'application/x-www-form-urlencoded'},
      body: formData
    })
    .then(r => r.json())
    .then(res => {
      closeChModal();
      if (res.success) {
        showCTToast(' Challenge sent to ' + selectedTeamName + '! Payment held.', 'success');
        setTimeout(() => { window.location.href = 'match_history.php'; }, 2500);
      } else {
        showCTToast(' ' + res.message, 'error');
        btn.disabled    = false;
        btn.textContent = ' Pay 25% from Wallet & Send';
      }
    });
  })
  .catch(() => {
    showCTToast(' Network error.', 'error');
    btn.disabled    = false;
    btn.textContent = ' Pay 25% from Wallet & Send';
  });
}

function filterTeams(q) {
  q = q.toLowerCase().trim();
  document.querySelectorAll('.team-card').forEach(c => {
    const combined = c.dataset.name + ' ' + c.dataset.city;
    c.style.display = combined.includes(q) ? '' : 'none';
  });
}

function showCTToast(msg, type) {
  const t = document.getElementById('ct-toast');
  t.textContent = msg;
  t.className   = 'show ' + type;
  setTimeout(() => { t.className = t.className.replace('show','').trim(); }, 4000);
}

// Close on overlay click / Escape
document.getElementById('challenge-overlay').addEventListener('click', function(e){ if(e.target===this) closeChModal(); });
document.addEventListener('keydown', e => { if(e.key==='Escape') closeChModal(); });

// ---- Profile Dropdown ----
function toggleProfileDropdown() {
  const menu = document.getElementById('profileDropdownMenu');
  if (!menu) return;
  if (menu.classList.contains('hidden')) {
    menu.classList.remove('hidden');
    setTimeout(() => { menu.classList.remove('opacity-0', 'scale-95'); menu.classList.add('opacity-100', 'scale-100'); }, 10);
  } else {
    menu.classList.remove('opacity-100', 'scale-100');
    menu.classList.add('opacity-0', 'scale-95');
    setTimeout(() => menu.classList.add('hidden'), 150);
  }
}
document.addEventListener('click', function(e) {
  const btn = document.getElementById('profileDropdownBtn');
  const menu = document.getElementById('profileDropdownMenu');
  if (btn && menu && !btn.contains(e.target) && !menu.contains(e.target)) {
    menu.classList.remove('opacity-100', 'scale-100');
    menu.classList.add('opacity-0', 'scale-95');
    setTimeout(() => menu.classList.add('hidden'), 150);
  }
});

function toggleMobileMenu() {
  const menu = document.getElementById('mobileNavigationMenu');
  if (menu) menu.classList.toggle('hidden');
}
</script>
</body>
</html>
