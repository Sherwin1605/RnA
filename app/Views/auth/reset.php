<span class="kicker"><span class="kicker-index">03</span>Tài khoản</span>
<h1 class="auth-title">Đặt lại mật khẩu</h1>
<?php if ($valid): ?>
<p class="auth-lead">Chọn mật khẩu mới có ít nhất 8 ký tự. Các thiết bị đang đăng nhập sẽ được đăng xuất.</p>
<form method="post" action="<?= url('/reset-password') ?>" class="form-ra" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <div class="field">
        <label for="password">Mật khẩu mới</label>
        <input id="password" name="password" type="password" required minlength="8" autocomplete="new-password"<?= invalid_attr('password') ?>>
        <?= field_error('password') ?>
    </div>
    <div class="field">
        <label for="password_confirmation">Nhập lại mật khẩu mới</label>
        <input id="password_confirmation" name="password_confirmation" type="password" required minlength="8" autocomplete="new-password">
    </div>
    <button class="btn-ra btn-ra--accent btn-ra--block" type="submit">Lưu mật khẩu mới</button>
</form>
<?php else: ?>
<p class="auth-lead">Liên kết này đã hết hạn hoặc đã được dùng.</p>
<a class="btn-ra btn-ra--accent btn-ra--block" href="<?= url('/forgot-password') ?>">Yêu cầu liên kết mới</a>
<?php endif; ?>
<p class="auth-switch"><a href="<?= url('/login') ?>">Quay lại đăng nhập</a></p>
