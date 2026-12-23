<?php
/**
 * VolunteerOps - Answer a call-out (PUBLIC - no login required)
 *
 * URL: /mobilization-answer.php?t=TOKEN
 *
 * The token is the whole access control, so there is no CSRF field: whoever
 * can forge the request already holds what the form itself would need.
 */
require_once __DIR__ . '/bootstrap.php';

// Public page: ?t[]=x must be an invalid link, not a TypeError.
$token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
$answer = is_string($_POST['answer'] ?? null) ? $_POST['answer'] : '';
$view = mobilizationHandleAnswerRequest($_SERVER['REQUEST_METHOD'] ?? 'GET', $token, $answer);
$row = $view['row'];
$styles = ['yes' => 'success', 'later' => 'warning', 'no' => 'secondary'];
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="el">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Άμεση Κινητοποίηση</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <style>body { background: #f4f6f9; } .card { max-width: 480px; }</style>
</head>
<body>
<div class="container py-4">
    <div class="card shadow-sm border-0 mx-auto">
        <div class="card-body p-4">
        <?php if ($view['state'] === 'invalid'): ?>
            <h1 class="h5 mb-0">Ο σύνδεσμος δεν είναι έγκυρος.</h1>
        <?php else: ?>
            <h1 class="h4 text-danger">🚨 Άμεση Κινητοποίηση</h1>
            <p class="text-muted mb-2"><?= h($row['name']) ?> · <?= formatDateTime($row['created_at']) ?></p>
            <p class="fs-5"><?= nl2br(h($row['message'])) ?></p>

            <?php if ($view['state'] === 'saved'): ?>
            <div class="alert alert-success">✅ Η απάντησή σας καταγράφηκε.</div>
            <?php elseif ($view['state'] === 'closed'): ?>
            <div class="alert alert-secondary">Η κινητοποίηση έχει κλείσει.</div>
            <?php endif; ?>

            <?php if ($row['answer']): ?>
            <p>Η απάντησή σας: <strong><?= h(MOBILIZATION_ANSWERS[$row['answer']]) ?></strong></p>
            <?php endif; ?>

            <?php if ((int) $row['is_open']): ?>
            <form method="post" action="mobilization-answer.php?t=<?= h($token) ?>" class="d-grid gap-3">
                <?php foreach (MOBILIZATION_ANSWERS as $key => $label): ?>
                <button type="submit" name="answer" value="<?= h($key) ?>"
                        class="btn btn-lg btn-<?= $row['answer'] === $key ? '' : 'outline-' ?><?= $styles[$key] ?>"><?= h($label) ?></button>
                <?php endforeach; ?>
            </form>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
