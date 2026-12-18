<?php
/**
 * layout/footer.php
 * Closes page-body, main-content, and app-layout. Outputs footer bar + scripts.
 */
?>
</div><!-- /.page-body -->

<footer class="app-footer">
    <span>&copy; 2026 BANAM KHATA &mdash; v<?= APP_VERSION ?></span>
</footer>
</div><!-- /.main-content -->
</div><!-- /#app-layout -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
<script src="<?= BASE_URL ?>/assets/js/app.js?v=12"></script>
<script>
// UI-05: every data table scrolls horizontally on small screens instead of clipping
document.querySelectorAll('.page-body table.table').forEach(function (t) {
    if (t.closest('.table-responsive')) return;
    var w = document.createElement('div');
    w.className = 'table-responsive';
    t.parentNode.insertBefore(w, t);
    w.appendChild(t);
});
// v8: sidebar rail/drawer, day/night theme and rail tooltips live in assets/js/app.js
</script>
</body>
</html>
