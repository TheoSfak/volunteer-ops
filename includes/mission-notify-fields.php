<?php
/**
 * VolunteerOps - Mission notification recipient picker (shared form partial)
 *
 * Rendered by both ways a mission ever goes live — mission-view.php's
 * "Δημοσίευση" panel (publishing an existing DRAFT) and mission-form.php's
 * "Κατάσταση" card (creating — or saving — a mission straight as Ανοιχτή) —
 * and by mission-view.php's "Επαναποστολή Email" reminder on an OPEN mission.
 * All three post the same field names, read back by the single
 * getMissionNotifyRecipients() in includes/email.php (used directly by resend,
 * and via sendMissionOpenedNotifications() by the two "went live" paths), so
 * this markup and that reader are the whole contract. Don't hand-roll another
 * copy of these inputs: the reason this partial exists is that the pages
 * drifted apart once already, and only one of them had the guest/visitor
 * exclusion.
 *
 * Element ids are fixed, so include this at most once per page.
 *
 * Optional caller variables, set before the include:
 *   $missionNotifyChecked    bool  initial state of the master checkbox (default true)
 *   $missionNotifyShowToggle bool  render the "Αποστολή ειδοποίησης Email" master
 *                                  checkbox at all (default true). Set false when
 *                                  sending is not optional for the caller's action
 *                                  (e.g. mission-view.php's "Επαναποστολή Email" button
 *                                  IS the send decision) — the targeting panel then
 *                                  always renders, with no toggle to hide it behind.
 */

if (!isset($missionNotifyChecked)) {
    $missionNotifyChecked = true;
}
if (!isset($missionNotifyShowToggle)) {
    $missionNotifyShowToggle = true;
}

// Queried here rather than by each caller: a partial that silently renders an
// empty "Ανά Θέση" group because one page forgot to run the query is a worse
// failure than one extra cheap read.
$missionNotifyPositions = dbFetchAll(
    "SELECT id, name FROM volunteer_positions WHERE is_active = 1 ORDER BY name"
);
$missionNotifyCohortYears = dbFetchAll(
    "SELECT DISTINCT cohort_year FROM users WHERE cohort_year IS NOT NULL ORDER BY cohort_year DESC"
);
?>
<?php if ($missionNotifyShowToggle): ?>
<!-- Notify toggle -->
<div class="form-check mb-2">
    <input class="form-check-input" type="checkbox" name="notify_volunteers"
           id="notifyVolunteers" value="1" <?= $missionNotifyChecked ? 'checked' : '' ?>
           onchange="toggleNotifyPanel(this.checked)">
    <label class="form-check-label small fw-semibold" for="notifyVolunteers">
        <i class="bi bi-envelope me-1"></i>Αποστολή ειδοποίησης Email
    </label>
</div>
<?php endif; ?>

<!-- Targeting panel (visible when checked, or always when there is no toggle) -->
<div id="notifyPanel" class="border rounded p-2 mb-3 bg-light small"<?= ($missionNotifyShowToggle && !$missionNotifyChecked) ? ' style="display:none;"' : '' ?>>
    <div class="mb-2 text-muted fw-semibold">Παραλήπτες:</div>

    <!-- All -->
    <div class="form-check mb-1">
        <input class="form-check-input" type="radio" name="notify_target"
               id="targetAll" value="all" checked
               onchange="toggleTargetGroups()">
        <label class="form-check-label" for="targetAll">
            <i class="bi bi-people me-1 text-primary"></i>Όλοι οι ενεργοί χρήστες
        </label>
    </div>

    <!-- By Role -->
    <div class="form-check mb-1">
        <input class="form-check-input" type="radio" name="notify_target"
               id="targetRoles" value="roles"
               onchange="toggleTargetGroups()">
        <label class="form-check-label" for="targetRoles">
            <i class="bi bi-shield-check me-1 text-success"></i>Ανά Ρόλο
        </label>
    </div>
    <div id="rolesGroup" class="ps-3 mb-2 d-none">
        <div class="form-check form-check-sm">
            <input class="form-check-input" type="checkbox" name="notify_roles[]" value="SHIFT_LEADER" id="roleShiftLeader">
            <label class="form-check-label" for="roleShiftLeader">Αρχηγοί Βάρδιας</label>
        </div>
        <div class="form-check form-check-sm">
            <input class="form-check-input" type="checkbox" name="notify_roles[]" value="VOLUNTEER" id="roleVolunteer">
            <label class="form-check-label" for="roleVolunteer">Εθελοντές</label>
        </div>
        <div class="form-check form-check-sm">
            <input class="form-check-input" type="checkbox" name="notify_roles[]" value="DEPARTMENT_ADMIN" id="roleDeptAdmin">
            <label class="form-check-label" for="roleDeptAdmin">Διαχ. Σώματος</label>
        </div>
        <div class="form-check form-check-sm">
            <input class="form-check-input" type="checkbox" name="notify_roles[]" value="BRANCH_ADMIN" id="roleBranchAdmin">
            <label class="form-check-label" for="roleBranchAdmin">Διαχ. Παραρτήματος</label>
        </div>
        <div class="form-check form-check-sm">
            <input class="form-check-input" type="checkbox" name="notify_roles[]" value="SYSTEM_ADMIN" id="roleSysAdmin">
            <label class="form-check-label" for="roleSysAdmin">Διαχ. Συστήματος</label>
        </div>
    </div>

    <!-- By Volunteer Type -->
    <div class="form-check mb-1">
        <input class="form-check-input" type="radio" name="notify_target"
               id="targetVtypes" value="vtypes"
               onchange="toggleTargetGroups()">
        <label class="form-check-label" for="targetVtypes">
            <i class="bi bi-person-badge me-1 text-warning"></i>Ανά Τύπο Εθελοντή
        </label>
    </div>
    <div id="vtypesGroup" class="ps-3 d-none">
        <div class="form-check form-check-sm">
            <input class="form-check-input" type="checkbox" name="notify_vtypes[]" value="TRAINEE_RESCUER" id="vtypeTrainee"
                   onchange="toggleTraineeCohort(this.checked)">
            <label class="form-check-label" for="vtypeTrainee">Εκπαιδευόμενοι Εθελοντές</label>
        </div>
        <?php if (!empty($missionNotifyCohortYears)): ?>
        <div id="traineeCohortGroup" class="ps-3 mb-2 d-none">
            <label class="form-label small text-muted mb-1">Σειρά (προαιρετικό — μόνο φετινοί ή μόνο περσινοί δόκιμοι)</label>
            <select name="notify_trainee_cohort_year" class="form-select form-select-sm">
                <option value="">Όλες οι σειρές</option>
                <?php foreach ($missionNotifyCohortYears as $cy): ?>
                <option value="<?= h($cy['cohort_year']) ?>"><?= h(cohortLabel($cy['cohort_year'])) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="form-check form-check-sm">
            <input class="form-check-input" type="checkbox" name="notify_vtypes[]" value="RESCUER" id="vtypeRescuer">
            <label class="form-check-label" for="vtypeRescuer">Εθελοντές Διασώστες</label>
        </div>
    </div>

    <?php if (!empty($missionNotifyPositions)): ?>
    <!-- By Position -->
    <div class="form-check mb-1">
        <input class="form-check-input" type="radio" name="notify_target"
               id="targetPositions" value="positions"
               onchange="toggleTargetGroups()">
        <label class="form-check-label" for="targetPositions">
            <i class="bi bi-briefcase me-1 text-danger"></i>Ανά Θέση
        </label>
    </div>
    <div id="positionsGroup" class="ps-3 d-none">
        <?php foreach ($missionNotifyPositions as $pos): ?>
        <div class="form-check form-check-sm">
            <input class="form-check-input" type="checkbox"
                   name="notify_positions[]" value="<?= (int)$pos['id'] ?>"
                   id="pos<?= (int)$pos['id'] ?>">
            <label class="form-check-label" for="pos<?= (int)$pos['id'] ?>">
                <?= h($pos['name']) ?>
            </label>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="text-muted mt-2 pt-2 border-top" style="font-size:.75rem;">
        <i class="bi bi-info-circle me-1"></i>Δεν περιλαμβάνονται ποτέ φιλοξενούμενοι
        συνεργαζόμενων ομάδων και επισκέπτες αποστολής.
    </div>
</div>
<script>
function toggleNotifyPanel(checked) {
    document.getElementById('notifyPanel').style.display = checked ? '' : 'none';
}
function toggleTargetGroups() {
    var target = document.querySelector('input[name="notify_target"]:checked').value;
    document.getElementById('rolesGroup').classList.toggle('d-none', target !== 'roles');
    document.getElementById('vtypesGroup').classList.toggle('d-none', target !== 'vtypes');
    var pg = document.getElementById('positionsGroup');
    if (pg) pg.classList.toggle('d-none', target !== 'positions');
}
function toggleTraineeCohort(checked) {
    var cg = document.getElementById('traineeCohortGroup');
    if (cg) cg.classList.toggle('d-none', !checked);
}

// Submit guard: catches the "picked a targeted group, checked no boxes in
// it" mistake inline, before the POST round-trip. Mirrors (does not
// replace) the server-side fail-closed validation in
// getMissionNotifyRecipients() — that function is still the one place that
// actually decides who gets emailed.
(function () {
    var panel = document.getElementById('notifyPanel');
    var form = document.currentScript && document.currentScript.closest('form');
    if (!panel || !form) return;

    var messages = {
        roles:     'Επιλέξτε τουλάχιστον έναν ρόλο, ή αλλάξτε σε «Όλοι οι ενεργοί χρήστες».',
        vtypes:    'Επιλέξτε τουλάχιστον έναν τύπο εθελοντή, ή αλλάξτε σε «Όλοι οι ενεργοί χρήστες».',
        positions: 'Επιλέξτε τουλάχιστον μία θέση, ή αλλάξτε σε «Όλοι οι ενεργοί χρήστες».'
    };
    var groupSelectors = {
        roles:     'input[name="notify_roles[]"]:checked',
        vtypes:    'input[name="notify_vtypes[]"]:checked',
        positions: 'input[name="notify_positions[]"]:checked'
    };
    var errorEl = null;

    function clearError() {
        if (errorEl) errorEl.textContent = '';
    }

    form.addEventListener('submit', function (e) {
        // offsetParent is null whenever the panel itself or any ancestor
        // (the toggle checkbox's display:none, mission-form.php's
        // missionNotifyWrap on a non-OPEN/recurring save, ...) is hidden —
        // one check instead of re-deriving every reason the panel can be
        // irrelevant to this particular submit.
        if (panel.offsetParent === null) return;

        var targetEl = panel.querySelector('input[name="notify_target"]:checked');
        var target = targetEl ? targetEl.value : 'all';
        if (!messages[target]) {
            clearError();
            return;
        }
        if (panel.querySelector(groupSelectors[target])) {
            clearError();
            return;
        }

        e.preventDefault();
        if (!errorEl) {
            errorEl = document.createElement('div');
            errorEl.className = 'text-danger small mt-2';
            errorEl.setAttribute('role', 'alert');
            panel.appendChild(errorEl);
        }
        errorEl.textContent = messages[target];
        errorEl.scrollIntoView({ block: 'nearest' });
    });

    panel.addEventListener('change', clearError);
})();
</script>
