<?php
/**
 * VolunteerOps - Newsletters (Campaign List)
 */
require_once __DIR__ . '/bootstrap.php';
requireRole([ROLE_SYSTEM_ADMIN]);

$pageTitle = 'Ενημερωτικά Δελτία';

// Handle delete (one or many)
if (isPost() && post('action') === 'delete') {
    verifyCsrf();
    $ids     = array_unique(array_filter((array)post('ids', []), 'is_string'));
    $deleted = deleteNewsletters($ids);
    foreach ($deleted as $id) {
        logAudit('newsletter_delete', 'newsletters', $id);
    }
    if ($deleted) {
        setFlash('success', count($deleted) === 1
            ? 'Το δελτίο διαγράφηκε.'
            : 'Διαγράφηκαν ' . count($deleted) . ' δελτία.');
    }
    if (count($deleted) < count($ids)) {
        setFlash('error', 'Κάποια δελτία δεν διαγράφηκαν: δεν βρέθηκαν ή η αποστολή τους είναι σε εξέλιξη.');
    }
    redirect('newsletters.php');
}

// Fetch campaigns with stats
$newsletters = dbFetchAll("
    SELECT n.*,
           u.name AS creator_name,
           d.name AS dept_name
    FROM newsletters n
    LEFT JOIN users u ON u.id = n.created_by
    LEFT JOIN departments d ON d.id = n.filter_dept_id
    ORDER BY n.created_at DESC
");

// Global stats
$totalCampaigns   = dbFetchValue("SELECT COUNT(*) FROM newsletters WHERE status = 'sent'");
$totalEmailsSent  = dbFetchValue("SELECT COALESCE(SUM(sent_count),0) FROM newsletters WHERE status = 'sent'");
$totalUnsubs      = dbFetchValue("SELECT COUNT(*) FROM newsletter_unsubscribes WHERE unsubscribed_at IS NOT NULL");
$totalFailed      = dbFetchValue("SELECT COALESCE(SUM(failed_count),0) FROM newsletters WHERE status = 'sent'");

include __DIR__ . '/includes/header.php';
?>

<style>
@media (max-width: 767.98px) {
    .newsletters-page-header { align-items: stretch !important; }
    .newsletters-page-header > .d-flex { display: grid !important; grid-template-columns: 1fr; width: 100%; }
    .newsletters-page-header .btn { width: 100%; }
    .newsletters-table-wrap { overflow: visible; }
    .newsletters-table thead { display: none; }
    .newsletters-table, .newsletters-table tbody, .newsletters-table tr, .newsletters-table td { display: block; width: 100%; }
    .newsletters-table tbody { padding: .75rem; }
    .newsletters-table tr { margin-bottom: .75rem; padding: .35rem .8rem; border: 1px solid var(--bs-border-color); border-radius: .75rem; background: var(--bs-body-bg); }
    .newsletters-table td { display: flex; justify-content: space-between; gap: 1rem; padding: .45rem 0; border: 0; border-bottom: 1px solid var(--bs-border-color-translucent); text-align: right !important; overflow-wrap: anywhere; }
    .newsletters-table td:last-child { border: 0; gap: .4rem; }
    .newsletters-table td::before { flex: 0 0 34%; color: var(--bs-secondary-color); font-weight: 600; text-align: left; }
    .newsletters-table td:nth-child(1)::before { content: "Τίτλος"; }
    .newsletters-table td:nth-child(2)::before { content: "Θέμα"; }
    .newsletters-table td:nth-child(3)::before { content: "Αποδέκτες"; }
    .newsletters-table td:nth-child(4)::before { content: "Κατάσταση"; }
    .newsletters-table td:nth-child(5)::before { content: "Ημερομηνία"; }
    .newsletters-table td:nth-child(6)::before { content: "Ενέργειες"; }
    .newsletters-table td[colspan]::before { display: none; }
    .newsletters-table td[colspan] { display: block; text-align: center !important; }
}
</style>

<div class="newsletters-page-header d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <h1 class="h3 mb-0"><i class="bi bi-envelope-paper me-2"></i><?= h($pageTitle) ?></h1>
    <div class="d-flex gap-2">
        <a href="newsletter-templates.php" class="btn btn-outline-info">
            <i class="bi bi-palette me-1"></i>Πρότυπα Email
        </a>
        <a href="newsletter-log.php" class="btn btn-outline-secondary">
            <i class="bi bi-bar-chart me-1"></i>Στατιστικά
        </a>
        <a href="newsletter-form.php" class="btn btn-primary">
            <i class="bi bi-plus-lg me-1"></i>Νέο Δελτίο
        </a>
    </div>
</div>

<?= displayFlash() ?>

<!-- Stats cards -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm text-center py-3">
            <div class="fs-2 fw-bold text-primary"><?= $totalCampaigns ?></div>
            <small class="text-muted">Αποσταλθέντα δελτία</small>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm text-center py-3">
            <div class="fs-2 fw-bold text-success"><?= number_format($totalEmailsSent) ?></div>
            <small class="text-muted">Emails αποστάλθηκαν</small>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm text-center py-3">
            <div class="fs-2 fw-bold text-danger"><?= number_format($totalFailed) ?></div>
            <small class="text-muted">Αποτυχίες</small>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm text-center py-3">
            <div class="fs-2 fw-bold text-warning"><?= $totalUnsubs ?></div>
            <small class="text-muted">Διαγραφές</small>
        </div>
    </div>
</div>

<!-- Campaign list -->
<div class="card shadow-sm">
    <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
        <strong>Ιστορικό Εκστρατειών</strong>
        <?php if (!empty($newsletters)): ?>
        <div class="d-flex align-items-center gap-3">
            <label class="form-check mb-0">
                <input type="checkbox" class="form-check-input" id="selectAll">
                <span class="form-check-label small">Επιλογή όλων</span>
            </label>
            <button type="button" class="btn btn-sm btn-danger" id="bulkDeleteBtn" disabled
                    data-bs-toggle="modal" data-bs-target="#deleteModal">
                <i class="bi bi-trash me-1"></i>Διαγραφή επιλεγμένων (<span id="selectedCount">0</span>)
            </button>
        </div>
        <?php endif; ?>
    </div>
    <div class="table-responsive newsletters-table-wrap">
        <table class="table table-hover align-middle mb-0 newsletters-table table-mobile-opt-out">
            <thead class="table-light">
                <tr>
                    <th>Τίτλος</th>
                    <th>Θέμα</th>
                    <th>Αποδέκτες</th>
                    <th>Κατάσταση</th>
                    <th>Ημ/νία</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($newsletters)): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">Δεν υπάρχουν εκστρατείες ακόμα.</td></tr>
            <?php else: ?>
                <?php foreach ($newsletters as $nl): ?>
                <tr>
                    <td>
                        <div class="d-flex align-items-start gap-2">
                            <input type="checkbox" class="form-check-input flex-shrink-0 nl-select"
                                   value="<?= $nl['id'] ?>" data-title="<?= h($nl['title']) ?>"
                                   aria-label="Επιλογή: <?= h($nl['title']) ?>">
                            <div>
                                <a href="newsletter-view.php?id=<?= $nl['id'] ?>" class="fw-semibold text-decoration-none">
                                    <?= h($nl['title']) ?>
                                </a>
                                <?php if ($nl['dept_name']): ?>
                                    <br><small class="text-muted"><i class="bi bi-building me-1"></i><?= h($nl['dept_name']) ?></small>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td class="text-muted small"><?= h(mb_strimwidth($nl['subject'], 0, 60, '…')) ?></td>
                    <td>
                        <?php if ($nl['status'] === 'sent'): ?>
                            <span class="text-success fw-semibold"><?= $nl['sent_count'] ?></span>
                            <?php if ($nl['failed_count']): ?>
                                / <span class="text-danger"><?= $nl['failed_count'] ?> αποτ.</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php
                        $badges = [
                            'draft'   => 'secondary',
                            'sending' => 'warning',
                            'sent'    => 'success',
                            'failed'  => 'danger',
                        ];
                        $labels = [
                            'draft'   => 'Πρόχειρο',
                            'sending' => 'Αποστολή…',
                            'sent'    => 'Εστάλη',
                            'failed'  => 'Αποτυχία',
                        ];
                        $b = $badges[$nl['status']] ?? 'secondary';
                        $l = $labels[$nl['status']] ?? $nl['status'];
                        ?>
                        <span class="badge bg-<?= $b ?>"><?= $l ?></span>
                    </td>
                    <td class="text-muted small">
                        <?= $nl['sent_at'] ? formatDateTime($nl['sent_at']) : formatDateTime($nl['created_at']) ?>
                        <br><small><?= h($nl['creator_name'] ?? '—') ?></small>
                    </td>
                    <td class="text-end">
                        <a href="newsletter-view.php?id=<?= $nl['id'] ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-eye"></i>
                        </a>
                        <?php if ($nl['status'] === 'draft'): ?>
                        <a href="newsletter-form.php?id=<?= $nl['id'] ?>" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-pencil"></i>
                        </a>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm btn-outline-danger" title="Διαγραφή"
                                data-bs-toggle="modal" data-bs-target="#deleteModal"
                                data-id="<?= $nl['id'] ?>" data-title="<?= h($nl['title']) ?>">
                            <i class="bi bi-trash"></i>
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Delete Modal (single row or selection) -->
<div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title">Διαγραφή Δελτίων</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete">
                <div id="deleteIds"></div>
                <div class="modal-body">
                    <p class="mb-2">Θέλετε σίγουρα να διαγράψετε τα παρακάτω;</p>
                    <ul class="fw-semibold mb-3 overflow-auto" id="deleteTitles" style="max-height: 14rem;"></ul>
                    <small class="text-muted">
                        Χάνονται οριστικά μαζί με το ιστορικό αποστολής και τα στατιστικά τους.
                        Τα emails που έχουν ήδη σταλεί δεν ανακαλούνται.
                    </small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-danger">Διαγραφή</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var boxes     = Array.from(document.querySelectorAll('.nl-select'));
    var selectAll = document.getElementById('selectAll');
    var bulkBtn   = document.getElementById('bulkDeleteBtn');

    function checkedBoxes() {
        return boxes.filter(function (b) { return b.checked; });
    }

    function refresh() {
        if (!selectAll) return;
        var n = checkedBoxes().length;
        document.getElementById('selectedCount').textContent = n;
        bulkBtn.disabled        = n === 0;
        selectAll.checked       = n > 0 && n === boxes.length;
        selectAll.indeterminate = n > 0 && n < boxes.length;
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            boxes.forEach(function (b) { b.checked = selectAll.checked; });
            refresh();
        });
    }
    boxes.forEach(function (b) { b.addEventListener('change', refresh); });
    refresh();

    document.getElementById('deleteModal').addEventListener('show.bs.modal', function (e) {
        var btn    = e.relatedTarget;
        var chosen = btn.id === 'bulkDeleteBtn'
            ? checkedBoxes().map(function (b) { return { id: b.value, title: b.dataset.title }; })
            : [{ id: btn.dataset.id, title: btn.dataset.title }];

        var ids    = document.getElementById('deleteIds');
        var titles = document.getElementById('deleteTitles');
        ids.textContent = '';
        titles.textContent = '';

        chosen.forEach(function (item) {
            var input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = 'ids[]';
            input.value = item.id;
            ids.appendChild(input);

            var li = document.createElement('li');
            li.textContent = item.title;
            titles.appendChild(li);
        });
    });
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
