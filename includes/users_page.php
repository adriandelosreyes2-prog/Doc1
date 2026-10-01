<?php
/**
 * Manage Users view, shared by the Registrar (admin/users.php) and the
 * Accountant (superadmin/users.php) pages.
 *
 * The including page handles its own POST actions first, then sets:
 *   $db          PDO connection
 *   $viewerRole  'admin' or 'superadmin'
 */

$roleNames = ['student' => 'Student', 'admin' => 'Registrar', 'superadmin' => 'Accountant'];
$roleTones = [
    'student'    => ['#DBEAFE', '#1E40AF'],
    'admin'      => ['#FFE4E6', 'var(--brand)'],
    'superadmin' => ['#D1FAE5', '#065F46'],
];
$roleTabs = [
    'all'        => 'All Users',
    'student'    => 'Students',
    'admin'      => 'Registrars',
    'superadmin' => 'Accountants',
];
$statusTabs = ['all' => 'All', 'active' => 'Active', 'inactive' => 'Inactive'];

// Filters are whitelisted; the search term only reaches SQL as a bound value.
$roleFilter   = array_key_exists($_GET['role'] ?? '', $roleTabs) ? $_GET['role'] : 'all';
$statusFilter = array_key_exists($_GET['status'] ?? '', $statusTabs) ? $_GET['status'] : 'all';
$userQuery    = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$perPage = 10;
$users = [];
$roleCounts = array_fill_keys(array_keys($roleTabs), 0);
$statusCounts = array_fill_keys(array_keys($statusTabs), 0);
$totalUsers = 0;

/** WHERE clause and bindings; $skip leaves one filter out so its own counts stay meaningful. */
$userWhere = static function (?string $skip = null) use ($roleFilter, $statusFilter, $userQuery): array {
    $sql = ['1=1'];
    $args = [];
    if ($skip !== 'role' && $roleFilter !== 'all') { $sql[] = 'role = ?'; $args[] = $roleFilter; }
    if ($skip !== 'status' && $statusFilter !== 'all') { $sql[] = 'status = ?'; $args[] = $statusFilter; }
    if ($userQuery !== '') {
        $sql[] = "(CONCAT_WS(' ', first_name, middle_name, last_name) LIKE ? OR CONCAT_WS(' ', first_name, last_name) LIKE ? OR email LIKE ? OR studentId LIKE ?)";
        $like = '%' . $userQuery . '%';
        array_push($args, $like, $like, $like, $like);
    }
    return [implode(' AND ', $sql), $args];
};

if (($db ?? null) instanceof PDO) {
    try {
        [$w, $a] = $userWhere('role');
        $stmt = $db->prepare("SELECT role, COUNT(*) FROM users WHERE $w GROUP BY role");
        $stmt->execute($a);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $r => $n) {
            if (isset($roleCounts[$r])) $roleCounts[$r] = (int) $n;
            $roleCounts['all'] += (int) $n;
        }

        [$w, $a] = $userWhere('status');
        $stmt = $db->prepare("SELECT status, COUNT(*) FROM users WHERE $w GROUP BY status");
        $stmt->execute($a);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $s => $n) {
            if (isset($statusCounts[$s])) $statusCounts[$s] = (int) $n;
            $statusCounts['all'] += (int) $n;
        }

        [$w, $a] = $userWhere();
        $stmt = $db->prepare("SELECT COUNT(*) FROM users WHERE $w");
        $stmt->execute($a);
        $totalUsers = (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log('Manage users count error: ' . $e->getMessage());
        $error = 'Database error. Please try again later.';
    }
}

$totalPages = max(1, (int) ceil($totalUsers / $perPage));
$page = min(max(1, (int) ($_GET['page'] ?? 1)), $totalPages);
$offset = ($page - 1) * $perPage;

if (($db ?? null) instanceof PDO) {
    try {
        [$w, $a] = $userWhere();
        $stmt = $db->prepare("SELECT id, first_name, last_name, middle_name, email, role, studentId, academic_year, department, status, joined
                              FROM users WHERE $w ORDER BY joined DESC, id DESC LIMIT $perPage OFFSET $offset");
        $stmt->execute($a);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('Manage users list error: ' . $e->getMessage());
        $error = 'Database error. Please try again later.';
    }
}

/** Link back to this page with one thing changed and the rest kept. */
function usersHref(array $overrides = []): string {
    $params = array_merge(array_intersect_key($_GET, array_flip(['role', 'status', 'q', 'page'])), $overrides);
    foreach (['role' => 'all', 'status' => 'all', 'q' => '', 'page' => 1] as $key => $default) {
        if (!isset($params[$key]) || (string) $params[$key] === (string) $default) unset($params[$key]);
    }
    return '?' . http_build_query($params);
}

include __DIR__ . '/layout.php';
?>

<div class="um-page w-full px-4 sm:px-6 lg:px-8 flex flex-col h-full min-h-0">
  <div class="flex flex-wrap items-end justify-between gap-3 mb-5 flex-shrink-0">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--ink)">Manage Users</h1>
      <p class="text-sm mt-1" style="color:#7A5C62">Add and edit student and staff accounts</p>
    </div>
    <button type="button" onclick="openModal('add-user-modal')" class="btn-primary">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
      Add User
    </button>
  </div>

  <?php if (!empty($error)): ?>
  <div class="mb-4 px-4 py-3 rounded-xl text-sm flex-shrink-0" style="background:#FEE2E2;color:#991B1B"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <!-- Role categories: each card is also the filter for that role. -->
  <nav class="um-roles mb-4 flex-shrink-0" aria-label="Filter by role">
    <?php foreach ($roleTabs as $key => $label):
      $tone = $roleTones[$key] ?? ['#F5E6CC', 'var(--brand)'];
      $isOn = $roleFilter === $key;
    ?>
    <a href="<?= htmlspecialchars(usersHref(['role' => $key, 'page' => 1])) ?>" class="um-role<?= $isOn ? ' is-on' : '' ?>" <?= $isOn ? 'aria-current="true"' : '' ?>>
      <span class="um-role-icon" style="background:<?= $tone[0] ?>;color:<?= $tone[1] ?>">
        <?php if ($key === 'all'): ?>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        <?php elseif ($key === 'student'): ?>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12v5c3 2 9 2 12 0v-5"/></svg>
        <?php elseif ($key === 'admin'): ?>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M8 13h8M8 17h5"/></svg>
        <?php else: ?>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/><path d="M6 15h4"/></svg>
        <?php endif; ?>
      </span>
      <span class="um-role-text">
        <span class="um-role-count"><?= $roleCounts[$key] ?></span>
        <span class="um-role-label"><?= $label ?></span>
      </span>
    </a>
    <?php endforeach; ?>
  </nav>

  <!-- The card fills the remaining height, so the footer stays put however
       many rows the current filter returns. -->
  <section class="um-card">
    <div class="um-bar">
      <form method="GET" class="um-search" role="search">
        <?php if ($roleFilter !== 'all'): ?><input type="hidden" name="role" value="<?= htmlspecialchars($roleFilter) ?>"><?php endif; ?>
        <?php if ($statusFilter !== 'all'): ?><input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter) ?>"><?php endif; ?>
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input id="user-search" name="q" type="text" value="<?= htmlspecialchars($userQuery) ?>" placeholder="Search name, email or LRN..." class="form-input" autocomplete="off" aria-label="Search users">
        <?php if ($userQuery !== ''): ?>
        <a href="<?= htmlspecialchars(usersHref(['q' => '', 'page' => 1])) ?>" class="um-search-clear" aria-label="Clear search">&times;</a>
        <?php endif; ?>
      </form>

      <div class="um-seg" role="group" aria-label="Filter by status">
        <?php foreach ($statusTabs as $key => $label): $isOn = $statusFilter === $key; ?>
        <a href="<?= htmlspecialchars(usersHref(['status' => $key, 'page' => 1])) ?>" class="um-seg-item<?= $isOn ? ' is-on' : '' ?>" <?= $isOn ? 'aria-current="true"' : '' ?>>
          <?php if ($key !== 'all'): ?><i class="um-dot" style="background:<?= $key === 'active' ? '#10B981' : '#9CA3AF' ?>"></i><?php endif; ?>
          <?= $label ?>
          <span class="um-seg-count"><?= $statusCounts[$key] ?></span>
        </a>
        <?php endforeach; ?>
      </div>

    </div>

    <div class="um-table table-wrap">
      <table class="w-full" style="border-collapse:collapse;border-spacing:0">
        <thead>
          <tr>
            <th style="width:32%">User</th>
            <th class="text-center" style="width:12%">Role</th>
            <th style="width:18%">LRN / Department</th>
            <th style="width:12%">Status</th>
            <th class="text-center" style="width:14%">Joined</th>
            <th class="text-right" style="width:12%">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($users as $u):
            $name = trim($u['first_name'] . ' ' . ($u['middle_name'] ? $u['middle_name'] . ' ' : '') . $u['last_name']);
            $tone = $roleTones[$u['role']] ?? ['#F3F4F6', '#374151'];
            $initials = strtoupper(mb_substr($u['first_name'], 0, 1) . mb_substr($u['last_name'], 0, 1));
            $active = $u['status'] === 'active';
            // Only the Accountant may change Accountant accounts.
            $canManage = !($u['role'] === 'superadmin' && $viewerRole !== 'superadmin');
          ?>
          <tr class="um-row">
            <td>
              <div class="flex items-center gap-3 min-w-0">
                <span class="um-avatar" style="background:<?= $tone[0] ?>;color:<?= $tone[1] ?>"><?= htmlspecialchars($initials) ?></span>
                <div class="min-w-0">
                  <p class="um-name"><?= htmlspecialchars($name) ?></p>
                  <p class="um-sub"><?= htmlspecialchars($u['email']) ?></p>
                </div>
              </div>
            </td>
            <td class="text-center"><span class="um-role-tag" style="background:<?= $tone[0] ?>;color:<?= $tone[1] ?>"><?= $roleNames[$u['role']] ?? ucfirst($u['role']) ?></span></td>
            <td class="um-meta">
              <?php if ($u['role'] === 'student'): ?><?= htmlspecialchars($u['studentId'] ?: '—') ?>
              <?php else: ?><?= htmlspecialchars($u['department'] ?: '—') ?><?php endif; ?>
            </td>
            <td>
              <span class="um-status <?= $active ? 'is-active' : 'is-inactive' ?>"><i class="um-dot"></i><?= $active ? 'Active' : 'Inactive' ?></span>
            </td>
            <td class="um-meta whitespace-nowrap text-center"><?= !empty($u['joined']) ? date('M j, Y', strtotime($u['joined'])) : '—' ?></td>
            <td class="text-right">
              <?php if ($canManage): ?>
              <button type="button" class="um-edit" onclick="openEditModal(this)" title="Edit <?= htmlspecialchars($name) ?>"
                      data-user="<?= htmlspecialchars(json_encode($u), ENT_QUOTES) ?>">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                Edit
              </button>
              <?php else: ?>
              <span class="um-locked" title="Only the Accountant can change Accountant accounts">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                Locked
              </span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>

      <?php if (!$users): ?>
      <div class="um-empty">
        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="var(--brand)" stroke-width="1.8" style="opacity:.25"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="17" y1="8" x2="23" y2="14"/><line x1="23" y1="8" x2="17" y2="14"/></svg>
        <p class="text-sm font-medium mt-2" style="color:var(--ink)">No users found</p>
        <p class="text-xs mt-1" style="color:#9B7A82">Try another role, status or search term.</p>
      </div>
      <?php endif; ?>
    </div>

    <!-- Always rendered, so it never jumps when a filter returns fewer rows. -->
    <div class="um-foot">
      <p class="text-xs" style="color:#9B7A82">
        <?php if ($totalUsers > 0): ?>
          Showing <?= $offset + 1 ?>&ndash;<?= min($offset + count($users), $totalUsers) ?> of <?= $totalUsers ?> users
        <?php else: ?>
          No users to show
        <?php endif; ?>
      </p>
      <div class="flex items-center gap-1.5">
        <?php $pageLink = static function (int $target, string $text, bool $disabled = false, bool $current = false): void {
            if ($disabled) { echo '<span class="um-page-btn is-disabled">' . $text . '</span>'; return; }
            echo '<a href="' . htmlspecialchars(usersHref(['page' => $target])) . '" class="um-page-btn' . ($current ? ' is-on' : '') . '"' . ($current ? ' aria-current="page"' : '') . '>' . $text . '</a>';
        }; ?>
        <?php $pageLink($page - 1, '&lsaquo; Prev', $page <= 1); ?>
        <?php
          $startPage = max(1, $page - 2);
          $endPage = min($totalPages, $page + 2);
          if ($startPage > 1) { $pageLink(1, '1'); if ($startPage > 2) echo '<span class="um-gap">&hellip;</span>'; }
          for ($i = $startPage; $i <= $endPage; $i++) $pageLink($i, (string) $i, false, $i === $page);
          if ($endPage < $totalPages) { if ($endPage < $totalPages - 1) echo '<span class="um-gap">&hellip;</span>'; $pageLink($totalPages, (string) $totalPages); }
        ?>
        <?php $pageLink($page + 1, 'Next &rsaquo;', $page >= $totalPages); ?>
      </div>
    </div>
  </section>
</div>

<?php
/** The add and edit forms share one field layout. */
$renderUserFields = static function (string $prefix, bool $withStatus) use ($viewerRole): void {
    $id = static fn(string $name) => $prefix === '' ? "new-$name" : "edit-$name";
?>
        <div class="modal-grid">
          <div>
            <label class="modal-label" for="<?= $id('first-name') ?>">First Name</label>
            <input name="firstName" id="<?= $id('first-name') ?>" type="text" class="form-input" placeholder="First name" required>
          </div>
          <div>
            <label class="modal-label" for="<?= $id('last-name') ?>">Last Name</label>
            <input name="lastName" id="<?= $id('last-name') ?>" type="text" class="form-input" placeholder="Last name" required>
          </div>
          <div>
            <label class="modal-label" for="<?= $id('middle-name') ?>">Middle Name <span>(optional)</span></label>
            <input name="middleName" id="<?= $id('middle-name') ?>" type="text" class="form-input" placeholder="Middle name">
          </div>
          <div>
            <label class="modal-label" for="<?= $id('role') ?>">Role</label>
            <select name="role" id="<?= $id('role') ?>" class="form-input" onchange="toggleRoleField('<?= $id('role') ?>')">
              <option value="student">Student</option>
              <option value="admin">Registrar</option>
              <?php if ($viewerRole === 'superadmin'): ?><option value="superadmin">Accountant</option><?php endif; ?>
            </select>
          </div>
          <div class="col-full">
            <label class="modal-label" for="<?= $id('email') ?>">Email</label>
            <input name="email" id="<?= $id('email') ?>" type="email" class="form-input" placeholder="name@example.com" required>
          </div>
          <div id="<?= $prefix ?>student-id-field">
            <label class="modal-label" for="<?= $id('student-id') ?>">LRN</label>
            <input name="studentId" id="<?= $id('student-id') ?>" type="text" class="form-input" placeholder="Up to 12 digits" inputmode="numeric" pattern="\d{1,12}" maxlength="12" title="LRN must be up to 12 digits.">
          </div>
          <div id="<?= $prefix ?>student-grade-field">
            <label class="modal-label" for="<?= $id('academic-year') ?>">Academic Year</label>
            <input name="academic_year" id="<?= $id('academic-year') ?>" type="text" class="form-input" placeholder="e.g. 2025-2026">
          </div>
          <div id="<?= $prefix ?>dept-field" class="col-full" style="display:none">
            <label class="modal-label" for="<?= $id('department') ?>">Department</label>
            <input name="department" id="<?= $id('department') ?>" type="text" class="form-input" placeholder="Department name">
          </div>
          <?php if ($withStatus): ?>
          <div class="col-full">
            <label class="modal-label" for="edit-status">Status</label>
            <select id="edit-status" name="status" class="form-input">
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>
          <?php endif; ?>
        </div>
<?php
};
?>

<!-- Add User Modal -->
<div id="add-user-modal" class="modal-overlay hidden">
  <div class="modal-box modal-box-lg">
    <form method="post" action="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>" class="flex flex-col min-h-0 flex-1">
      <input type="hidden" name="action" value="add_user">
      <div class="modal-head">
        <h3 class="font-bold text-base" style="color:var(--ink)">Add New User</h3>
        <button type="button" onclick="closeModal('add-user-modal')" aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
      </div>
      <div class="modal-body">
        <?php $renderUserFields('', false); ?>
      </div>
      <div class="modal-foot">
        <button type="button" onclick="closeModal('add-user-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
        <button type="submit" class="btn-primary flex-1 justify-center">Create User</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit User Modal -->
<div id="edit-user-modal" class="modal-overlay hidden">
  <div class="modal-box modal-box-lg">
    <form method="post" action="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>" class="flex flex-col min-h-0 flex-1">
      <input type="hidden" name="action" value="edit_user">
      <input type="hidden" name="id" id="edit-user-id">
      <div class="modal-head">
        <h3 class="font-bold text-base" style="color:var(--ink)">Edit User</h3>
        <button type="button" onclick="closeModal('edit-user-modal')" aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#9B7A82" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
      </div>
      <div class="modal-body">
        <?php $renderUserFields('edit-', true); ?>
      </div>
      <div class="modal-foot">
        <button type="button" onclick="closeModal('edit-user-modal')" class="btn-outline flex-1 justify-center">Cancel</button>
        <button type="submit" class="btn-primary flex-1 justify-center">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<style>
  /* ---- Role categories ---- */
  .um-roles { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:.75rem; }
  .um-role {
    display:flex; align-items:center; gap:.75rem; padding:.8rem 1rem;
    background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem;
    transition:border-color .15s, box-shadow .15s;
  }
  .um-role:hover { border-color:#D4AF8F; }
  .um-role.is-on { border-color:var(--brand); box-shadow:inset 0 0 0 1px var(--brand); background:#FFFAF5; }
  .um-role-icon { width:2.25rem; height:2.25rem; border-radius:.75rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
  .um-role-text { display:flex; flex-direction:column; min-width:0; line-height:1.15; }
  .um-role-count { font-size:1.2rem; font-weight:700; color:var(--ink); }
  .um-role-label { font-size:.74rem; color:#7A5C62; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .um-role.is-on .um-role-label { color:var(--brand); font-weight:600; }
  @media (max-width:720px) { .um-roles { grid-template-columns:repeat(2,minmax(0,1fr)); } }

  /* ---- Card: fills the rest of the page ---- */
  .um-card {
    flex:1 1 auto; min-height:22rem; display:flex; flex-direction:column; overflow:hidden;
    background:#FFFFFF; border:1px solid #E8D5B7; border-radius:1rem; margin-bottom:.25rem;
  }
  .um-bar {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem;
    padding:.75rem 1rem; border-bottom:1px solid #F0E2CF; flex-shrink:0;
  }

  /* Status as a segmented switch */
  .um-seg { display:inline-flex; gap:.2rem; padding:.2rem; background:#FFF8F0; border:1px solid #E8D5B7; border-radius:.75rem; }
  .um-seg-item {
    display:inline-flex; align-items:center; gap:.4rem; padding:.35rem .75rem; border-radius:.55rem;
    font-size:.76rem; font-weight:500; color:#7A5C62; white-space:nowrap;
  }
  .um-seg-item:hover { color:var(--brand); }
  .um-seg-item.is-on { background:#FFFFFF; color:var(--brand); font-weight:600; box-shadow:0 1px 3px rgba(61,0,16,.12); }
  .um-seg-count { min-width:1.3rem; padding:0 .35rem; border-radius:999px; background:#F5E6CC; color:var(--brand); font-size:.66rem; font-weight:600; text-align:center; line-height:1.15rem; }
  .um-seg-item.is-on .um-seg-count { background:var(--brand); color:#FFF8F0; }
  .um-dot { width:.4rem; height:.4rem; border-radius:999px; display:inline-block; flex-shrink:0; }

  .um-search { position:relative; flex:0 1 18rem; min-width:12rem; }
  .um-search svg { position:absolute; left:.7rem; top:50%; transform:translateY(-50%); pointer-events:none; }
  .um-search .form-input { width:100%; padding:.45rem 1.9rem .45rem 2rem; font-size:.8rem; border-radius:.65rem; }
  .um-search-clear { position:absolute; right:.6rem; top:50%; transform:translateY(-50%); color:#9B7A82; font-size:1.05rem; line-height:1; }
  .um-search-clear:hover { color:var(--brand); }

  /* ---- Table: scrolls inside the card ---- */
  .um-table { flex:1 1 auto; min-height:0; overflow-y:auto; position:relative; }
  .um-table thead th {
    position:sticky; top:0; z-index:2; background:#FFF8F0; text-align:left;
    padding:.65rem 1rem; font-size:.68rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:#9B7A82;
    border-bottom:1px solid #E8D5B7; white-space:nowrap;
  }
  .um-table thead th.text-right { text-align:right; }
  .um-table thead th.text-center { text-align:center; }
  .um-row td { padding:.6rem 1rem; height:3.6rem; border-bottom:1px solid #F5EADB; vertical-align:middle; }
  .um-row:hover td { background:#FFFAF5; }
  .um-avatar { width:2.2rem; height:2.2rem; border-radius:999px; display:flex; align-items:center; justify-content:center; font-size:.72rem; font-weight:700; flex-shrink:0; }
  .um-name { font-size:.85rem; font-weight:600; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:16rem; }
  .um-sub { font-size:.74rem; color:#9B7A82; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:16rem; }
  .um-meta { font-size:.8rem; color:#7A5C62; }
  .um-role-tag { display:inline-block; padding:.18rem .6rem; border-radius:.45rem; font-size:.72rem; font-weight:600; white-space:nowrap; }
  .um-status { display:inline-flex; align-items:center; gap:.4rem; font-size:.78rem; font-weight:500; white-space:nowrap; }
  .um-status.is-active { color:#065F46; }
  .um-status.is-active .um-dot { background:#10B981; box-shadow:0 0 0 3px #D1FAE5; }
  .um-status.is-inactive { color:#6B7280; }
  .um-status.is-inactive .um-dot { background:#9CA3AF; box-shadow:0 0 0 3px #F3F4F6; }
  .um-edit {
    display:inline-flex; align-items:center; gap:.35rem; padding:.35rem .7rem; border-radius:.55rem;
    border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand); font-size:.74rem; font-weight:600;
  }
  .um-edit:hover { background:#F5E6CC; border-color:#D4AF8F; }
  .um-locked { display:inline-flex; align-items:center; gap:.3rem; font-size:.72rem; color:#9F1239; }
  .um-empty { position:absolute; inset:2.4rem 0 0; display:flex; flex-direction:column; align-items:center; justify-content:center; text-align:center; padding:1rem; }

  /* ---- Footer ---- */
  .um-foot {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.5rem;
    padding:.65rem 1rem; border-top:1px solid #E8D5B7; background:#FFF8F0; flex-shrink:0;
  }
  .um-page-btn {
    min-width:1.9rem; height:1.9rem; padding:0 .55rem; display:inline-flex; align-items:center; justify-content:center;
    border-radius:.5rem; border:1px solid #E8D5B7; background:#FFFFFF; color:var(--brand); font-size:.74rem; font-weight:500;
  }
  .um-page-btn:hover { background:#F5E6CC; }
  .um-page-btn.is-on { background:var(--brand); border-color:var(--brand); color:#FFF8F0; }
  .um-page-btn.is-disabled { color:#C9B3A0; background:transparent; cursor:default; }
  .um-gap { padding:0 .2rem; font-size:.74rem; color:#9B7A82; }
</style>

<script>
function toggleRoleField(selectId) {
  const select = document.getElementById(selectId);
  if (!select) return;
  const role = select.value;
  const prefix = selectId === 'new-role' ? '' : 'edit-';
  const show = (id, on) => { const el = document.getElementById(prefix + id); if (el) el.style.display = on ? '' : 'none'; };
  show('student-id-field', role === 'student');
  show('student-grade-field', role === 'student');
  show('dept-field', role !== 'student');
}

// Row data travels as JSON, so names with quotes or apostrophes load intact.
function openEditModal(button) {
  const u = JSON.parse(button.dataset.user);
  document.getElementById('edit-user-id').value = u.id;
  document.getElementById('edit-first-name').value = u.first_name || '';
  document.getElementById('edit-last-name').value = u.last_name || '';
  document.getElementById('edit-middle-name').value = u.middle_name || '';
  document.getElementById('edit-email').value = u.email || '';
  document.getElementById('edit-role').value = u.role;
  document.getElementById('edit-student-id').value = u.studentId || '';
  document.getElementById('edit-academic-year').value = u.academic_year || '';
  document.getElementById('edit-department').value = u.department || '';
  document.getElementById('edit-status').value = u.status;
  toggleRoleField('edit-role');
  openModal('edit-user-modal');
}

// Search covers every page, so it runs on the server: the list reloads a
// moment after typing stops and the cursor is put back in the box.
(function () {
  const search = document.getElementById('user-search');
  if (!search) return;
  let timer;
  search.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(() => search.form.submit(), 450);
  });
  if (search.value) {
    search.focus();
    search.setSelectionRange(search.value.length, search.value.length);
  }
})();
</script>

<?php include __DIR__ . '/layout_end.php'; ?>
