<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
start_app_session();

function fm_valid_path(string $path): bool {
    $path = str_replace('\\', '/', $path);
    if ($path === '' || strlen($path) > 240 || str_starts_with($path, '/') || str_contains($path, "\0") || str_contains($path, '//')) {
        return false;
    }
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            return false;
        }
    }
    return true;
}

if (!function_exists('user_plan')) {
    function user_plan(array $u): array {
        $set = settings();
        if (function_exists('user_has_paid_plan') && user_has_paid_plan($u)) {
            $plans = (array)db_get('plans', []);
            $pid = (string)($u['plan_id'] ?? '');
            if (!empty($plans[$pid]) && is_array($plans[$pid])) {
                return $plans[$pid];
            }
        }
        return [
            'name' => 'Free',
            'max_services' => (int)($set['free_services'] ?? 2),
            'max_mb' => (int)($set['free_mb'] ?? 10)
        ];
    }
}

function get_service_by_id(string $id): ?array {
    $services = all_services();
    foreach ($services as $s) {
        if ((string)($s['_id'] ?? '') === $id) {
            return $s;
        }
    }
    return null;
}

function save_service_record(array $sv): void {
    $services = all_services();
    $found = false;
    foreach ($services as $i => $s) {
        if ((string)($s['_id'] ?? '') === (string)($sv['_id'] ?? '')) {
            $services[$i] = $sv;
            $found = true;
            break;
        }
    }
    if (!$found) {
        $services[] = $sv;
    }
    db_set('services', $services);
}

function status_class(string $s): string { 
    return strtolower((string)preg_replace('/[^a-z]/i', '', $s)); 
}

function service_card(array $sv): void {
    $st = (string)($sv['status'] ?? 'Pending'); 
    echo '<a class="servicecard card" href="/?page=service&id='.h((string)($sv['_id']??'')).'"><div class="servicecardtop"><span class="serviceglyph">⌘</span><span class="status '.status_class($st).'">'.h($st).'</span></div><h3>'.h((string)($sv['name']??'Unnamed service')).'</h3><p>'.h((string)($sv['language']??'Python')).' runtime · '.count(files_from_db((array)($sv['files']??[]))).' files</p><div class="servicecardbottom"><small>Updated '.date('d M, H:i', (int)($sv['updated_at']??time())).'</small><span>↗</span></div></a>';
}

try {
    // 1. AJAX Handlers
    if (isset($_GET['ajax']) && $_GET['ajax'] === 'service_status') {
        header('Content-Type: application/json; charset=utf-8');
        $sid = (string)($_GET['id'] ?? '');
        $sv = get_service_by_id($sid);
        if (!$sv) {
            echo json_encode(['status' => 'Unknown', 'queue_reason' => 'Service not found']);
        } else {
            echo json_encode([
                'status' => (string)($sv['status'] ?? 'Pending'),
                'queue_reason' => (string)($sv['queue_reason'] ?? $sv['status'] ?? '')
            ]);
        }
        exit;
    }

    $page = (string)($_GET['page'] ?? 'home');
    $u = current_user();

    // 2. Handle Logout
    if ($page === 'auth' && isset($_GET['logout'])) {
        $_SESSION = [];
        if (session_id()) session_destroy();
        redirect('/?page=auth');
    }

    // 3. POST Actions Handler
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = (string)($_POST['csrf'] ?? '');
        if ($token === '' || $token !== csrf_token()) {
            throw new RuntimeException('Security verification expired (CSRF mismatch). Please reload and try again.');
        }

        $action = (string)($_POST['action'] ?? '');

        // --- AUTH ACTIONS ---
        if ($action === 'login') {
            $email = trim(strtolower((string)($_POST['email'] ?? '')));
            $pass = (string)($_POST['password'] ?? '');
            $users = (array)db_get('users', []);
            $found = null;
            $foundId = null;
            foreach ($users as $id => $user) {
                if (strtolower((string)($user['email'] ?? '')) === $email) {
                    $found = $user;
                    $foundId = $id;
                    break;
                }
            }
            if (!$found || !password_verify($pass, (string)($found['password'] ?? ''))) {
                throw new RuntimeException('Invalid email address or password.');
            }
            if (!empty($found['banned'])) {
                throw new RuntimeException('Your account has been suspended.');
            }
            $_SESSION['uid'] = $foundId;
            redirect('/?page=dashboard');
        } elseif ($action === 'register') {
            $email = trim(strtolower((string)($_POST['email'] ?? '')));
            $pass = (string)($_POST['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Please enter a valid email address.');
            if (strlen($pass) < 6) throw new RuntimeException('Password must be at least 6 characters long.');
            
            $users = (array)db_get('users', []);
            foreach ($users as $user) {
                if (strtolower((string)($user['email'] ?? '')) === $email) {
                    throw new RuntimeException('An account with this email already exists.');
                }
            }
            $uid = bin2hex(random_bytes(8));
            $users[$uid] = [
                'email' => $email,
                'password' => password_hash($pass, PASSWORD_DEFAULT),
                'balance' => 0.0,
                'created_at' => time()
            ];
            db_set('users', $users);
            $_SESSION['uid'] = $uid;
            redirect('/?page=dashboard');
        }

        // --- USER REQUIRED ACTIONS ---
        if (!$u) {
            redirect('/?page=auth');
        }

        if ($action === 'create_service') {
            $name = trim((string)($_POST['name'] ?? ''));
            $lang = (string)($_POST['language'] ?? 'Python');
            if ($name === '') throw new RuntimeException('Please give your service a name.');
            
            $plan = user_plan($u);
            $userServices = array_filter(all_services(), fn($s) => (string)($s['uid'] ?? '') === (string)$u['_id']);
            if (count($userServices) >= (int)$plan['max_services']) {
                throw new RuntimeException('Service limit reached for your plan. Please upgrade to add more.');
            }

            $sid = bin2hex(random_bytes(6));
            $entryFile = $lang === 'PHP' ? 'index.php' : 'main.py';
            $templateCode = $lang === 'PHP' 
                ? "<?php\necho 'Service started...';\nwhile(true) {\n    sleep(10);\n}\n"
                : "import time\nprint('Service started...')\nwhile True:\n    time.sleep(10)\n";

            $newService = [
                '_id' => $sid,
                'uid' => $u['_id'],
                'name' => $name,
                'language' => $lang,
                'status' => 'Stopped',
                'files' => [$entryFile => base64_encode($templateCode)],
                'created_at' => time(),
                'updated_at' => time()
            ];
            save_service_record($newService);
            redirect('/?page=service&id=' . urlencode($sid));
        }

        if ($action === 'service_ctrl') {
            $sid = (string)($_POST['id'] ?? '');
            $cmd = (string)($_POST['cmd'] ?? '');
            $s = get_service_by_id($sid);
            if (!$s || (string)$s['uid'] !== (string)$u['_id']) throw new RuntimeException('Service not found.');

            if ($cmd === 'delete') {
                $all = array_filter(all_services(), fn($item) => (string)($item['_id'] ?? '') !== $sid);
                db_set('services', array_values($all));
                redirect('/?page=dashboard');
            } elseif (in_array($cmd, ['start', 'stop', 'restart'], true)) {
                $s['status'] = ($cmd === 'stop') ? 'Stopped' : 'Running';
                $s['updated_at'] = time();
                save_service_record($s);
                redirect('/?page=service&id=' . urlencode($sid));
            }
        }

        if ($action === 'file_save' || $action === 'file_upload') {
            $sid = (string)($_POST['id'] ?? '');
            $s = get_service_by_id($sid);
            if (!$s || (string)$s['uid'] !== (string)$u['_id']) throw new RuntimeException('Service not found.');

            $filename = trim((string)($_POST['filename'] ?? ''));
            $content = '';
            $uploadSize = 0;

            if ($action === 'file_upload') {
                if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('File upload failed or no file selected.');
                }
                $uploadSize = (int)$_FILES['file']['size'];
                $content = (string)file_get_contents($_FILES['file']['tmp_name']);
                if ($filename === '') {
                    $filename = basename((string)$_FILES['file']['name']);
                }
            } else {
                $content = (string)($_POST['content'] ?? '');
                $uploadSize = strlen($content);
            }

            if (!fm_valid_path($filename)) {
                throw new RuntimeException('Invalid file name or directory traversal path.');
            }

            $plan = user_plan($u);
            $max = (int)($plan['max_mb'] ?? 10) * 1024 * 1024;
            if ($uploadSize > $max || strlen($content) > $max) {
                throw new RuntimeException('File exceeds your plan size limit.');
            }

            $files = files_from_db((array)($s['files'] ?? []));
            $total = 0;
            foreach ($files as $fn => $encoded) {
                if ($fn !== $filename) {
                    $total += strlen(base64_decode((string)$encoded, true) ?: '');
                }
            }
            if ($total + strlen($content) > $max) {
                throw new RuntimeException('Total service files exceed your plan size limit.');
            }

            $files[$filename] = base64_encode($content);
            $s['files'] = $files;
            $s['updated_at'] = time();
            save_service_record($s);
            redirect('/?page=service&id=' . urlencode($sid) . '&file=' . urlencode($filename));
        }

        if ($action === 'file_delete') {
            $sid = (string)($_POST['id'] ?? '');
            $filename = (string)($_POST['filename'] ?? '');
            $s = get_service_by_id($sid);
            if (!$s || (string)$s['uid'] !== (string)$u['_id']) throw new RuntimeException('Service not found.');

            $files = files_from_db((array)($s['files'] ?? []));
            unset($files[$filename]);
            $s['files'] = $files;
            $s['updated_at'] = time();
            save_service_record($s);
            redirect('/?page=service&id=' . urlencode($sid));
        }

        if ($action === 'payment_request') {
            $amt = (float)($_POST['amount'] ?? 0);
            $utr = trim((string)($_POST['utr'] ?? ''));
            if ($amt < 1) throw new RuntimeException('Minimum payment amount is ₹1.');
            if (strlen($utr) < 8 || strlen($utr) > 30) throw new RuntimeException('UTR / Reference ID must be between 8 and 30 characters.');

            $reqs = (array)db_get('payment_requests', []);
            $rid = bin2hex(random_bytes(6));
            $reqs[$rid] = [
                'uid' => $u['_id'],
                'email' => $u['email'] ?? '',
                'amount' => $amt,
                'utr' => $utr,
                'status' => 'pending',
                'created_at' => time()
            ];
            db_set('payment_requests', $reqs);
            redirect('/?page=deposit&msg=requested');
        }

        if ($action === 'buy_plan') {
            $pid = (string)($_POST['plan_id'] ?? '');
            $plans = (array)db_get('plans', []);
            if (!isset($plans[$pid]) || empty($plans[$pid]['active'])) throw new RuntimeException('Selected plan is not available.');
            $p = $plans[$pid];
            $price = (float)($p['price'] ?? 0);

            $users = (array)db_get('users', []);
            $uid = (string)$u['_id'];
            $bal = (float)($users[$uid]['balance'] ?? 0);

            if ($bal < $price) throw new RuntimeException('Insufficient wallet balance. Please add funds first.');

            $users[$uid]['balance'] = $bal - $price;
            $users[$uid]['plan_id'] = $pid;
            $users[$uid]['plan_expires'] = time() + ((int)($p['days'] ?? 30) * 86400);
            db_set('users', $users);
            redirect('/?page=plans');
        }

        if ($action === 'redeem_gift') {
            $code = trim(strtoupper((string)($_POST['code'] ?? '')));
            $gifts = (array)db_get('gifts', []);
            $foundKey = null;
            foreach ($gifts as $k => $g) {
                if (strtoupper((string)($g['code'] ?? '')) === $code) {
                    $foundKey = $k;
                    break;
                }
            }
            if ($foundKey === null) throw new RuntimeException('Invalid gift code.');
            $g = $gifts[$foundKey];

            if (!empty($g['expiry']) && strtotime((string)$g['expiry']) < time()) {
                throw new RuntimeException('This gift code has expired.');
            }
            $uses = (array)($g['uses'] ?? []);
            if (in_array($u['_id'], $uses, true)) {
                throw new RuntimeException('You have already redeemed this gift code.');
            }
            if (count($uses) >= (int)($g['max_uses'] ?? 1)) {
                throw new RuntimeException('This gift code has reached its usage limit.');
            }

            $uses[] = $u['_id'];
            $gifts[$foundKey]['uses'] = $uses;
            db_set('gifts', $gifts);

            $users = (array)db_get('users', []);
            $uid = (string)$u['_id'];
            $users[$uid]['balance'] = (float)($users[$uid]['balance'] ?? 0) + (float)($g['amount'] ?? 0);
            db_set('users', $users);
            redirect('/?page=dashboard');
        }

        // --- ADMIN POST ACTIONS ---
        if (str_starts_with($action, 'admin_')) {
            if (!is_admin()) throw new RuntimeException('Unauthorized.');

            if ($action === 'admin_save') {
                $set = settings();
                foreach (['site_name', 'free_services', 'free_mb', 'max_concurrent', 'ram_mb', 'max_failures', 'upi_id', 'channel_url'] as $k) {
                    if (isset($_POST[$k])) {
                        $set[$k] = in_array($k, ['free_services', 'free_mb', 'max_concurrent', 'ram_mb', 'max_failures']) ? (int)$_POST[$k] : trim((string)$_POST[$k]);
                    }
                }
                $set['maintenance'] = !empty($_POST['maintenance']);
                db_set('settings', $set);
                redirect('/?page=admin&tab=settings');
            } elseif ($action === 'admin_user') {
                $uid = (string)($_POST['uid'] ?? '');
                $cmd = (string)($_POST['cmd'] ?? '');
                $users = (array)db_get('users', []);
                if (isset($users[$uid])) {
                    if ($cmd === 'balance') {
                        $users[$uid]['balance'] = (float)($_POST['balance'] ?? 0);
                    } elseif ($cmd === 'ban') {
                        $users[$uid]['banned'] = empty($users[$uid]['banned']);
                    }
                    db_set('users', $users);
                }
                redirect('/?page=admin&tab=users');
            } elseif ($action === 'admin_service') {
                $sid = (string)($_POST['id'] ?? '');
                $cmd = (string)($_POST['cmd'] ?? '');
                $services = all_services();
                if ($cmd === 'delete') {
                    $services = array_values(array_filter($services, fn($item) => (string)($item['_id'] ?? '') !== $sid));
                    db_set('services', $services);
                } else {
                    foreach ($services as &$sv) {
                        if ((string)($sv['_id'] ?? '') === $sid) {
                            if ($cmd === 'stop') $sv['status'] = 'Stopped';
                            elseif ($cmd === 'suspend') { $sv['status'] = 'Suspended'; $sv['suspended'] = true; }
                            elseif ($cmd === 'resume') { $sv['status'] = 'Stopped'; $sv['suspended'] = false; }
                            $sv['updated_at'] = time();
                            break;
                        }
                    }
                    db_set('services', $services);
                }
                redirect('/?page=admin&tab=services');
            } elseif ($action === 'admin_payment') {
                $rid = (string)($_POST['rid'] ?? '');
                $decision = (string)($_POST['decision'] ?? '');
                $reqs = (array)db_get('payment_requests', []);
                if (isset($reqs[$rid]) && ($reqs[$rid]['status'] ?? '') === 'pending') {
                    $reqs[$rid]['status'] = ($decision === 'success') ? 'success' : 'rejected';
                    if ($decision === 'success') {
                        $users = (array)db_get('users', []);
                        $targetUid = (string)($reqs[$rid]['uid'] ?? '');
                        if (isset($users[$targetUid])) {
                            $users[$targetUid]['balance'] = (float)($users[$targetUid]['balance'] ?? 0) + (float)($reqs[$rid]['amount'] ?? 0);
                            db_set('users', $users);
                        }
                    }
                    db_set('payment_requests', $reqs);
                }
                redirect('/?page=admin&tab=payments');
            } elseif ($action === 'admin_plan') {
                $pid = trim((string)($_POST['plan_id'] ?? ''));
                if ($pid === '') $pid = bin2hex(random_bytes(4));
                $plans = (array)db_get('plans', []);
                $plans[$pid] = [
                    'name' => trim((string)($_POST['name'] ?? 'Custom Plan')),
                    'price' => (float)($_POST['price'] ?? 0),
                    'days' => (int)($_POST['days'] ?? 30),
                    'max_services' => (int)($_POST['max_services'] ?? 5),
                    'max_mb' => (int)($_POST['max_mb'] ?? 20),
                    'active' => true
                ];
                db_set('plans', $plans);
                redirect('/?page=admin&tab=plans');
            } elseif ($action === 'admin_gift') {
                $code = trim(strtoupper((string)($_POST['code'] ?? '')));
                $gifts = (array)db_get('gifts', []);
                $gifts[] = [
                    'code' => $code,
                    'amount' => (float)($_POST['amount'] ?? 0),
                    'max_uses' => (int)($_POST['max_uses'] ?? 1),
                    'expiry' => (string)($_POST['expiry'] ?? ''),
                    'uses' => []
                ];
                db_set('gifts', $gifts);
                redirect('/?page=admin&tab=gifts');
            }
        }
    }

    // 4. View Routing
    if ($page === 'auth') {
        if ($u) redirect('/?page=dashboard');
        render_header('Account login & register');
        echo '<div class="authwrap card narrow"><span class="eyebrow">PORTAL ACCESS</span><h2>Welcome to BotRocket</h2>';
        echo '<div class="authtabs"><button class="btn secondary" onclick="document.getElementById(\'loginBox\').style.display=\'block\';document.getElementById(\'regBox\').style.display=\'none\';">Login</button> <button class="btn secondary" onclick="document.getElementById(\'loginBox\').style.display=\'none\';document.getElementById(\'regBox\').style.display=\'block\';">Register</button></div>';
        
        echo '<div id="loginBox"><form method="post" class="authform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="login"><label>Email<input type="email" name="email" required></label><label>Password<input type="password" name="password" required></label><button class="btn primary full">Login</button></form></div>';
        echo '<div id="regBox" style="display:none;"><form method="post" class="authform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="register"><label>Email<input type="email" name="email" required></label><label>Password (min 6 chars)<input type="password" name="password" minlength="6" required></label><button class="btn primary full">Create Account</button></form></div>';
        echo '</div>';
        render_footer();
        exit;
    }

    // --- USER PANEL PAGES ---
    if (in_array($page, ['dashboard', 'service', 'deposit', 'plans', 'gift'], true)) {
        if (!$u) redirect('/?page=auth');
        render_header(ucfirst($page));
        echo '<div class="userwrap"><div class="panelhead"><div><span class="eyebrow">WORKSPACE</span><h1>'.h(ucfirst($page)).'</h1></div><div class="userquick"><span class="pill">Balance: ₹'.number_format((float)($u['balance']??0),2).'</span><a class="btn secondary small" href="/?page=auth&logout=1">Logout</a></div></div>';
        echo '<div class="usernav"><a class="'.($page==='dashboard'?'selected':'').'" href="/?page=dashboard">Services</a><a class="'.($page==='deposit'?'selected':'').'" href="/?page=deposit">Deposit</a><a class="'.($page==='plans'?'selected':'').'" href="/?page=plans">Plans</a><a class="'.($page==='gift'?'selected':'').'" href="/?page=gift">Gift code</a>'.(is_admin()?'<a class="btn small primary" href="/?page=admin">Admin Panel</a>':'').'</div><section class="usercontent">';

        if ($page === 'dashboard') {
            $userServices = array_filter(all_services(), fn($s) => (string)($s['uid'] ?? '') === (string)$u['_id']);
            $plan = user_plan($u);
            echo '<div class="dashhead card"><div><h3>Create Bot Service</h3><p class="muted">Allowed in your plan: '.count($userServices).' / '.(int)$plan['max_services'].' services.</p></div>';
            if (count($userServices) < (int)$plan['max_services']) {
                echo '<form method="post" class="inlineform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="create_service"><input name="name" placeholder="Service name" required><select name="language"><option value="Python">Python</option><option value="PHP">PHP</option></select><button class="btn primary">Deploy New Bot</button></form>';
            } else {
                echo '<a href="/?page=plans" class="btn primary">Upgrade Plan to Add More</a>';
            }
            echo '</div>';
            echo '<div class="servicesgrid">';
            foreach ($userServices as $sv) {
                service_card($sv);
            }
            if (!$userServices) {
                echo '<div class="card full"><p>No bots running yet. Create your first service above.</p></div>';
            }
            echo '</div>';
        } elseif ($page === 'service') {
            $sid = (string)($_GET['id'] ?? '');
            $s = get_service_by_id($sid);
            if (!$s || (string)$s['uid'] !== (string)$u['_id']) {
                throw new RuntimeException('Service not found or unauthorized.');
            }
            $st = (string)($s['status'] ?? 'Pending');
            $files = files_from_db((array)($s['files'] ?? []));
            $activeFile = (string)($_GET['file'] ?? array_key_first($files) ?? '');
            $activeContent = isset($files[$activeFile]) ? (string)base64_decode((string)$files[$activeFile]) : '';

            echo '<div class="service-view">';
            echo '<div class="card service-header"><div><h2>'.h((string)($s['name']??'')).'</h2><span class="status '.status_class($st).'">'.h($st).'</span> <small>Runtime: '.h((string)($s['language']??'Python')).'</small></div>';
            echo '<div class="service-actions"><form method="post" class="inlineform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="service_ctrl"><input type="hidden" name="id" value="'.h($sid).'">';
            if ($st === 'Running') {
                echo '<button name="cmd" value="restart" class="btn secondary">Restart</button><button name="cmd" value="stop" class="btn secondary">Stop</button>';
            } else {
                echo '<button name="cmd" value="start" class="btn primary">Start</button>';
            }
            echo '<button name="cmd" value="delete" class="btn danger" onclick="return confirm(\'Delete this service and files?\')">Delete</button></form></div></div>';

            echo '<div class="filemanager-wrap card"><h3>File Manager</h3><div class="fm-grid">';
            echo '<div class="fm-files"><ul>';
            foreach ($files as $fn => $enc) {
                echo '<li><a class="'.($fn===$activeFile?'selected':'').'" href="/?page=service&id='.h($sid).'&file='.h($fn).'">📄 '.h($fn).'</a> ';
                echo '<form method="post" style="display:inline;" onsubmit="return confirm(\'Delete file?\');"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="file_delete"><input type="hidden" name="id" value="'.h($sid).'"><input type="hidden" name="filename" value="'.h($fn).'"><button class="btn-text">×</button></form></li>';
            }
            echo '</ul>';
            echo '<hr><form method="post" enctype="multipart/form-data" class="fm-upload"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="file_upload"><input type="hidden" name="id" value="'.h($sid).'"><input type="file" name="file" required><button class="btn secondary small">Upload</button></form></div>';

            echo '<div class="fm-editor">';
            if ($activeFile !== '') {
                echo '<form method="post"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="file_save"><input type="hidden" name="id" value="'.h($sid).'"><input type="hidden" name="filename" value="'.h($activeFile).'"><div class="editor-bar"><span>Editing: <b>'.h($activeFile).'</b></span><button class="btn primary small">Save File</button></div><textarea name="content" rows="18" class="code-editor">'.h($activeContent).'</textarea></form>';
            } else {
                echo '<p class="muted">Select or upload a file to edit.</p>';
            }
            echo '</div></div></div></div>';
        } elseif ($page === 'deposit') {
            $amt = (int)($_GET['amount'] ?? 100);
            $set = settings();
            echo '<div class="depositwrap">';
            if (isset($_GET['msg']) && $_GET['msg'] === 'requested') {
                echo '<div class="notice"><b>Payment request submitted!</b><p>An administrator will verify your UTR reference and credit your wallet balance shortly.</p></div>';
            }
            echo '<div class="card"><h3>Add Funds via UPI</h3><p class="muted">Pay to the UPI address below and submit the transaction reference (UTR).</p>';
            if (!empty($set['upi_id'])) {
                echo '<div class="upibox"><span class="eyebrow">UPI ID</span><h2><code>'.h($set['upi_id']).'</code></h2></div>';
            } else {
                echo '<p class="muted">No UPI ID configured currently. Contact administrator.</p>';
            }
            echo '</div>';

            echo '<div class="card"><h3>Submit Transaction Details</h3>';
            echo '<form method="post" class="fileform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="payment_request"><label>Amount (₹)<input type="number" name="amount" min="1" max="100000" value="'.h((string)$amt).'" required></label><label>UPI UTR / transaction reference<input name="utr" minlength="8" maxlength="30" placeholder="12-digit UPI reference number" required></label><button class="btn primary">Send payment request</button></form></div>';
            echo '</div>';
        } elseif ($page === 'plans') {
            $plans = (array)db_get('plans', []); 
            $activePaid = user_has_paid_plan($u); 
            echo $activePaid ? '<div class="notice"><b>Paid plan active</b><p>Your current plan ends on '.date('d M Y H:i', (int)($u['plan_expires']??time())).'. You cannot purchase another plan until it expires.</p></div>' : '';
            echo '<div class="plansgrid"><div class="plan card"><span class="eyebrow">DEFAULT PLAN</span><h2>Free</h2><div class="price">₹0 <small>/ forever</small></div><p>'.(int)settings()['free_services'].' services</p><p>'.(int)settings()['free_mb'].' MB per service</p><span class="pill">Always available</span></div>';
            foreach ($plans as $pid => $p) {
                if (is_array($p) && !empty($p['active'])) {
                    echo '<div class="plan card"><span class="eyebrow">UPGRADE</span><h2>'.h((string)($p['name']??'')).'</h2><div class="price">₹'.number_format((float)($p['price']??0), 2).' <small>/ '.(int)($p['days']??30).' days</small></div><p>'.(int)($p['max_services']??1).' services</p><p>'.(int)($p['max_mb']??10).' MB per service</p>'.($activePaid ? '<button class="btn secondary full" disabled>Current paid plan active</button>' : '<form method="post"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="buy_plan"><input type="hidden" name="plan_id" value="'.h((string)$pid).'"><button class="btn primary full">Buy with wallet</button></form>').'</div>';
                }
            }
            echo '</div>';
        } elseif ($page === 'gift') {
            $set = settings(); 
            echo '<div class="giftbox card"><div class="gifticon">🎁</div><h2>Your next reward might be one code away.</h2><p class="muted">Join the community channel, then redeem a valid gift code.</p>'.(!empty($set['channel_url']) ? '<a class="btn secondary" target="_blank" rel="noopener" href="'.h($set['channel_url']).'">Join channel ↗</a>' : '<p class="muted">No channel configured.</p>').'<form method="post" class="inlineform giftform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="redeem_gift"><input name="code" placeholder="ENTER GIFT CODE" required><button class="btn primary">Redeem code</button></form></div>';
        }

        echo '</section></div>'; 
        render_footer(); 
        exit;
    }

    // --- ADMIN PANEL ---
    if ($page === 'admin') {
        if (!is_admin()) redirect('/?page=auth'); 
        $tab = (string)($_GET['tab'] ?? 'overview'); 
        $users = (array)db_get('users', []); 
        $services = all_services(); 
        $requests = (array)db_get('payment_requests', []); 
        $plans = (array)db_get('plans', []); 
        $gifts = (array)db_get('gifts', []); 
        $set = settings();

        render_header('Admin panel'); 
        echo '<div class="adminwrap"><div class="panelhead"><div><span class="eyebrow">SYSTEM CONTROL</span><h1>Admin panel</h1></div><a class="btn secondary" href="/?page=dashboard">User panel</a></div><div class="adminnav">'; 
        foreach (['overview'=>'Overview','users'=>'Users','services'=>'Services','payments'=>'Payments','plans'=>'Plans','gifts'=>'Gift codes','settings'=>'Settings'] as $k => $v) {
            echo '<a class="'.($tab === $k ? 'selected' : '').'" href="/?page=admin&tab='.$k.'">'.h($v).'</a>';
        }
        echo '</div>';

        if ($tab === 'overview') {
            echo '<div class="stats"><div class="stat"><span>Users</span><strong>'.count($users).'</strong></div><div class="stat"><span>Services</span><strong>'.count($services).'</strong></div><div class="stat"><span>Payment requests</span><strong>'.count($requests).'</strong></div></div><div class="notice"><b>Runtime safety</b><p>Bot processes are separate from Apache and have an unprivileged account. Container isolation is not a substitute for a dedicated VM/container per tenant.</p></div>';
        } elseif ($tab === 'settings') {
            echo '<form method="post" class="card adminform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="admin_save">'; 
            foreach (['site_name'=>'Site name','free_services'=>'Free service limit','free_mb'=>'Free MB per service','max_concurrent'=>'Max concurrent bots','ram_mb'=>'Per-bot RAM limit (MB)','max_failures'=>'Crash failure limit','upi_id'=>'UPI ID','channel_url'=>'Gift channel URL'] as $k => $label) {
                echo '<label>'.h($label).'<input name="'.h($k).'" value="'.h((string)($set[$k]??'')).'" '.(in_array($k, ['free_services','free_mb','max_concurrent','ram_mb','max_failures']) ? 'type="number" min="1"' : '').'></label>';
            } 
            echo '<label class="check"><input type="checkbox" name="maintenance" '.(!empty($set['maintenance']) ? 'checked' : '').'> Maintenance mode</label><button class="btn primary">Save platform settings</button></form>';
            
            $hf = []; 
            if (envv('HF_TOKEN') && envv('HF_REPO_ID')) $hf[] = ['name'=>'HF_TOKEN','repo'=>envv('HF_REPO_ID'),'type'=>envv('HF_REPO_TYPE','space')]; 
            for ($i = 1; $i <= 50; $i++) {
                if (envv('HF_TOKEN_'.$i) && envv('HF_REPO_'.$i)) $hf[] = ['name'=>'HF_TOKEN_'.$i,'repo'=>envv('HF_REPO_'.$i),'type'=>envv('HF_REPO_TYPE_'.$i,'space')];
            } 
            echo '<div class="card"><h3>Private backup slots</h3><p class="muted">Configured Hugging Face credentials are never displayed. Add/replace them only in Render Secrets.</p><div class="tablewrap"><table><tr><th>Secret name</th><th>Private repo</th><th>Type</th><th>Status</th></tr>'; 
            if ($hf) {
                foreach ($hf as $slot) echo '<tr><td><code>'.h($slot['name']).'</code></td><td>'.h($slot['repo']).'</td><td>'.h($slot['type']).'</td><td><span class="pill">Configured</span></td></tr>';
            } else {
                echo '<tr><td colspan="4">No HF backup slot configured.</td></tr>';
            } 
            echo '</table></div></div>';
        } elseif ($tab === 'users') {
            echo '<div class="card tablewrap"><table><tr><th>Email</th><th>Balance</th><th>Account</th><th>Actions</th></tr>';
            foreach ($users as $id => $uu) {
                echo '<tr><td>'.h((string)($uu['email']??'')).'</td><td><form class="inlineform" method="post"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="admin_user"><input type="hidden" name="uid" value="'.h((string)$id).'"><input type="hidden" name="cmd" value="balance"><input type="number" step=".01" min="0" name="balance" value="'.h((string)($uu['balance']??0)).'"><button class="btn small secondary">Set</button></form></td><td>'.(!empty($uu['banned']) ? 'Banned' : 'Active').'</td><td><form method="post"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="admin_user"><input type="hidden" name="uid" value="'.h((string)$id).'"><input type="hidden" name="cmd" value="ban"><button class="btn small danger">'.(!empty($uu['banned']) ? 'Unban' : 'Ban').'</button></form></td></tr>';
            }
            echo '</table></div>';
        } elseif ($tab === 'services') {
            echo '<div class="admin-service-list">';
            foreach ($services as $sv) {
                $sid = (string)($sv['_id'] ?? '');
                $st = (string)($sv['status'] ?? 'Pending');
                $owner = (string)($users[$sv['uid']]['email'] ?? $sv['uid'] ?? 'Unknown');
                $suspended = !empty($sv['suspended']) || $st === 'Suspended';
                echo '<article class="admin-service-card" data-service-id="'.h($sid).'"><div class="admin-service-info"><div><small>SERVICE</small><b>'.h((string)($sv['name']??'Unnamed service')).'</b><code>'.h($sid).'</code></div><div><small>OWNER</small><span>'.h($owner).'</span></div><div><small>STATUS</small><span class="admin-live-status status '.h(strtolower((string)preg_replace('/[^a-z]/i','',$st))).'">'.h($st).'</span></div></div><div class="admin-service-actions"><a class="btn small secondary" href="/?page=service&id='.h($sid).'">Open</a><form method="post" class="inlineform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="admin_service"><input type="hidden" name="id" value="'.h($sid).'"><button name="cmd" value="stop" class="btn small secondary">Stop</button>'.($suspended ? '<button name="cmd" value="resume" class="btn small primary">Reactivate</button>' : '<button name="cmd" value="suspend" class="btn small danger">Suspend</button>').'<button name="cmd" value="delete" class="btn small danger" onclick="return confirm(\'Delete service?\')">Delete</button></form></div></article>';
            }
            if (!$services) echo '<div class="card">No services found.</div>';
            echo '</div><script>(function(){async function poll(){for(const card of document.querySelectorAll("[data-service-id]")){try{const r=await fetch("/?ajax=service_status&id="+encodeURIComponent(card.dataset.serviceId),{cache:"no-store"});if(!r.ok)continue;const d=await r.json();const el=card.querySelector(".admin-live-status");if(el&&d.status){el.textContent=d.status;el.className="admin-live-status status "+d.status.toLowerCase().replace(/[^a-z]/g,"");el.title=d.queue_reason||d.status;}}catch(e){}}}poll();setInterval(poll,2500)})();</script>';
        } elseif ($tab === 'payments') {
            echo '<div class="card tablewrap"><table><tr><th>User</th><th>Amount</th><th>UTR</th><th>Status</th><th>Decision</th></tr>';
            foreach ($requests as $rid => $r) {
                echo '<tr><td>'.h((string)($r['email']??$r['uid']??'')).'</td><td>₹'.h((string)($r['amount']??0)).'</td><td>'.h((string)($r['utr']??'')).'</td><td>'.h((string)($r['status']??'')).'</td><td>';
                if (($r['status'] ?? '') === 'pending') {
                    foreach (['success'=>'Success', 'reject'=>'Reject'] as $d => $label) {
                        echo '<form method="post" class="inlineform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="admin_payment"><input type="hidden" name="rid" value="'.h((string)$rid).'"><button name="decision" value="'.$d.'" class="btn small '.($d === 'success' ? 'primary' : 'danger').'">'.h($label).'</button></form>';
                    }
                }
                echo '</td></tr>';
            }
            echo '</table></div>';
        } elseif ($tab === 'plans') {
            echo '<div class="card"><h2>Create / update plan</h2><form method="post" class="adminform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="admin_plan"><label>Existing plan ID (blank to create)<input name="plan_id"></label><label>Name<input name="name" required></label><label>Price ₹<input type="number" step=".01" min="0" name="price" required></label><label>Duration in days<input type="number" min="1" name="days" value="30" required></label><label>Max services<input type="number" min="1" name="max_services" value="20" required></label><label>MB per service<input type="number" min="1" name="max_mb" value="10" required></label><button class="btn primary">Save plan</button></form></div><div class="card"><h3>Existing plans</h3>';
            foreach ($plans as $pid => $p) {
                echo '<p><b>'.h((string)($p['name']??'')).'</b> · ₹'.h((string)($p['price']??0)).' · '.h((string)$pid).'</p>';
            }
            echo '</div>';
        } elseif ($tab === 'gifts') {
            echo '<div class="card"><h2>Create gift code</h2><form method="post" class="adminform"><input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="admin_gift"><label>Code<input name="code" required></label><label>Reward ₹<input type="number" step=".01" min=".01" name="amount" required></label><label>Max uses<input type="number" min="1" name="max_uses" value="1" required></label><label>Expiry date (optional)<input type="date" name="expiry"></label><button class="btn primary">Create code</button></form></div><div class="card"><h3>Existing codes</h3>';
            foreach ($gifts as $g) {
                echo '<p><code>'.h((string)($g['code']??'')).'</code> · ₹'.h((string)($g['amount']??0)).' · '.count((array)($g['uses']??[])).'/'.h((string)($g['max_uses']??1)).' uses</p>';
            }
            echo '</div>';
        }
        echo '</div>'; 
        render_footer(); 
        exit;
    }

    // --- LANDING PAGE (DEFAULT) ---
    render_header('Bot hosting, without the busywork'); 
    $user = current_user();

    echo '<section class="hero"><div class="hero-copy"><span class="eyebrow"><span class="pulse"></span> YOUR BOTS. YOUR CONTROL.</span><h1>Ship your bots.<br><span>Not your weekends.</span></h1><p>One calm, powerful workspace to deploy, monitor, and manage your Python and PHP bots — without exposing them as public websites.</p><div class="hero-actions"><a class="btn primary large" href="'.($user ? '/?page=dashboard' : '/?page=auth').'">Get Started <span>↗</span></a><a class="btn secondary large" href="#features">Explore features</a></div><div class="trustrow"><span>✓ Simple deployment</span><span>✓ Live logs</span><span>✓ One dashboard</span></div></div><div class="hero-visual"><div class="orbit orbit1"></div><div class="orbit orbit2"></div><div class="terminal"><div class="terminaltop"><span></span><span></span><span></span><b>botrocket / runtime</b></div><div class="termline"><i>$</i> bot deploy <em>telegram-helper</em></div><div class="termok">✓ source synced</div><div class="termok">✓ runtime checked</div><div class="termline"><i>$</i> bot status</div><div class="termstatus"><span class="pulse"></span> Runtime ready <b>●</b></div><div class="graph"><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span></div></div><div class="floatcard"><span>●</span><div><b>Logs streaming</b><small>Updated just now</small></div></div></div></section>';
    echo '<section class="metrics"><div><b>'.count((array)db_get('users', [])).'+</b><span>Creator accounts</span></div><div><b>'.count(all_services()).'</b><span>Services registered</span></div><div><b>24/7</b><span>Worker supervision</span></div><div><b>2 sec</b><span>Log refresh</span></div></section>';
    echo '<section id="features" class="contentsection"><div class="sectionintro"><span class="eyebrow">BUILT FOR BUILDERS</span><h2>Everything you need.<br><span>Nothing you don\'t.</span></h2><p>Keep the work in one place, from your first script to a fleet of services.</p></div><div class="featuregrid"><article class="feature card"><div class="featureicon">⌘</div><h3>One control center</h3><p>Start, stop, restart and inspect your bot services from one clean dashboard.</p></article><article class="feature card"><div class="featureicon">⌁</div><h3>Live logs</h3><p>Watch runtime output as it happens and find errors without digging through servers.</p></article><article class="feature card"><div class="featureicon">▤</div><h3>Source file manager</h3><p>Edit scripts, manage requirements and restart safely after changes.</p></article><article class="feature card"><div class="featureicon">◈</div><h3>Plans and wallet</h3><p>Upgrade service and storage limits with a wallet-based plan flow.</p></article><article class="feature card"><div class="featureicon">⛨</div><h3>Private services</h3><p>Hosted scripts do not receive public URLs from this platform.</p></article><article class="feature card"><div class="featureicon">↻</div><h3>Automatic recovery</h3><p>Worker supervision retries crashed bots with backoff and keeps bounded logs.</p></article></div></section>';
    echo '<section class="contentsection how"><div class="sectionintro"><span class="eyebrow">THREE STEPS</span><h2>From script to <span>running.</span></h2></div><div class="steps"><div class="step"><b>01</b><h3>Create an account</h3><p>Set up your private workspace in moments.</p></div><div class="step"><b>02</b><h3>Add your bot files</h3><p>Use Python or PHP and optional requirements.txt.</p></div><div class="step"><b>03</b><h3>Start and monitor</h3><p>Control the process and check logs from the dashboard.</p></div></div></section>';
    echo '<section id="plans" class="contentsection planspublic"><div class="sectionintro"><span class="eyebrow">CLEAR LIMITS</span><h2>Start free. <span>Scale when ready.</span></h2><p>Free limits are permanent and can be adjusted by your administrator.</p></div><div class="plansgrid"><div class="plan card"><span class="eyebrow">FOREVER FREE</span><h3>Free</h3><div class="price">₹0 <small>/ forever</small></div><p>Up to '.(int)settings()['free_services'].' services</p><p>'.(int)settings()['free_mb'].' MB source per service</p><a class="btn secondary full" href="'.($user ? '/?page=plans' : '/?page=auth').'">Get started</a></div><div class="plan card featuredplan"><span class="eyebrow">FLEXIBLE UPGRADES</span><h3>Paid plans</h3><div class="price">Your pace</div><p>More services and source storage</p><p>Manage upgrades from your wallet</p><a class="btn primary full" href="'.($user ? '/?page=plans' : '/?page=auth').'">View available plans</a></div></div></section>';
    echo '<section class="contentsection faq"><div class="sectionintro"><span class="eyebrow">FAQ</span><h2>Good questions.<br><span>Clear answers.</span></h2></div><details><summary>Which languages are supported?</summary><p>Python and PHP scripts are supported. HTML-only sites are not.</p></details><details><summary>Will my bot get a public website URL?</summary><p>No. Service source and runtime are managed privately by the platform.</p></details><details><summary>What happens if a bot crashes?</summary><p>The worker can retry a service with backoff and marks repeated failures as Failed.</p></details><details><summary>Are wallet deposits automatic?</summary><p>No. UPI payments require a submitted UTR and administrator approval.</p></details></section>';
    echo '<section class="cta"><span class="eyebrow">READY WHEN YOU ARE</span><h2>Your next bot deserves<br>a better home.</h2><a class="btn primary large" href="'.($user ? '/?page=dashboard' : '/?page=auth').'">Get Started ↗</a></section>';
    render_footer();

} catch (Throwable $e) {
    http_response_code(400); 
    render_header('Something needs attention'); 
    echo '<div class="card narrow"><h1>We could not complete that.</h1><p>'.h($e->getMessage()).'</p><a class="btn secondary" href="javascript:history.back()">Go back</a></div>'; 
    render_footer();
}
