<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$me = require_role('patient');
$uid = $me['user']['id'];
$token = $me['token'];
$userEmail = trim((string) ($me['user']['email'] ?? ($me['profile']['email'] ?? '')));
$msg = '';
$err = '';

$prefs = [
    'email_reminders'   => '1',
    'sms_reminders'     => '0',
    'reminder_lead'     => '24',
    'show_crisis_banner'=> '1',
    'privacy_pseudonym' => '0',
    'share_history'     => '1',
    'high_legibility'   => '0',
];

$otpCookieName = 'sc_pwd_otp_p_' . substr(hash('sha256', $uid), 0, 12);
$otpSecret = (string) (getenv('SUPABASE_SERVICE_ROLE_KEY') ?: (getenv('SUPABASE_ANON_KEY') ?: 'serenitycare-otp-secret'));

$setOtpCookie = function (string $email) use ($otpCookieName, $otpSecret): void {
    $payload = base64_encode(json_encode([
        'email'      => $email,
        'expires_at' => time() + 600,
    ]));
    $sig = hash_hmac('sha256', $payload, $otpSecret);
    setcookie($otpCookieName, $payload . '.' . $sig, [
        'expires'  => time() + 600,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https(),
    ]);
};

$getOtpCookie = function () use ($otpCookieName, $otpSecret): ?array {
    $raw = (string) ($_COOKIE[$otpCookieName] ?? '');
    if ($raw === '' || strpos($raw, '.') === false) {
        return null;
    }
    [$payload, $sig] = explode('.', $raw, 2);
    $expected = hash_hmac('sha256', $payload, $otpSecret);
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $decoded = json_decode((string) base64_decode($payload), true);
    if (!is_array($decoded) || empty($decoded['email']) || empty($decoded['expires_at'])) {
        return null;
    }
    if ((int) $decoded['expires_at'] < time()) {
        return null;
    }
    return $decoded;
};

$clearOtpCookie = function () use ($otpCookieName): void {
    setcookie($otpCookieName, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https(),
    ]);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $err = 'Session expired. Please reload the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'send_pwd_otp') {
        if ($userEmail === '') {
            $err = 'No email address is linked to your student account.';
        } else {
            $otpRes = sb_send_otp($userEmail);
            $otpHttp = (int) ($otpRes['status'] ?? 0);
            if ($otpHttp >= 200 && $otpHttp < 300) {
                $setOtpCookie($userEmail);
                $msg = 'A Gmail verification code was sent to ' . $userEmail . '. Enter it below along with your new password.';
            } else {
                $err = 'Could not send the Gmail verification code. Please check Supabase Email Auth settings and try again.';
            }
        }
    } else {
        $emailRemind = isset($_POST['email_reminders']) ? '1' : '0';
        $smsRemind = isset($_POST['sms_reminders']) ? '1' : '0';
        $lead = (int) ($_POST['reminder_lead'] ?? 24);
        $crisis = isset($_POST['show_crisis_banner']) ? '1' : '0';
        $pseudo = isset($_POST['privacy_pseudonym']) ? '1' : '0';
        $shareHist = isset($_POST['share_history']) ? '1' : '0';
        $legibility = isset($_POST['high_legibility']) ? '1' : '0';

        $newPrefs = [
            'email_reminders'   => $emailRemind,
            'sms_reminders'     => $smsRemind,
            'reminder_lead'     => (string) $lead,
            'show_crisis_banner'=> $crisis,
            'privacy_pseudonym' => $pseudo,
            'share_history'     => $shareHist,
            'high_legibility'   => $legibility,
        ];

        $newPass = (string) ($_POST['new_password'] ?? '');
        $confirmPass = (string) ($_POST['confirm_password'] ?? '');
        $otpCode = trim((string) ($_POST['pwd_otp_code'] ?? ''));
        $passwordChanged = false;

        if ($newPass !== '' || $confirmPass !== '' || $otpCode !== '') {
            $pendingOtp = $getOtpCookie();

            if ($newPass === '' || $confirmPass === '') {
                $err = 'Enter and confirm your new password to update it.';
            } elseif ($newPass !== $confirmPass) {
                $err = 'New password and confirmation do not match.';
            } elseif (strlen($newPass) < 6) {
                $err = 'New password must be at least 6 characters long.';
            } elseif ($userEmail === '') {
                $err = 'No email address is linked to your student account.';
            } elseif ($otpCode === '') {
                $err = 'Please enter the Gmail verification code sent to ' . $userEmail . '.';
            } elseif ($pendingOtp === null && $otpCode === '') {
                $err = 'Click "Send Gmail Code" first and enter your verification code within 10 minutes.';
            } else {
                $verifyEmail = ($pendingOtp !== null && !empty($pendingOtp['email'])) ? (string) $pendingOtp['email'] : $userEmail;
                $verifyRes = sb_verify_otp($verifyEmail, $otpCode, 'email');
                $vStatus = (int) ($verifyRes['status'] ?? 0);
                $vData = is_array($verifyRes['data'] ?? null) ? $verifyRes['data'] : [];

                if ($vStatus < 200 || $vStatus >= 300) {
                    $err = 'Invalid or expired Gmail verification code. Click "Send Gmail Code" and try again.';
                } else {
                    $activeToken = !empty($vData['access_token']) ? (string) $vData['access_token'] : $token;
                    if (!empty($vData['access_token'])) {
                        $_SESSION['sb_token'] = $activeToken;
                        if (!empty($vData['refresh_token'])) {
                            $_SESSION['sb_refresh_token'] = (string) $vData['refresh_token'];
                        }
                    }

                    if (!sb_update_password($activeToken, $newPass)) {
                        $err = 'Gmail code verified, but updating the password failed. Please sign in again and retry.';
                    } else {
                        $clearOtpCookie();
                        $passwordChanged = true;
                        audit_from($me, 'password_changed', 'user', $uid, 'Updated account password after Gmail OTP verification in patient settings.');
                    }
                }
            }
        }

        if ($err === '') {
            setcookie('patient_prefs_' . substr($uid, 0, 8), json_encode($newPrefs), [
                'expires'  => time() + (86400 * 365),
                'path'     => '/',
                'httponly' => false,
                'samesite' => 'Lax',
                'secure'   => is_https(),
            ]);

            audit_from($me, 'patient_settings_updated', 'patient_prefs', $uid, 'Updated reminder preferences, appearance, and student privacy controls.');
            $prefs = array_merge($prefs, $newPrefs);
            $msg = $passwordChanged
                ? 'Your student privacy settings and Gmail-verified password have been updated.'
                : 'Your personal privacy and reminder preferences have been updated.';
        }
    }
} else {
    $cookieName = 'patient_prefs_' . substr($uid, 0, 8);
    if (!empty($_COOKIE[$cookieName])) {
        $saved = json_decode($_COOKIE[$cookieName], true);
        if (is_array($saved)) {
            $prefs = array_merge($prefs, $saved);
        }
    }
}

$rightContent = patient_header($uid, $token);
page_start('patient', 'Settings', '/patient/settings.php', 'Student Privacy & Settings', 'Manage personal identity privacy, history sharing, session reminders, and support options.', $rightContent);
?>
            <?php echo patient_search_modal($token); ?>
            <?php if ($msg): ?><div class="alert success"><?php echo e($msg); ?></div><?php endif; ?>
            <?php if ($err): ?><div class="alert error"><?php echo e($err); ?></div><?php endif; ?>

            <div class="settings-hub">
                <div class="settings-header-tabs">
                    <button type="button" class="settings-tab-btn active" data-target="patient-privacy"><?php echo icon('shield'); ?> Student Privacy</button>
                    <button type="button" class="settings-tab-btn" data-target="patient-reminders"><?php echo icon('bell'); ?> Reminders &amp; Alerts</button>
                    <button type="button" class="settings-tab-btn" data-target="patient-ui"><?php echo icon('sparkles'); ?> Appearance &amp; UI</button>
                    <button type="button" class="settings-tab-btn" data-target="patient-support"><?php echo icon('user'); ?> Crisis &amp; Support</button>
                </div>

                <form method="POST" action="/patient/settings.php">
                    <?php echo csrf_field(); ?>

                    <div id="patient-privacy" class="settings-section-pane">
                        <div class="settings-card">
                            <div class="settings-card-header">
                                <h3>Student Identity &amp; History Privacy</h3>
                                <p>Decide how your identity is displayed during booking and whether prior shared summaries carry over to new counselors.</p>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">Display Name Anonymity During Booking</div>
                                    <p class="settings-desc">Show only your initials and grade level to counselors until your appointment request has been officially accepted.</p>
                                </div>
                                <div class="settings-action">
                                    <label class="toggle-switch">
                                        <input type="checkbox" name="privacy_pseudonym" value="1"<?php echo ($prefs['privacy_pseudonym'] === '1') ? ' checked' : ''; ?>>
                                        <span class="switch-slider"></span>
                                    </label>
                                </div>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">Counseling History Continuity</div>
                                    <p class="settings-desc">Allow newly booked guidance counselors to view previously shared diagnostic summaries to support continuity of care.</p>
                                </div>
                                <div class="settings-action">
                                    <label class="toggle-switch">
                                        <input type="checkbox" name="share_history" value="1"<?php echo ($prefs['share_history'] === '1') ? ' checked' : ''; ?>>
                                        <span class="switch-slider"></span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div id="patient-reminders" class="settings-section-pane" style="display:none;">
                        <div class="settings-card">
                            <div class="settings-card-header">
                                <h3>Session Reminders &amp; Scheduling Alerts</h3>
                                <p>Choose how and when you want to be reminded about your upcoming counseling appointments.</p>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">Email Appointment Reminders</div>
                                    <p class="settings-desc">Receive an email reminder before your scheduled session with the date, time, and counselor details.</p>
                                </div>
                                <div class="settings-action">
                                    <label class="toggle-switch">
                                        <input type="checkbox" name="email_reminders" value="1"<?php echo ($prefs['email_reminders'] === '1') ? ' checked' : ''; ?>>
                                        <span class="switch-slider"></span>
                                    </label>
                                </div>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">SMS Text Message Reminders</div>
                                    <p class="settings-desc">Receive an SMS alert on your registered phone number prior to your appointment.</p>
                                </div>
                                <div class="settings-action">
                                    <label class="toggle-switch">
                                        <input type="checkbox" name="sms_reminders" value="1"<?php echo ($prefs['sms_reminders'] === '1') ? ' checked' : ''; ?>>
                                        <span class="switch-slider"></span>
                                    </label>
                                </div>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">Reminder Timing Lead Time</div>
                                    <p class="settings-desc">How far in advance would you like to receive your appointment reminder notification?</p>
                                </div>
                                <div class="settings-action" style="min-width: 170px;">
                                    <select name="reminder_lead">
                                        <option value="2" <?php echo ($prefs['reminder_lead'] === '2') ? 'selected' : ''; ?>>2 Hours Before</option>
                                        <option value="12" <?php echo ($prefs['reminder_lead'] === '12') ? 'selected' : ''; ?>>12 Hours Before</option>
                                        <option value="24" <?php echo ($prefs['reminder_lead'] === '24') ? 'selected' : ''; ?>>24 Hours Before (1 Day)</option>
                                        <option value="48" <?php echo ($prefs['reminder_lead'] === '48') ? 'selected' : ''; ?>>48 Hours Before (2 Days)</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div id="patient-ui" class="settings-section-pane" style="display:none;">
                        <div class="settings-card">
                            <div class="settings-card-header">
                                <h3>Appearance &amp; Dark Mode</h3>
                                <p>Personalize your portal theme and readability across your student sessions.</p>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">Dark Mode Theme</div>
                                    <p class="settings-desc">Switch between clean Silver/Blue-White neumorphism and calming Obsidian Slate dark mode for evening sessions.</p>
                                </div>
                                <div class="settings-action">
                                    <label class="toggle-switch">
                                        <input type="checkbox" id="dark_mode_switch_patient" class="theme-toggle-input">
                                        <span class="switch-slider"></span>
                                    </label>
                                </div>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">Preview Skeleton Loading Frames</div>
                                    <p class="settings-desc">See the shimmering animated skeleton loading state designed to provide tactile feedback while records load.</p>
                                </div>
                                <div class="settings-action">
                                    <button type="button" class="btn btn-secondary" data-skeleton-preview>
                                        <?php echo icon('sparkles'); ?> Preview Skeletons
                                    </button>
                                </div>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">Enhanced Text Legibility</div>
                                    <p class="settings-desc">Increase font contrast and spacing for clearer readability across diagnostic results.</p>
                                </div>
                                <div class="settings-action">
                                    <label class="toggle-switch">
                                        <input type="checkbox" name="high_legibility" value="1"<?php echo ($prefs['high_legibility'] === '1') ? ' checked' : ''; ?>>
                                        <span class="switch-slider"></span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div id="patient-support" class="settings-section-pane" style="display:none;">
                        <div class="settings-card">
                            <div class="settings-card-header">
                                <h3>24/7 Crisis Hotline &amp; Emergency Support</h3>
                                <p>Immediate resources available anytime you need urgent guidance or mental health support.</p>
                            </div>

                            <div class="settings-row">
                                <div class="settings-info">
                                    <div class="settings-title">Display Crisis Hotline Banner on Dashboard</div>
                                    <p class="settings-desc">Keep the 24/7 guidance and mental health crisis hotline shortcut readily available on your dashboard overview.</p>
                                </div>
                                <div class="settings-action">
                                    <label class="toggle-switch">
                                        <input type="checkbox" name="show_crisis_banner" value="1"<?php echo ($prefs['show_crisis_banner'] === '1') ? ' checked' : ''; ?>>
                                        <span class="switch-slider"></span>
                                    </label>
                                </div>
                            </div>

                            <div class="note-box" style="margin-top: 14px;">
                                <strong>Always Remember</strong>
                                <small>If you or someone you know is in immediate danger or experiencing an emotional crisis, you can reach the National Center for Mental Health (NCMH) Crisis Hotline at 1553 or 0917-899-8727 (USAP) 24/7.</small>
                            </div>
                        </div>
                    </div>

                    <div class="settings-card" style="margin-top: 20px;">
                        <div class="settings-card-header">
                            <h3>Student Account Password (Gmail Verification)</h3>
                            <p>Leave password fields blank if you only want to save preferences. To change your password, send and enter the code sent to <?php echo e($userEmail ?: 'your Gmail'); ?>.</p>
                        </div>

                        <div class="settings-row">
                            <div class="settings-info">
                                <div class="settings-title">Gmail Verification Code</div>
                                <p class="settings-desc">Request a code via Gmail before saving a new password.</p>
                            </div>
                            <div class="settings-action" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                                <input type="text" name="pwd_otp_code" autocomplete="one-time-code" placeholder="Enter Gmail code" style="min-width:160px;">
                                <button type="submit" name="action" value="send_pwd_otp" class="btn btn-secondary">Send Gmail Code</button>
                            </div>
                        </div>

                        <div class="settings-row">
                            <div class="settings-info">
                                <div class="settings-title">New Password</div>
                                <p class="settings-desc">Use at least 6 characters.</p>
                            </div>
                            <div class="settings-action" style="min-width: 240px;">
                                <input type="password" name="new_password" autocomplete="new-password" placeholder="At least 6 characters">
                            </div>
                        </div>

                        <div class="settings-row">
                            <div class="settings-info">
                                <div class="settings-title">Confirm New Password</div>
                                <p class="settings-desc">Re-enter your new password to confirm.</p>
                            </div>
                            <div class="settings-action" style="min-width: 240px;">
                                <input type="password" name="confirm_password" autocomplete="new-password" placeholder="Re-enter new password">
                            </div>
                        </div>
                    </div>

                    <div style="margin-top: 20px;">
                        <button type="submit" name="action" value="save_settings" class="btn">Save Student Settings</button>
                    </div>
                </form>
            </div>
<?php page_end(); ?>