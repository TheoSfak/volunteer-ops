/* Which day of a long search the map and the figures show (SAR phase 6). Command only. */
// Read from the card: the page declares WR_MISSION_ID after this file has run.
const wrDayMission = document.getElementById('searchDayBox')?.dataset.mission || '0';
const WR_DAY_KEY = 'wr-search-day-' + wrDayMission;
let wrSearchDay = 'all';
try { wrSearchDay = sessionStorage.getItem(WR_DAY_KEY) || 'all'; } catch (e) { /* starts on all */ }

function wrDayQuery() { return '&day=' + wrSearchDay; }
function wrDayLabel() { return wrSearchDay === 'all' ? '' : t('search_day.' + wrSearchDay); }

function wrDayPaint() {
    document.querySelectorAll('#searchDayBox [data-day]').forEach(b => {
        const on = b.dataset.day === wrSearchDay;
        b.classList.toggle('active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    const link = document.getElementById('searchSummaryLink');
    if (link) link.href = 'mission-search-summary.php?mission_id=' + wrDayMission + wrDayQuery();
}

document.getElementById('searchDayBox')?.addEventListener('click', e => {
    const b = e.target.closest('[data-day]');
    if (!b || b.dataset.day === wrSearchDay) return;
    wrSearchDay = b.dataset.day;
    try { sessionStorage.setItem(WR_DAY_KEY, wrSearchDay); } catch (e2) { /* not remembered */ }
    wrDayPaint();
    if (typeof ringAreaLoad === 'function') ringAreaLoad(true);
    if (typeof wrCovLoad === 'function') { wrCovLoad(); wrCovUi(); }
    document.dispatchEvent(new CustomEvent('wr-day-changed'));
});
wrDayPaint();
