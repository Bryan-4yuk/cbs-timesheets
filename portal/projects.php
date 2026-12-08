<?php
/**
 * Clients and projects — CBS Timesheet Portal (admin)
 *
 * A client holds what never changes from one invoice to the next: the
 * billing address, the hourly rate, GST and the next invoice number.
 * A project (a job for that client) holds what never changes from one
 * week to the next: the project number, the site, the position worked
 * and the usual shift. The timesheet's "Fill my usual week" and the
 * invoice both read from here, so the details are typed once.
 *
 * Supervisor-to-project assignment drives the approval queue, so it is
 * managed here too.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_role(ROLE_ADMIN);

$me = (int) user_id();

const DAY_SHORT = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

/** Money or null from a form field ("70", "70.00", ""). */
function post_money(string $key): ?float
{
    $v = str_replace([',', '$', ' '], '', post($key));
    if ($v === '') {
        return null;
    }
    return is_numeric($v) && (float) $v >= 0 && (float) $v < 100000 ? round((float) $v, 2) : null;
}

/** "HH:MM" or null. */
function post_time(string $key): ?string
{
    $v = post($key);
    return preg_match('/^\d{2}:\d{2}$/', $v) ? $v . ':00' : null;
}

/** Selected weekday chips as "0,1,2". */
function post_days(): string
{
    $days = array_map('intval', (array) ($_POST['days'] ?? []));
    $days = array_values(array_unique(array_filter($days, static fn($d) => $d >= 0 && $d <= 6)));
    sort($days);
    return implode(',', $days);
}

/** Read the client fields shared by create and update. */
function client_input(): array
{
    return [
        'company_name'   => trim(mb_substr(post('company_name'), 0, 150)),
        'contact_person' => trim(mb_substr(post('contact_person'), 0, 100)),
        'contact_email'  => mb_strtolower(trim(mb_substr(post('contact_email'), 0, 150))),
        'phone'          => trim(mb_substr(post('phone'), 0, 30)),
        'address'        => trim(mb_substr(post('address'), 0, 255)),
        'hourly_rate'    => post_money('hourly_rate'),
        'gst_rate'       => post_money('gst_rate') ?? 5.00,
        'next_invoice_no'=> max(1, (int) post('next_invoice_no', '1')),
    ];
}

function client_problems(array $c): array
{
    $err = [];
    if ($c['company_name'] === '') {
        $err[] = 'Enter the company name.';
    }
    if ($c['contact_person'] === '') {
        $err[] = 'Enter a contact person. Client sign-off emails need a name.';
    }
    if (!filter_var($c['contact_email'], FILTER_VALIDATE_EMAIL)) {
        $err[] = 'Enter a valid contact email for this client.';
    }
    if ($c['gst_rate'] > 30) {
        $err[] = 'GST looks wrong: enter it as a percentage, e.g. 5.';
    }
    return $err;
}

/** Read the project fields shared by create and update. */
function project_input(): array
{
    return [
        'project_name'          => trim(mb_substr(post('project_name'), 0, 150)),
        'project_number'        => trim(mb_substr(post('project_number'), 0, 50)),
        'location_address'      => trim(mb_substr(post('location_address'), 0, 255)),
        'site_location'         => trim(mb_substr(post('site_location'), 0, 150)),
        'position_title'        => trim(mb_substr(post('position_title'), 0, 100)),
        'hourly_rate'           => post_money('project_rate'),
        'default_start'         => post_time('default_start'),
        'default_end'           => post_time('default_end'),
        'default_break_minutes' => min(MAX_BREAK_MINUTES, max(0, (int) post('default_break_minutes', '30'))),
        'default_days'          => post_days(),
    ];
}

function nullify(string $v): ?string
{
    return $v !== '' ? $v : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = post('action');

    /* ---- Client: create or update ------------------------------------ */
    if ($action === 'create_client' || $action === 'update_client') {
        $c   = client_input();
        $cid = (int) post('client_id', '0');
        $err = client_problems($c);
        $back = $action === 'create_client' ? 'projects.php#new-client' : 'projects.php#c-' . $cid;

        if ($err) {
            foreach ($err as $m) {
                flash('error', $m);
            }
            redirect($back);
        }

        $params = [
            ':n' => $c['company_name'], ':p' => $c['contact_person'], ':e' => $c['contact_email'],
            ':ph' => nullify($c['phone']), ':a' => nullify($c['address']),
            ':r' => $c['hourly_rate'], ':g' => $c['gst_rate'], ':ni' => $c['next_invoice_no'],
        ];

        if ($action === 'create_client') {
            db()->prepare(
                'INSERT INTO clients (company_name, contact_person, contact_email, phone,
                                      address, hourly_rate, gst_rate, next_invoice_no)
                 VALUES (:n, :p, :e, :ph, :a, :r, :g, :ni)'
            )->execute($params);
            $cid = (int) db()->lastInsertId();
            audit_log('client.create', $me, ['entity_type' => 'clients', 'entity_id' => $cid, 'name' => $c['company_name']]);
            flash('ok', $c['company_name'] . ' added. Now add the job you do for them.', 'Client saved');
            redirect('projects.php#c-' . $cid);
        }

        $params[':id'] = $cid;
        db()->prepare(
            'UPDATE clients SET company_name = :n, contact_person = :p, contact_email = :e, phone = :ph,
                    address = :a, hourly_rate = :r, gst_rate = :g, next_invoice_no = :ni
              WHERE id = :id'
        )->execute($params);
        audit_log('client.update', $me, ['entity_type' => 'clients', 'entity_id' => $cid]);
        flash('ok', $c['company_name'] . ' updated.');
        redirect($back);
    }

    /* ---- Project: create or update ----------------------------------- */
    if ($action === 'create_project' || $action === 'update_project') {
        $p        = project_input();
        $clientId = (int) post('client_id', '0');
        $pid      = (int) post('project_id', '0');
        $back     = 'projects.php#c-' . $clientId;

        $st = db()->prepare('SELECT COUNT(*) FROM clients WHERE id = :id');
        $st->execute([':id' => $clientId]);
        if ((int) $st->fetchColumn() === 0) {
            flash('error', 'Choose a client.');
            redirect('projects.php');
        }
        if ($p['project_name'] === '' || $p['location_address'] === '') {
            flash('error', 'A project needs a name and a location.');
            redirect($back);
        }
        if (($p['default_start'] === null) !== ($p['default_end'] === null)) {
            flash('error', 'Give the usual shift both a start and an end time, or leave both empty.');
            redirect($back);
        }

        $params = [
            ':n' => $p['project_name'], ':pn' => nullify($p['project_number']),
            ':l' => $p['location_address'], ':s' => nullify($p['site_location']),
            ':pos' => nullify($p['position_title']), ':r' => $p['hourly_rate'],
            ':ds' => $p['default_start'], ':de' => $p['default_end'],
            ':db' => $p['default_break_minutes'], ':dd' => $p['default_days'],
        ];

        if ($action === 'create_project') {
            $params[':c'] = $clientId;
            db()->prepare(
                'INSERT INTO projects (client_id, project_name, project_number, location_address,
                        site_location, position_title, hourly_rate,
                        default_start, default_end, default_break_minutes, default_days)
                 VALUES (:c, :n, :pn, :l, :s, :pos, :r, :ds, :de, :db, :dd)'
            )->execute($params);
            $pid = (int) db()->lastInsertId();
            audit_log('project.create', $me, ['entity_type' => 'projects', 'entity_id' => $pid, 'name' => $p['project_name']]);
            flash('ok', $p['project_name'] . ' created.');
            redirect($back);
        }

        $params[':id'] = $pid;
        db()->prepare(
            'UPDATE projects SET project_name = :n, project_number = :pn, location_address = :l,
                    site_location = :s, position_title = :pos, hourly_rate = :r,
                    default_start = :ds, default_end = :de, default_break_minutes = :db, default_days = :dd
              WHERE id = :id'
        )->execute($params);
        audit_log('project.update', $me, ['entity_type' => 'projects', 'entity_id' => $pid]);
        flash('ok', $p['project_name'] . ' updated.');
        redirect($back);
    }

    /* ---- Open / close a project -------------------------------------- */
    if ($action === 'toggle_project') {
        $pid = (int) post('project_id', '0');

        $st = db()->prepare('SELECT project_name, is_active, client_id FROM projects WHERE id = :id');
        $st->execute([':id' => $pid]);
        $p = $st->fetch();

        if (!$p) {
            flash('error', 'No such project.');
            redirect('projects.php');
        }

        $now = (int) $p['is_active'] === 1 ? 0 : 1;
        db()->prepare('UPDATE projects SET is_active = :a WHERE id = :id')
            ->execute([':a' => $now, ':id' => $pid]);

        audit_log($now ? 'project.reopen' : 'project.close', $me, ['entity_type' => 'projects', 'entity_id' => $pid]);

        flash('ok', $p['project_name'] . ($now ? ' reopened.' : ' closed. It no longer appears when logging hours.'));
        redirect('projects.php#c-' . (int) $p['client_id']);
    }

    /* ---- Assign / unassign a supervisor ------------------------------ */
    if ($action === 'assign') {
        $pid = (int) post('project_id', '0');
        $sid = (int) post('supervisor_id', '0');

        $st = db()->prepare("SELECT COUNT(*) FROM users WHERE id = :id AND role IN ('supervisor','admin') AND is_active = 1");
        $st->execute([':id' => $sid]);

        if ((int) $st->fetchColumn() === 0) {
            flash('error', 'That person is not an active supervisor.');
            redirect('projects.php');
        }

        db()->prepare(
            'INSERT IGNORE INTO project_supervisors (project_id, supervisor_id) VALUES (:p, :s)'
        )->execute([':p' => $pid, ':s' => $sid]);

        audit_log('project.assign_supervisor', $me, ['entity_type' => 'projects', 'entity_id' => $pid, 'supervisor_id' => $sid]);
        flash('ok', 'Supervisor assigned.');
        redirect('projects.php#p-' . $pid);
    }

    if ($action === 'unassign') {
        $pid = (int) post('project_id', '0');
        $sid = (int) post('supervisor_id', '0');

        db()->prepare('DELETE FROM project_supervisors WHERE project_id = :p AND supervisor_id = :s')
            ->execute([':p' => $pid, ':s' => $sid]);

        audit_log('project.unassign_supervisor', $me, ['entity_type' => 'projects', 'entity_id' => $pid, 'supervisor_id' => $sid]);
        flash('ok', 'Supervisor removed from that project.');
        redirect('projects.php#p-' . $pid);
    }
}

/* --- Read ------------------------------------------------------------ */
$clients = db()->query(
    'SELECT c.*,
            (SELECT COUNT(*) FROM invoices i WHERE i.client_id = c.id) AS invoice_count
       FROM clients c ORDER BY c.is_active DESC, c.company_name'
)->fetchAll();

$projects = db()->query(
    'SELECT p.*, c.hourly_rate AS client_rate,
            (SELECT COUNT(*) FROM timesheet_entries e WHERE e.project_id = p.id) AS entry_count
       FROM projects p
       JOIN clients c ON c.id = p.client_id
      ORDER BY p.is_active DESC, p.project_name'
)->fetchAll();

$byClient = [];
foreach ($projects as $p) {
    $byClient[(int) $p['client_id']][] = $p;
}

$supervisors = db()->query(
    "SELECT id, full_name FROM users
      WHERE role IN ('supervisor','admin') AND is_active = 1
      ORDER BY full_name"
)->fetchAll();

$assigned = [];
foreach (db()->query(
    'SELECT ps.project_id, ps.supervisor_id, u.full_name
       FROM project_supervisors ps JOIN users u ON u.id = ps.supervisor_id
      ORDER BY u.full_name'
)->fetchAll() as $a) {
    $assigned[(int) $a['project_id']][] = $a;
}

/** The client form, for create (empty $c) and edit. */
function client_form(array $c, string $action): void
{
    $id = (int) ($c['id'] ?? 0);
    $k  = $id ?: 'new';
    ?>
    <form method="post" action="projects.php" data-guard novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= e($action) ?>">
        <?php if ($id): ?><input type="hidden" name="client_id" value="<?= $id ?>"><?php endif; ?>

        <div class="form-grid">
            <div class="field span-2">
                <label for="cn-<?= $k ?>">Company name</label>
                <input type="text" id="cn-<?= $k ?>" name="company_name" maxlength="150" required
                       value="<?= e($c['company_name'] ?? '') ?>" placeholder="Northline Energy Ltd.">
            </div>
            <div class="field span-2">
                <label for="ca-<?= $k ?>">Billing address <span class="u-muted">(printed on invoices)</span></label>
                <input type="text" id="ca-<?= $k ?>" name="address" maxlength="255"
                       value="<?= e($c['address'] ?? '') ?>" placeholder="Street, town, province">
            </div>
            <div class="field">
                <label for="cp-<?= $k ?>">Contact person</label>
                <input type="text" id="cp-<?= $k ?>" name="contact_person" maxlength="100" required
                       autocapitalize="words" value="<?= e($c['contact_person'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="ce-<?= $k ?>">Contact email</label>
                <input type="email" id="ce-<?= $k ?>" name="contact_email" maxlength="150" required
                       inputmode="email" autocapitalize="none" spellcheck="false"
                       value="<?= e($c['contact_email'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="cph-<?= $k ?>">Phone <span class="u-muted">(optional)</span></label>
                <input type="tel" id="cph-<?= $k ?>" name="phone" maxlength="30" value="<?= e($c['phone'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="cr-<?= $k ?>">Rate per hour (<?= e(CO_CURRENCY) ?>)</label>
                <input type="text" id="cr-<?= $k ?>" name="hourly_rate" inputmode="decimal"
                       value="<?= isset($c['hourly_rate']) && $c['hourly_rate'] !== null ? e(number_format((float) $c['hourly_rate'], 2, '.', '')) : '' ?>"
                       placeholder="70.00">
            </div>
            <div class="field">
                <label for="cg-<?= $k ?>">GST (%)</label>
                <input type="text" id="cg-<?= $k ?>" name="gst_rate" inputmode="decimal"
                       value="<?= e(number_format((float) ($c['gst_rate'] ?? 5), 2, '.', '')) ?>">
            </div>
            <div class="field">
                <label for="ci-<?= $k ?>">Next invoice number</label>
                <input type="number" id="ci-<?= $k ?>" name="next_invoice_no" min="1" step="1" inputmode="numeric"
                       value="<?= (int) ($c['next_invoice_no'] ?? 1) ?>">
                <p class="field__hint">Invoice numbers run per client.</p>
            </div>
        </div>

        <button class="btn btn--primary" type="submit" data-busy="Saving…">
            <i class="ri-save-3-line" aria-hidden="true"></i> <?= $id ? 'Save client' : 'Add client' ?>
        </button>
    </form>
    <?php
}

/** The project form, for create (empty $p) and edit. */
function project_form(int $clientId, array $p, string $action): void
{
    $id = (int) ($p['id'] ?? 0);
    $k  = $id ?: 'new' . $clientId;
    $days = project_days($p['default_days'] ?? '0,1,2,3,4,5,6');
    $hm = static fn($t) => $t ? substr((string) $t, 0, 5) : '';
    ?>
    <form method="post" action="projects.php" data-guard novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= e($action) ?>">
        <input type="hidden" name="client_id" value="<?= $clientId ?>">
        <?php if ($id): ?><input type="hidden" name="project_id" value="<?= $id ?>"><?php endif; ?>

        <div class="form-grid">
            <div class="field">
                <label for="pn-<?= $k ?>">Job / project name</label>
                <input type="text" id="pn-<?= $k ?>" name="project_name" maxlength="150" required
                       value="<?= e($p['project_name'] ?? '') ?>" placeholder="HSE services">
            </div>
            <div class="field">
                <label for="pnum-<?= $k ?>">Project number</label>
                <input type="text" id="pnum-<?= $k ?>" name="project_number" maxlength="50"
                       value="<?= e($p['project_number'] ?? '') ?>" placeholder="24117">
            </div>
            <div class="field">
                <label for="pl-<?= $k ?>">Location</label>
                <input type="text" id="pl-<?= $k ?>" name="location_address" maxlength="255" required
                       value="<?= e($p['location_address'] ?? '') ?>" placeholder="Site address">
            </div>
            <div class="field">
                <label for="ps-<?= $k ?>">Site on the timesheet</label>
                <input type="text" id="ps-<?= $k ?>" name="site_location" maxlength="150"
                       value="<?= e($p['site_location'] ?? '') ?>" placeholder="Fort McMurray, AB">
            </div>
            <div class="field">
                <label for="pp-<?= $k ?>">Position worked</label>
                <input type="text" id="pp-<?= $k ?>" name="position_title" maxlength="100"
                       value="<?= e($p['position_title'] ?? '') ?>" placeholder="HSE Coordinator">
            </div>
            <div class="field">
                <label for="pr-<?= $k ?>">Rate for this job <span class="u-muted">(blank = client rate)</span></label>
                <input type="text" id="pr-<?= $k ?>" name="project_rate" inputmode="decimal"
                       value="<?= isset($p['hourly_rate']) && $p['hourly_rate'] !== null ? e(number_format((float) $p['hourly_rate'], 2, '.', '')) : '' ?>">
            </div>
        </div>

        <fieldset style="border:0;padding:0;margin:.5rem 0 0;">
            <legend class="h-sub" style="font-size:var(--step-0);margin-bottom:.25rem;">Usual shift</legend>
            <p class="field__hint" style="margin:0 0 .8rem;">"Fill my usual week" on the timesheet copies this. Change any day after.</p>
            <div class="input-group input-group--3">
                <div class="field">
                    <label for="pds-<?= $k ?>">Start</label>
                    <input type="time" id="pds-<?= $k ?>" name="default_start" step="300" value="<?= e($hm($p['default_start'] ?? '')) ?>">
                </div>
                <div class="field">
                    <label for="pde-<?= $k ?>">End</label>
                    <input type="time" id="pde-<?= $k ?>" name="default_end" step="300" value="<?= e($hm($p['default_end'] ?? '')) ?>">
                </div>
                <div class="field">
                    <label for="pdb-<?= $k ?>">Break (min)</label>
                    <input type="number" id="pdb-<?= $k ?>" name="default_break_minutes" min="0" max="<?= (int) MAX_BREAK_MINUTES ?>" step="5"
                           inputmode="numeric" value="<?= (int) ($p['default_break_minutes'] ?? 30) ?>">
                </div>
            </div>
            <div class="field">
                <span class="u-small" style="display:block;font-weight:600;margin-bottom:.4rem;">Days worked</span>
                <div class="chips">
                    <?php foreach (DAY_SHORT as $i => $d): ?>
                        <label class="chip">
                            <input type="checkbox" name="days[]" value="<?= $i ?>" <?= in_array($i, $days, true) ? 'checked' : '' ?>>
                            <span><?= e($d) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </fieldset>

        <button class="btn btn--primary" type="submit" data-busy="Saving…">
            <i class="ri-save-3-line" aria-hidden="true"></i> <?= $id ? 'Save job' : 'Add job' ?>
        </button>
    </form>
    <?php
}

layout_start('Clients');
?>

<div class="page-head">
    <div>
        <h1 class="h-page">Clients &amp; jobs</h1>
        <p>Type a client's details once. Timesheets and invoices fill themselves from here.</p>
    </div>
    <a class="btn btn--primary" href="#new-client" data-open="new-client">
        <i class="ri-add-line" aria-hidden="true"></i> Add a client
    </a>
</div>

<dl class="stat-grid">
    <div class="stat"><dt><i class="ri-building-2-line" aria-hidden="true"></i>Clients</dt><dd class="tnum"><?= count($clients) ?></dd></div>
    <div class="stat"><dt><i class="ri-briefcase-4-line" aria-hidden="true"></i>Jobs</dt><dd class="tnum"><?= count($projects) ?></dd></div>
    <div class="stat"><dt><i class="ri-shield-user-line" aria-hidden="true"></i>Supervisors</dt><dd class="tnum"><?= count($supervisors) ?></dd></div>
</dl>

<details class="card" id="new-client" <?= $clients ? '' : 'open' ?>>
    <summary><span class="h-sub">New client</span></summary>
    <?php client_form([], 'create_client'); ?>
</details>

<?php if (!$clients): ?>
    <div class="empty">
        <i class="ri-building-2-line" aria-hidden="true"></i>
        <h3 class="h-sub">No clients yet</h3>
        <p class="u-muted u-small" style="margin:0;">Add one above, then the job you do for them. Until then, nobody can log hours.</p>
    </div>
<?php endif; ?>

<?php foreach ($clients as $c):
    $cid   = (int) $c['id'];
    $jobs  = $byClient[$cid] ?? [];
?>
<section class="card" id="c-<?= $cid ?>" aria-labelledby="ch-<?= $cid ?>" style="padding:0;overflow:hidden;">
    <div style="padding:clamp(1.1rem,3vw,1.5rem);display:flex;flex-wrap:wrap;gap:1rem;align-items:flex-start;justify-content:space-between;">
        <div style="display:flex;gap:.9rem;align-items:center;min-width:0;">
            <span class="row-link__icon" aria-hidden="true" style="width:3rem;height:3rem;"><i class="ri-building-2-line"></i></span>
            <div style="min-width:0;">
                <h2 class="h-sub" id="ch-<?= $cid ?>"><?= e($c['company_name']) ?></h2>
                <p class="u-muted u-small" style="margin:.15rem 0 0;"><?= e($c['address'] ?: 'No billing address yet') ?></p>
            </div>
        </div>
        <dl class="kv" style="grid-template-columns:repeat(3,auto);gap:.15rem 1.5rem;">
            <dt>Rate</dt><dt>GST</dt><dt>Next invoice</dt>
            <dd class="tnum"><?= $c['hourly_rate'] !== null ? e(CO_CURRENCY . ' ' . fmt_money((float) $c['hourly_rate'])) . '/h' : '<span class="u-muted">not set</span>' ?></dd>
            <dd class="tnum"><?= e(rtrim(rtrim(number_format((float) $c['gst_rate'], 2), '0'), '.')) ?>%</dd>
            <dd class="tnum">#<?= (int) $c['next_invoice_no'] ?></dd>
        </dl>
    </div>

    <details style="border-top:1px solid var(--border);padding:0 clamp(1.1rem,3vw,1.5rem);">
        <summary style="cursor:pointer;min-height:48px;display:flex;align-items:center;gap:.5rem;font-weight:700;">
            <i class="ri-edit-2-line" aria-hidden="true"></i> Edit client details
            <span class="u-muted u-small" style="font-weight:500;">&middot; <?= e($c['contact_person']) ?>, <?= e($c['contact_email']) ?></span>
        </summary>
        <div style="padding-bottom:1.25rem;"><?php client_form($c, 'update_client'); ?></div>
    </details>

    <div style="background:var(--sunken);padding:clamp(1rem,3vw,1.5rem);display:grid;gap:.75rem;">
        <?php foreach ($jobs as $p):
            $pid  = (int) $p['id'];
            $subs = $assigned[$pid] ?? [];
            $assignedIds = array_map(static fn($a) => (int) $a['supervisor_id'], $subs);
            $available = array_filter($supervisors, static fn($s) => !in_array((int) $s['id'], $assignedIds, true));
            $rate = project_rate($p);
            $pd   = project_days($p['default_days']);
        ?>
        <article class="card<?= (int) $p['is_active'] ? '' : ' is-dim' ?>" id="p-<?= $pid ?>" style="margin:0;">
            <div class="card__head">
                <div style="min-width:0;">
                    <h3 class="h-sub" style="font-size:var(--step-0);">
                        <?= e($p['project_name']) ?>
                        <?php if ($p['project_number']): ?><span class="u-muted" style="font-weight:600;">&middot; #<?= e($p['project_number']) ?></span><?php endif; ?>
                    </h3>
                    <p class="u-muted u-small" style="margin:.15rem 0 0;">
                        <?= e($p['site_location'] ?: $p['location_address']) ?>
                        <?= $p['position_title'] ? ' &middot; ' . e($p['position_title']) : '' ?>
                        &middot; <?= (int) $p['entry_count'] ?> day<?= (int) $p['entry_count'] === 1 ? '' : 's' ?> logged
                    </p>
                </div>
                <span class="pill pill--<?= (int) $p['is_active'] ? 'ok' : 'muted' ?>"><?= (int) $p['is_active'] ? 'Open' : 'Closed' ?></span>
            </div>

            <div class="btn-row" style="gap:.4rem;margin-bottom:.9rem;">
                <span class="pill pill--ink"><i class="ri-time-line" aria-hidden="true"></i>
                    <?= $p['default_start'] ? e(substr((string) $p['default_start'], 0, 5) . '–' . substr((string) $p['default_end'], 0, 5)) . ', ' . (int) $p['default_break_minutes'] . ' min break' : 'No usual shift' ?>
                </span>
                <span class="pill"><?= $pd ? e(implode(' ', array_map(static fn($d) => DAY_SHORT[$d], $pd))) : 'No days' ?></span>
                <span class="pill pill--warn"><?= $rate !== null ? e(CO_CURRENCY . ' ' . fmt_money($rate)) . '/h' : 'No rate' ?></span>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:.45rem;align-items:center;margin-bottom:.9rem;">
                <span class="u-small u-muted" style="font-weight:600;">Supervisors:</span>
                <?php if (!$subs): ?>
                    <span class="u-small u-muted">none, sheets go to an administrator</span>
                <?php endif; ?>
                <?php foreach ($subs as $s): ?>
                    <form method="post" action="projects.php" style="margin:0;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="unassign">
                        <input type="hidden" name="project_id" value="<?= $pid ?>">
                        <input type="hidden" name="supervisor_id" value="<?= (int) $s['supervisor_id'] ?>">
                        <button class="pill pill--info" type="submit"
                                aria-label="Remove <?= e($s['full_name']) ?> from <?= e($p['project_name']) ?>">
                            <?= e($s['full_name']) ?> &times;
                        </button>
                    </form>
                <?php endforeach; ?>
                <?php if ($available): ?>
                <form method="post" action="projects.php" style="margin:0;display:flex;gap:.4rem;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="assign">
                    <input type="hidden" name="project_id" value="<?= $pid ?>">
                    <label class="u-hide" for="sup-<?= $pid ?>">Assign a supervisor to <?= e($p['project_name']) ?></label>
                    <select id="sup-<?= $pid ?>" name="supervisor_id" required style="min-height:40px;padding-block:.35rem;font-size:var(--step--1);width:auto;">
                        <option value="">Add supervisor…</option>
                        <?php foreach ($available as $s): ?>
                            <option value="<?= (int) $s['id'] ?>"><?= e($s['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn--ghost btn--sm" type="submit">Add</button>
                </form>
                <?php endif; ?>
            </div>

            <details>
                <summary class="btn btn--ghost btn--sm" style="list-style:none;display:inline-flex;">
                    <i class="ri-edit-2-line" aria-hidden="true"></i> Edit job &amp; usual shift
                </summary>
                <div style="margin-top:1rem;"><?php project_form($cid, $p, 'update_project'); ?></div>
            </details>

            <form method="post" action="projects.php" style="margin:.6rem 0 0;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle_project">
                <input type="hidden" name="project_id" value="<?= $pid ?>">
                <button class="btn btn--<?= (int) $p['is_active'] ? 'danger' : 'ghost' ?> btn--sm" type="submit">
                    <?= (int) $p['is_active'] ? 'Close job' : 'Reopen job' ?>
                </button>
            </form>
        </article>
        <?php endforeach; ?>

        <details class="card" style="margin:0;" <?= $jobs ? '' : 'open' ?>>
            <summary><span class="h-sub" style="font-size:var(--step-0);">Add a job for <?= e($c['company_name']) ?></span></summary>
            <?php project_form($cid, [], 'create_project'); ?>
        </details>
    </div>
</section>
<?php endforeach; ?>

<p class="u-muted u-small" style="margin-top:2rem;text-align:center;">
    Closing a job hides it when logging hours but keeps every day already booked against it.
    Jobs and clients are never deleted: the payroll record depends on them.
</p>

<?php layout_end(); ?>
