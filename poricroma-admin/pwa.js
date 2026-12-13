(function () {
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function () {
                // Keep admin functional even if service worker registration is blocked
            });
        });
    }

    const installButtons = Array.prototype.slice.call(document.querySelectorAll('[data-admin-install]'));
    if (!installButtons.length) return;

    const isStandalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
        || window.navigator.standalone === true;
    if (isStandalone) return;

    let deferredPrompt = null;

    function setInstallButtonsVisible(visible) {
        installButtons.forEach(function (btn) {
            btn.hidden = !visible;
        });
    }

    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        deferredPrompt = event;
        setInstallButtonsVisible(true);
    });

    window.addEventListener('appinstalled', function () {
        deferredPrompt = null;
        setInstallButtonsVisible(false);
    });

    installButtons.forEach(function (btn) {
        btn.addEventListener('click', async function () {
            if (!deferredPrompt) return;
            btn.disabled = true;
            try {
                deferredPrompt.prompt();
                await deferredPrompt.userChoice;
            } catch (err) {
                // Ignore cancelled or failed prompt
            } finally {
                deferredPrompt = null;
                btn.disabled = false;
                setInstallButtonsVisible(false);
            }
        });
    });
})();
