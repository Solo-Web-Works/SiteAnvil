<?php
/** @var string $username */
/** @var list<string> $errors */
?>
<section class="account">
    <h1>Account</h1>
    <p class="muted">Signed in as <strong><?= e($username) ?></strong>.</p>

    <?php if ($errors !== []): ?>
    <ul class="errors">
        <?php foreach ($errors as $error): ?>
        <li><?= e($error) ?></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <form method="post" action="/account/password" class="card form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <label>Current password
            <input type="password" name="current_password" autocomplete="current-password" required autofocus>
        </label>
        <label>New password
            <input type="password" name="new_password" autocomplete="new-password" minlength="12" required>
            <span class="hint">At least 12 characters.</span>
        </label>
        <label>New password again
            <input type="password" name="confirm_password" autocomplete="new-password" minlength="12" required>
        </label>
        <button type="submit" class="btn">Change password</button>
    </form>
</section>
