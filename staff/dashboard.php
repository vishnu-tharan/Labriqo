<?php

require_once __DIR__ . '/../includes/auth.php';

$user = requireRole('staff');
$basePath = '../';
$pageTitle = 'Dashboard';
$database = db();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    if (in_array(formValue('action'), ['approve_student', 'reject_student'], true)) {
        $studentId = filter_var(formValue('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($studentId !== false) {
            $rejecting = formValue('action') === 'reject_student';
            $sql = $rejecting
                ? "DELETE FROM users WHERE id = ? AND role = 'student' AND is_approved = 0
                   AND NOT EXISTS (SELECT 1 FROM borrow_requests WHERE user_id = users.id)"
                : "UPDATE users SET is_approved = 1 WHERE id = ? AND role = 'student' AND is_approved = 0";
            $database->beginTransaction();
            try {
                $approval = $database->prepare($sql);
                $approval->execute([$studentId]);
                $changed = $approval->rowCount() === 1;
                if ($changed) {
                    recordStaffActivity($database, $user['id'], $rejecting ? 'Registration rejected' : 'Registration approved', 'Student account', $studentId);
                }
                $database->commit();
            } catch (Throwable $exception) {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
                throw $exception;
            }
            if ($changed) {
                $_SESSION['notice'] = $rejecting ? 'Registration rejected and student ID released.' : 'Student account approved.';
                redirect('dashboard.php#student-approvals');
            }
        }
        $errors[] = 'This student account is no longer awaiting approval.';
    } else {
        http_response_code(400);
        exit('Choose a valid account action.');
    }
}


if (queryValue('view') === 'activity') {
    $pageTitle = 'Staff activity';
    $statement = $database->prepare(
        'SELECT a.id, a.action_name, a.target_type, a.target_id, a.detail, a.recorded_at, u.name AS staff_name
         FROM staff_activity a JOIN users u ON u.id = a.staff_id ORDER BY a.id DESC'
    );
    $pagination = paginate($database, $statement, []);
    require __DIR__ . '/../includes/header.php';
    ?>
    <div class="page-heading page-actions">
        <h1>Staff activity</h1>
        <a href="dashboard.php">Back to dashboard</a>
    </div>
    <?php if ($pagination['records'] === []): ?>
        <p class="panel">No staff activity has been recorded yet.</p>
    <?php else: ?>
        <div class="table-scroll" tabindex="0" role="region" aria-label="Staff activity">
            <table>
                <thead>
                    <tr><th scope="col">When</th><th scope="col">Staff member</th><th scope="col">Action</th><th scope="col">Record</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($pagination['records'] as $entry): ?>
                        <tr>
                            <td><?= escape($entry['recorded_at']) ?></td>
                            <td><?= escape($entry['staff_name']) ?></td>
                            <td>
                                <?= escape($entry['action_name']) ?>
                                <?php if ($entry['detail'] !== null): ?>
                                    <small class="table-note"><?= escape($entry['detail']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?= escape($entry['target_type']) ?> #<?= (int) $entry['target_id'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$statement = $database->prepare(
    "SELECT id, name, student_id, email, department FROM users
     WHERE role = 'student' AND is_approved = 0 ORDER BY created_at, id"
);
$studentPagination = paginate($database, $statement, []);
$pendingStudents = $studentPagination['records'];

$inventory = $database->query(
    'SELECT COUNT(*) AS equipment_types, COALESCE(SUM(total_quantity), 0) AS total_units
     FROM equipment WHERE is_active = 1'
)->fetch();

$lending = $database->query(
    "SELECT COALESCE(SUM(CASE WHEN status = 'borrowed' THEN quantity - settled_quantity ELSE 0 END), 0) AS borrowed_units,
            COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending_requests,
            COUNT(CASE WHEN status = 'borrowed' AND due_date < CURRENT_DATE() THEN 1 END) AS overdue_loans
     FROM borrow_requests"
)->fetch();

$summary = [
    'Active equipment types' => [$inventory['equipment_types'], 'equipment.php?active=1'],
    'Total equipment units' => [$inventory['total_units'], 'equipment.php?active=1'],
    'Borrowed units' => [$lending['borrowed_units'], 'returns.php'],
    'Pending requests' => [$lending['pending_requests'], 'requests.php?status=pending'],
    'Overdue loans' => [$lending['overdue_loans'], 'returns.php?view=overdue'],
];

$lowStock = $database->query(
    'SELECT id, equipment_code, name, available_quantity FROM equipment
     WHERE is_active = 1 AND available_quantity <= 2
     ORDER BY available_quantity, name, id LIMIT 5'
)->fetchAll();

$recentReturns = $database->query(
    "SELECT r.id, r.quantity, r.return_date, u.name AS student_name, u.student_id,
            e.name AS equipment_name, e.equipment_code
     FROM borrow_requests r
     JOIN users u ON r.user_id = u.id
     JOIN equipment e ON r.equipment_id = e.id
     WHERE r.status = 'returned' AND r.return_date IS NOT NULL
     ORDER BY r.return_date DESC, r.id DESC
     LIMIT 5"
)->fetchAll();

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading page-actions dashboard-heading">
    <div>
        <h1>Staff dashboard</h1>
        <p class="dashboard-welcome">Welcome, <?= escape($user['name']) ?>.</p>
        <p class="dashboard-meta"><?= escape($user['department']) ?> · <?= escape($user['email']) ?></p>
    </div>
    <div class="form-actions">
        <a href="dashboard.php?view=activity">Staff activity</a>
        <a class="button" href="requests.php">Review requests</a>
    </div>
</div>

<div class="dashboard-stats" role="group" aria-label="Inventory and lending summary">
    <?php foreach ($summary as $label => [$value, $url]): ?>
        <a class="stat-card<?= $label === 'Overdue loans' && (int) $value > 0 ? ' stat-card-overdue' : '' ?>"
           href="<?= escape($url) ?>">
            <span class="stat-label"><?= escape($label) ?></span>
            <strong class="stat-value"><?= number_format((int) $value) ?></strong>
        </a>
    <?php endforeach; ?>
</div>

<section class="dashboard-heading" aria-labelledby="low-stock-title">
    <div class="page-actions dashboard-section-heading">
        <h2 id="low-stock-title">Low stock</h2>
        <a href="equipment.php?active=1">View active inventory</a>
    </div>
    <?php if ($lowStock === []): ?>
        <p class="panel dashboard-empty">All active equipment has more than two units available.</p>
    <?php else: ?>
        <div class="table-scroll dashboard-table" tabindex="0" role="region" aria-labelledby="low-stock-title">
            <table>
                <thead><tr><th scope="col">Equipment</th><th scope="col">Code</th><th scope="col">Available units</th></tr></thead>
                <tbody>
                    <?php foreach ($lowStock as $item): ?>
                        <tr>
                            <th scope="row">
                                <a href="equipment.php?mode=edit&amp;id=<?= (int) $item['id'] ?>"><?= escape($item['name']) ?></a>
                            </th>
                            <td><?= escape($item['equipment_code']) ?></td>
                            <td><?= (int) $item['available_quantity'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section id="student-approvals" class="panel dashboard-heading" aria-labelledby="approval-title">
    <h2 id="approval-title">Student account approvals</h2>
    <?php if ($pendingStudents === []): ?>
        <p>No student accounts are awaiting approval.</p>
    <?php else: ?>
        <p>Verify the student ID and email against your records. Rejecting an unverified registration releases the student ID and email.</p>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="approval-title">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Student ID</th>
                        <th scope="col">Name</th>
                        <th scope="col">Email</th>
                        <th scope="col">Department</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingStudents as $student): ?>
                        <tr>
                            <th scope="row"><?= escape($student['student_id']) ?></th>
                            <td><?= escape($student['name']) ?></td>
                            <td><?= escape($student['email']) ?></td>
                            <td><?= escape($student['department']) ?></td>
                            <td>
                                <form method="post" action="dashboard.php#student-approvals">
                                    <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                                    <input type="hidden" name="user_id" value="<?= (int) $student['id'] ?>">
                                    <button class="button" type="submit" name="action" value="approve_student">Approve account</button>
                                    <button class="button button-danger" type="submit" name="action" value="reject_student">Reject registration</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($studentPagination['pages'] > 1): ?>
            <nav class="pagination" aria-label="Student approval pages">
                <?php if ($studentPagination['page'] > 1): ?>
                    <a class="button" rel="prev"
                       href="?<?= escape(http_build_query(['page' => $studentPagination['page'] - 1])) ?>#student-approvals">Previous</a>
                <?php endif; ?>
                <span>Page <?= (int) $studentPagination['page'] ?> of <?= (int) $studentPagination['pages'] ?></span>
                <?php if ($studentPagination['page'] < $studentPagination['pages']): ?>
                    <a class="button" rel="next"
                       href="?<?= escape(http_build_query(['page' => $studentPagination['page'] + 1])) ?>#student-approvals">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section aria-labelledby="return-title">
    <div class="page-actions dashboard-section-heading">
        <h2 id="return-title">Recently returned equipment</h2>
        <a href="requests.php?status=returned">View return history</a>
    </div>

    <?php if ($recentReturns === []): ?>
        <p class="panel dashboard-empty">No equipment has been returned yet.</p>
    <?php else: ?>
        <div class="table-scroll dashboard-table" tabindex="0" role="region" aria-labelledby="return-title">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Request</th>
                        <th scope="col">Student</th>
                        <th scope="col">Equipment</th>
                        <th scope="col">Quantity</th>
                        <th scope="col">Returned on</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentReturns as $return): ?>
                        <tr>
                            <th scope="row">#<?= (int) $return['id'] ?></th>
                            <td>
                                <?= escape($return['student_name']) ?>
                                <small class="table-note"><?= escape($return['student_id']) ?></small>
                            </td>
                            <td>
                                <?= escape($return['equipment_name']) ?>
                                <small class="table-note"><?= escape($return['equipment_code']) ?></small>
                            </td>
                            <td><?= (int) $return['quantity'] ?></td>
                            <td><time><?= escape($return['return_date']) ?></time></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
