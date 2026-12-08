<?php
/**
 * Sign out - CBS Timesheet Portal
 *
 * POST-only. A GET logout can be triggered by any <img src> on a page
 * the user visits, which is a nuisance CSRF: it forcibly signs people out.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    auth_logout();
    redirect('index.php');
}

require __DIR__ . '/includes/auth_layout.php';

auth_start('Sign out');
?>
    <h1 class="h-page" style="margin-bottom:.4rem;">Sign out?</h1>
    <p class="u-muted" style="margin-bottom:1.5rem;">You will need your password again to get back in.</p>
    <form method="post" action="logout.php">
        <?= csrf_field() ?>
        <div class="btn-row">
            <button class="btn btn--primary" type="submit"><i class="ri-logout-box-r-line" aria-hidden="true"></i> Sign out</button>
            <a class="btn btn--ghost" href="dashboard.php">Stay signed in</a>
        </div>
    </form>
<?php auth_end(); ?>
