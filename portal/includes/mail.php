<?php
/**
 * Outbound mail — CBS Timesheet Portal
 *
 * Plain PHP mail() with correctly-formed headers. No SMTP library, because
 * this deploys to cPanel shared hosting where the local MTA already
 * authenticates as the domain, and adding a vendored SMTP client would
 * mean shipping a dependency tree onto a server with no composer.
 *
 * Deliverability depends on DKIM being enabled in the hosting dashboard
 * and Email Routing being set to Local Mail Exchanger. Both are recorded
 * in DEPLOY.md.
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

/**
 * Send a plain-text email.
 *
 * Header injection is the risk here: a newline in a recipient address or
 * subject line lets an attacker append their own Bcc: and turn the app
 * into an open relay. Both are validated and stripped.
 *
 * @return bool false on refusal or transport failure — the caller decides
 *              whether that is worth telling the user about.
 */
function send_mail(string $to, string $subject, string $body, array $opts = []): bool
{
    $to = trim($to);

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        error_log('[CBS mail] refused, invalid recipient: ' . $to);
        return false;
    }

    // Any CR or LF in a header value is an injection attempt, never legitimate.
    if (preg_match('/[\r\n]/', $to . $subject)) {
        error_log('[CBS mail] refused, header injection attempt');
        audit_log('mail.injection_blocked', null, ['to' => $to]);
        return false;
    }

    $subject = mb_substr(trim($subject), 0, 180);

    $headers = [
        'From'                      => sprintf('%s <%s>', MAIL_FROM_NAME, MAIL_FROM_ADDRESS),
        'Reply-To'                  => $opts['reply_to'] ?? MAIL_FROM_ADDRESS,
        'MIME-Version'              => '1.0',
        'Content-Type'              => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
        'X-Mailer'                  => 'CBS-Portal',
        // Transactional mail should not be auto-replied to or filed as bulk.
        'Auto-Submitted'            => 'auto-generated',
        'X-Auto-Response-Suppress'  => 'All',
    ];

    $headerLines = [];
    foreach ($headers as $k => $v) {
        $headerLines[] = $k . ': ' . str_replace(["\r", "\n"], '', (string) $v);
    }

    // Encode the subject so non-ASCII survives; RFC 2047.
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    // -f sets the envelope sender, which is what SPF is checked against.
    $params = '-f' . MAIL_FROM_ADDRESS;

    $ok = @mail($to, $encodedSubject, wordwrap($body, 78, "\r\n"), implode("\r\n", $headerLines), $params);

    if (!$ok) {
        error_log('[CBS mail] transport failed for ' . $to . ' — ' . $subject);
    }

    audit_log($ok ? 'mail.sent' : 'mail.failed', null, [
        'to'      => $to,
        'subject' => $subject,
    ]);

    return $ok;
}

/* =====================================================================
   TEMPLATES
   Plain text on purpose. It renders everywhere, cannot carry a tracking
   pixel, and does not land in Promotions the way a marketing-styled HTML
   mail does.
   ===================================================================== */

function mail_signature(): string
{
    return "\n\n--\n"
         . APP_LEGAL_NAME . "\n"
         . "Safety is our main goal\n"
         . "780-555-0100  ·  https://" . APP_DOMAIN . "\n";
}

function mail_password_reset(string $to, string $name, string $link, int $hours): bool
{
    $body = "Hello {$name},\n\n"
          . "Someone asked to reset the password on your CBS Timesheets account.\n\n"
          . "To set a new one, open this link:\n\n"
          . "{$link}\n\n"
          . "The link works once and expires in {$hours} hours.\n\n"
          . "If this was not you, you can ignore this email — your password has not\n"
          . "changed, and nobody can sign in without it."
          . mail_signature();

    return send_mail($to, 'Reset your CBS Timesheets password', $body);
}

function mail_account_created(string $to, string $name, string $tempPassword): bool
{
    $body = "Hello {$name},\n\n"
          . "An account has been created for you on CBS Timesheets, where you log\n"
          . "your shifts each week.\n\n"
          . "  Sign in:   https://" . APP_DOMAIN . "/portal/\n"
          . "  Email:     {$to}\n"
          . "  Password:  {$tempPassword}\n\n"
          . "You will be asked to choose your own password the first time you sign in.\n"
          . "Do not reply to this message with your new password — nobody at the office\n"
          . "will ever ask you for it.\n\n"
          . "On a phone, use Install or Add to Home Screen when the portal offers it.\n"
          . "It then opens like an app, full screen."
          . mail_signature();

    return send_mail($to, 'Your CBS Timesheets account', $body);
}

/** Tell the admins a new staff account is waiting for approval. */
function mail_signup_waiting(string $to, string $adminName, string $name, string $email): bool
{
    $body = "Hello {$adminName},\n\n"
          . "{$name} ({$email}) created an account on CBS Timesheets.\n"
          . "They cannot sign in until you approve them.\n\n"
          . "  Review: https://" . APP_DOMAIN . "/portal/people.php\n"
          . mail_signature();

    return send_mail($to, 'New account waiting: ' . $name, $body);
}

/** Tell a new staff member their account was approved. */
function mail_signup_approved(string $to, string $name): bool
{
    $body = "Hello {$name},\n\n"
          . "Your CBS Timesheets account has been approved. You can sign in now\n"
          . "with the email and password you chose:\n\n"
          . "  https://" . APP_DOMAIN . "/portal/\n"
          . mail_signature();

    return send_mail($to, 'Your CBS Timesheets account is ready', $body);
}

/** Tell the admins someone wants a submitted week reopened. */
function mail_reopen_request(string $to, string $adminName, string $employee, string $week, string $reason, int $sheetId): bool
{
    $body = "Hello {$adminName},\n\n"
          . "{$employee} asks to reopen their timesheet for the week of {$week}.\n\n"
          . "Reason given:\n{$reason}\n\n"
          . "Reopen it or keep it as it is:\n"
          . "https://" . APP_DOMAIN . "/portal/review.php?id={$sheetId}\n"
          . mail_signature();

    return send_mail($to, "Reopen request — {$employee}, week of {$week}", $body);
}

function mail_timesheet_submitted(string $to, string $supervisorName, string $employee, string $week): bool
{
    $body = "Hello {$supervisorName},\n\n"
          . "{$employee} has submitted a timesheet for the week of {$week}.\n\n"
          . "Review it here:\n"
          . "https://" . APP_DOMAIN . "/portal/approvals.php\n\n"
          . "Anything the validation checks flagged is shown on the review screen\n"
          . "before you approve."
          . mail_signature();

    return send_mail($to, "Timesheet to review — {$employee}, week of {$week}", $body);
}

function mail_timesheet_decision(string $to, string $name, string $week, bool $approved, string $note): bool
{
    if ($approved) {
        $body = "Hello {$name},\n\n"
              . "Your timesheet for the week of {$week} has been approved.\n\n"
              . ($note !== '' ? "Note from your supervisor:\n{$note}\n\n" : '')
              . "Nothing further is needed from you.";
    } else {
        $body = "Hello {$name},\n\n"
              . "Your timesheet for the week of {$week} has been returned for edit.\n\n"
              . "Reason given:\n{$note}\n\n"
              . "Open it, make the correction and submit it again:\n"
              . "https://" . APP_DOMAIN . "/portal/timesheet.php";
    }

    return send_mail(
        $to,
        ($approved ? 'Approved' : 'Returned for edit') . " — timesheet, week of {$week}",
        $body . mail_signature()
    );
}
