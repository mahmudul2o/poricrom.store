(function () {
    const path = window.location.pathname;
    if (window.self !== window.top || path.startsWith('/admin') || /^\/order(?:\/|$)/.test(path)) return;
    if (document.getElementById('floating_whatsapp_btn')) return;

    const fallbackNumber = '8801619109904';
    const message = 'Hello Poricroma, I would like to inquire about a timepiece.';
    const button = document.createElement('a');
    button.id = 'floating_whatsapp_btn';
    button.className = 'storefront-whatsapp';
    if (/^\/cart(?:\/|$)/.test(path)) {
        button.classList.add('storefront-whatsapp--above-checkout');
    }
    button.target = '_blank';
    button.rel = 'noopener noreferrer';
    button.setAttribute('aria-label', 'Chat with Poricroma on WhatsApp');
    button.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor"><path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91C2.13 13.66 2.59 15.36 3.45 16.86L2.05 22L7.3 20.62C8.75 21.41 10.38 21.83 12.04 21.83C17.5 21.83 21.95 17.38 21.95 11.92C21.95 9.27 20.92 6.78 19.05 4.91C17.18 3.03 14.69 2 12.04 2M12.05 3.67C14.25 3.67 16.31 4.53 17.87 6.09C19.42 7.65 20.28 9.72 20.28 11.92C20.28 16.46 16.58 20.15 12.04 20.15C10.56 20.15 9.11 19.76 7.85 19L7.55 18.83L4.43 19.65L5.26 16.61L5.06 16.29C4.24 14.99 3.8 13.47 3.8 11.91C3.81 7.37 7.5 3.67 12.05 3.67M9.11 7.44C8.95 7.44 8.68 7.5 8.46 7.74C8.23 7.97 7.6 8.56 7.6 9.77C7.6 10.98 8.48 12.14 8.6 12.31C8.72 12.47 10.32 14.94 12.78 16C13.37 16.25 13.82 16.41 14.18 16.52C14.77 16.71 15.31 16.68 15.73 16.62C16.2 16.55 17.18 16.03 17.38 15.44C17.59 14.86 17.59 14.36 17.53 14.25C17.47 14.15 17.32 14.09 17.09 13.98C16.85 13.86 15.68 13.28 15.46 13.2C15.24 13.12 15.08 13.08 14.92 13.32C14.76 13.55 14.3 14.09 14.16 14.25C14.02 14.41 13.89 14.43 13.65 14.31C13.42 14.2 12.67 13.95 11.78 13.16C11.09 12.54 10.62 11.78 10.49 11.55C10.36 11.31 10.47 11.19 10.59 11.07C10.7 10.96 10.83 10.78 10.95 10.64C11.07 10.5 11.11 10.39 11.19 10.23C11.27 10.07 11.23 9.93 11.17 9.81C11.11 9.69 10.64 8.54 10.45 8.07C10.26 7.62 10.07 7.68 9.92 7.67C9.78 7.67 9.62 7.67 9.46 7.67C9.3 7.67 9.11 7.44 9.11 7.44Z"/></svg>';

    function normalizeNumber(value) {
        let digits = String(value || '').replace(/\D/g, '');
        if (digits.startsWith('0')) return '88' + digits;
        return digits.startsWith('880') ? digits : fallbackNumber;
    }

    function updateLink(value) {
        button.href = 'https://wa.me/' + normalizeNumber(value) + '?text=' + encodeURIComponent(message);
    }

    updateLink(fallbackNumber);
    document.body.appendChild(button);

    fetch('/api/site-content')
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (data) {
            const number = data && data.content && data.content.contact && data.content.contact.whatsapp;
            if (number) updateLink(number);
        })
        .catch(function () {});
})();
