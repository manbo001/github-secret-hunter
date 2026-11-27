    </div>
</div>
<script<?= csp_script_attr() ?>>
(function () {
    var btn = document.getElementById('themeToggle');
    if (!btn) { return; }
    btn.addEventListener('click', function () {
        var html = document.documentElement;
        var next = html.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        html.setAttribute('data-theme', next);
        try { localStorage.setItem('sm-theme', next); } catch (e) {}
    });
})();

// 表单确认弹窗统一处理：form[data-confirm] 提交前弹 confirm，
// 取代内联 onsubmit/onclick 事件属性（CSP nonce 模式下内联事件属性不会被执行）
document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
        if (!window.confirm(f.getAttribute('data-confirm'))) {
            e.preventDefault();
        }
    });
});

// 令牌删除确认（影响面动态文案，tokens.php 专有）
document.querySelectorAll('form[data-token-delete="1"]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (typeof tokenDeleteConfirm === 'function' && !tokenDeleteConfirm(form)) {
            e.preventDefault();
        }
    });
});
</script>
</body>
</html>
