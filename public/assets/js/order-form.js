/* Màn hình tạo đơn: lọc món, tăng giảm số phần, tính tạm tổng tiền. Máy chủ tính lại toàn bộ khi gửi. */
(function () {
    'use strict';
    const form = document.getElementById('orderForm');
    if (!form) return;
    const dishes = Array.from(form.querySelectorAll('.order-dish'));
    const vat = Number(form.dataset.vat || 0);
    const money = (n) => Math.round(n).toLocaleString('vi-VN') + ' ₫';
    const plain = (s) => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd');
    const qtyOf = (dish) => dish.querySelector('input[type="number"]');
    const byId = (id) => document.getElementById(id);
    const submit = byId('orderSubmit');

    function refresh() {
        let sub = 0;
        const lines = byId('cartLines');
        lines.textContent = '';
        dishes.forEach(function (dish) {
            const qty = Math.min(99, Math.max(0, Math.floor(Number(qtyOf(dish).value) || 0)));
            dish.classList.toggle('is-picked', qty > 0);
            if (!qty) return;
            const cost = qty * Number(dish.dataset.price);
            sub += cost;
            const li = document.createElement('li');
            const name = document.createElement('span');
            const price = document.createElement('span');
            name.textContent = qty + '× ' + dish.dataset.name;
            price.textContent = money(cost);
            li.append(name, price);
            lines.appendChild(li);
        });
        const tax = Math.round(sub * vat / 100);
        byId('cartSub').textContent = money(sub);
        byId('cartTax').textContent = money(tax);
        byId('cartTotal').textContent = money(sub + tax);
        byId('cartEmpty').hidden = sub > 0;
        submit.disabled = lines.children.length === 0;
    }

    function filter() {
        const q = plain(byId('dishSearch').value.trim());
        const category = byId('dishCategory').value;
        let shown = 0;
        dishes.forEach(function (dish) {
            const ok = plain(dish.dataset.name).includes(q) && (!category || dish.dataset.category === category);
            dish.hidden = !ok;
            if (ok) shown++;
        });
        byId('dishEmpty').hidden = shown > 0;
    }

    function tables() {
        const type = form.querySelector('input[name="order_type"]:checked');
        if (!type) return;
        const dineIn = type.value === 'dine_in';
        const picked = form.querySelector('input[name="table_id"]:checked');
        byId('orderTables').hidden = !dineIn;
        form.querySelectorAll('input[name="table_id"]').forEach(function (radio) {
            radio.required = dineIn;
        });
        form.querySelectorAll('[data-bookings-for]').forEach(function (box) {
            const on = dineIn && picked !== null && picked.value === box.dataset.bookingsFor;
            box.hidden = !on;
            box.querySelector('select').disabled = !on;
        });
    }

    form.addEventListener('click', function (e) {
        const button = e.target.closest('[data-step]');
        if (!button) return;
        const input = button.parentElement.querySelector('input');
        input.value = Math.min(99, Math.max(0, (Number(input.value) || 0) + Number(button.dataset.step)));
        refresh();
    });
    form.addEventListener('input', function (e) {
        if (e.target.type === 'number') refresh();
    });
    form.addEventListener('change', tables);
    // Enter trong ô tìm món hay ô số phần không được gửi đơn dở dang.
    form.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault();
    });
    byId('dishSearch').addEventListener('input', filter);
    byId('dishCategory').addEventListener('change', filter);
    form.addEventListener('submit', function () {
        // Chỉ gửi món đã chọn và chặn bấm hai lần.
        dishes.forEach(function (dish) {
            if (!(Number(qtyOf(dish).value) > 0)) dish.querySelectorAll('input').forEach(function (i) { i.disabled = true; });
        });
        submit.disabled = true;
    });
    // Bấm Quay lại của trình duyệt: mở khóa các ô đã khóa lúc gửi.
    window.addEventListener('pageshow', function (e) {
        if (e.persisted) location.reload();
    });
    refresh();
    tables();
})();
