// Gói riêng những biểu tượng giao diện đang dùng: 524 KB còn khoảng 20 KB.
// Thêm biểu tượng mới vào view thì chạy lại: node tools/icons/build.js
const fs = require('fs'), path = require('path');
const root = path.join(__dirname, '..', '..');
const lucide = require('./lucide.min.js');

const files = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const full = path.join(dir, entry.name);
    return entry.isDirectory() ? files(full) : /\.(php|js)$/.test(entry.name) && entry.name !== 'icons.js' ? [full] : [];
});
const pascal = (name) => name.replace(/(^|-)([a-z0-9])/g, (_, dash, letter) => letter.toUpperCase());

// Tên có thể nằm trong data-lucide hoặc trong mảng cấu hình, nên nhận mọi chuỗi trùng tên biểu tượng.
const used = {};
for (const file of [...files(path.join(root, 'app')), ...files(path.join(root, 'public/assets/js'))]) {
    for (const [, name] of fs.readFileSync(file, 'utf8').matchAll(/["']([a-z][a-z0-9]*(?:-[a-z0-9]+)*)["']/g)) {
        const icon = lucide.icons[pascal(name)];
        if (icon) used[name] = icon;
    }
}
const sorted = Object.fromEntries(Object.entries(used).sort(([a], [b]) => a.localeCompare(b)));
const runtime = function (icons) {
    var NS = 'http://www.w3.org/2000/svg';
    function createIcons() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-lucide]'), function (el) {
            var name = el.getAttribute('data-lucide'), nodes = icons[name];
            if (!nodes || el.tagName.toLowerCase() === 'svg') return;
            var svg = document.createElementNS(NS, 'svg');
            var base = { width: 24, height: 24, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': 2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' };
            Object.keys(base).forEach(function (key) { svg.setAttribute(key, base[key]); });
            Array.prototype.forEach.call(el.attributes, function (attr) { svg.setAttribute(attr.name, attr.value); });
            svg.setAttribute('class', ('lucide lucide-' + name + ' ' + (el.getAttribute('class') || '')).trim());
            nodes.forEach(function (node) {
                var child = document.createElementNS(NS, node[0]);
                Object.keys(node[1]).forEach(function (key) { if (key !== 'key') child.setAttribute(key, node[1][key]); });
                svg.appendChild(child);
            });
            el.parentNode.replaceChild(svg, el);
        });
    }
    window.lucide = { createIcons: createIcons };
};
const banner = '// Tạo bởi tools/icons/build.js từ Lucide (giấy phép ISC, https://lucide.dev). Không sửa tay.\n';
const out = path.join(root, 'public/assets/js/icons.js');
fs.writeFileSync(out, banner + '(' + runtime.toString() + ')(' + JSON.stringify(sorted) + ');\n');
console.log(Object.keys(sorted).length + ' biểu tượng, ' + Math.round(fs.statSync(out).size / 1024) + ' KB');
