<?php
require __DIR__ . '/../../core/middleware.php';
require_login();

$user_id = user_id();

$projectsStmt = $pdo->prepare('
    SELECT p.id, p.name AS project_name, c.name AS client_name
    FROM projects p
    JOIN clients c ON c.id = p.client_id
    WHERE p.user_id = ? AND p.is_active = 1
    ORDER BY c.name, p.name
');
$projectsStmt->execute([$user_id]);
$projects = $projectsStmt->fetchAll(PDO::FETCH_ASSOC);

$categoriesStmt = $pdo->prepare('
    SELECT id, name
    FROM work_categories
    WHERE user_id = ? AND is_active = 1
    ORDER BY name
');
$categoriesStmt->execute([$user_id]);
$categories = $categoriesStmt->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        http_response_code(400);
        exit('Invalid CSRF token.');
    }

    if (!empty($_POST['start_timer'])) {
        $project_id = (int)($_POST['project_id'] ?? 0);
        $category_id = (int)($_POST['category_id'] ?? 0);

        $projectStmt = $pdo->prepare('SELECT id FROM projects WHERE id = ? AND user_id = ? LIMIT 1');
        $projectStmt->execute([$project_id, $user_id]);
        $project = $projectStmt->fetch(PDO::FETCH_ASSOC);

        $categoryStmt = $pdo->prepare('SELECT id FROM work_categories WHERE id = ? AND user_id = ? LIMIT 1');
        $categoryStmt->execute([$category_id, $user_id]);
        $category = $categoryStmt->fetch(PDO::FETCH_ASSOC);

        if ($project && $category) {
            try {
                $pdo->beginTransaction();
                // Lock a stable row even when the user has no open timer.
                $lock = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
                $lock->execute([$user_id]);
                if (!$lock->fetchColumn()) {
                    throw new RuntimeException('Timer owner no longer exists.');
                }

                $switchedAt = $pdo->query('SELECT NOW()')->fetchColumn();
                $pdo->prepare('
                    UPDATE time_records
                    SET duration = TIMESTAMPDIFF(SECOND, start_time, ?), end_time = ?
                    WHERE user_id = ? AND duration IS NULL
                ')->execute([$switchedAt, $switchedAt, $user_id]);

                $pdo->prepare('
                    INSERT INTO time_records (user_id, job_id, project_id, category_id, start_time)
                    VALUES (?, NULL, ?, ?, ?)
                ')->execute([$user_id, $project_id, $category_id, $switchedAt]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                log_exception($e, 'Timer start failed.');
                $_SESSION['timer_error'] = 'Could not start the timer. Check your running timers and try again.';
            }
        } else {
            $_SESSION['timer_error'] = 'Select a valid project and category.';
        }

        redirect_to_route('track');
    }

    if (!empty($_POST['stop_timer'])) {
        $record_id = (int)$_POST['stop_timer'];
        $returnTo = safe_redirect_path((string)($_POST['return_to'] ?? route_url('track')), route_url('track'), [
            route_url('track'),
            route_url('dashboard'),
            '/track.php',
            '/dashboard.php',
        ]);

        $pdo->prepare('
            UPDATE time_records
            SET duration = TIMESTAMPDIFF(SECOND, start_time, NOW()),
                end_time = NOW()
            WHERE id = ? AND user_id = ? AND duration IS NULL
        ')->execute([$record_id, $user_id]);

        redirect_to_route('entry_edit', [
            'id' => $record_id,
            'stopped' => '1',
            'return' => $returnTo,
        ]);
    }
}

$runningStmt = $pdo->prepare('
    SELECT tr.id, tr.start_time, p.name AS project_name, c.name AS client_name, wc.name AS category_name
    FROM time_records tr
    LEFT JOIN projects p ON p.id = tr.project_id
    LEFT JOIN clients c ON c.id = p.client_id
    LEFT JOIN work_categories wc ON wc.id = tr.category_id
    WHERE tr.user_id = ? AND tr.duration IS NULL
    ORDER BY tr.start_time DESC
');
$runningStmt->execute([$user_id]);
$running = $runningStmt->fetchAll(PDO::FETCH_ASSOC);

render_layout_header();
?>

<h1 class="mb-4">Track Time</h1>

<?php if (isset($_SESSION['timer_error'])): ?>
    <div class="alert alert-danger" role="alert"><?= h($_SESSION['timer_error']) ?></div>
    <?php unset($_SESSION['timer_error']); ?>
<?php endif; ?>

<div class="card mb-4 p-3">
    <h2 class="h5 mb-3">Running Timers</h2>
    <?php if (!empty($running)): ?>
        <ul class="list-group">
            <?php foreach ($running as $r): ?>
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <span>
                        <?= htmlspecialchars(($r['client_name'] ? $r['client_name'] . ' — ' : '') . ($r['project_name'] ?? 'Untitled Project')) ?>
                        <span class="text-muted">/ <?= htmlspecialchars($r['category_name'] ?? 'No Category') ?></span>
                        <?php
                        $dt = new DateTime($r['start_time'], new DateTimeZone('UTC'));
                        $dt->setTimezone(user_timezone_object());
                        $ts = $dt->getTimestamp();
                        ?>
                        <span class="timer badge bg-primary ms-2" data-start-ts="<?= $ts ?>">0:00</span>
                    </span>
                    <form method="post" class="m-0">
                        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="return_to" value="<?= h(route_url('track')) ?>">
                        <button type="submit" name="stop_timer" value="<?= $r['id'] ?>" class="btn btn-danger btn-sm">Stop</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p><em>No timers running.</em></p>
    <?php endif; ?>
</div>

<div class="card mb-4 p-3">
    <h2 class="h5 mb-3"><?= $running ? 'Switch timers' : 'Start a New Timer' ?></h2>
    <?php if ($running): ?>
        <p id="switch_hint">Switching stops the current timer and starts the selected project and category immediately.</p>
    <?php endif; ?>
    <form method="post" class="row g-2">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <div class="col-md-6">
            <label for="project_id" class="form-label">Project</label>
            <select id="project_id" name="project_id" class="form-select" required>
                <?php foreach ($projects as $i => $project): ?>
                    <option value="<?= $project['id'] ?>" <?= $i === 0 ? 'selected' : '' ?>>
                        <?= htmlspecialchars($project['client_name'] . ' — ' . $project['project_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label for="category_id" class="form-label">Category</label>
            <select id="category_id" name="category_id" class="form-select" required>
                <?php foreach ($categories as $i => $category): ?>
                    <option value="<?= $category['id'] ?>" <?= $i === 0 ? 'selected' : '' ?>>
                        <?= htmlspecialchars($category['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2 d-flex align-items-end">
            <button type="submit" name="start_timer" value="1" class="btn btn-primary w-100"
                <?= $running ? 'aria-describedby="switch_hint"' : '' ?>><?= $running ? 'Switch Timer' : 'Start' ?></button>
        </div>
    </form>
</div>

<?php render_layout_footer(); ?>
