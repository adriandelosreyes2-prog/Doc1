<?php
// ============================================================
//  Documate — Request calendar
// ============================================================
//  A month at a glance: how many requests came in each day, how
//  many fall due, and which are already late. Picking a day
//  lists those requests with their deadlines beside the grid.
//
//  There is no deadline column — a request is due
//  processing_days after it was filed, and that figure lives in
//  the document type catalogue, so api/request_calendar.php
//  derives it.
// ============================================================

/** The button that opens the calendar. Sits beside the other list controls. */
function renderRequestCalendarButton(string $activeDate = ''): void
{
    $label = $activeDate !== '' ? date('M j, Y', strtotime($activeDate)) : 'Calendar';
    $isSet = $activeDate !== '';
    ?>
    <button type="button" onclick="openRequestCalendar()"
            class="btn-outline text-xs" style="padding:.375rem .75rem;flex-shrink:0<?= $isSet ? ';border-color:var(--brand);color:var(--brand);font-weight:600' : '' ?>"
            title="See how many requests came in each day and what falls due">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
      <?= htmlspecialchars($label) ?>
    </button>
    <?php
}

/**
 * The calendar panel.
 *
 * @param string $activeDate  Day currently filtering the list, if any.
 * @param array  $keepParams  Query parameters to carry when a day is applied.
 */
function renderRequestCalendarModal(string $activeDate = '', array $keepParams = []): void
{
    $openMonth = $activeDate !== '' ? substr($activeDate, 0, 7) : date('Y-m');
    ?>
<div id="request-calendar-modal" class="modal-overlay hidden">
  <div class="rc-panel">

    <!-- Header: month navigation -->
    <div class="rc-head">
      <div class="rc-head-titles">
        <h3 class="rc-title">Request Calendar</h3>
        <p class="rc-subtitle">How many came in each day, and what falls due.</p>
      </div>
      <div class="rc-nav">
        <button type="button" onclick="shiftRequestCalendar(-1)" aria-label="Previous month" class="rc-nav-btn">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg>
        </button>
        <span id="rc-month-label" class="rc-month-label">&nbsp;</span>
        <button type="button" onclick="shiftRequestCalendar(1)" aria-label="Next month" class="rc-nav-btn">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </button>
        <button type="button" onclick="goToCalendarToday()" class="rc-today-btn">Today</button>
      </div>
    </div>

    <!-- Month totals -->
    <div class="rc-stats">
      <div class="rc-stat">
        <span class="rc-stat-label">Requests filed</span>
        <span class="rc-stat-value" id="rc-stat-filed" style="color:var(--ink)">—</span>
      </div>
      <div class="rc-stat">
        <span class="rc-stat-label">Falling due</span>
        <span class="rc-stat-value" id="rc-stat-due" style="color:#B45309">—</span>
      </div>
      <div class="rc-stat">
        <span class="rc-stat-label">Overdue</span>
        <span class="rc-stat-value" id="rc-stat-overdue" style="color:#B91C1C">—</span>
      </div>
    </div>

    <!-- Grid + day detail -->
    <div class="rc-body">
      <div class="rc-grid-wrap">
        <div class="rc-weekdays">
          <?php foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $weekday): ?>
          <span><?= $weekday ?></span>
          <?php endforeach; ?>
        </div>
        <div id="rc-days" class="rc-days"></div>
        <div class="rc-legend">
          <span><i class="rc-key" style="background:var(--brand)"></i>Filed that day</span>
          <span><i class="rc-key" style="background:#F59E0B"></i>Due</span>
          <span><i class="rc-key" style="background:#DC2626"></i>Overdue</span>
        </div>
      </div>

      <aside class="rc-detail">
        <div id="rc-detail-empty" class="rc-detail-empty">
          <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#C9AE96" stroke-width="1.6"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
          <p class="rc-detail-empty-title">Pick a day</p>
          <p class="rc-detail-empty-text">Its requests and deadlines will show here.</p>
        </div>
        <div id="rc-detail-content" hidden>
          <p id="rc-detail-date" class="rc-detail-date"></p>
          <div id="rc-detail-lists"></div>
        </div>
      </aside>
    </div>

    <!-- Actions -->
    <div class="rc-foot">
      <?php if ($activeDate !== ''): ?>
      <a href="<?= htmlspecialchars(requestCalendarUrl($keepParams, null)) ?>" class="btn-outline text-sm">Clear date filter</a>
      <?php endif; ?>
      <span class="rc-foot-spacer"></span>
      <button type="button" onclick="closeModal('request-calendar-modal')" class="btn-outline text-sm">Close</button>
      <a id="rc-apply" class="btn-primary text-sm" href="#" hidden>Show these requests</a>
    </div>
  </div>
</div>

<style>
  /* ---- Panel shell ---- */
  .rc-panel {
    display:flex; flex-direction:column; overflow:hidden;
    width:min(100%, 1040px); height:min(88vh, 780px);
    border-radius:1rem; background:#FFF8F0;
    box-shadow:0 24px 70px rgba(61,0,16,.28);
  }
  .rc-head {
    display:flex; align-items:center; gap:1rem; flex-shrink:0;
    padding:1rem 1.25rem; border-bottom:1px solid #E8D5B7; background:#FFFFFF;
  }
  .rc-head-titles { min-width:0; flex:1 1 auto; }
  .rc-title { font-size:1rem; font-weight:700; color:var(--ink); margin:0; }
  .rc-subtitle { font-size:.75rem; color:#9B7A82; margin:.15rem 0 0; }
  .rc-nav { display:flex; align-items:center; gap:.4rem; flex-shrink:0; }
  .rc-nav-btn {
    display:inline-flex; align-items:center; justify-content:center;
    width:2rem; height:2rem; border-radius:.5rem; color:var(--brand);
    border:1px solid #E8D5B7; background:#FFFFFF; transition:background .12s ease;
  }
  .rc-nav-btn:hover { background:#F5E6CC; }
  .rc-month-label { min-width:9.5rem; text-align:center; font-size:.9rem; font-weight:700; color:var(--ink); }
  .rc-today-btn {
    margin-left:.25rem; padding:.35rem .7rem; border-radius:.5rem;
    border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand);
    font-size:.72rem; font-weight:600;
  }
  .rc-today-btn:hover { background:#F5E6CC; }

  /* ---- Month totals ---- */
  .rc-stats {
    display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:1px; flex-shrink:0;
    background:#E8D5B7; border-bottom:1px solid #E8D5B7;
  }
  .rc-stat { display:flex; flex-direction:column; gap:.15rem; padding:.7rem 1.25rem; background:#FFFDFA; }
  .rc-stat-label { font-size:.66rem; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82; }
  .rc-stat-value { font-size:1.35rem; font-weight:700; line-height:1.1; }

  /* ---- Body ---- */
  .rc-body { display:flex; flex:1 1 auto; min-height:0; }
  .rc-grid-wrap { flex:1 1 auto; min-width:0; display:flex; flex-direction:column; padding:1rem 1.25rem; }
  .rc-weekdays, .rc-days { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:.35rem; }
  .rc-weekdays { flex-shrink:0; margin-bottom:.4rem; }
  .rc-weekdays span { text-align:center; font-size:.66rem; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82; }
  .rc-days { flex:1 1 auto; min-height:0; grid-auto-rows:minmax(4.25rem,1fr); }

  .rc-day {
    position:relative; display:flex; flex-direction:column; gap:.2rem;
    padding:.4rem .45rem; border:1px solid #EFE2D2; border-radius:.6rem;
    background:#FFFFFF; text-align:left; overflow:hidden;
    transition:border-color .12s ease, box-shadow .12s ease, background .12s ease;
  }
  .rc-day.is-clickable { cursor:pointer; }
  .rc-day.is-clickable:hover { border-color:#D4AF8F; box-shadow:0 2px 8px rgba(61,0,16,.08); }
  .rc-day.is-blank { border-color:transparent; background:transparent; }
  .rc-day.is-today { border-color:var(--brand); box-shadow:inset 0 0 0 1px var(--brand); }
  .rc-day.is-selected { background:#FFF1F2; border-color:var(--brand); box-shadow:inset 0 0 0 2px var(--brand); }
  .rc-daynum { font-size:.78rem; font-weight:600; color:var(--ink); }
  .rc-day.is-outside .rc-daynum { color:#C9AE96; }
  .rc-badges { display:flex; flex-direction:column; gap:.15rem; margin-top:auto; }
  .rc-badge {
    display:inline-flex; align-items:center; gap:.25rem; align-self:flex-start;
    padding:.1rem .4rem; border-radius:.35rem;
    font-size:.65rem; font-weight:700; line-height:1.35; white-space:nowrap;
  }
  .rc-badge-filed { background:#F5E6CC; color:var(--brand); }
  .rc-badge-due { background:#FEF3C7; color:#92400E; }
  .rc-badge-late { background:#FEE2E2; color:#991B1B; }

  .rc-legend { display:flex; flex-wrap:wrap; gap:1rem; flex-shrink:0; margin-top:.85rem; font-size:.7rem; color:#7A5C62; }
  .rc-legend span { display:inline-flex; align-items:center; gap:.4rem; }
  .rc-key { width:9px; height:9px; border-radius:999px; display:inline-block; }

  /* ---- Day detail ---- */
  .rc-detail {
    width:20rem; flex-shrink:0; display:flex; flex-direction:column;
    border-left:1px solid #E8D5B7; background:#FFFFFF; overflow-y:auto;
  }
  .rc-detail-empty { margin:auto; padding:2rem 1.25rem; text-align:center; }
  .rc-detail-empty svg { margin-inline:auto; }
  .rc-detail-empty-title { margin:.6rem 0 .2rem; font-size:.85rem; font-weight:700; color:var(--ink); }
  .rc-detail-empty-text { margin:0; font-size:.72rem; color:#9B7A82; }
  .rc-detail-date {
    position:sticky; top:0; z-index:1; margin:0;
    padding:.85rem 1.1rem; border-bottom:1px solid #E8D5B7; background:#FFF8F0;
    font-size:.82rem; font-weight:700; color:var(--ink);
  }
  .rc-section-title {
    display:flex; align-items:center; gap:.4rem;
    padding:.75rem 1.1rem .35rem;
    font-size:.66rem; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82;
  }
  .rc-item { display:block; padding:.55rem 1.1rem; border-top:1px solid #F5E6CC; }
  a.rc-item:hover { background:#FFFDFA; }
  .rc-item-top { display:flex; align-items:baseline; justify-content:space-between; gap:.5rem; }
  .rc-item-id { font-size:.68rem; font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-weight:700; color:var(--brand); }
  .rc-item-student { font-size:.8rem; font-weight:600; color:var(--ink); overflow-wrap:anywhere; }
  .rc-item-type { font-size:.72rem; color:#7A5C62; overflow-wrap:anywhere; }
  .rc-item-meta { display:flex; flex-wrap:wrap; align-items:center; gap:.4rem; margin-top:.3rem; }
  .rc-chip { padding:.08rem .4rem; border-radius:.3rem; font-size:.63rem; font-weight:700; }
  .rc-chip-due { background:#FEF3C7; color:#92400E; }
  .rc-chip-late { background:#FEE2E2; color:#991B1B; }
  .rc-chip-done { background:#F3F4F6; color:#4B5563; }
  .rc-empty-note { padding:.5rem 1.1rem 0; font-size:.72rem; color:#9B7A82; }

  /* ---- Footer ---- */
  .rc-foot {
    display:flex; align-items:center; gap:.6rem; flex-shrink:0;
    padding:.75rem 1.25rem; border-top:1px solid #E8D5B7; background:#FFF8F0;
  }
  .rc-foot-spacer { flex:1 1 auto; }

  @media (max-width:900px) {
    .rc-panel { height:92vh; }
    .rc-body { flex-direction:column; }
    .rc-detail { width:auto; border-left:0; border-top:1px solid #E8D5B7; max-height:16rem; }
    .rc-days { grid-auto-rows:minmax(3.4rem,auto); }
    .rc-head { flex-wrap:wrap; }
    .rc-stat-value { font-size:1.15rem; }
  }
</style>

<script>
const RC_ACTIVE = '<?= htmlspecialchars($activeDate, ENT_QUOTES) ?>';
const RC_APPLY_BASE = <?= json_encode(requestCalendarUrl($keepParams, '__DAY__'), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
let rcMonth = '<?= $openMonth ?>';
let rcToday = '';
let rcSelected = RC_ACTIVE;
let rcByFiled = {};
let rcByDue = {};
const rcCache = {};

function openRequestCalendar() {
  openModal('request-calendar-modal');
  loadRequestCalendar();
}

function shiftRequestCalendar(delta) {
  const [y, m] = rcMonth.split('-').map(Number);
  const d = new Date(y, m - 1 + delta, 1);
  rcMonth = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
  loadRequestCalendar();
}

function goToCalendarToday() {
  const now = new Date();
  rcMonth = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0');
  loadRequestCalendar();
}

async function loadRequestCalendar() {
  document.getElementById('rc-month-label').textContent = rcMonthName(rcMonth);

  if (!rcCache[rcMonth]) {
    try {
      const res = await fetch('<?= APP_BASE ?>/api/request_calendar.php?month=' + rcMonth);
      const data = await res.json();
      if (!data.ok) throw new Error(data.error || 'Failed');
      rcCache[rcMonth] = data;
    } catch (e) {
      document.getElementById('rc-days').innerHTML =
        '<div style="grid-column:1/-1;padding:2rem;text-align:center;color:#9B7A82;font-size:.8rem">Could not load this month.</div>';
      return;
    }
  }

  const data = rcCache[rcMonth];
  rcToday = data.today;

  // Bucket by the day filed and, separately, by the day due.
  rcByFiled = {};
  rcByDue = {};
  data.requests.forEach(function (r) {
    (rcByFiled[r.filed] = rcByFiled[r.filed] || []).push(r);
    if (r.due && r.open) (rcByDue[r.due] = rcByDue[r.due] || []).push(r);
  });

  drawRequestCalendar();
  if (rcSelected && rcSelected.slice(0, 7) === rcMonth) {
    showCalendarDay(rcSelected);
  } else {
    clearCalendarDetail();
  }
}

function rcMonthName(month) {
  const [y, m] = month.split('-').map(Number);
  return new Date(y, m - 1, 1).toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
}

function drawRequestCalendar() {
  const [year, month] = rcMonth.split('-').map(Number);
  const first = new Date(year, month - 1, 1);
  const daysInMonth = new Date(year, month, 0).getDate();
  const grid = document.getElementById('rc-days');
  grid.innerHTML = '';

  let filedTotal = 0, dueTotal = 0, lateTotal = 0;

  for (let i = 0; i < first.getDay(); i++) {
    const blank = document.createElement('div');
    blank.className = 'rc-day is-blank';
    grid.appendChild(blank);
  }

  for (let day = 1; day <= daysInMonth; day++) {
    const iso = rcMonth + '-' + String(day).padStart(2, '0');
    const filed = (rcByFiled[iso] || []).length;
    const due = rcByDue[iso] || [];
    const late = due.filter(function (r) { return r.due < rcToday; }).length;

    filedTotal += filed;
    dueTotal += due.length;
    lateTotal += late;

    const cell = document.createElement(filed || due.length ? 'button' : 'div');
    if (cell.tagName === 'BUTTON') {
      cell.type = 'button';
      cell.className = 'rc-day is-clickable';
      cell.onclick = function () { showCalendarDay(iso); };
    } else {
      cell.className = 'rc-day';
    }
    if (iso === rcToday) cell.classList.add('is-today');
    if (iso === rcSelected) cell.classList.add('is-selected');

    const num = document.createElement('span');
    num.className = 'rc-daynum';
    num.textContent = day;
    cell.appendChild(num);

    const badges = document.createElement('span');
    badges.className = 'rc-badges';
    if (filed) badges.appendChild(rcBadge('rc-badge-filed', filed + (filed === 1 ? ' request' : ' requests')));
    if (late) badges.appendChild(rcBadge('rc-badge-late', late + ' overdue'));
    else if (due.length) badges.appendChild(rcBadge('rc-badge-due', due.length + ' due'));
    cell.appendChild(badges);

    grid.appendChild(cell);
  }

  document.getElementById('rc-stat-filed').textContent = filedTotal;
  document.getElementById('rc-stat-due').textContent = dueTotal;
  document.getElementById('rc-stat-overdue').textContent = lateTotal;
}

function rcBadge(cls, text) {
  const b = document.createElement('span');
  b.className = 'rc-badge ' + cls;
  b.textContent = text;
  return b;
}

function clearCalendarDetail() {
  document.getElementById('rc-detail-empty').hidden = false;
  document.getElementById('rc-detail-content').hidden = true;
  document.getElementById('rc-apply').hidden = true;
}

function showCalendarDay(iso) {
  rcSelected = iso;
  drawRequestCalendar();

  const filed = rcByFiled[iso] || [];
  const due = (rcByDue[iso] || []).filter(function (r) { return r.filed !== iso; });

  document.getElementById('rc-detail-empty').hidden = true;
  document.getElementById('rc-detail-content').hidden = false;
  document.getElementById('rc-detail-date').textContent =
    new Date(iso + 'T00:00:00').toLocaleDateString(undefined,
      { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });

  const lists = document.getElementById('rc-detail-lists');
  lists.innerHTML = '';
  lists.appendChild(rcSection('Filed this day', filed, 'filed', iso));
  if (due.length) lists.appendChild(rcSection('Also due this day', due, 'due', iso));

  const apply = document.getElementById('rc-apply');
  if (filed.length) {
    apply.hidden = false;
    apply.href = RC_APPLY_BASE.replace('__DAY__', iso);
    apply.textContent = 'Show ' + filed.length + (filed.length === 1 ? ' request' : ' requests');
  } else {
    apply.hidden = true;
  }
}

function rcSection(title, items, mode, iso) {
  const wrap = document.createElement('div');
  const heading = document.createElement('p');
  heading.className = 'rc-section-title';
  heading.textContent = title + ' (' + items.length + ')';
  wrap.appendChild(heading);

  if (!items.length) {
    const note = document.createElement('p');
    note.className = 'rc-empty-note';
    note.textContent = 'Nothing filed on this day.';
    wrap.appendChild(note);
    return wrap;
  }

  items.forEach(function (r) {
    const row = document.createElement('div');
    row.className = 'rc-item';

    const top = document.createElement('div');
    top.className = 'rc-item-top';
    const id = document.createElement('span');
    id.className = 'rc-item-id';
    id.textContent = r.id;
    top.appendChild(id);
    row.appendChild(top);

    const student = document.createElement('p');
    student.className = 'rc-item-student';
    student.textContent = r.student;
    student.style.margin = '.1rem 0 0';
    row.appendChild(student);

    const type = document.createElement('p');
    type.className = 'rc-item-type';
    type.textContent = r.type;
    type.style.margin = '.05rem 0 0';
    row.appendChild(type);

    const meta = document.createElement('div');
    meta.className = 'rc-item-meta';

    const status = document.createElement('span');
    status.className = 'rc-chip rc-chip-done';
    status.textContent = r.status;
    meta.appendChild(status);

    if (r.open && r.due) {
      const overdue = r.due < rcToday;
      const dueChip = document.createElement('span');
      dueChip.className = 'rc-chip ' + (overdue ? 'rc-chip-late' : 'rc-chip-due');
      const label = new Date(r.due + 'T00:00:00')
        .toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
      dueChip.textContent = (mode === 'due' ? 'Filed ' +
          new Date(r.filed + 'T00:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
        : (overdue ? 'Overdue — due ' + label : 'Due ' + label));
      meta.appendChild(dueChip);
    }

    row.appendChild(meta);
    wrap.appendChild(row);
  });

  return wrap;
}
</script>
    <?php
}

/** Build a link back to the list with the day filter set (or cleared). */
function requestCalendarUrl(array $keepParams, ?string $day): string
{
    $params = array_filter($keepParams, static fn($v) => $v !== '' && $v !== null);
    if ($day !== null) {
        $params['date'] = $day;
    } else {
        unset($params['date']);
    }
    unset($params['page']);
    return '?' . http_build_query($params);
}
