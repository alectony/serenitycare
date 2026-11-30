<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$me = require_role('admin');
$token = $me['token'];
$msg = '';
$err = '';

function sc_gmail_config(): array {
    $user = trim((string) (getenv('GMAIL_SMTP_USER') ?: ($_ENV['GMAIL_SMTP_USER'] ?? '')));
    $pass = preg_replace('/\s+/', '', (string) (getenv('GMAIL_SMTP_PASS') ?: ($_ENV['GMAIL_SMTP_PASS'] ?? '')));
    $host = trim((string) (getenv('GMAIL_SMTP_HOST') ?: ($_ENV['GMAIL_SMTP_HOST'] ?? 'smtp.gmail.com')));
    $port = (int) (getenv('GMAIL_SMTP_PORT') ?: ($_ENV['GMAIL_SMTP_PORT'] ?? 587));
    return [
        'user' => $user,
        'pass' => $pass,
        'host' => $host !== '' ? $host : 'smtp.gmail.com',
        'port' => $port > 0 ? $port : 587,
    ];
}

function sc_smtp_read($fp): string {
    $data = '';
    while (($line = fgets($fp, 515)) !== false) {
        $data .= $line;
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

function sc_smtp_cmd($fp, string $cmd, array $expectedCodes): bool {
    fwrite($fp, $cmd . "\r\n");
    $resp = sc_smtp_read($fp);
    $code = (int) substr($resp, 0, 3);
    return in_array($code, $expectedCodes, true);
}

function sc_send_interview_gmail(string $toEmail, string $toName, string $appId, string $licenseType, string $licenseNo): array {
    $cfg = sc_gmail_config();
    if ($cfg['user'] === '' || $cfg['pass'] === '') {
        return ['ok' => false, 'error' => 'Set GMAIL_SMTP_USER and GMAIL_SMTP_PASS in Vercel Environment Variables first.'];
    }
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Applicant email is missing or invalid.'];
    }

    $cleanName = str_replace(["\r", "\n"], ' ', $toName !== '' ? $toName : 'Applicant');
    $cleanEmail = str_replace(["\r", "\n"], '', $toEmail);
    $subject = 'SerenityCare Guidance Counselor Interview Invitation (' . $appId . ')';

    $bodyText = "Hello {$cleanName},\n\n"
        . "Thank you for applying for a Guidance Counselor role with SerenityCare.\n"
        . "We have reviewed your application ({$appId}) and credential ({$licenseType} #{$licenseNo}) and would like to invite you for an interview.\n\n"
        . "Please reply to this email with your preferred date and time availability so our team can confirm your schedule.\n\n"
        . "Best regards,\n"
        . "SerenityCare Administration & Counseling Committee";

    $headers = [
        'Date: ' . date('r'),
        'From: SerenityCare <' . $cfg['user'] . '>',
        'Reply-To: ' . $cfg['user'],
        'To: ' . $cleanName . ' <' . $cleanEmail . '>',
        'Subject: ' . $subject,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];
    $message = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $bodyText) . "\r\n.";

    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);

    $transport = ($cfg['port'] === 465) ? 'ssl://' . $cfg['host'] . ':' . $cfg['port'] : 'tcp://' . $cfg['host'] . ':' . $cfg['port'];
    $fp = @stream_socket_client($transport, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return ['ok' => false, 'error' => 'SMTP connection failed: ' . ($errstr ?: 'Unable to connect')];
    }
    stream_set_timeout($fp, 12);

    $greeting = sc_smtp_read($fp);
    if ((int) substr($greeting, 0, 3) !== 220) {
        fclose($fp);
        return ['ok' => false, 'error' => 'Unexpected SMTP greeting.'];
    }

    if (!sc_smtp_cmd($fp, 'EHLO serenitycare.app', [250])) {
        fclose($fp);
        return ['ok' => false, 'error' => 'SMTP EHLO rejected.'];
    }

    if ($cfg['port'] !== 465) {
        if (!sc_smtp_cmd($fp, 'STARTTLS', [220])) {
            fclose($fp);
            return ['ok' => false, 'error' => 'SMTP STARTTLS failed.'];
        }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            fclose($fp);
            return ['ok' => false, 'error' => 'TLS encryption handshake failed.'];
        }
        if (!sc_smtp_cmd($fp, 'EHLO serenitycare.app', [250])) {
            fclose($fp);
            return ['ok' => false, 'error' => 'SMTP EHLO after STARTTLS rejected.'];
        }
    }

    if (!sc_smtp_cmd($fp, 'AUTH LOGIN', [334])) {
        fclose($fp);
        return ['ok' => false, 'error' => 'SMTP AUTH LOGIN not accepted.'];
    }
    if (!sc_smtp_cmd($fp, base64_encode($cfg['user']), [334])) {
        fclose($fp);
        return ['ok' => false, 'error' => 'SMTP username rejected.'];
    }
    if (!sc_smtp_cmd($fp, base64_encode($cfg['pass']), [235])) {
        fclose($fp);
        return ['ok' => false, 'error' => 'Gmail App Password rejected. Check GMAIL_SMTP_PASS.'];
    }
    if (!sc_smtp_cmd($fp, 'MAIL FROM:<' . $cfg['user'] . '>', [250])) {
        fclose($fp);
        return ['ok' => false, 'error' => 'MAIL FROM rejected.'];
    }
    if (!sc_smtp_cmd($fp, 'RCPT TO:<' . $cleanEmail . '>', [250, 251])) {
        fclose($fp);
        return ['ok' => false, 'error' => 'RCPT TO rejected.'];
    }
    if (!sc_smtp_cmd($fp, 'DATA', [354])) {
        fclose($fp);
        return ['ok' => false, 'error' => 'DATA command rejected.'];
    }
    if (!sc_smtp_cmd($fp, $message, [250])) {
        fclose($fp);
        return ['ok' => false, 'error' => 'Message body rejected by Gmail.'];
    }

    sc_smtp_cmd($fp, 'QUIT', [221, 250]);
    fclose($fp);
    return ['ok' => true, 'error' => ''];
}

function sc_admin_load_applications($token, &$err): array {
    $res = sb_request(
        'GET',
        'counselor_applications',
        'select=*&order=submitted_at.desc',
        null,
        $token
    );

    if ($res['status'] === 200 && is_array($res['data'])) {
        return $res['data'];
    }

    if ($res['status'] !== 404) {
        $err = 'Could not load counselor applications from Supabase (HTTP ' . (int) ($res['status'] ?? 0) . ').';
    }

    $candidates = [
        '/tmp/sc_counselor_applications.json',
        __DIR__ . '/../includes/data/counselor_applications.json',
    ];
    foreach ($candidates as $path) {
        if (file_exists($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded) && !empty($decoded)) {
                return array_reverse($decoded);
            }
        }
    }

    return [];
}

function sc_admin_find_application(array $apps, string $appId): ?array {
    foreach ($apps as $app) {
        if (($app['id'] ?? '') === $appId) {
            return $app;
        }
    }
    return null;
}

function sc_admin_update_application_status($token, string $appId, string $newStatus, string $adminId): bool {
    $payload = [
        'status'      => $newStatus,
        'reviewed_by' => $adminId,
        'reviewed_at' => date('c'),
    ];

    $res = sb_request(
        'PATCH',
        'counselor_applications',
        'id=eq.' . urlencode($appId),
        $payload,
        $token,
        'return=representation'
    );

    $ok = ($res['status'] === 200 || $res['status'] === 204);

    foreach (['/tmp/sc_counselor_applications.json', __DIR__ . '/../includes/data/counselor_applications.json'] as $path) {
        if (file_exists($path)) {
            $list = json_decode((string) file_get_contents($path), true);
            if (is_array($list)) {
                $changed = false;
                foreach ($list as &$item) {
                    if (($item['id'] ?? '') === $appId) {
                        $item['status'] = $newStatus;
                        $changed = true;
                    }
                }
                unset($item);
                if ($changed) {
                    @file_put_contents($path, json_encode($list, JSON_PRETTY_PRINT));
                }
            }
        }
    }

    return $ok;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $err = 'Session expired. Please reload the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'app_status') {
        $appId = trim($_POST['app_id'] ?? '');
        $newAppStatus = trim($_POST['new_status'] ?? 'reviewed');
        $allowedAppStatuses = ['pending_review', 'reviewed', 'interview', 'accepted', 'rejected', 'archived'];

        if ($appId === '' || !in_array($newAppStatus, $allowedAppStatuses, true)) {
            $err = 'Invalid application status update.';
        } elseif (sc_admin_update_application_status($token, $appId, $newAppStatus, $me['user']['id'])) {
            $msg = 'Application ' . $appId . ' status changed to ' . ucfirst(str_replace('_', ' ', $newAppStatus)) . '.';
            audit_from($me, 'counselor_app_' . $newAppStatus, 'application', $appId);

            if ($newAppStatus === 'interview') {
                $currentApps = sc_admin_load_applications($token, $err);
                $targetApp = sc_admin_find_application($currentApps, $appId);
                $mailRes = sc_send_interview_gmail(
                    (string) ($targetApp['email'] ?? ''),
                    (string) ($targetApp['full_name'] ?? ''),
                    $appId,
                    (string) ($targetApp['license_type'] ?? 'RGC'),
                    (string) ($targetApp['license_no'] ?? '')
                );
                if ($mailRes['ok']) {
                    $msg .= ' Interview Gmail invitation sent to ' . ($targetApp['email'] ?? '') . '.';
                } else {
                    $err = 'Status updated to Interview, but Gmail was not sent: ' . $mailRes['error'];
                }
            }
        } else {
            $err = 'Could not update application status in Supabase.';
        }
    } else {
        $id = $_POST['counselor_id'] ?? '';
        $action = $_POST['action'] ?? '';
        $note = trim($_POST['note'] ?? '');
        $map = ['verify' => 'verified', 'reject' => 'rejected', 'reset' => 'pending'];

        if (!is_uuid($id) || !isset($map[$action])) {
            $err = 'Invalid request.';
        } else {
            $newStatus = $map[$action];
            $ok = true;

            if ($newStatus === 'verified') {
                $d = sb_request('GET', 'counselor_details', 'select=license_number&counselor_id=eq.' . urlencode($id), null, $token);
                $ok = ($d['status'] === 200 && !empty($d['data'][0]['license_number']));
                if (!$ok) {
                    $err = 'This counselor has not submitted a license number yet, so they cannot be verified.';
                }
            }
            if ($ok) {
                $r = sb_request('POST', 'counselor_verifications', 'on_conflict=counselor_id', [
                    'counselor_id' => $id,
                    'status'       => $newStatus,
                    'note'         => $note !== '' ? mb_substr($note, 0, 300) : null,
                    'reviewed_by'  => $me['user']['id'],
                    'reviewed_at'  => date('c'),
                ], $token, 'resolution=merge-duplicates,return=representation');
                if ($r['status'] === 200 || $r['status'] === 201) {
                    audit_from($me, 'counselor_' . $newStatus, 'user', $id, $note);
                    $msg = 'Counselor marked as ' . $newStatus . '.';
                } else {
                    $err = 'Could not save the decision.';
                }
            }
        }
    }
}

$applications = sc_admin_load_applications($token, $err);

$cr = sb_request('GET', 'profiles', 'select=id,full_name,email,is_active&role=eq.counselor&order=full_name.asc', null, $token);
$failed = ($cr['status'] !== 200 || !is_array($cr['data']));
$counselors = $failed ? [] : $cr['data'];

$details = [];
$dr = sb_request('GET', 'counselor_details', 'select=counselor_id,specialization,license_number', null, $token);
if ($dr['status'] === 200 && is_array($dr['data'])) {
    foreach ($dr['data'] as $d) {
        $details[$d['counselor_id']] = $d;
    }
}

$verif = [];
$vr = sb_request('GET', 'counselor_verifications', 'select=counselor_id,status,note,reviewed_at', null, $token);
if ($vr['status'] === 200 && is_array($vr['data'])) {
    foreach ($vr['data'] as $v) {
        $verif[$v['counselor_id']] = $v;
    }
}

$rows = [];
foreach ($counselors as $c) {
    $c['status'] = $verif[$c['id']]['status'] ?? 'pending';
    $c['note'] = $verif[$c['id']]['note'] ?? '';
    $c['reviewed_at'] = $verif[$c['id']]['reviewed_at'] ?? '';
    $c['details'] = $details[$c['id']] ?? null;
    $rows[] = $c;
}
$counts = ['pending' => 0, 'verified' => 0, 'rejected' => 0];
foreach ($rows as $r) {
    $counts[$r['status']]++;
}

$filter = $_GET['status'] ?? 'pending';
$allowedFilters = ['all', 'pending', 'verified', 'rejected', 'applications'];
if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'pending';
}
$shown = $filter === 'all' ? $rows : array_values(array_filter($rows, fn($r) => $r['status'] === $filter));

page_start('admin', 'Counselor Verification', '/admin/counselors.php', 'Counselor Staffing & Verification', 'Manage counselor credentials, hiring applications, and booking permissions.');
?>
            <?php if ($msg): ?><div class="alert success"><?php echo e($msg); ?></div><?php endif; ?>
            <?php if ($err): ?><div class="alert error"><?php echo e($err); ?></div><?php endif; ?>

            <div class="stats">
                <?php echo stat_card('Pending review', $counts['pending'], 'Awaiting staff decision', 'clock'); ?>
                <?php echo stat_card('Verified', $counts['verified'], 'Can receive student bookings', 'shield'); ?>
                <?php echo stat_card('Job Applications', count($applications), 'Resumes submitted via landing page', 'file'); ?>
            </div>

            <div class="card">
                <div class="card-head">
                    <div>
                        <h2><?php echo $filter === 'applications' ? 'Counselor Hiring Applications &amp; Resumes' : 'Guidance Counselors'; ?></h2>
                        <p class="card-sub"><?php echo $filter === 'applications' ? 'Review resumes, credentials, and experience submitted by job applicants' : 'Check counselor license, then verify or reject'; ?></p>
                    </div>
                    <div class="tabs">
                        <?php foreach (['pending' => 'Pending', 'verified' => 'Verified', 'rejected' => 'Rejected', 'all' => 'All Staff', 'applications' => 'Resumes / Hiring (' . count($applications) . ')'] as $k => $label): ?>
                            <a class="tab<?php echo $filter === $k ? ' active' : ''; ?>" href="/admin/counselors.php?status=<?php echo e($k); ?>"><?php echo e($label); ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if ($filter === 'applications'): ?>
                    <?php if (empty($applications)): ?>
                        <p class="empty" style="text-align:center;padding:36px 0;">No counselor applications or resumes submitted yet. Applicants can apply via the Landing Page "We're Hiring" post-it.</p>
                    <?php else: ?>
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Applicant Name &amp; Contact</th>
                                    <th>Credentials &amp; PRC License</th>
                                    <th>Experience &amp; Specialization</th>
                                    <th>Resume / CV</th>
                                    <th>Status &amp; Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($applications as $app): ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo e($app['full_name'] ?? ''); ?></strong><br>
                                            <small><?php echo e($app['email'] ?? ''); ?> &bull; <?php echo e($app['phone'] ?? ''); ?></small><br>
                                            <small style="color:var(--muted);"><?php echo e(fmt_dt($app['submitted_at'] ?? '')); ?></small>
                                        </td>
                                        <td>
                                            <span class="status active" style="font-size:11px;padding:2px 6px;"><?php echo e($app['license_type'] ?? 'RGC'); ?></span>
                                            <strong style="font-size:13px;display:block;margin-top:2px;">#<?php echo e($app['license_no'] ?? ''); ?></strong>
                                            <small style="color:var(--ink-secondary);"><?php echo e(($app['degree'] ?? '') ?: 'Degree on file'); ?></small>
                                        </td>
                                        <td>
                                            <strong><?php echo (int) ($app['experience_years'] ?? 0); ?> Years</strong><br>
                                            <small style="color:var(--ink-secondary);"><?php echo e(($app['specializations'] ?? '') ?: 'General counseling'); ?></small>
                                            <?php if (!empty($app['cover_note'])): ?>
                                                <div style="font-size:11.5px;color:var(--muted);margin-top:4px;max-width:240px;line-height:1.4;">&ldquo;<?php echo e(mb_strimwidth($app['cover_note'], 0, 90, '...')); ?>&rdquo;</div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($app['resume_file'])): ?>
                                                <a href="<?php echo e($app['resume_file']); ?>" target="_blank" download="<?php echo e(($app['resume_name'] ?? '') ?: 'Resume'); ?>" class="btn-sm" style="display:inline-flex;align-items:center;gap:4px;">
                                                    <?php echo icon('file'); ?> Download CV
                                                </a>
                                                <small style="display:block;font-size:10.5px;color:var(--muted);margin-top:2px;max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo e($app['resume_name'] ?? ''); ?></small>
                                            <?php else: ?>
                                                <small style="color:var(--muted);">No file attached</small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div style="display:flex;flex-direction:column;gap:6px;">
                                                <span class="status <?php echo in_array($app['status'] ?? '', ['interview', 'accepted']) ? 'active' : (($app['status'] ?? '') === 'rejected' ? 'rejected' : 'pending'); ?>" style="font-size:11px;">
                                                    <?php echo e(ucfirst(str_replace('_', ' ', $app['status'] ?? 'pending_review'))); ?>
                                                </span>
                                                <form method="POST" action="/admin/counselors.php?status=applications" style="display:flex;gap:4px;flex-wrap:wrap;">
                                                    <?php echo csrf_field(); ?>
                                                    <input type="hidden" name="action" value="app_status">
                                                    <input type="hidden" name="app_id" value="<?php echo e($app['id'] ?? ''); ?>">
                                                    <?php if (($app['status'] ?? '') !== 'interview'): ?>
                                                        <button type="submit" name="new_status" value="interview" class="btn-success-sm" title="Invite applicant for interview">Interview</button>
                                                    <?php endif; ?>
                                                    <?php if (($app['status'] ?? '') !== 'accepted'): ?>
                                                        <button type="submit" name="new_status" value="accepted" class="btn-sm" title="Accept candidate">Hire</button>
                                                    <?php endif; ?>
                                                    <?php if (($app['status'] ?? '') !== 'archived'): ?>
                                                        <button type="submit" name="new_status" value="archived" class="btn-outline-danger-sm" title="Archive application">&times;</button>
                                                    <?php endif; ?>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                <?php else: ?>
                    <?php if ($failed): ?><div class="alert error">Could not load counselors. Please refresh.</div><?php endif; ?>

                    <table class="data-table">
                        <thead><tr><th>Counselor</th><th>Specialization</th><th>License no.</th><th>Status</th><th>Decision</th></tr></thead>
                        <tbody>
                        <?php if (!$shown): ?>
                            <tr><td colspan="5">No counselors in this list.</td></tr>
                        <?php else: foreach ($shown as $c): ?>
                            <tr>
                                <td><strong><?php echo e($c['full_name'] ?? '-'); ?></strong><br><small><?php echo e($c['email'] ?? ''); ?></small></td>
                                <td><?php echo e($c['details']['specialization'] ?? '—'); ?></td>
                                <td><?php echo $c['details'] && $c['details']['license_number'] ? e($c['details']['license_number']) : '<small>Not submitted</small>'; ?></td>
                                <td><?php echo status_badge($c['status']); ?><?php if ($c['note']): ?><br><small><?php echo e($c['note']); ?></small><?php endif; ?></td>
                                <td>
                                    <form method="POST" action="/admin/counselors.php?status=<?php echo e($filter); ?>" class="decision-form">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="counselor_id" value="<?php echo e($c['id']); ?>">
                                        <input type="text" name="note" maxlength="300" placeholder="Optional note" aria-label="Note">
                                        <div class="row-actions">
                                            <?php if ($c['status'] !== 'verified'): ?><button type="submit" name="action" value="verify" class="btn-success-sm">Verify</button><?php endif; ?>
                                            <?php if ($c['status'] !== 'rejected'): ?><button type="submit" name="action" value="reject" class="btn-outline-danger-sm">Reject</button><?php endif; ?>
                                            <?php if ($c['status'] !== 'pending'): ?><button type="submit" name="action" value="reset" class="btn-sm">Reset</button><?php endif; ?>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
<?php page_end(); ?>
```[cite: 1, 11]

### Step-by-Step Buttons to Press in Vercel & Test

<Steps>
  <Step subtitle="Google Account" title="Create a 16-character Gmail App Password">
    In your sending Google Account, turn on **2-Step Verification**, go to **Security** -> **App passwords**, create one for your app, and copy the 16-character password (spaces do not matter).
    *Verification:* Google displays a 16-character password once upon creation.
  </Step>
  <Step subtitle="Vercel Dashboard" title="Open your project's Environment Variables">
    On `vercel.com`, click your project (`serenitycare-drab`) -> click **Settings** (top/side navigation) -> click **Environment Variables**[cite: 21].
    *Verification:* The list of environment variables for your project opens.
  </Step>
  <Step subtitle="Vercel Dashboard" title="Add GMAIL_SMTP_USER and GMAIL_SMTP_PASS">
    Click **Add New**, enter `GMAIL_SMTP_USER` and your sender Gmail address, click **Save**, then click **Add New** again, enter `GMAIL_SMTP_PASS` and the 16-character App Password, and click **Save**.
    *Verification:* Both `GMAIL_SMTP_USER` and `GMAIL_SMTP_PASS` appear in the Environment Variables list.
  </Step>
  <Step subtitle="Vercel Dashboard" title="Redeploy so Vercel loads the new variables">
    Push the updated `admin/counselors.php` to Git (or in Vercel, click **Deployments** -> click the **...** menu on your latest deployment -> click **Redeploy** -> confirm **Redeploy**).
    *Verification:* The deployment status changes to **Ready**.
  </Step>
  <Step subtitle="SerenityCare Admin" title="Click Interview and check the applicant inbox">
    Log in as admin on `/admin/counselors.php`, open **Resumes / Hiring**, and click **Interview** on an applicant row[cite: 1, 22].
    *Verification:* A green confirmation banner appears saying the status changed and the Gmail interview invitation was sent, and the email arrives in the applicant's Gmail inbox.
  </Step>
</Steps>