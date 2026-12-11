<?php
// includes/footer.php
?>
<?php if (isset($_SESSION['user_id'])): ?>
    </main>
</div>

<nav class="mobile-bottom-nav" aria-label="Mobile quick navigation">
    <a href="dashboard.php" class="<?= hrms_is_active('dashboard.php') ?>">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 10.5L12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1v-9.5z"/></svg>
        <span>Home</span>
    </a>
    <a href="schedule.php" class="<?= hrms_is_active('schedule.php') ?>">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
        <span>Shifts</span>
    </a>
    <a href="request_leave.php" class="<?= hrms_is_active('request_leave.php', ['leave_calendar.php']) ?>">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
        <span>Time Off</span>
    </a>
    <a href="time_clock.php" class="<?= hrms_is_active('time_clock.php') ?>">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        <span>Clock</span>
    </a>
    <button type="button" id="bottomNavMoreBtn" aria-label="More navigation options">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/><circle cx="5" cy="12" r="1"/></svg>
        <span>More</span>
    </button>
</nav>

<script>
(function () {
    const drawer = document.getElementById('mobileDrawer');
    const backdrop = document.getElementById('mobileDrawerBackdrop');
    const openBtn = document.getElementById('mobileMoreBtn');
    const bottomMoreBtn = document.getElementById('bottomNavMoreBtn');
    const closeBtn = document.getElementById('mobileDrawerClose');

    if (!drawer || !backdrop) return;

    function openDrawer() {
        drawer.hidden = false;
        backdrop.hidden = false;
        requestAnimationFrame(() => {
            drawer.classList.add('is-open');
            backdrop.classList.add('is-open');
        });
        if (openBtn) openBtn.setAttribute('aria-expanded', 'true');
    }

    function closeDrawer() {
        drawer.classList.remove('is-open');
        backdrop.classList.remove('is-open');
        if (openBtn) openBtn.setAttribute('aria-expanded', 'false');
        setTimeout(() => {
            if (!drawer.classList.contains('is-open')) {
                drawer.hidden = true;
                backdrop.hidden = true;
            }
        }, 200);
    }

    if (openBtn) openBtn.addEventListener('click', openDrawer);
    if (bottomMoreBtn) bottomMoreBtn.addEventListener('click', openDrawer);
    if (closeBtn) closeBtn.addEventListener('click', closeDrawer);
    backdrop.addEventListener('click', closeDrawer);
})();
</script>
<?php else: ?>
    </main>
<?php endif; ?>

<footer class="footer">
    <p>&copy; <?= date('Y') ?> HR Management System. All rights reserved.</p>
</footer>
</body>
</html>
