<?php
// includes/settings_sidebar.php - Responsive Settings Top Bar (Desktop) & Icon Drawer (Mobile)
require_once __DIR__ . '/auth.php';

$currentTab  = $activeTab ?? $_GET['tab'] ?? 'account';
$currentPage = basename($_SERVER['PHP_SELF']);

$navGroups = [
    [
        'id'    => 'personal',
        'title' => 'Personal',
        'items' => [
            [
                'label'  => 'My Account',
                'href'   => 'settings.php?tab=account',
                'active' => ($currentPage === 'settings.php' && $currentTab === 'account'),
            ],
        ],
    ],
];

if (hasRole('admin')) {
    $adminGroups = [
        [
            'id'    => 'org',
            'title' => 'Organization & Roles',
            'items' => [
                ['label' => 'Job Positions', 'href' => 'positions.php', 'active' => ($currentPage === 'positions.php')],
                ['label' => 'Departments', 'href' => 'departments.php', 'active' => ($currentPage === 'departments.php')],
                ['label' => 'Shift Templates', 'href' => 'shift_templates.php', 'active' => ($currentPage === 'shift_templates.php')],
                ['label' => 'Citation Settings', 'href' => 'citation_settings.php', 'active' => ($currentPage === 'citation_settings.php')],
            ],
        ],
        [
            'id'    => 'company',
            'title' => 'Company & Payroll',
            'items' => [
                ['label' => 'Company Overview', 'href' => 'company_details.php', 'active' => ($currentPage === 'company_details.php')],
                ['label' => 'Business Hours', 'href' => 'business_hours.php', 'active' => ($currentPage === 'business_hours.php')],
                ['label' => 'Payroll Settings', 'href' => 'payroll_settings.php', 'active' => ($currentPage === 'payroll_settings.php')],
                ['label' => 'Locations', 'href' => 'locations.php', 'active' => ($currentPage === 'locations.php')],
            ],
        ],
        [
            'id'    => 'benefits',
            'title' => 'Benefits & Leave',
            'items' => [
                ['label' => 'Company Holidays', 'href' => 'company_holidays.php', 'active' => ($currentPage === 'company_holidays.php')],
                ['label' => 'PTO Categories', 'href' => 'leave_types.php', 'active' => ($currentPage === 'leave_types.php')],
                ['label' => 'Employee PTO Balances', 'href' => 'leave_balances.php', 'active' => ($currentPage === 'leave_balances.php')],
                ['label' => 'Benefit Plans', 'href' => 'benefit_plans.php', 'active' => ($currentPage === 'benefit_plans.php')],
                ['label' => 'Benefit Enrollments', 'href' => 'benefit_enrollments.php', 'active' => ($currentPage === 'benefit_enrollments.php')],
            ],
        ],
        [
            'id'    => 'system',
            'title' => 'System & Security',
            'items' => [
                ['label' => 'Email Notifications', 'href' => 'alert_settings.php', 'active' => ($currentPage === 'alert_settings.php')],
                ['label' => 'Email Settings', 'href' => 'smtp_settings.php', 'active' => ($currentPage === 'smtp_settings.php')],
                ['label' => 'LDAP Integration', 'href' => 'ldap_connect.php', 'active' => ($currentPage === 'ldap_connect.php')],
                ['label' => 'LDAP Directory Sync', 'href' => 'sync_ldap.php', 'active' => ($currentPage === 'sync_ldap.php')],
                ['label' => 'OIDC SSO Settings', 'href' => 'oidc_settings.php', 'active' => ($currentPage === 'oidc_settings.php')],
            ],
        ],
    ];

    $navGroups = array_merge($navGroups, $adminGroups);
}

$activeGroupTitle = 'Personal';
$activePageLabel  = 'My Account';
foreach ($navGroups as $group) {
    foreach ($group['items'] as $item) {
        if (!empty($item['active'])) {
            $activeGroupTitle = $group['title'];
            $activePageLabel  = $item['label'];
            break 2;
        }
    }
}
?>

<aside class="settings-nav-shell" id="settingsNavShell" aria-label="Settings Navigation">
    <!-- Phone Trigger: Settings Icon Button -->
    <div class="settings-phone-trigger-wrap">
        <button
            type="button"
            class="settings-gear-btn"
            id="settingsGearBtn"
            aria-expanded="false"
            aria-controls="settingsPhoneMenu"
            aria-label="Open Settings Menu"
        >
            <span class="settings-gear-icon" aria-hidden="true">&#9881;</span>
            <span class="settings-gear-text">
                <span class="settings-gear-label">Settings</span>
                <span class="settings-gear-active"><?= htmlspecialchars($activePageLabel) ?></span>
            </span>
            <span class="settings-gear-caret" aria-hidden="true">&#9662;</span>
        </button>
    </div>

    <!-- Desktop Top Bar: Category Dropdowns -->
    <nav class="settings-top-bar" aria-label="Settings Categories">
        <?php foreach ($navGroups as $index => $group):
            $hasActive = false;
            foreach ($group['items'] as $item) {
                if (!empty($item['active'])) {
                    $hasActive = true;
                    break;
                }
            }
            $menuId = 'settingsDropdown_' . htmlspecialchars($group['id']) . '_' . $index;
        ?>
            <div class="settings-dropdown <?= $hasActive ? 'has-active' : '' ?>" data-dropdown>
                <button
                    type="button"
                    class="settings-dropdown-btn"
                    aria-expanded="false"
                    aria-controls="<?= $menuId ?>"
                >
                    <span><?= htmlspecialchars($group['title']) ?></span>
                    <span class="settings-caret" aria-hidden="true">&#9662;</span>
                </button>
                <div class="settings-dropdown-menu" id="<?= $menuId ?>" role="menu">
                    <?php foreach ($group['items'] as $item): ?>
                        <a
                            href="<?= htmlspecialchars($item['href']) ?>"
                            role="menuitem"
                            class="settings-dropdown-item <?= !empty($item['active']) ? 'is-active' : '' ?>"
                            <?= !empty($item['active']) ? 'aria-current="page"' : '' ?>
                        >
                            <?= htmlspecialchars($item['label']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </nav>

    <!-- Phone Expandable Menu (Drops Down / Slides Up From Icon Button) -->
    <div class="settings-phone-menu" id="settingsPhoneMenu">
        <div class="settings-phone-menu-inner">
            <?php foreach ($navGroups as $group): ?>
                <div class="settings-phone-group">
                    <div class="settings-phone-group-title"><?= htmlspecialchars($group['title']) ?></div>
                    <div class="settings-phone-links">
                        <?php foreach ($group['items'] as $item): ?>
                            <a
                                href="<?= htmlspecialchars($item['href']) ?>"
                                class="settings-phone-link <?= !empty($item['active']) ? 'is-active' : '' ?>"
                                <?= !empty($item['active']) ? 'aria-current="page"' : '' ?>
                            >
                                <?= htmlspecialchars($item['label']) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</aside>

<script>
(function () {
    const shell = document.getElementById('settingsNavShell');
    if (!shell) {
        return;
    }

    // Desktop category dropdown click toggle
    const dropdowns = shell.querySelectorAll('[data-dropdown]');
    dropdowns.forEach(function (dd) {
        const btn = dd.querySelector('.settings-dropdown-btn');
        if (!btn) {
            return;
        }
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            const isOpen = dd.classList.contains('is-open');
            dropdowns.forEach(function (other) {
                other.classList.remove('is-open');
                const otherBtn = other.querySelector('.settings-dropdown-btn');
                if (otherBtn) {
                    otherBtn.setAttribute('aria-expanded', 'false');
                }
            });
            if (!isOpen) {
                dd.classList.add('is-open');
                btn.setAttribute('aria-expanded', 'true');
            }
        });
    });

    // Phone settings icon button toggle
    const gearBtn = document.getElementById('settingsGearBtn');
    const phoneMenu = document.getElementById('settingsPhoneMenu');
    if (gearBtn && phoneMenu) {
        gearBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            const expanded = gearBtn.getAttribute('aria-expanded') === 'true';
            const nextState = !expanded;
            gearBtn.setAttribute('aria-expanded', nextState ? 'true' : 'false');
            phoneMenu.classList.toggle('is-open', nextState);
        });
    }

    // Close menus when clicking outside or pressing Escape
    document.addEventListener('click', function (e) {
        if (!shell.contains(e.target)) {
            dropdowns.forEach(function (dd) {
                dd.classList.remove('is-open');
                const btn = dd.querySelector('.settings-dropdown-btn');
                if (btn) {
                    btn.setAttribute('aria-expanded', 'false');
                }
            });
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            dropdowns.forEach(function (dd) {
                dd.classList.remove('is-open');
                const btn = dd.querySelector('.settings-dropdown-btn');
                if (btn) {
                    btn.setAttribute('aria-expanded', 'false');
                }
            });
            if (gearBtn && phoneMenu) {
                gearBtn.setAttribute('aria-expanded', 'false');
                phoneMenu.classList.remove('is-open');
            }
        }
    });
})();
</script>
