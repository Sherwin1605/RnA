// Trang chủ: cuộn êm theo từng phần trên máy tính và chỉ mục số bên phải.
// Mỗi nấc lăn chỉ dời điểm đích; trang luôn trượt về đích với vận tốc liên tục, nên lăn dồn dập không bị
// khoá hay khựng. Ngừng lăn thì trang tự về đúng mép phần gần nhất theo hướng đang đi.
(function () {
    'use strict';
    var sections = Array.prototype.slice.call(document.querySelectorAll('[data-section]'));
    if (!sections.length) return;
    var header = document.querySelector('.ra-header');
    var pager = document.querySelector('.home-pager');
    var desktop = window.matchMedia('(min-width: 992px) and (min-height: 640px)');

    var FOLLOW = 0.13;    // giây để bám theo tay lăn
    var SETTLE = 0.2;     // giây để về mép phần, chậm hơn cho êm
    var IDLE = 160;       // ms không lăn thì coi là đã ngừng
    var paused = false, raf = 0, pos = 0, velocity = 0, target = 0, wanted = 0, pace = FOLLOW;
    var direction = 1, lastWheel = 0, lastFrame = 0, settled = true;

    function maxScroll() { return document.documentElement.scrollHeight - window.innerHeight; }
    function viewHeight() { return window.innerHeight - (header ? header.offsetHeight : 0); }
    function topOf(section) {
        var top = section.getBoundingClientRect().top + window.scrollY - (header ? header.offsetHeight : 0);
        return Math.max(0, Math.min(Math.round(top), maxScroll()));
    }

    // Điểm dừng cho vị trí y khi khách ngừng lăn.
    function restingPoint(y) {
        var stops = sections.map(topOf).concat(maxScroll());
        for (var i = 0; i < stops.length - 1; i++) {
            var from = stops[i], to = stops[i + 1];
            if (y < from || y > to || to <= from) continue;
            // Phần cao hơn màn hình (cửa sổ thấp, phóng to chữ): để khách đọc tự do cho tới mép dưới.
            var free = Math.max(from, to - viewHeight());
            if (i < sections.length - 1 && free - from > 40) {
                if (y <= free) return y;
                from = free;
            }
            var enough = Math.min(40, (to - from) * 0.08);
            if (direction > 0) return y - from > enough ? to : from;
            return to - y > enough ? from : to;
        }
        return y;
    }

    function stop() { cancelAnimationFrame(raf); raf = 0; velocity = 0; settled = true; }

    function frame(now) {
        // Trang bị cuộn bằng cách khác (kéo thanh cuộn, phím): nhường ngay.
        if (Math.abs(window.scrollY - pos) > 3) { stop(); return; }
        var dt = Math.min(0.05, Math.max(0.001, (now - lastFrame) / 1000));
        lastFrame = now;
        if (!settled && now - lastWheel > IDLE) { target = restingPoint(target); pace = SETTLE; settled = true; }

        // Lò xo tắt dần tới hạn: vận tốc không bao giờ nhảy đột ngột khi đích thay đổi.
        var omega = 2 / pace, x = omega * dt, decay = 1 / (1 + x + 0.48 * x * x + 0.235 * x * x * x);
        var gap = pos - target, temp = (velocity + omega * gap) * dt;
        velocity = (velocity - omega * temp) * decay;
        pos = target + (gap + temp) * decay;

        if (settled && Math.abs(pos - target) < 0.5 && Math.abs(velocity) < 8) {
            pos = target;
            window.scrollTo({ top: pos, behavior: 'instant' });
            stop();
            return;
        }
        window.scrollTo({ top: pos, behavior: 'instant' });
        raf = requestAnimationFrame(frame);
    }

    function start() {
        if (raf) return;
        pos = window.scrollY; velocity = 0; lastFrame = performance.now();
        raf = requestAnimationFrame(frame);
    }

    function scrollsItself(node, delta) {
        for (; node && node !== document.body && node.nodeType === 1; node = node.parentNode) {
            if (node.scrollHeight <= node.clientHeight + 1 || !/(auto|scroll)/.test(getComputedStyle(node).overflowY)) continue;
            if (delta > 0 ? node.scrollTop + node.clientHeight < node.scrollHeight - 1 : node.scrollTop > 0) return true;
        }
        return false;
    }

    window.addEventListener('wheel', function (e) {
        if (paused || !desktop.matches || e.defaultPrevented || e.ctrlKey || e.shiftKey || Math.abs(e.deltaX) > Math.abs(e.deltaY)) return;
        if (e.target.closest && e.target.closest('.ai-drawer, .ai-drawer-backdrop')) return;
        if (scrollsItself(e.target, e.deltaY)) return;
        e.preventDefault();
        var delta = e.deltaY * (e.deltaMode === 1 ? 33 : e.deltaMode === 2 ? viewHeight() : 1);
        if (!delta) return;
        var turned = (delta > 0 ? 1 : -1) !== direction;
        direction = delta > 0 ? 1 : -1;
        if (!raf || turned) { target = wanted = window.scrollY; }
        // Đang trượt về mép phần mà khách lăn tiếp: tính từ chỗ đang đứng và không kéo đích lùi lại,
        // để mỗi nấc lăn chậm không nhảy thêm cả một phần.
        else if (settled) wanted = pos;
        wanted = Math.max(0, Math.min(maxScroll(), wanted + delta));
        target = direction > 0 ? Math.max(target, wanted) : Math.min(target, wanted);
        pace = FOLLOW; settled = false; lastWheel = performance.now();
        start();
    }, { passive: false });
    ['keydown', 'pointerdown', 'touchstart'].forEach(function (type) { window.addEventListener(type, stop, { passive: true }); });
    window.addEventListener('resize', stop);
    // Khung Trợ lý R&A mở thì trang phía sau đứng yên.
    document.addEventListener('ra:ai-drawer', function (e) { paused = !!(e.detail && e.detail.open); if (paused) stop(); });

    if (!pager) return;
    pager.addEventListener('click', function (e) {
        var link = e.target.closest('a[data-pager]');
        var section = link && document.getElementById(link.getAttribute('data-pager'));
        if (!section) return;
        e.preventDefault();
        target = topOf(section); pace = 0.28; settled = true;
        start();
        if (history.replaceState) history.replaceState(null, '', '#' + section.id);
    });

    // Phần nằm sau chỉ mục (đường giữa màn hình) quyết định số đang chọn và màu chữ.
    if (!('IntersectionObserver' in window)) return;
    var links = Array.prototype.slice.call(pager.querySelectorAll('a[data-pager]'));
    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (!entry.isIntersecting) return;
            links.forEach(function (link) {
                if (link.getAttribute('data-pager') === entry.target.id) link.setAttribute('aria-current', 'true');
                else link.removeAttribute('aria-current');
            });
            pager.classList.toggle('is-dark', entry.target.getAttribute('data-tone') === 'dark');
        });
    }, { rootMargin: '-50% 0px -50% 0px' });
    sections.forEach(function (section) { io.observe(section); });
})();
