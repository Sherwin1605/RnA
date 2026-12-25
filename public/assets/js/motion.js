// Khối nội dung mờ dần hiện ra khi cuộn tới. Tắt khi trình duyệt không hỗ trợ.
(function () {
    var root = document.documentElement;
    var calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!('IntersectionObserver' in window)) { root.classList.add('motion-off'); return; }
    // Máy bật "giảm chuyển động" (Windows: tắt Animation effects) vẫn có hiệu ứng, nhưng chỉ mờ dần, không trượt/parallax.
    root.classList.add('motion-on');
    if (calm) root.classList.add('motion-soft');

    // 1. Gắn hiệu ứng hiện dần cho các khối nội dung chung (không phải sửa từng view).
    var groups = [
        '.dish-card, .combo-card, .home-combo, .reservation-card-ra'
    ].join(',');
    var items = Array.prototype.filter.call(document.querySelectorAll(groups), function (el) {
        return !el.closest('.admin-shell') && !el.classList.contains('reveal');
    });
    items.forEach(function (el) { el.classList.add('reveal'); });

    // Lệch thời gian cho các phần tử anh em (thẻ món, thẻ combo...) để chúng hiện nối tiếp nhau.
    function stagger(list) {
        var byParent = new Map();
        list.forEach(function (el) {
            var p = el.parentNode;
            var i = byParent.get(p) || 0;
            el.style.setProperty('--reveal-delay', Math.min(i, 7) * 80 + 'ms');
            byParent.set(p, i + 1);
        });
    }
    stagger(Array.prototype.slice.call(document.querySelectorAll('.reveal')));

    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (en.isIntersecting) { en.target.classList.add('is-visible'); io.unobserve(en.target); }
        });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
    Array.prototype.forEach.call(document.querySelectorAll('.reveal'), function (el) { io.observe(el); });

})();
