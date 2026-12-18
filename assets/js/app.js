window.toggleSidebar = function () {
    document.getElementById('sidebar')?.classList.toggle('show');
};

document.querySelectorAll('[data-confirm]').forEach(function (element) {
    element.addEventListener('click', function (event) {
        if (!window.confirm(element.dataset.confirm)) {
            event.preventDefault();
        }
    });
});

setInterval(function () {
    fetch('/edualert/api/notifications.php')
        .then(function (response) { return response.json(); })
        .then(function (data) {
            var badge = document.querySelector('.notification-badge');
            if (badge) badge.textContent = data.unread || 0;
        })
        .catch(function () {});
}, 60000);
