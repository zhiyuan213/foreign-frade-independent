<?php
/** Plugin Name: OZKAMA 客户页面加载提示 */
defined('ABSPATH') || exit;

// Install before the admin bundles, so the recovery UI works if they fail to load.
add_action('admin_head', static function () {
    if (($_GET['page'] ?? '') !== 'wc-admin' || ($_GET['path'] ?? '') !== '/customers') return;
    ?>
    <script id="oz-customers-session">
    (() => {
        let checking = false;
        async function check() {
            const root = document.querySelector('#root');
            if (!root || root.childElementCount || checking) return;
            const app = Array.from(document.scripts).find(s => s.src.includes('/woocommerce/assets/client/admin/app/index.js'));
            if (!app || new URL(app.src).origin !== location.origin) return;
            checking = true;
            try {
                const response = await fetch(app.src, {cache: 'no-store'});
                if (response.status !== 401 || (await response.json()).error !== 'verification_expired' || root.childElementCount) return;
                const notice = document.createElement('div');
                notice.className = 'notice notice-warning';
                notice.setAttribute('role', 'alert');
                const p = document.createElement('p');
                p.textContent = '站点验证已过期，客户列表暂时无法加载。';
                const verify = document.createElement('a');
                verify.href = <?php echo wp_json_encode(home_url('/')); ?>;
                verify.target = '_blank';
                verify.rel = 'noopener';
                verify.textContent = '打开站点完成验证';
                const reload = document.createElement('button');
                reload.type = 'button';
                reload.className = 'button';
                reload.textContent = '重新加载客户列表';
                reload.onclick = () => location.reload();
                p.append(' ', verify, '，返回后点击 ', reload);
                notice.append(p);
                root.append(notice);
            } catch { /* Other network failures do not establish that verification expired. */ }
            finally { checking = false; }
        }
        window.addEventListener('load', () => setTimeout(check, 1200), {once:true});
    })();
    </script>
    <?php
}, 0);
