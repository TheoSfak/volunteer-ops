<?php
/**
 * VolunteerOps - Άμεση Κινητοποίηση
 * The system admin calls every active volunteer and sees who is coming:
 * Telegram with answer buttons, notification and email for the rest.
 * Org-wide, not tied to a mission.
 */
require_once __DIR__ . '/bootstrap.php';
requireRole([ROLE_SYSTEM_ADMIN]);

$pageTitle = 'Άμεση Κινητοποίηση';
$currentPage = 'mobilization';

/** Sends (or reminds) and reports the outcome as a flash message. */
function mobilizationDispatch(int $id, bool $onlyUnanswered): void {
    // Must finish even if the tab is closed right after confirming.
    set_time_limit(0);
    ignore_user_abort(true);

    $useTelegram = isTelegramConfigured();
    $useButtons = $useTelegram && telegramEnsureButtonUpdates();
    $sent = mobilizationSend($id, mobilizationTransports(), $useTelegram, $useButtons, $onlyUnanswered);

    $text = "Στάλθηκε σε {$sent['delivered']} εθελοντές.";
    if ($sent['failed'] > 0) {
        $text .= " Σε {$sent['failed']} απέτυχε: καλέστε τους τηλεφωνικά.";
    }
    if ($useTelegram && !$useButtons) {
        $text .= ' Το Telegram δεν δέχτηκε τα κουμπιά απάντησης, στάλθηκε σύνδεσμος.';
    }
    setFlash($sent['failed'] > 0 || ($useTelegram && !$useButtons) ? 'warning' : 'success', $text);
}

/** The part of a call-out's view that refreshes while it is open. */
function mobilizationRenderResults(array $results): void {
    $open = (int) $results['broadcast']['is_open'];
    $counts = $results['counts'];
    $boxes = [
        'yes' => [MOBILIZATION_ANSWERS['yes'], 'success'],
        'later' => [MOBILIZATION_ANSWERS['later'], 'warning'],
        'no' => [MOBILIZATION_ANSWERS['no'], 'secondary'],
        'none' => ['Χωρίς απάντηση', 'danger'],
    ];
    ?>
    <div data-open="<?= $open ?>">
        <div class="row g-2 mb-3">
            <?php foreach ($boxes as $key => [$label, $style]): ?>
            <div class="col-6 col-md-3">
                <div class="card border-<?= $style ?> text-center py-2">
                    <div class="fs-2 fw-bold"><?= (int) $counts[$key] ?></div>
                    <div class="small"><?= h($label) ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="card shadow-sm">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 admin-mobile-cards">
                    <thead class="table-light">
                        <tr><th>Όνομα</th><th>Τηλέφωνο</th><th>Απάντηση</th><th>Αποστολή</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($results['rows'] as $r): ?>
                        <tr>
                            <td data-label="Όνομα"><?= h($r['name']) ?></td>
                            <td data-label="Τηλέφωνο"><?php if ($r['phone']): ?><a href="tel:<?= h($r['phone']) ?>"><?= h($r['phone']) ?></a><?php else: ?>—<?php endif; ?></td>
                            <td data-label="Απάντηση">
                                <?php if ($r['answer']): ?>
                                <span class="badge bg-<?= $boxes[$r['answer']][1] ?>"><?= h(MOBILIZATION_ANSWERS[$r['answer']]) ?></span>
                                <span class="text-muted small"><?= formatDateTime($r['answered_at'], 'H:i') ?></span>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td class="small" data-label="Αποστολή">
                                <?= $r['channel'] === 'telegram' ? 'Telegram' : ($r['channel'] === 'email' ? 'Email' : '') ?>
                                <?php if ($r['status'] === 'failed'): ?><span class="badge bg-danger">Απέτυχε</span>
                                <?php elseif ($r['status'] === 'pending'): ?><span class="badge bg-light text-dark">Σε αναμονή</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}

if (isPost()) {
    verifyCsrf();
    $action = post('action');
    $id = (int) post('id');

    if ($action === 'send') {
        $message = trim(post('message'));
        if ($message === '') {
            setFlash('error', 'Το μήνυμα είναι υποχρεωτικό.');
            redirect('mobilization.php');
        }
        $id = mobilizationCreate($message, getCurrentUserId());
        logAudit('mobilization_send', 'mobilization_broadcasts', $id);
        mobilizationDispatch($id, false);
        redirect('mobilization.php?id=' . $id);
    } elseif ($action === 'remind') {
        $results = mobilizationResults($id);
        if ($results && (int) $results['broadcast']['is_open']) {
            logAudit('mobilization_remind', 'mobilization_broadcasts', $id);
            mobilizationDispatch($id, true);
        }
        redirect('mobilization.php?id=' . $id);
    } elseif ($action === 'close') {
        mobilizationClose($id, getCurrentUserId());
        logAudit('mobilization_close', 'mobilization_broadcasts', $id);
        setFlash('success', 'Η κινητοποίηση έκλεισε.');
        redirect('mobilization.php?id=' . $id);
    } elseif ($action === 'delete') {
        dbExecute("DELETE FROM mobilization_broadcasts WHERE id = ?", [$id]);
        logAudit('mobilization_delete', 'mobilization_broadcasts', $id);
        setFlash('success', 'Η κινητοποίηση διαγράφηκε από το ιστορικό.');
    }
    redirect('mobilization.php');
}

$viewId = (int) get('id');
$view = $viewId ? mobilizationResults($viewId) : null;

if ($view && get('poll')) {
    mobilizationRenderResults($view);
    exit;
}

$audience = mobilizationAudience();
$total = count($audience);
$viaTelegram = isTelegramConfigured()
    ? count(array_filter($audience, fn($u) => !empty($u['telegram_chat_id'])))
    : 0;
$viaEmail = $total - $viaTelegram;

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <h1 class="h3 mb-0"><i class="bi bi-broadcast me-2"></i><?= h($pageTitle) ?></h1>
    <?php if ($view): ?><a class="btn btn-outline-secondary" href="mobilization.php">← Ιστορικό</a><?php endif; ?>
</div>

<?= displayFlash() ?>

<?php if ($view): $b = $view['broadcast']; ?>
    <div class="card shadow-sm mb-3">
        <div class="card-body">
            <p class="mb-2"><?= nl2br(h($b['message'])) ?></p>
            <div class="text-muted small mb-2">
                <?= h($b['sender_name'] ?? '—') ?> · <?= formatDateTime($b['created_at']) ?> ·
                <?= (int) $b['is_open'] ? 'Ανοιχτή' : 'Κλειστή' ?>
            </div>
            <?php if ((int) $b['is_open']): ?>
            <form method="post" class="d-inline" onsubmit="return confirm('Να σταλεί ξανά σε όσους δεν απάντησαν;');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="remind">
                <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                <button type="submit" class="btn btn-warning"><i class="bi bi-bell me-1"></i>Υπενθύμιση</button>
            </form>
            <form method="post" class="d-inline" onsubmit="return confirm('Κλείσιμο; Δεν θα δέχεται άλλες απαντήσεις.');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="close">
                <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                <button type="submit" class="btn btn-outline-secondary">Κλείσιμο</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <div id="mobResults"><?php mobilizationRenderResults($view); ?></div>

    <?php if ((int) $b['is_open']): ?>
    <script>
    (function () {
        const box = document.getElementById('mobResults');
        const timer = setInterval(async () => {
            try {
                const r = await fetch('mobilization.php?id=<?= (int) $b['id'] ?>&poll=1', {cache: 'no-store'});
                if (!r.ok || r.redirected) return;
                box.innerHTML = await r.text();
                if (box.querySelector('[data-open="0"]')) clearInterval(timer);
            } catch (e) { /* next tick */ }
        }, 15000);
    })();
    </script>
    <?php endif; ?>

<?php else: ?>
    <?php
    $history = dbFetchAll(
        "SELECT b.*, u.name AS sender_name, " . mobilizationOpenSql() . " AS is_open
           FROM mobilization_broadcasts b
           LEFT JOIN users u ON u.id = b.sent_by
       ORDER BY b.created_at DESC, b.id DESC
          LIMIT 50"
    );
    $answers = [];
    if ($history) {
        $ids = array_column($history, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (dbFetchAll(
            "SELECT broadcast_id, answer, COUNT(*) AS n FROM mobilization_broadcast_recipients
              WHERE broadcast_id IN ($in) AND answer IS NOT NULL
           GROUP BY broadcast_id, answer",
            $ids
        ) as $a) {
            $answers[$a['broadcast_id']][$a['answer']] = (int) $a['n'];
        }
    }
    ?>
    <div class="card shadow-sm mb-4 border-danger border-opacity-50">
        <div class="card-body text-center py-4">
            <p class="text-muted mb-3">
                <strong><?= $total ?></strong> ενεργοί εθελοντές: <?= $viaTelegram ?> με Telegram, <?= $viaEmail ?> με email και ειδοποίηση.
            </p>
            <?php if (!isTelegramConfigured()): ?>
            <p class="small text-warning-emphasis">Δεν έχει ρυθμιστεί bot Telegram. <a href="settings.php?tab=general">Ρυθμίσεις</a></p>
            <?php endif; ?>
            <button type="button" class="btn btn-danger btn-lg px-5 py-3 fw-bold" data-bs-toggle="modal" data-bs-target="#mobilizeModal" <?= $total === 0 ? 'disabled' : '' ?>>
                <i class="bi bi-broadcast me-2"></i>🚨 Άμεση Κινητοποίηση
            </button>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-header bg-white"><strong>Ιστορικό Κινητοποιήσεων</strong></div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 admin-mobile-cards">
                <thead class="table-light">
                    <tr><th>Μήνυμα</th><th>Απαντήσεις</th><th>Από</th><th>Ημ/νία</th><th></th></tr>
                </thead>
                <tbody>
                <?php if (!$history): ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">Δεν έχει σταλεί ακόμα καμία κινητοποίηση.</td></tr>
                <?php endif; ?>
                <?php foreach ($history as $b): $a = $answers[$b['id']] ?? []; ?>
                    <tr>
                        <td data-label="Μήνυμα">
                            <a href="mobilization.php?id=<?= (int) $b['id'] ?>"><?= h(mb_strimwidth($b['message'], 0, 120, '…')) ?></a>
                            <?php if ((int) $b['is_open']): ?><span class="badge bg-danger">Ανοιχτή</span><?php endif; ?>
                        </td>
                        <td class="text-nowrap" data-label="Απαντήσεις">
                            <span class="badge bg-success" title="Έρχομαι"><?= $a['yes'] ?? 0 ?></span>
                            <span class="badge bg-warning text-dark" title="Έρχομαι σε 1 ώρα"><?= $a['later'] ?? 0 ?></span>
                            <span class="badge bg-secondary" title="Δεν μπορώ"><?= $a['no'] ?? 0 ?></span>
                            <span class="text-muted small">/ <?= (int) $b['recipients_count'] ?></span>
                        </td>
                        <td data-label="Από"><?= h($b['sender_name'] ?? '—') ?></td>
                        <td data-label="Ημ/νία" class="text-muted small"><?= formatDateTime($b['created_at']) ?></td>
                        <td data-label="Ενέργειες" class="text-end">
                            <form method="post" class="d-inline" onsubmit="return confirm('Οριστική διαγραφή αυτής της κινητοποίησης από το ιστορικό;');">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Διαγραφή"><i class="bi bi-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="modal fade" id="mobilizeModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="post" onsubmit="if (!confirm('Θα σταλεί ΑΜΕΣΑ: <?= $viaTelegram ?> με Telegram, <?= $viaEmail ?> με email. Συνέχεια;')) return false; this.querySelector('[type=submit]').disabled = true;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="send">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title"><i class="bi bi-broadcast me-2"></i>Άμεση Κινητοποίηση</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label fw-semibold">Μήνυμα <span class="text-danger">*</span></label>
                        <textarea class="form-control" name="message" rows="6" maxlength="3500" placeholder="π.χ. Χρειαζόμαστε άμεσα εθελοντές για επιχείρηση σε εξέλιξη." required></textarea>
                        <small class="text-muted">Κάθε εθελοντής μπορεί να απαντήσει: Έρχομαι, Έρχομαι σε 1 ώρα, Δεν μπορώ.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                        <button type="submit" class="btn btn-danger"><i class="bi bi-send-fill me-1"></i>Αποστολή Τώρα</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<style>
@media (max-width: 767.98px) {
    .admin-mobile-cards thead { display: none; }
    .admin-mobile-cards, .admin-mobile-cards tbody, .admin-mobile-cards tr, .admin-mobile-cards td { display: block; width: 100%; }
    .admin-mobile-cards tr:not(:has(td[colspan])) { margin: .75rem; width: calc(100% - 1.5rem); padding: .75rem; border: 1px solid var(--bs-border-color); border-radius: .75rem; background: var(--bs-body-bg); }
    .admin-mobile-cards tr:not(:has(td[colspan])) td { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; padding: .45rem 0; border: 0; text-align: right !important; }
    .admin-mobile-cards tr:not(:has(td[colspan])) td::before { content: attr(data-label); flex: 0 0 38%; color: var(--bs-secondary-color); font-weight: 600; text-align: left; }
}
</style>

<?php include __DIR__ . '/includes/footer.php'; ?>
