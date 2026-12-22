<span class="kicker"><span class="kicker-index">03</span>Tài khoản</span>
<h1 class="auth-title">Quên mật khẩu</h1>
<?php if ($mailReady): ?>
<p class="auth-lead">Nhập email đã đăng ký. Chúng tôi gửi liên kết để bạn chọn mật khẩu mới.</p>
<form method="post" action="<?= url('/forgot-password') ?>" class="form-ra" novalidate>
    <?= csrf_field() ?>
    <div class="field">
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="<?= e(old('email')) ?>" required autocomplete="email"<?= invalid_attr('email') ?>>
        <?= field_error('email') ?>
    </div>
    <button class="btn-ra btn-ra--accent btn-ra--block" type="submit">Gửi liên kết</button>
</form>
<?php else: ?>
<p class="auth-lead">Vui lòng liên hệ nhà hàng và cho biết email tài khoản. Quản trị viên sẽ xác minh rồi gửi bạn liên kết đặt lại mật khẩu.</p>
<?php if (\App\Services\GoogleOAuthService::enabled()): ?>
<p>Nếu email của bạn là Gmail, bạn có thể <a href="<?= url('/auth/google') ?>">đăng nhập bằng Google</a> ngay.</p>
<?php endif; ?>
<?php endif; ?>
<p class="auth-switch"><a href="<?= url('/login') ?>">Quay lại đăng nhập</a></p>
